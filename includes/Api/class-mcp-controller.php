<?php

/**
 * The MCP endpoint (docs/mcp.md): POST /wp-json/escalated/v1/mcp.
 */

namespace Escalated\Api;

use Escalated\Mcp\JsonRpcException;
use Escalated\Mcp\McpServer;
use Escalated\Services\TicketAccess;
use Escalated\Support\McpSettings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Streamable HTTP, stateless: one JSON-RPC 2.0 message per POST and one JSON
 * answer (no SSE stream, no session id). GET and DELETE answer 405, as the
 * transport allows for a server that offers neither a server-to-client
 * stream nor sessions. A port of escalated-laravel's McpController and
 * GuardMcpEndpoint.
 *
 * Before the message is read (the permission callback):
 *
 * - 404 while the admin has not turned the MCP server on, so an install that
 *   never enables it has no endpoint that answers.
 * - 403 for a browser Origin that is neither this site's nor listed in
 *   ESCALATED_MCP_ALLOWED_ORIGINS (the transport's DNS rebinding rule).
 *   Desktop and command-line clients send no Origin.
 * - The staff API token check: 401 (with `WWW-Authenticate: Bearer`) for a
 *   missing, unknown or expired token, 403 for a token without the `agent`
 *   ability or whose owner is no longer staff, 429 over the API rate limit.
 *
 * Then notifications and client responses are accepted with 202 and no
 * body. A body that is not JSON, not a JSON-RPC 2.0 message, or a batch
 * answers 400 with a JSON-RPC error. Method errors (unknown method or tool,
 * bad params) answer 200 with the error in the body, as JSON-RPC does.
 */
class Mcp_Controller extends Base_Controller
{
    /** Whether the last token check failed on the rate limit. */
    private bool $rate_limited = false;

    public function register_routes(): void
    {
        register_rest_route($this->namespace, '/mcp', [
            [
                'methods' => [WP_REST_Server::READABLE, WP_REST_Server::CREATABLE, WP_REST_Server::DELETABLE],
                'callback' => [$this, 'handle'],
                'permission_callback' => [$this, 'guard'],
                'args' => [],
            ],
        ]);

        // WordPress answers a JSON body it cannot parse with its own 400
        // before the permission callback runs; this endpoint answers it after
        // its own checks, as a JSON-RPC parse error.
        add_filter('rest_request_before_callbacks', [self::class, 'keep_invalid_json'], 10, 3);
        // After WordPress's own Allow header (rest_send_allow_header, priority 10).
        add_filter('rest_post_dispatch', [self::class, 'finish_response'], 20, 3);
    }

    /** The endpoint's route, as WordPress matches it. */
    public static function route(): string
    {
        return '/escalated/v1/mcp';
    }

    /**
     * @param  mixed  $response
     * @return mixed
     */
    public static function keep_invalid_json($response, $handler, $request)
    {
        if ($response instanceof WP_Error && $response->get_error_code() === 'rest_invalid_json'
            && $request instanceof WP_REST_Request && $request->get_route() === self::route()) {
            return null;
        }

        return $response;
    }

    /**
     * A 401 from the endpoint gets `WWW-Authenticate: Bearer`, and a 405
     * `Allow: POST` in place of the methods WordPress lists for the route.
     *
     * @param  mixed  $response
     * @return mixed
     */
    public static function finish_response($response, $server, $request)
    {
        if (! $response instanceof WP_REST_Response || ! $request instanceof WP_REST_Request || $request->get_route() !== self::route()) {
            return $response;
        }

        if ($response->get_status() === 401) {
            $response->header('WWW-Authenticate', 'Bearer realm="escalated"');
        } elseif ($response->get_status() === 405) {
            $response->header('Allow', 'POST');
        }

        return $response;
    }

    /**
     * @return true|WP_Error
     */
    public function guard(WP_REST_Request $request)
    {
        if (! McpSettings::enabled()) {
            return $this->error('rest_no_route', __('No route was found matching the URL and request method.', 'escalated'), 404);
        }

        $origin = $request->get_header('origin');
        if ($origin !== null && $origin !== '' && ! $this->origin_allowed($origin)) {
            return $this->error('escalated_forbidden', __('This origin may not use the MCP endpoint.', 'escalated'), 403);
        }

        $this->rate_limited = false;
        if ($this->check_token_permission($request) === null) {
            return $this->rate_limited
                ? $this->error('escalated_rate_limited', __('Too many requests.', 'escalated'), 429)
                : $this->token_error();
        }

        return true;
    }

    protected function check_rate_limit(string $token_hash): bool
    {
        $allowed = parent::check_rate_limit($token_hash);
        $this->rate_limited = ! $allowed;

        return $allowed;
    }

    public function handle(WP_REST_Request $request): WP_REST_Response
    {
        if ($request->get_method() !== 'POST') {
            $response = new WP_REST_Response(null, 405);
            $response->header('Allow', 'POST');

            return $response;
        }

        try {
            $message = json_decode($request->get_body(), true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return $this->rpc_error(null, new JsonRpcException(JsonRpcException::PARSE_ERROR, 'Parse error: the body is not valid JSON.'), 400);
        }

        if (! is_array($message) || $message === [] || array_is_list($message)) {
            $error = is_array($message) && $message !== []
                ? 'Batch requests are not supported: send one JSON-RPC message per request.'
                : 'Invalid Request: expected a JSON-RPC 2.0 message object.';

            return $this->rpc_error(null, new JsonRpcException(JsonRpcException::INVALID_REQUEST, $error), 400);
        }

        $has_id = array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        $valid_id = is_string($id) || is_int($id);

        if (($message['jsonrpc'] ?? null) !== '2.0' || ($has_id && ! $valid_id)) {
            return $this->rpc_error($valid_id ? $id : null, new JsonRpcException(JsonRpcException::INVALID_REQUEST, 'Invalid Request: expected "jsonrpc": "2.0" and a string or number id.'), 400);
        }

        $method = $message['method'] ?? null;

        if ($method === null) {
            // A client's response to a server request. This server sends
            // none, so there is nothing to match it to: accept and drop it.
            if ($has_id && (array_key_exists('result', $message) || array_key_exists('error', $message))) {
                return new WP_REST_Response(null, 202);
            }

            return $this->rpc_error($valid_id ? $id : null, new JsonRpcException(JsonRpcException::INVALID_REQUEST, 'Invalid Request: no method.'), 400);
        }

        if (! is_string($method) || $method === '') {
            return $this->rpc_error($valid_id ? $id : null, new JsonRpcException(JsonRpcException::INVALID_REQUEST, 'Invalid Request: method must be a string.'), 400);
        }

        // A notification (no id): notifications/initialized, cancelled, ...
        if (! $has_id) {
            return new WP_REST_Response(null, 202);
        }

        $version = $request->get_header('mcp_protocol_version');
        if ($method !== 'initialize' && $version !== null && ! McpServer::supports_version($version)) {
            return $this->rpc_error($id, new JsonRpcException(JsonRpcException::INVALID_REQUEST, "Unsupported MCP-Protocol-Version: {$version}.", [
                'supported' => McpServer::PROTOCOL_VERSIONS,
            ]), 400);
        }

        $params = $message['params'] ?? [];
        if (! is_array($params) || ($params !== [] && array_is_list($params))) {
            return $this->rpc_error($id, new JsonRpcException(JsonRpcException::INVALID_PARAMS, 'Invalid params: params must be an object.'));
        }

        $user = TicketAccess::token_user($request) ?? 0;

        try {
            $result = TicketAccess::run_as($user, static fn () => (new McpServer)->call($method, $params, $user));
        } catch (JsonRpcException $e) {
            return $this->rpc_error($id, $e);
        } catch (\Throwable $e) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('Escalated MCP: '.$e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
            }

            return $this->rpc_error($id, new JsonRpcException(JsonRpcException::INTERNAL_ERROR, 'Internal error.'));
        }

        return new WP_REST_Response(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], 200);
    }

    /** @param  string|int|null  $id */
    private function rpc_error($id, JsonRpcException $e, int $status = 200): WP_REST_Response
    {
        return new WP_REST_Response(['jsonrpc' => '2.0', 'id' => $id, 'error' => $e->to_error()], $status);
    }

    private function origin_allowed(string $origin): bool
    {
        $origin = rtrim(strtolower($origin), '/');

        foreach (array_merge([home_url(), site_url(), rest_url()], McpSettings::allowed_origins()) as $candidate) {
            $parts = is_string($candidate) && $candidate !== '' ? wp_parse_url($candidate) : false;
            if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
                continue;
            }

            $normalised = strtolower($parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : ''));
            if ($normalised === $origin) {
                return true;
            }
        }

        return false;
    }
}
