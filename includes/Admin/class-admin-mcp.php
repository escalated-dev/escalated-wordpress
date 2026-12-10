<?php

namespace Escalated\Admin;

use Escalated\Models\ApiToken;
use Escalated\Models\AuditLog;
use Escalated\Services\TicketAccess;
use Escalated\Support\McpSettings;

/**
 * The MCP server's two wp-admin screens (docs/mcp.md):
 *
 * - Escalated > MCP server: the admin settings (mcp_enabled,
 *   mcp_allow_customer_replies, mcp_allow_ticket_updates).
 * - Escalated > AI assistants ("Connect an AI assistant"), for every agent
 *   while MCP is on: makes the agent's own MCP tokens (kind `mcp`, ability
 *   `agent`, named "MCP: <name>"), shows a new token once with the client
 *   instructions, and revokes them.
 */
class Admin_Mcp
{
    public const NAME_MAX = 64;

    public function __construct()
    {
        add_action('admin_init', [$this, 'handle_post']);
    }

    /** The admin settings screen. */
    public function render_settings(): void
    {
        $settings = McpSettings::all();
        $can_manage = current_user_can('escalated_settings_manage');
        $mcp_url = McpSettings::endpoint_url();
        $connect_url = McpSettings::connect_url();
        $flash = $this->take_flash();

        include ESCALATED_PLUGIN_DIR.'templates/admin/mcp-settings.php';
    }

    /** The agent's "Connect an AI assistant" screen. */
    public function render_connect(): void
    {
        if (! McpSettings::enabled()) {
            wp_die(esc_html__('The MCP server is turned off.', 'escalated'), '', ['response' => 404]);
        }

        $user = get_current_user_id();
        $mcp_url = McpSettings::endpoint_url();
        $tokens = self::tokens_for($user);
        $settings = [
            'allow_customer_replies' => McpSettings::allow_customer_replies(),
            'allow_ticket_updates' => McpSettings::allow_ticket_updates(),
        ];
        $flash = $this->take_flash();
        $plain_token = get_transient(self::token_key($user)) ?: null;
        if ($plain_token !== null) {
            delete_transient(self::token_key($user));
        }

        include ESCALATED_PLUGIN_DIR.'templates/admin/mcp-connect.php';
    }

    public function handle_post(): void
    {
        if (! isset($_POST['escalated_mcp_action'])) {
            return;
        }

        $action = sanitize_key(wp_unslash($_POST['escalated_mcp_action']));
        $settings = $action === 'save_settings';

        if (! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_escalated_nonce'] ?? '')), $settings ? 'escalated_mcp_settings' : 'escalated_mcp_tokens')) {
            wp_die(esc_html__('Security check failed.', 'escalated'));
        }

        $result = $this->process($action, wp_unslash($_POST), get_current_user_id());
        if ($result['status'] >= 400 && $result['status'] !== 422) {
            wp_die(esc_html($result['message']), '', ['response' => $result['status']]);
        }

        set_transient(self::flash_key(get_current_user_id()), [
            'type' => $result['errors'] === [] ? 'success' : 'error',
            'message' => $result['message'],
        ], MINUTE_IN_SECONDS);
        if ($result['token'] !== null) {
            set_transient(self::token_key(get_current_user_id()), $result['token'], MINUTE_IN_SECONDS);
        }

        wp_safe_redirect($settings ? McpSettings::settings_url() : McpSettings::connect_url());
        exit;
    }

