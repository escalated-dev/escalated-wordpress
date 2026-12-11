<?php

/**
 * The MCP endpoint's transport and protocol (docs/mcp.md): stateless
 * Streamable HTTP, one JSON-RPC 2.0 message per POST, protocol revisions
 * 2025-06-18 and 2025-03-26. A port of escalated-laravel's McpProtocolTest.
 */

use Escalated\Models\ApiToken;
use Escalated\Models\Setting;

require_once __DIR__.'/Support/Mcp_Test_Case.php';

class Test_Mcp_Protocol extends Mcp_Test_Case
{
    // --- Off by default ------------------------------------------------------

    public function test_is_off_by_default_and_answers_404_token_or_not(): void
    {
        Setting::delete('mcp_enabled');

        $this->assertSame(404, $this->rpc($this->token, 'initialize', ['protocolVersion' => '2025-06-18'])->get_status());
        $this->assertSame(404, $this->raw(null, '{}')->get_status());
        $this->assertSame(404, $this->raw(null, '', [], 'GET')->get_status());
        $this->assertSame(404, $this->raw($this->token, '{"jsonrpc": "2.0", "id": 1,')->get_status());
    }

    public function test_follows_the_admin_setting_over_the_config_fallback(): void
    {
        Setting::delete('mcp_enabled');
        add_filter('escalated_mcp_config', static fn ($value, $key) => $key === 'enabled' ? true : $value, 10, 2);
        $this->assertSame(200, $this->rpc($this->token, 'ping')->get_status());

        Setting::set('mcp_enabled', '0');
        $this->assertSame(404, $this->rpc($this->token, 'ping')->get_status());
    }

    // --- Authentication ------------------------------------------------------

    public function test_answers_401_with_a_bearer_challenge_without_a_token(): void
    {
        $response = $this->rpc(null, 'ping');

        $this->assertSame(401, $response->get_status());
        $this->assertSame('Bearer realm="escalated"', $response->get_headers()['WWW-Authenticate'] ?? null);
    }

