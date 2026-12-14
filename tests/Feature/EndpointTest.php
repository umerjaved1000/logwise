<?php

namespace Logwise\Tests\Feature;

use Logwise\Tests\TestCase;

class EndpointTest extends TestCase
{
    public function test_disabled_endpoint_is_hidden(): void
    {
        config(['logwise.enabled' => false]);
        $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertNotFound();
    }

    public function test_endpoint_without_keys_is_hidden(): void
    {
        config(['logwise.keys' => '']);
        $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertNotFound();
    }

    public function test_missing_or_wrong_key_is_rejected(): void
    {
        $this->postJson('/mcp/logwise', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])
            ->assertStatus(401)->assertHeader('WWW-Authenticate');

        $this->withHeaders(['Authorization' => 'Bearer lw_wrong'])
            ->postJson('/mcp/logwise', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])
            ->assertStatus(401);
    }

    public function test_x_api_key_header_works(): void
    {
        $this->withHeaders(['X-Api-Key' => self::KEY])
            ->postJson('/mcp/logwise', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])
            ->assertOk()->assertJsonPath('id', 1);
    }

    public function test_failed_attempts_are_throttled(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->withHeaders(['Authorization' => 'Bearer nope'])->postJson('/mcp/logwise', [])->assertStatus(401);
        }
        $this->withHeaders(['Authorization' => 'Bearer nope'])->postJson('/mcp/logwise', [])->assertStatus(429);
    }

    public function test_ip_allow_list_and_origin_check(): void
    {
        config(['logwise.allowed_ips' => ['10.0.0.0/8']]);
        $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertForbidden();

        config(['logwise.allowed_ips' => ['127.0.0.1']]);
        $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertOk();

        $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Origin' => 'https://evil.example'])->assertForbidden();
        $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Origin' => 'https://claude.ai'])->assertOk();
    }

    public function test_initialize_list_and_protocol_basics(): void
    {
        $init = $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1'],
        ]]);
        $init->assertOk()
            ->assertJsonPath('result.protocolVersion', '2025-06-18')
            ->assertJsonPath('result.serverInfo.name', 'logwise')
            ->assertJsonPath('result.capabilities.tools.listChanged', false);

        $this->mcp(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->assertStatus(202);

        $list = $this->mcp(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], ['MCP-Protocol-Version' => '2025-06-18'])->assertOk();
        $tools = collect($list->json('result.tools'));
        $this->assertEqualsCanonicalizing(
            ['summarize_errors', 'tail_logs', 'search_logs', 'log_stats', 'list_log_files', 'failed_jobs', 'app_health'],
            $tools->pluck('name')->all()
        );
        foreach ($tools as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint']);
            $this->assertFalse($tool['annotations']['destructiveHint']);
            $this->assertNotEmpty($tool['title']);
            $this->assertSame('object', $tool['inputSchema']['type']);
        }

        $this->mcp(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'nope'])->assertJsonPath('error.code', -32601);
        $this->mcp(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'ping'], ['MCP-Protocol-Version' => '1999-01-01'])->assertStatus(400);
        $this->withHeaders(['Authorization' => 'Bearer '.self::KEY])->get('/mcp/logwise')->assertStatus(405);
    }

    public function test_bad_tool_arguments_return_tool_errors(): void
    {
        [$result] = $this->callTool('tail_logs', ['limit' => 0]);
        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('at least 1', $result['content'][0]['text']);

        [$result] = $this->callTool('search_logs', []);
        $this->assertTrue($result['isError']);

        [$result] = $this->callTool('tail_logs', ['file' => '../.env']);
        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('Unknown log file', $result['content'][0]['text']);

        $this->mcp(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/call', 'params' => ['name' => 'drop_tables']])
            ->assertJsonPath('error.code', -32602);
    }
}