    /**
     * Run one form action for this user. Returns the HTTP-like status, the
     * message to show, field errors, and the plain-text token when one was
     * made (the only time it exists outside the client).
     *
     * @param  array<string, mixed>  $input
     * @return array{status: int, message: string, errors: array<string, string>, token: ?string}
     */
    public function process(string $action, array $input, int $user): array
    {
        $result = static fn (int $status, string $message, array $errors = [], ?string $token = null) => compact('status', 'message', 'errors', 'token');

        if ($action === 'save_settings') {
            if (! user_can($user, 'escalated_settings_manage')) {
                return $result(403, __('Permission denied.', 'escalated'));
            }

            $values = [];
            $errors = [];
            foreach (array_keys(McpSettings::all()) as $key) {
                $value = $input[$key] ?? null;
                if (! in_array($value, [true, false, 0, 1, '0', '1'], true)) {
                    $errors[$key] = __('Choose on or off.', 'escalated');

                    continue;
                }
                $values[$key] = (bool) $value;
            }
            if ($errors !== []) {
                return $result(422, __('The settings were not saved.', 'escalated'), $errors);
            }

            $old = McpSettings::all();
            McpSettings::save($values);
            AuditLog::record('settings.updated', 'settings', null, $old, McpSettings::all(), $user);

            return $result(200, __('MCP settings saved.', 'escalated'));
        }

        if (! in_array($action, ['create_token', 'revoke_token'], true)) {
            return $result(400, __('Unknown action.', 'escalated'));
        }
        if (! McpSettings::enabled()) {
            return $result(404, __('The MCP server is turned off.', 'escalated'));
        }
        if (! TicketAccess::is_staff($user)) {
            return $result(403, __('Permission denied.', 'escalated'));
        }

        if ($action === 'create_token') {
            $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
            if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
                /* translators: %d: maximum length */
                return $result(422, __('The connection was not created.', 'escalated'), ['name' => sprintf(__('Give the connection a name of up to %d characters.', 'escalated'), self::NAME_MAX)]);
            }

            $created = ApiToken::create_token($user, McpSettings::TOKEN_NAME_PREFIX.sanitize_text_field($name), ['agent'], McpSettings::TOKEN_KIND);
            if (! $created) {
                return $result(500, __('The token could not be created.', 'escalated'));
            }

            return $result(201, __('Connection created. Copy the token now: it is not shown again.', 'escalated'), [], $created['token']);
        }

        $id = absint($input['id'] ?? 0);
        $token = $id > 0 ? ApiToken::find($id) : null;
        if (! $token || (int) $token->user_id !== $user || ! ApiToken::is_mcp($token)) {
            return $result(404, __('Token not found.', 'escalated'));
        }

        ApiToken::delete($id);

        return $result(200, __('Token revoked.', 'escalated'));
    }

    /**
     * The user's MCP tokens, newest first, without their hashes.
     *
     * @return list<array{id: int, name: string, created_at: ?string, last_used_at: ?string, expires_at: ?string}>
     */
    public static function tokens_for(int $user): array
    {
        $tokens = array_filter(ApiToken::for_user($user), [ApiToken::class, 'is_mcp']);
        usort($tokens, static fn ($a, $b) => [(string) $b->created_at, (int) $b->id] <=> [(string) $a->created_at, (int) $a->id]);

        return array_values(array_map(static fn ($token) => [
            'id' => (int) $token->id,
            'name' => str_starts_with((string) $token->name, McpSettings::TOKEN_NAME_PREFIX)
                ? substr((string) $token->name, strlen(McpSettings::TOKEN_NAME_PREFIX))
                : (string) $token->name,
            'created_at' => $token->created_at ?: null,
            'last_used_at' => $token->last_used_at ?: null,
            'expires_at' => $token->expires_at ?: null,
        ], $tokens));
    }

    private static function flash_key(int $user): string
    {
        return 'escalated_mcp_flash_'.$user;
    }

    private static function token_key(int $user): string
    {
        return 'escalated_mcp_new_token_'.$user;
    }

    /** @return array{type: string, message: string}|null */
    private function take_flash(): ?array
    {
        $key = self::flash_key(get_current_user_id());
        $flash = get_transient($key);
        if ($flash !== false) {
            delete_transient($key);
        }

        return is_array($flash) ? $flash : null;
    }
}
