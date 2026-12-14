<?php

namespace Logwise\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Logwise\Mcp\Server;

final class McpController
{
    public function __invoke(Request $request, Server $server): JsonResponse|Response
    {
        $version = $request->headers->get('MCP-Protocol-Version');
        if ($version !== null && ! in_array($version, Server::PROTOCOL_VERSIONS, true)) {
            return response()->json([
                'jsonrpc' => '2.0', 'id' => null,
                'error' => ['code' => -32600, 'message' => 'Unsupported MCP-Protocol-Version. Supported: '.implode(', ', Server::PROTOCOL_VERSIONS)],
            ], 400);
        }

        $raw = $request->getContent();
        if (strlen($raw) > 1_000_000) {
            return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Request too large']], 413);
        }

        $message = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']], 400);
        }

        if ($channel = config('logwise.audit_channel')) {
            $key = $request->attributes->get('logwise_key');
            $ip = $request->ip();
            $server->onCall(fn (string $tool, array $args) => Log::channel($channel)->info('logwise tool call', [
                'tool' => $tool, 'key' => $key, 'ip' => $ip, 'args' => array_keys($args),
            ]));
        }

        // JSON-RPC batch (older protocol versions)
        if (is_array($message) && array_is_list($message) && $message !== []) {
            $responses = array_values(array_filter(array_map(fn ($m) => $server->handle($m), array_slice($message, 0, 20))));

            return $responses === [] ? response('', 202) : $this->json($responses);
        }

        $response = $server->handle($message);

        return $response === null ? response('', 202) : $this->json($response);
    }

    public function notAllowed(): Response
    {
        // Stateless server: no SSE stream (GET) and no sessions to delete (DELETE).
        return response('', 405, ['Allow' => 'POST']);
    }

    private function json(array $payload): JsonResponse
    {
        return response()->json($payload, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
