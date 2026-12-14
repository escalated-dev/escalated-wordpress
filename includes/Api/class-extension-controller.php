<?php

namespace Escalated\Api;

use Escalated\Escalated;
use Escalated\Models\ApiToken;
use Escalated\Services\TicketAccess;
use Escalated\Support\BrowserExtensions;
use WP_REST_Request;
use WP_REST_Response;

class Extension_Controller extends Base_Controller
{
    public function register_routes(): void
    {
        foreach (['meta', 'auth/exchange', 'auth/revoke'] as $endpoint) {
            register_rest_route($this->namespace, '/'.$endpoint, [
                'methods' => $endpoint === 'meta' ? 'GET' : 'POST',
                'callback' => [$this, 'handle'],
                'permission_callback' => '__return_true',
            ]);
        }
    }

    public function handle(WP_REST_Request $request): WP_REST_Response
    {
        $action = basename($request->get_route());
        $limit = $action === 'exchange' ? 10 : 60;
        $key = 'escalated_extension_'.hash('sha256', $action.'|'.($_SERVER['REMOTE_ADDR'] ?? 'local'));
        $now = time();
        $bucket = get_transient($key);
        if (! is_array($bucket) || $bucket['until'] <= $now) {
            $bucket = ['until' => $now + 60, 'count' => 0];
        }
        $remaining = $bucket['until'] - $now;
        if ($bucket['count'] >= $limit) {
            $response = new WP_REST_Response(['message' => 'Too many requests.', 'retry_after' => $remaining], 429);
            $response->header('Retry-After', (string) $remaining);
        } else {
            $bucket['count']++;
            set_transient($key, $bucket, $remaining);
            $response = match ($action) {
                'exchange' => $this->exchange($request->get_json_params() ?? []),
                'revoke' => $this->revoke($request),
                default => $this->meta($request),
            };
        }
        $response->header('X-RateLimit-Limit', (string) $limit);
        $response->header('X-RateLimit-Remaining', (string) ($limit - $bucket['count']));
        $response->header('Cache-Control', 'no-store');
        if ($action === 'meta') {
            $response->header('Vary', 'Authorization');
        }

        return $response;
    }

    private function current(WP_REST_Request $request): ?object
    {
        $header = (string) $request->get_header('Authorization');
        if (! preg_match('/\ABearer (\S+)\z/i', $header, $match)) {
            return null;
        }
        $token = ApiToken::find_by_token($match[1]);
        if (! $token || ApiToken::is_mcp($token) || ! TicketAccess::is_staff((int) $token->user_id)
            || ($token->expires_at && strtotime($token->expires_at) <= time())) {
            return null;
        }

        return $token;
    }

    private function meta(WP_REST_Request $request): WP_REST_Response
    {
        $info = [
            'api_version' => '1.0', 'backend' => 'wordpress',
            'features' => ['tickets.create', 'tickets.updated_since', 'tickets.open_filter', 'tickets.last_customer_reply_at', 'tickets.macro', 'macros', 'canned_responses', 'auth.exchange', 'auth.revoke'],
            'connect_url' => BrowserExtensions::url(),
            'web_url_template' => admin_url('admin.php?page=escalated&action=view&reference={reference}'),
        ];
        if ($this->current($request)) {
            $info['backend_version'] = ESCALATED_VERSION;
        }

        return new WP_REST_Response($info);
    }

    private function revoke(WP_REST_Request $request): WP_REST_Response
    {
        $token = $this->current($request);
        if (! $token) {
            return new WP_REST_Response(['message' => 'Unauthenticated.'], 401);
        }

        return ApiToken::delete($token->id) ? new WP_REST_Response(null, 204) : new WP_REST_Response(['message' => 'Could not revoke token.'], 500);
    }

    private function exchange(array $body): WP_REST_Response
    {
        foreach (['code', 'code_verifier', 'redirect_uri'] as $field) {
            if (! is_string($body[$field] ?? null) || $body[$field] === '') {
                return new WP_REST_Response(['message' => 'A code, verifier and redirect URI are required.'], 422);
            }
        }
        $invalid = new WP_REST_Response(['message' => 'Invalid or expired code.'], 400);
        $table = Escalated::table('extension_codes');
        $db = Escalated::db();
        $digest = hash('sha256', $body['code']);
        // Claim before verifying. Mark a concurrent replay so the original
        // request cannot link a new token after the replay has returned.
        $claimed = $db->update($table, ['used' => 1], ['digest' => $digest, 'used' => 0]);
        if ($claimed === false) {
            return $invalid;
        }
        if ($claimed === 0) {
            $db->update($table, ['used' => 2], ['digest' => $digest, 'used' => 1]);
            $issued = $db->get_var($db->prepare("SELECT issued_token_id FROM {$table} WHERE digest = %s", $digest));
            if ($issued) {
                $db->delete(ApiToken::table(), ['kind' => BrowserExtensions::KIND, 'id' => $issued]);
            }

            return $invalid;
        }

        $row = $db->get_row($db->prepare("SELECT * FROM {$table} WHERE digest = %s", $digest));
        $verifier = $body['code_verifier'];
        if (! $row || (int) $row->expires_at <= time() || $row->redirect_uri !== $body['redirect_uri']
            || ! preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $verifier)
            || ! hash_equals($row->challenge, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='))
            || ! TicketAccess::is_staff((int) $row->user_id)) {
            return $invalid;
        }
        $user = get_userdata((int) $row->user_id);
        if (! $user) {
            return $invalid;
        }
        $name = 'Browser extension'.($row->client_name === '' ? '' : ' ('.$row->client_name.')');
        $plain = bin2hex(random_bytes(32));
        $id = ApiToken::create(['user_id' => $user->ID, 'name' => $name, 'kind' => BrowserExtensions::KIND,
            'token' => hash('sha256', $plain), 'abilities' => ['agent'], 'extension_id' => $row->extension_id]);
        if (! $id) {
            return $invalid;
        }
        if ($db->update($table, ['issued_token_id' => $id], ['digest' => $digest, 'used' => 1]) !== 1) {
            ApiToken::delete($id);

            return $invalid;
        }

        return new WP_REST_Response([
            'token' => $plain, 'token_type' => 'Bearer', 'expires_at' => null,
            'user' => ['id' => $user->ID, 'name' => $user->display_name, 'email' => $user->user_email],
        ]);
    }
}
