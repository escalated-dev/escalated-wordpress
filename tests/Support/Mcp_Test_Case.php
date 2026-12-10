<?php

use Escalated\Escalated;
use Escalated\Models\ApiToken;
use Escalated\Models\Setting;
use Escalated\Models\Ticket;
use Escalated\Support\McpSettings;

/**
 * Shared helpers for the MCP tests (docs/mcp.md): a REST server, the agent's
 * MCP token, and JSON-RPC calls to POST /escalated/v1/mcp.
 */
abstract class Mcp_Test_Case extends WP_UnitTestCase
{
    public const MCP_ROUTE = '/escalated/v1/mcp';

    protected WP_REST_Server $server;

    protected int $agent;

    protected string $token;

    public function set_up(): void
    {
        parent::set_up();
        \Escalated\Activator::activate();
        // Activation runs DDL, which commits the test transaction, so rows
        // from earlier tests can still be there.
        foreach (['tickets', 'replies', 'api_tokens', 'canned_responses', 'articles', 'departments', 'department_agent', 'ticket_activities', 'ticket_tag'] as $table) {
            Escalated::db()->query('DELETE FROM '.Escalated::table($table));
        }
        foreach ([McpSettings::ENABLED, McpSettings::ALLOW_CUSTOMER_REPLIES, McpSettings::ALLOW_TICKET_UPDATES, 'visibility', 'api_rate_limit'] as $key) {
            Setting::delete($key);
        }
        Setting::set(McpSettings::ENABLED, '1');

        global $wp_rest_server;
        $this->server = $wp_rest_server = new WP_REST_Server;
        do_action('rest_api_init');

        $this->agent = self::factory()->user->create(['role' => 'escalated_agent', 'display_name' => 'Agent']);
        $this->token = $this->mcp_token($this->agent);
    }

    public function tear_down(): void
    {
        global $wp_rest_server;
        $wp_rest_server = null;
        remove_all_filters('escalated_mcp_config');
        remove_all_filters('escalated_mcp_allowed_origins');
        remove_all_filters('escalated_access_roles_permissions');
        wp_set_current_user(0);
        parent::tear_down();
    }

    /** A token of the kind the connect page makes, for this user. */
    protected function mcp_token(int $user): string
    {
        return ApiToken::create_token($user, 'MCP: Test', ['agent'], McpSettings::TOKEN_KIND)['token'];
    }

    /** POST one JSON-RPC request. */
    protected function rpc(?string $token, string $method, array $params = [], array $headers = [], $id = 1): WP_REST_Response
    {
        $message = ['jsonrpc' => '2.0', 'method' => $method];
        if ($id !== null) {
            $message['id'] = $id;
        }
        if ($params !== []) {
            $message['params'] = $params;
        }

        return $this->raw($token, (string) wp_json_encode($message), $headers);
    }

    /** Send a raw body. */
    protected function raw(?string $token, string $body, array $headers = [], string $method = 'POST'): WP_REST_Response
    {
        $request = new WP_REST_Request($method, self::MCP_ROUTE);
        $request->set_header('Content-Type', 'application/json');
        $request->set_header('Accept', 'application/json, text/event-stream');
        if ($token !== null) {
            $request->set_header('Authorization', 'Bearer '.$token);
        }
        foreach ($headers as $name => $value) {
            $request->set_header($name, $value);
        }
        $request->set_body($body);

        $response = rest_ensure_response($this->server->dispatch($request));

        return apply_filters('rest_post_dispatch', $response, $this->server, $request);
    }

    /** Call a tool; returns the JSON-RPC result as decoded JSON. */
    protected function tool(string $name, array $arguments = [], ?string $token = null): array
    {
        $response = $this->rpc($token ?? $this->token, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        $this->assertSame(200, $response->get_status(), (string) wp_json_encode($response->get_data()));

        return $this->json($response)['result'];
    }

    /** The response data as a client would decode it. */
    protected function json(WP_REST_Response $response): array
    {
        return json_decode((string) wp_json_encode($response->get_data()), true);
    }

    /** @return list<string> */
    protected function tool_names(): array
    {
        return array_column($this->json($this->rpc($this->token, 'tools/list'))['result']['tools'], 'name');
    }

    protected function ticket(array $attributes = []): object
    {
        $id = Ticket::create(array_merge([
            'reference' => Ticket::generate_reference(),
            'subject' => 'Help',
            'description' => 'Please help.',
            'status' => 'open',
            'priority' => 'medium',
            'guest_name' => 'Pat Customer',
            'guest_email' => 'pat@example.com',
        ], $attributes));

        return Ticket::find($id);
    }

    protected function reply_count(): int
    {
        return (int) Escalated::db()->get_var('SELECT COUNT(*) FROM '.Escalated::table('replies'));
    }
}
