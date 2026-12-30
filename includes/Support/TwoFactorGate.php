<?php

namespace Escalated\Support;

use Escalated\Models\AuditLog;
use Escalated\Models\Setting;
use Escalated\Models\TwoFactor;
use Escalated\Services\TicketAccess;
use Escalated\Services\TwoFactorService;
use WP_Error;

/**
 * Two-factor enforcement (ADR 2026-10-29-configurable-access-features,
 * escalated-laravel's RequireTwoFactor). While two-factor is on:
 *
 * - a user with a confirmed enrolment who has not passed the challenge in
 *   this login session is sent to it from every Escalated wp-admin screen,
 *   and refused (403, two_factor_required) on the staff REST routes they
 *   reach with their login cookie;
 * - when two-factor is required, a staff user without an enrolment is sent
 *   to enrol and can use nothing else.
 *
 * The pass is kept in the user's WordPress login session
 * (WP_Session_Tokens), so a new login is challenged again and signing out
 * ends it. API token requests are not challenged; the password sign-in that
 * issues staff tokens asks for the code itself (sign_in_refusal()).
 */
final class TwoFactorGate
{
    public const CHALLENGE_PAGE = 'escalated-two-factor-challenge';

    public const ENROL_PAGE = 'escalated-two-factor';

    private const SESSION_KEY = 'escalated_two_factor_passed';

    private const INTENDED_KEY = 'escalated_two_factor_intended';

    public const ATTEMPTS_PER_MINUTE = 5;

    public static function register(): void
    {
        add_action('admin_init', [self::class, 'guard_admin'], 1);
        add_filter('rest_dispatch_request', [self::class, 'guard_rest'], 4, 4);
    }

    /**
     * Whether staff must enrol: the `two_factor_required` setting when an
     * admin has saved it, else ESCALATED_TWO_FACTOR_REQUIRED. Only while
     * two-factor is on.
     */
    public static function required(): bool
    {
        if (! AccessFeatures::two_factor()) {
            return false;
        }
        $setting = Setting::get('two_factor_required');
        if ($setting !== null && $setting !== '') {
            return in_array(strtolower((string) $setting), ['1', 'true', 'on', 'yes'], true);
        }

        return AccessFeatures::two_factor_required_default();
    }

    /** Whether this login session has passed the challenge for the user. */
    public static function passed(int $user_id): bool
    {
        $token = wp_get_session_token();
        if ($user_id <= 0 || $token === '') {
            return false;
        }
        $session = \WP_Session_Tokens::get_instance($user_id)->get($token);

        return is_array($session) && (int) ($session[self::SESSION_KEY] ?? 0) === $user_id;
    }

    /**
     * Mark this login session as having passed the challenge. When headers
     * can still be sent, the session gets a new token first (as Laravel's
     * session()->regenerate()), and the old one is destroyed.
     */
    public static function mark_passed(int $user_id): void
    {
        $manager = \WP_Session_Tokens::get_instance($user_id);
        $token = wp_get_session_token();
        $session = $token !== '' ? $manager->get($token) : null;
        if (! is_array($session)) {
            return;
        }

        if (! headers_sent() && apply_filters('escalated_two_factor_regenerate_session', true)) {
            $expiration = (int) ($session['expiration'] ?? time() + DAY_IN_SECONDS);
            $new = $manager->create($expiration);
            $manager->destroy($token);
            wp_set_auth_cookie($user_id, false, '', $new);
            $_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie($user_id, $expiration, 'logged_in', $new);
            $token = $new;
            $session = $manager->get($token) ?? $session;
        }

        $session[self::SESSION_KEY] = $user_id;
        $manager->update($token, $session);
    }

    /** Redirect Escalated wp-admin screens to the challenge or to enrolment. */
    public static function guard_admin(): void
    {
        if (! AccessFeatures::two_factor()) {
            return;
        }
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ($page === '' || ! str_starts_with($page, 'escalated')) {
            return;
        }
        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return;
        }
        if ($page === self::CHALLENGE_PAGE) {
            self::leave_challenge($user_id);

            return;
        }