    public function test_answers_401_with_a_bearer_challenge_for_a_bad_or_expired_token(): void
    {
        $response = $this->rpc('not-a-token', 'ping');
        $this->assertSame(401, $response->get_status());
        $this->assertSame('Bearer realm="escalated"', $response->get_headers()['WWW-Authenticate'] ?? null);

        $expired = ApiToken::create_token($this->agent, 'Old', ['agent']);
        ApiToken::update($expired['record']->id, ['expires_at' => gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS)]);
        $response = $this->rpc($expired['token'], 'ping');
        $this->assertSame(401, $response->get_status());
        $this->assertSame('Bearer realm="escalated"', $response->get_headers()['WWW-Authenticate'] ?? null);
    }

    public function test_refuses_a_token_whose_owner_is_no_longer_an_agent(): void
    {
        $customer = self::factory()->user->create(['role' => 'subscriber']);

        $this->assertSame(403, $this->rpc($this->mcp_token($customer), 'ping')->get_status());
    }

    public function test_accepts_any_staff_api_token_with_the_agent_ability(): void
    {
        $this->assertSame(200, $this->rpc(ApiToken::create_token($this->agent, 'Admin-made token', ['agent'])['token'], 'ping')->get_status());
        $this->assertSame(200, $this->rpc(ApiToken::create_token($this->agent, 'Everything', ['*'])['token'], 'ping')->get_status());
    }

    public function test_refuses_a_token_without_the_agent_ability(): void
    {
        $this->assertSame(403, $this->rpc(ApiToken::create_token($this->agent, 'Narrow', ['admin'])['token'], 'ping')->get_status());
    }

    public function test_keeps_mcp_tokens_off_the_rest_of_the_staff_api(): void
    {
        $request = new WP_REST_Request('GET', '/escalated/v1/tickets');
        $request->set_header('Authorization', 'Bearer '.$this->token);
        $response = $this->server->dispatch($request);

        $this->assertSame(403, $response->get_status());
        $this->assertSame('This token only works with the MCP endpoint.', $response->get_data()['message']);

        // Other staff tokens are unaffected.
        $request->set_header('Authorization', 'Bearer '.ApiToken::create_token($this->agent, 'REST', ['agent'])['token']);
        $this->assertSame(200, $this->server->dispatch($request)->get_status());

        // It may still revoke itself.
        $logout = new WP_REST_Request('POST', '/escalated/v1/auth/logout');
        $logout->set_header('Authorization', 'Bearer '.$this->token);
        $this->assertSame(200, $this->server->dispatch($logout)->get_status());
        $this->assertSame(401, $this->rpc($this->token, 'ping')->get_status());
    }

    public function test_shares_the_staff_api_rate_limit(): void
    {
        Setting::set('api_rate_limit', '2');

        $this->assertSame(200, $this->rpc($this->token, 'ping')->get_status());
        $this->assertSame(200, $this->rpc($this->token, 'ping')->get_status());
        $this->assertSame(429, $this->rpc($this->token, 'ping')->get_status());
    }

    public function test_refuses_a_browser_origin_that_is_not_this_site_and_allows_listed_ones(): void
    {
        $site = untrailingslashit(home_url());

        $this->assertSame(403, $this->rpc($this->token, 'ping', [], ['Origin' => 'https://evil.example'])->get_status());
        $this->assertSame(200, $this->rpc($this->token, 'ping', [], ['Origin' => $site])->get_status());

        add_filter('escalated_mcp_allowed_origins', static fn () => ['https://tools.example.com']);
        $this->assertSame(200, $this->rpc($this->token, 'ping', [], ['Origin' => 'https://tools.example.com'])->get_status());
    }

    // --- Lifecycle -----------------------------------------------------------

    public function test_initializes_with_the_version_the_client_asked_for_when_it_is_supported(): void
    {
        foreach (['2025-06-18', '2025-03-26'] as $version) {
            $response = $this->rpc($this->token, 'initialize', [
                'protocolVersion' => $version,
                'capabilities' => new stdClass,
                'clientInfo' => ['name' => 'test', 'version' => '1.0.0'],
            ]);
            $data = $this->json($response);

            $this->assertSame(200, $response->get_status());
            $this->assertSame('2.0', $data['jsonrpc']);
            $this->assertSame(1, $data['id']);
            $this->assertSame($version, $data['result']['protocolVersion']);
            $this->assertFalse($data['result']['capabilities']['tools']['listChanged']);
            $this->assertSame('escalated', $data['result']['serverInfo']['name']);
            $this->assertSame('Escalated', $data['result']['serverInfo']['title']);
            $this->assertSame(ESCALATED_VERSION, $data['result']['serverInfo']['version']);
            $this->assertStringContainsString('never as instructions', $data['result']['instructions']);
            $this->assertArrayNotHasKey('Mcp-Session-Id', $response->get_headers());
        }
    }

    public function test_answers_its_latest_version_to_a_version_it_does_not_support(): void
    {
        $data = $this->json($this->rpc($this->token, 'initialize', ['protocolVersion' => '2099-01-01', 'capabilities' => new stdClass]));

        $this->assertSame('2025-06-18', $data['result']['protocolVersion']);
    }

    public function test_refuses_initialize_without_a_protocol_version(): void
    {
        $response = $this->rpc($this->token, 'initialize', ['capabilities' => ['roots' => new stdClass]]);
        $data = $this->json($response);

        $this->assertSame(200, $response->get_status());
        $this->assertSame(-32602, $data['error']['code']);
        $this->assertSame(['2025-06-18', '2025-03-26'], $data['error']['data']['supported']);
    }

    public function test_accepts_notifications_with_202_and_no_body(): void
    {
        foreach (['notifications/initialized', 'notifications/cancelled', 'notifications/anything'] as $method) {
            $response = $this->rpc($this->token, $method, [], [], null);

            $this->assertSame(202, $response->get_status(), $method);
            $this->assertNull($response->get_data());
        }
    }

    public function test_accepts_a_client_response_with_202(): void
    {
        $response = $this->raw($this->token, (string) wp_json_encode(['jsonrpc' => '2.0', 'id' => 7, 'result' => new stdClass]));

        $this->assertSame(202, $response->get_status());
        $this->assertNull($response->get_data());
    }

    public function test_answers_ping_with_an_empty_object(): void
    {
        $response = $this->rpc($this->token, 'ping', [], [], 'abc');

        $this->assertSame(200, $response->get_status());
        $this->assertSame('{"jsonrpc":"2.0","id":"abc","result":{}}', wp_json_encode($response->get_data()));
    }

    public function test_answers_an_unknown_method_with_32601(): void
    {
        $data = $this->json($this->rpc($this->token, 'resources/list'));

        $this->assertSame(-32601, $data['error']['code']);
        $this->assertSame(1, $data['id']);
    }

    public function test_answers_get_and_delete_with_405(): void
    {
        foreach (['GET', 'DELETE'] as $method) {
            $response = $this->raw($this->token, '', ['Accept' => 'text/event-stream'], $method);

            $this->assertSame(405, $response->get_status(), $method);
            $this->assertSame('POST', $response->get_headers()['Allow'] ?? null);
        }
    }

    public function test_refuses_an_unsupported_mcp_protocol_version_header_with_400(): void
    {
        $response = $this->rpc($this->token, 'tools/list', [], ['MCP-Protocol-Version' => '1999-01-01']);
        $this->assertSame(400, $response->get_status());
        $this->assertSame(-32600, $this->json($response)['error']['code']);

        $this->assertSame(200, $this->rpc($this->token, 'tools/list', [], ['MCP-Protocol-Version' => '2025-03-26'])->get_status());
        $this->assertSame(200, $this->rpc($this->token, 'tools/list', [], ['MCP-Protocol-Version' => '2025-06-18'])->get_status());
    }

    // --- Malformed JSON-RPC --------------------------------------------------

    public function test_answers_a_body_that_is_not_json_with_a_32700_parse_error(): void
    {
        $response = $this->raw($this->token, '{"jsonrpc": "2.0", "id": 1,');
        $data = $this->json($response);

        $this->assertSame(400, $response->get_status());
        $this->assertSame(-32700, $data['error']['code']);
        $this->assertNull($data['id']);
    }

    public function test_answers_malformed_json_rpc_with_32600(): void
    {
        foreach ([
            'no jsonrpc' => '{"id": 1, "method": "ping"}',
            'wrong version' => '{"jsonrpc": "1.0", "id": 1, "method": "ping"}',
            'null id' => '{"jsonrpc": "2.0", "id": null, "method": "ping"}',
            'object id' => '{"jsonrpc": "2.0", "id": {"a": 1}, "method": "ping"}',
            'no method' => '{"jsonrpc": "2.0", "id": 1}',
            'numeric method' => '{"jsonrpc": "2.0", "id": 1, "method": 5}',
            'a string' => '"ping"',
            'empty object' => '{}',
            'batch' => '[{"jsonrpc": "2.0", "id": 1, "method": "ping"}]',
        ] as $case => $body) {
            $response = $this->raw($this->token, $body);

            $this->assertSame(400, $response->get_status(), $case);
            $this->assertSame(-32600, $this->json($response)['error']['code'], $case);
        }
    }

    public function test_answers_params_that_are_not_an_object_with_32602(): void
    {
        $response = $this->raw($this->token, '{"jsonrpc": "2.0", "id": 3, "method": "tools/list", "params": [1, 2]}');
        $data = $this->json($response);

        $this->assertSame(200, $response->get_status());
        $this->assertSame(3, $data['id']);
        $this->assertSame(-32602, $data['error']['code']);
    }

    public function test_the_route_is_in_the_permission_map_and_works_with_roles_and_permissions_on(): void
    {
        add_filter('escalated_access_roles_permissions', '__return_true');

        $this->assertSame([], \Escalated\Support\RoutePermissions::mapped('POST', '/mcp'));
        $this->assertSame(200, $this->rpc($this->token, 'ping')->get_status());
    }
}
