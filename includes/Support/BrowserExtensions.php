<?php

namespace Escalated\Support;

use Escalated\Escalated;
use Escalated\Models\ApiToken;
use Escalated\Services\TicketAccess;

final class BrowserExtensions
{
    public const KIND = 'browser_extension';

    public static function register(): void
    {
        add_action('admin_post_escalated_connect_extension', [self::class, 'connect']);
        add_action('admin_post_nopriv_escalated_connect_extension', [self::class, 'connect']);
        add_action('admin_post_escalated_disconnect_extension', [self::class, 'disconnect']);
    }

    public static function url(): string
    {
        return admin_url('admin-post.php?action=escalated_connect_extension');
    }

    private static function staff(): bool
    {
        $user = get_current_user_id();

        return TicketAccess::is_staff($user) && (! AccessFeatures::two_factor() || TwoFactorGate::denial($user, false) === null);
    }

    private static function valid($uri): bool
    {
        return is_string($uri) && preg_match('#\Ahttps://[a-p]{32}\.chromiumapp\.org/\z#D', $uri) === 1;
    }

    /** The screen and both form actions validate the unmodified parameters. */
    public static function decision(array $input, bool $show = false): array
    {
        $uri = $input['redirect_uri'] ?? null;
        if (! self::valid($uri)) {
            return ['status' => 400];
        }
        if (! self::staff()) {
            return ['status' => 403];
        }
        if (! $show && (! is_string($input['_wpnonce'] ?? null) || ! wp_verify_nonce($input['_wpnonce'], 'escalated_extension'))) {
            return ['status' => 403];
        }
        $state = is_string($input['state'] ?? null) ? $input['state'] : '';
        $challenge = $input['code_challenge'] ?? null;
        $finish = static function (array $params) use ($uri, $state) {
            if ($state !== '') {
                $params['state'] = $state;
            }

            return ['status' => 302, 'redirect' => $uri.'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986)];
        };
        if ($state === '' || ! is_string($challenge) || ! preg_match('/\A[A-Za-z0-9_-]{43}\z/', $challenge) || ($input['code_challenge_method'] ?? '') !== 'S256') {
            return $finish(['error' => 'invalid_request']);
        }
        $name = is_string($input['client_name'] ?? null) ? $input['client_name'] : '';
        preg_match('/\A.{0,64}/us', $name, $match);
        $name = $match[0] ?? '';
        $id = substr($uri, 8, 32);
        if ($show) {
            return ['status' => 200, 'extension_id' => $id, 'params' => ['client_name' => $name, 'redirect_uri' => $uri, 'state' => $state, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256']];
        }
        if (($input['decision'] ?? '') !== 'approve') {
            return $finish(['error' => 'access_denied']);
        }

        $db = Escalated::db();
        $table = Escalated::table('extension_codes');
        $db->query($db->prepare("DELETE FROM {$table} WHERE expires_at < %d", time() - 60));
        $code = bin2hex(random_bytes(32));
        $ok = $db->insert($table, [
            'digest' => hash('sha256', $code), 'challenge' => $challenge, 'user_id' => get_current_user_id(),
            'redirect_uri' => $uri, 'extension_id' => $id, 'client_name' => $name, 'expires_at' => time() + 60,
        ]);

        return $ok ? $finish(['code' => $code]) : ['status' => 500];
    }

    public static function connect(): void
    {
        nocache_headers();
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: frame-ancestors 'none'");
        header('Referrer-Policy: no-referrer');
        $show = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET';
        $input = wp_unslash($show ? $_GET : $_POST);
        if (! self::valid($input['redirect_uri'] ?? null)) {
            wp_die(esc_html__('Invalid extension callback.', 'escalated'), '', ['response' => 400]);
        }
        if ($show && ! is_user_logged_in()) {
            $params = array_intersect_key($input, array_flip(['redirect_uri', 'client_name', 'state', 'code_challenge', 'code_challenge_method']));
            wp_safe_redirect(wp_login_url(self::url().'&'.http_build_query($params, '', '&', PHP_QUERY_RFC3986)));
            exit;
        }
        $result = self::decision($input, $show);
        if ($result['status'] === 302) {
            // The destination was matched against the exact extension callback above.
            wp_redirect($result['redirect']);
            exit;
        }
        if ($result['status'] !== 200) {
            wp_die(esc_html__('Sign in as an agent and complete any required two-factor challenge before connecting.', 'escalated'), '', ['response' => $result['status']]);
        }
        require ESCALATED_PLUGIN_DIR.'templates/admin/connect-extension.php';
        exit;
    }

    public static function connections(): void
    {
        if (! self::staff()) {
            wp_die(esc_html__('Agent access required.', 'escalated'), '', ['response' => 403]);
        }
        $tokens = array_filter(ApiToken::for_user(get_current_user_id()), static fn ($token) => $token->kind === self::KIND);
        require ESCALATED_PLUGIN_DIR.'templates/admin/browser-extensions.php';
    }

    public static function disconnect(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ! self::staff()) {
            wp_die(esc_html__('Agent access required.', 'escalated'), '', ['response' => 403]);
        }
        $id = absint($_POST['id'] ?? 0);
        check_admin_referer('escalated_disconnect_extension_'.$id);
        Escalated::db()->delete(ApiToken::table(), ['id' => $id, 'kind' => self::KIND, 'user_id' => get_current_user_id()]);
        wp_safe_redirect(admin_url('admin.php?page=escalated-browser-extensions'));
        exit;
    }
}