        $to = self::denial($user_id, $page === self::ENROL_PAGE);
        if ($to === null) {
            return;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $host = sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'] ?? ''));
            $uri = esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? ''));
            if ($host !== '' && $uri !== '') {
                update_user_meta($user_id, self::INTENDED_KEY, set_url_scheme('http://'.$host.$uri));
            }
        }
        wp_safe_redirect(admin_url('admin.php?page='.$to));
        exit;
    }

    /**
     * Send a user who has nothing to answer on the challenge page on: to
     * enrolment when that is required, else to the page they asked for. While
     * the enrolment cannot be read, denial() keeps them here.
     */
    private static function leave_challenge(int $user_id): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            return;
        }
        $to = self::denial($user_id, false);
        if ($to === self::CHALLENGE_PAGE) {
            return;
        }
        wp_safe_redirect($to === null ? self::take_intended($user_id) : admin_url('admin.php?page='.$to));
        exit;
    }

    /**
     * Refuse the staff REST routes (login-cookie requests) with 403
     * two_factor_required. API token requests and the user's own two-factor
     * routes pass.
     *
     * @param  mixed  $result
     * @return mixed
     */
    public static function guard_rest($result, \WP_REST_Request $request, string $route, array $handler)
    {
        if ($result !== null || ! AccessFeatures::two_factor() || ! str_starts_with($route, '/escalated/v1')) {
            return $result;
        }
        $path = RoutePermissions::normalize($route);
        if (RoutePermissions::is_public($path) || str_starts_with($path, '/admin/two-factor')) {
            return $result;
        }
        if (TicketAccess::token_user($request) !== null) {
            return $result;
        }
        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return $result;
        }

        $to = self::denial($user_id, false);
        if ($to === null) {
            return $result;
        }

        return new WP_Error('escalated_two_factor_required', $to === self::CHALLENGE_PAGE
            ? __('Two-factor authentication is required.', 'escalated')
            : __('Set up two-factor authentication to continue.', 'escalated'), ['status' => 403, 'two_factor_required' => true]);
    }

    /**
     * Where the user must go first (the challenge or enrolment page), or null.
     * An enrolment that cannot be read counts as one, so only a session that
     * has passed the challenge goes on.
     */
    public static function denial(int $user_id, bool $on_enrolment_page): ?string
    {
        try {
            $challenged = TwoFactor::confirmed_for_user($user_id) !== null;
        } catch (TwoFactorUnavailable) {
            $challenged = true;
        }
        if ($challenged) {
            return self::passed($user_id) ? null : self::CHALLENGE_PAGE;
        }
        if (! $on_enrolment_page && self::required() && TicketAccess::is_staff($user_id)) {
            return self::ENROL_PAGE;
        }

        return null;
    }

    /**
     * Why a password sign-in may not have a staff token yet, or null: enrol
     * (two-factor is required and not set up), missing (no code was sent),
     * throttled, or the field with the wrong code (code or recovery_code). A
     * valid code is used up.
     *
     * @throws TwoFactorUnavailable
     */
    public static function sign_in_refusal(int $user_id, array $input): ?string
    {
        if (! AccessFeatures::two_factor()) {
            return null;
        }
        $record = TwoFactor::confirmed_for_user($user_id);
        if ($record === null) {
            return self::required() ? 'enrol' : null;
        }
        [$field, $value] = self::submitted_code($input);
        if ($value === '') {
            return 'missing';
        }
        if (! self::allow_attempt($record)) {
            return 'throttled';
        }

        return self::consume_code($record, $field, $value) ? null : $field;
    }

    /** The page asked for before the challenge, once, else the ticket list. */
    public static function take_intended(int $user_id): string
    {
        $url = (string) get_user_meta($user_id, self::INTENDED_KEY, true);
        delete_user_meta($user_id, self::INTENDED_KEY);
        $fallback = admin_url('admin.php?page=escalated');

        return $url === '' ? $fallback : wp_validate_redirect($url, $fallback);
    }

    /**
     * The field a user filled in (recovery_code or code) and its value, ''
     * when it is missing or not text.
     *
     * @return array{0: string, 1: string}
     */
    public static function submitted_code(array $input): array
    {
        foreach (['recovery_code', 'code'] as $field) {
            $value = $input[$field] ?? '';
            if (! is_string($value)) {
                return [$field, ''];
            }
            $value = trim(sanitize_text_field($value));
            if ($value !== '') {
                return [$field, $value];
            }
        }

        return ['code', ''];
    }

    /**
     * Use up a submitted code: true when it is valid for the enrolment.
     *
     * @throws TwoFactorUnavailable
     */
    public static function consume_code(object $record, string $field, string $value): bool
    {
        if ($value === '') {
            return false;
        }

        return $field === 'recovery_code'
            ? TwoFactor::consume_recovery_code($record->id, strtoupper($value))
            : (new TwoFactorService)->verify_and_consume($record, $value);
    }

    /**
     * Turn two-factor off for a user. A confirmed enrolment needs a `code` or
     * `recovery_code`; an unfinished setup does not. Audited only when an
     * enrolment was removed.
     *
     * @return string|null Null when it is off, else the error: code,
     *                     recovery_code, throttled or failed.
     */
    public static function disable(int $user_id, array $input): ?string
    {
        return self::change($user_id, $input, 'two_factor.disable_failed', static function ($record) use ($user_id): bool {
            if ($record === null) {
                return true;
            }
            if (! (TwoFactor::is_confirmed($record) ? TwoFactor::delete_as_read($record) : TwoFactor::empty_as_read($record))) {
                return false;
            }
            AuditLog::record('two_factor.disabled', 'User', $user_id, null, null, $user_id);

            return true;
        });
    }

    /**
     * Replace the recovery codes of a confirmed enrolment, which needs a
     * `code` or `recovery_code`. Returns the same errors as disable(), and
     * not_enabled when there is no confirmed enrolment.
     *
     * @param  string[]  $codes  The new plain codes.
     */
    public static function replace_recovery_codes(int $user_id, array $input, array $codes): ?string
    {
        return self::change($user_id, $input, 'two_factor.recovery_codes_failed', static fn ($record, $step) => TwoFactor::is_confirmed($record) ? TwoFactor::replace_codes_as_read($record, $codes, $step) : 'not_enabled');
    }

    /**
     * Change a user's enrolment, with a valid code when it is confirmed. The
     * code is checked but not recorded: the change happens in one statement
     * and only if the enrolment is still as it was read, so a code used, or a
     * setup confirmed, at the same moment is checked again. An enrolment that
     * replaced it at that moment is left alone. An attempt is counted once,
     * and only when a code is needed.
     *
     * @param  string  $refused  The audit action for a refused code.
     * @param  callable  $change  Gets the record or null, and the time step of
     *                            a TOTP code; false when nothing changed, or
     *                            an error.
     */
    private static function change(int $user_id, array $input, string $refused, callable $change): ?string
    {
        try {
            $record = TwoFactor::for_user($user_id);
            // Encrypted anew for every setup, which can reuse the row's id.
            $secret = $record?->secret;
            $counted = false;
            [$field, $value] = self::submitted_code($input);

            for ($try = 0; $try < 3; $try++) {
                if ($try > 0) {
                    $record = TwoFactor::for_user($user_id);
                    if ($record !== null && $record->secret !== $secret) {
                        break;
                    }
                }
                $step = null;
                if (TwoFactor::is_confirmed($record)) {
                    if (! $counted && ! self::allow_attempt($record)) {
                        return 'throttled';
                    }
                    $counted = true;
                    if ($field === 'code') {
                        $step = (new TwoFactorService)->accepted_step($record, $value);
                        $valid = $step !== null;
                    } else {
                        $valid = TwoFactor::recovery_hashes_without($record, $value) !== null;
                    }
                    if (! $valid) {
                        if ($value !== '') {
                            AuditLog::record($refused, 'User', $user_id, null, null, $user_id);
                        }

                        return $field;
                    }
                }
                $result = $change($record, $step);
                if ($result !== false) {
                    return $result === true ? null : $result;
                }
            }
        } catch (TwoFactorUnavailable) {
            // Answered like a change that did not happen.
        }

        return 'failed';
    }

    /**
     * Count an attempt with a code for an enrolment: false past
     * ATTEMPTS_PER_MINUTE a minute.
     *
     * @throws TwoFactorUnavailable when it cannot be counted.
     */
    public static function allow_attempt(object $record): bool
    {
        return TwoFactor::count_attempt($record, self::ATTEMPTS_PER_MINUTE, MINUTE_IN_SECONDS);
    }
}
