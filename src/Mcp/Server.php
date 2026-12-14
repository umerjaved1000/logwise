<?php

namespace Logwise\Mcp;

use InvalidArgumentException;
use Logwise\Support\Output;

/**
 * Stateless MCP JSON-RPC handler (tools only).
 */
final class Server
{
    public const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    public const VERSION = '1.0.0';

    /** @var array<string, Tool> */
    private array $tools = [];

    /** @var callable|null fn(string $tool, array $args): void */
    private $onCall;

    /**
     * @param  Tool[]  $tools
     */
    public function __construct(array $tools, private readonly Toolkit $kit, private readonly string $name = 'logwise')
    {
        foreach ($tools as $tool) {
            $this->tools[$tool->name()] = $tool;
        }
    }

    public function onCall(callable $callback): void
    {
        $this->onCall = $callback;
    }

    public function tools(): array
    {
        return $this->tools;
    }

    /**
     * Handles one JSON-RPC message. Returns null for notifications and responses.
     */
    public function handle(mixed $message): ?array
    {
        if (! is_array($message) || array_is_list($message)) {
            return $this->error(null, -32600, 'Invalid Request');
        }

        $id = $message['id'] ?? null;
        $isRequest = array_key_exists('id', $message);

        if (! isset($message['method'])) {
            // A JSON-RPC response or garbage: responses need no reply.
            return isset($message['result']) || isset($message['error']) ? null : $this->error($id, -32600, 'Invalid Request');
        }

        if (($message['jsonrpc'] ?? null) !== '2.0' || ! is_string($message['method'])) {
            return $this->error($id, -32600, 'Invalid Request');
        }

        if (! $isRequest) {
            return null; // notification (e.g. notifications/initialized)
        }

        $params = $message['params'] ?? [];
        if (! is_array($params)) {
            return $this->error($id, -32602, 'Invalid params');
        }

        try {
            return match ($message['method']) {
                'initialize' => $this->result($id, $this->initialize($params)),
                'ping' => $this->result($id, new \stdClass()),
                'tools/list' => $this->result($id, ['tools' => array_values(array_map(fn (Tool $t) => $t->definition($this->kit), $this->tools))]),
                'tools/call' => $this->callTool($id, $params),
                'resources/list' => $this->result($id, ['resources' => []]),
                'resources/templates/list' => $this->result($id, ['resourceTemplates' => []]),
                'prompts/list' => $this->result($id, ['prompts' => []]),
                'logging/setLevel' => $this->result($id, new \stdClass()),
                default => $this->error($id, -32601, 'Method not found: '.$message['method']),
            };
        } catch (\Throwable $e) {
            report($e);

            return $this->error($id, -32603, 'Internal error');
        }
    }

    private function initialize(array $params): array
    {
        $requested = (string) ($params['protocolVersion'] ?? '');

        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => [
                'name' => $this->name,
                'title' => 'Logwise: Laravel logs',
                'version' => self::VERSION,
            ],
            'instructions' => 'Read-only access to this Laravel application\'s logs, failed queue jobs and basic health. Secrets and personal data are redacted before results are returned. Times are in the app timezone shown in each result. Start with summarize_errors or tail_logs; use search_logs with include_trace for details of one error.',
        ];
    }

    private function callTool(mixed $id, array $params): array
    {
        $name = $params['name'] ?? null;
        if (! is_string($name) || ! isset($this->tools[$name])) {
            return $this->error($id, -32602, 'Unknown tool: '.(is_string($name) ? $name : '(missing)'));
        }

        $tool = $this->tools[$name];
        $args = $params['arguments'] ?? [];
        if (! is_array($args)) {
            return $this->error($id, -32602, 'Tool arguments must be an object');
        }

        try {
            $args = $this->validate($tool, $args);
        } catch (InvalidArgumentException $e) {
            return $this->result($id, $this->toolError($e->getMessage()));
        }

        if ($this->onCall) {
            ($this->onCall)($name, $args);
        }

        try {
            [$payload, $listKey] = $tool->run($args, $this->kit);
        } catch (InvalidArgumentException $e) {
            return $this->result($id, $this->toolError($e->getMessage()));
        } catch (\Throwable $e) {
            report($e);

            return $this->result($id, $this->toolError('The tool failed: '.$this->kit->redactor->text(class_basename($e).': '.$e->getMessage())));
        }

        $payload = $this->kit->redactor->deep($payload);
        $text = Output::encode($payload, (int) ($this->kit->limits['max_response_bytes'] ?? 120000), $listKey);

        return $this->result($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => false]);
    }

    /** Minimal JSON-schema validation and coercion for tool arguments. */
    private function validate(Tool $tool, array $args): array
    {
        $props = $tool->properties($this->kit);
        $out = [];

        foreach ($args as $key => $value) {
            if (! isset($props[$key])) {
                throw new InvalidArgumentException("Unknown argument \"{$key}\". Allowed: ".(implode(', ', array_keys($props)) ?: 'none').'.');
            }
        }

        foreach ($tool->required() as $req) {
            if (! array_key_exists($req, $args) || $args[$req] === null || $args[$req] === '') {
                throw new InvalidArgumentException("Missing required argument \"{$req}\".");
            }
        }

        foreach ($props as $key => $schema) {
            if (! array_key_exists($key, $args) || $args[$key] === null) {
                if (array_key_exists('default', $schema)) {
                    $out[$key] = $schema['default'];
                }
                continue;
            }

            $v = $args[$key];
            switch ($schema['type'] ?? 'string') {
                case 'integer':
                    if (is_string($v) && preg_match('/^-?\d+$/', $v)) {
                        $v = (int) $v;
                    }
                    if (is_float($v) && floor($v) === $v) {
                        $v = (int) $v;
                    }
                    if (! is_int($v)) {
                        throw new InvalidArgumentException("\"{$key}\" must be an integer.");
                    }
                    if (isset($schema['minimum']) && $v < $schema['minimum']) {
                        throw new InvalidArgumentException("\"{$key}\" must be at least {$schema['minimum']}.");
                    }
                    if (isset($schema['maximum']) && $v > $schema['maximum']) {
                        throw new InvalidArgumentException("\"{$key}\" must be at most {$schema['maximum']}.");
                    }
                    break;
                case 'boolean':
                    if (is_string($v) && in_array(strtolower($v), ['true', 'false', '1', '0'], true)) {
                        $v = in_array(strtolower($v), ['true', '1'], true);
                    }
                    if (! is_bool($v)) {
                        throw new InvalidArgumentException("\"{$key}\" must be true or false.");
                    }
                    break;
                default:
                    if (! is_string($v)) {
                        throw new InvalidArgumentException("\"{$key}\" must be a string.");
                    }
                    if (isset($schema['enum'])) {
                        $v = strtolower($v);
                        if (! in_array($v, $schema['enum'], true)) {
                            throw new InvalidArgumentException("\"{$key}\" must be one of: ".implode(', ', $schema['enum']).'.');
                        }
                    }
                    if (isset($schema['minLength']) && mb_strlen($v) < $schema['minLength']) {
                        throw new InvalidArgumentException("\"{$key}\" must be at least {$schema['minLength']} characters.");
                    }
                    if (isset($schema['maxLength']) && mb_strlen($v) > $schema['maxLength']) {
                        throw new InvalidArgumentException("\"{$key}\" must be at most {$schema['maxLength']} characters.");
                    }
            }
            $out[$key] = $v;
        }

        return $out;
    }

    private function toolError(string $message): array
    {
        return ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true];
    }

    private function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
