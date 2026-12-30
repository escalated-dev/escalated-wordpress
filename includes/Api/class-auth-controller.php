<?php

/**
 * Auth Controller — general JSON API auth for the Flutter app.
 *
 * WordPress owns its users, so authentication is WP-native: login verifies
 * credentials with wp_authenticate() and issues an Escalated API token; the
 * token-authenticated endpoints reuse the Bearer-token machinery in
 * Base_Controller. Mirrors the /auth contract of the other backends.
 *
 * The token a login or registration issues carries the user's Escalated
 * role: `*` for Escalated admins, `agent` for other staff, and `customer`
 * for everyone else. A customer token only reaches the routes about its own
 * account (me, profile, refresh, logout); the staff routes refuse it. While
 * two-factor is on, staff who have or must have it need a code for theirs.
 */

namespace Escalated\Api;

use Escalated\Models\ApiToken;
use Escalated\Models\AuditLog;
use Escalated\Models\TwoFactor;
use Escalated\Services\TicketAccess;
use Escalated\Support\MobileLoginLimiter;
use Escalated\Support\TwoFactorGate;
use Escalated\Support\TwoFactorUnavailable;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

class Auth_Controller extends Base_Controller
{
    /**
     * Route base.
     *
     * @var string
     */
    protected $rest_base = 'auth';

    /** Attempts a minute at the current password when changing the email. */
    private const PASSWORD_ATTEMPTS = 5;

    /**
     * Register routes.
     */
    public function register_routes(): void
    {
        $public = '__return_true';
        $staff = [$this, 'token_permissions_check'];
        $own = [$this, 'self_token_permissions_check'];

        $routes = [
            ['validate', WP_REST_Server::CREATABLE, 'validate_token', $staff],
            ['login', WP_REST_Server::CREATABLE, 'login', $public],
            ['register', WP_REST_Server::CREATABLE, 'register', $public],
            ['logout', WP_REST_Server::CREATABLE, 'logout', $own],
            ['refresh', WP_REST_Server::CREATABLE, 'refresh', $own],
            ['me', WP_REST_Server::READABLE, 'me', $own],
            ['profile', WP_REST_Server::EDITABLE, 'update_profile', $own],
        ];

        foreach ($routes as [$path, $methods, $callback, $permission]) {
            register_rest_route(
                $this->namespace,
                '/'.$this->rest_base.'/'.$path,
                [
                    [
                        'methods' => $methods,
                        'callback' => [$this, $callback],
                        'permission_callback' => $permission,
                        'args' => [],
                    ],
                ]
            );
        }
    }

    /**
     * Validate the provided Bearer token and return user information.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return \WP_REST_Response|\WP_Error
     */
    public function validate_token(WP_REST_Request $request)
    {
        $user_id = $this->check_token_permission($request);

        if ($user_id === null) {
            return $this->error('escalated_invalid_token', __('Invalid or expired API token.', 'escalated'), 401);
        }

        $user = get_userdata($user_id);

        if (! $user) {
            return $this->error('escalated_user_not_found', __('User associated with this token no longer exists.', 'escalated'), 404);
        }

        $token = $this->request_token($request);
        $response = $this->success([
            'valid' => true,
            'user' => $this->user_payload($user) + ['name' => $user->display_name],
            'abilities' => json_decode($token->abilities, true),
            'is_agent' => \Escalated\Services\TicketAccess::is_staff($user_id),
            'is_admin' => \Escalated\Services\TicketAccess::is_admin($user_id),
            'token_name' => $token->name ?? null,
            'expires_at' => empty($token->expires_at) ? null : get_gmt_from_date($token->expires_at, 'c'),
        ]);
        $limit = (int) \Escalated\Models\Setting::get('api_rate_limit', 60);
        $count = (int) get_transient('escalated_rate_'.substr($token->token, 0, 16));
        $response->header('X-RateLimit-Limit', (string) $limit);
        $response->header('X-RateLimit-Remaining', (string) max(0, $limit - $count));
        $response->header('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Authenticate credentials and issue an API token. Staff who have
     * two-factor, or must have it, also send a `code` or `recovery_code`.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return \WP_REST_Response|\WP_Error
     */
    public function login(WP_REST_Request $request)
    {
        $username = (string) ($request->get_param('username') ?: $request->get_param('email'));
        $password = (string) $request->get_param('password');

        if ($username === '' || $password === '') {
            return $this->error('escalated_missing_credentials', __('Username and password are required.', 'escalated'), 422);
        }

        // Count by account, so its login name and its email share one count.
        $known = get_user_by('login', $username) ?: get_user_by('email', $username);
        $account = $known ? 'user:'.$known->ID : 'name:'.$username;
        $retry_after = Mobile_Guest_Controller::api_attempt()['retry_after'] ?? MobileLoginLimiter::attempt($account);
        if ($retry_after !== null) {
            return $this->too_many_attempts($retry_after);
        }

        $user = wp_authenticate($username, $password);

        if (is_wp_error($user)) {
            return $this->invalid_credentials();
        }

        $abilities = $this->login_abilities($user);
        if ($abilities !== ['customer']) {
            $refused = $this->two_factor_error($user, $this->body_params($request));
            if ($refused !== null) {
                return $refused;
            }
        }

        $issued = $this->issue_token_response($user, $abilities);
        if ($issued['token'] === null) {
            return $this->error('escalated_token_failed', __('Something went wrong.', 'escalated'), 500);
        }

        // A password reset deletes the tokens that exist at that moment, so
        // look at the password again now that this one does.
        clean_user_cache($user);
        $now = get_userdata($user->ID);
        if (! $now || ($now->user_pass !== $user->user_pass && ! wp_check_password($password, $now->user_pass, $now->ID))) {
            ApiToken::delete(ApiToken::find_by_token((string) $issued['token'])->id ?? 0);

            return $this->invalid_credentials();
        }

        MobileLoginLimiter::succeeded($account);

        return $this->success($issued);
    }

    /**
     * Register a new account (only when WordPress registration is open).
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return \WP_REST_Response|\WP_Error
     */
    public function register(WP_REST_Request $request)
    {
        if (! get_option('users_can_register')) {
            return $this->error('escalated_registration_disabled', __('Registration is disabled.', 'escalated'), 403);
        }

        $email = sanitize_email((string) $request->get_param('email'));
        $username = (string) ($request->get_param('username') ?: $email);
        $password = (string) $request->get_param('password');

        if (! is_email($email) || $password === '') {
            return $this->error('escalated_invalid_registration', __('A valid email and password are required.', 'escalated'), 422);
        }

        $user_id = wp_create_user($username, $password, $email);

        if (is_wp_error($user_id)) {
            return $this->error('escalated_registration_failed', $user_id->get_error_message(), 422);
        }

        // The site's default role can make a new account staff.
        $user = get_userdata($user_id);
        $abilities = $this->login_abilities($user);
        if ($abilities !== ['customer']) {
            $refused = $this->two_factor_error($user, $this->body_params($request));
            if ($refused !== null) {
                return $refused;
            }
        }

        return $this->success($this->issue_token_response($user, $abilities), 201);
    }

    /**
     * Return the authenticated user.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return \WP_REST_Response
     */
    public function me(WP_REST_Request $request)
    {
        $user = get_userdata($this->check_token_permission($request, 'self'));

        return $this->success(['user' => $this->user_payload($user)]);
    }

    /**
     * Update the authenticated user's profile. A new email needs the
     * account's `current_password`: whoever has the mailbox can reset it.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return \WP_REST_Response|\WP_Error
     */
    public function update_profile(WP_REST_Request $request)
    {
        $user_id = $this->check_token_permission($request, 'self');
        if ($user_id === null) {
            return $this->token_error();
        }
        $args = ['ID' => $user_id];

        if ($request->get_param('display_name') !== null) {
            $args['display_name'] = sanitize_text_field((string) $request->get_param('display_name'));
        }
        if ($request->get_param('email') !== null) {
            $email = sanitize_email((string) $request->get_param('email'));
            if (! is_email($email)) {
                return $this->error('escalated_invalid_email', __('Invalid email address.', 'escalated'), 422);
            }
            if ($email !== get_userdata($user_id)->user_email) {
                $refused = $this->confirm_password($user_id, $this->body_params($request)['current_password'] ?? '');
                if ($refused !== null) {
                    return $refused;
                }
            }
            $args['user_email'] = $email;
        }

        $result = wp_update_user($args);

        if (is_wp_error($result)) {
            return $this->error('escalated_profile_update_failed', $result->get_error_message(), 422);
        }

        return $this->success(['user' => $this->user_payload(get_userdata($user_id))]);
    }

    /**
     * Revoke the current token.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return \WP_REST_Response
     */
    public function logout(WP_REST_Request $request)
    {
        $this->revoke_request_token($request);

        return $this->success(['success' => true]);
    }

    /**
     * Replace the current token with a fresh one, which keeps its name,
     * abilities and expiry.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return \WP_REST_Response|\WP_Error
     */
    public function refresh(WP_REST_Request $request)
    {
        $user = get_userdata($this->check_token_permission($request, 'self'));
        $current = $this->request_token($request);

        $plain_token = $user && $current ? ApiToken::rotate($current) : null;
        if ($plain_token === false) {
            return $this->error('escalated_token_failed', __('Something went wrong.', 'escalated'), 500);
        }

        if ($plain_token === null) {
            $this->token_failure = 'token';

            return $this->token_error();
        }

        return $this->success([
            'token' => $plain_token,
            'user' => $this->user_payload($user),
        ]);
    }

    /**
     * The abilities a password login gives a user: `*` for Escalated
     * admins, `agent` for other staff, `customer` for everyone else.
     *
     * @param  \WP_User  $user
     */
    private function login_abilities($user): array
    {
        if (TicketAccess::is_admin((int) $user->ID)) {
            return ['*'];
        }

        if (TicketAccess::is_staff((int) $user->ID)) {
            return ['agent'];
        }

        return ['customer'];
    }

    /**
     * The answer while a staff sign-in still needs its second factor, or null
     * when it does not.
     *
     * @param  \WP_User  $user
     * @return WP_REST_Response|\WP_Error|null
     */
    private function two_factor_error($user, array $input)
    {
        try {
            $refusal = TwoFactorGate::sign_in_refusal((int) $user->ID, $input);
            $reset = $refusal === 'throttled' ? (int) (TwoFactor::confirmed_for_user((int) $user->ID)->attempts_reset_at ?? 0) : 0;
        } catch (TwoFactorUnavailable) {
            return $this->error('escalated_two_factor_failed', __('Something went wrong.', 'escalated'), 500);
        }
        if ($refusal === null) {
            return null;
        }
        if ($refusal === 'enrol' || $refusal === 'missing') {
            return new \WP_Error('escalated_two_factor_required', $refusal === 'missing'
                ? __('Two-factor authentication is required.', 'escalated')
                : __('Set up two-factor authentication to continue.', 'escalated'), ['status' => 403, 'two_factor_required' => true]);
        }
        if ($refusal === 'throttled') {
            return $this->too_many_attempts(max(1, $reset - time()));
        }
        AuditLog::record('two_factor.challenge_failed', 'User', (int) $user->ID, null, null, (int) $user->ID);

        return $this->code_error($refusal);
    }

    /**
     * Check the account's own password (not an application password). Null
     * when it is right.
     *
     * @param  mixed  $password
     * @return WP_REST_Response|\WP_Error|null
     */
    private function confirm_password(int $user_id, $password)
    {
        if (! is_string($password) || $password === '') {
            return $this->error('escalated_current_password_required', __('Enter your current password to change your email address.', 'escalated'), 422);
        }
        $key = 'escalated_profile_password_'.$user_id;
        $retry_after = MobileLoginLimiter::hit($key, self::PASSWORD_ATTEMPTS, MINUTE_IN_SECONDS);
        if ($retry_after !== null) {
            return $this->too_many_attempts($retry_after);
        }
        clean_user_cache($user_id);
        if (! wp_check_password($password, (string) get_userdata($user_id)->user_pass, $user_id)) {
            return $this->error('escalated_invalid_current_password', __('The current password is incorrect.', 'escalated'), 422);
        }
        delete_transient($key);

        return null;
    }

    private function invalid_credentials(): \WP_Error
    {
        return $this->error('escalated_invalid_credentials', __('Invalid credentials.', 'escalated'), 401);
    }

    private function too_many_attempts(int $retry_after): WP_REST_Response
    {
        $response = new WP_REST_Response([
            'code' => 'escalated_rate_limited',
            'message' => __('Too many requests.', 'escalated'),
            'retry_after' => $retry_after,
        ], 429);
        $response->header('Retry-After', (string) $retry_after);

        return $response;
    }

    /**
     * Issue an API token for a user and build the token+user response.
     *
     * @param  \WP_User  $user
     */
    private function issue_token_response($user, array $abilities): array
    {
        $created = ApiToken::create_token($user->ID, ApiToken::SIGN_IN_NAME, $abilities);

        return [
            'token' => $created ? $created['token'] : null,
            'user' => $this->user_payload($user),
        ];
    }

    /**
     * Serialize a user for API responses.
     *
     * @param  \WP_User  $user
     */
    private function user_payload($user): array
    {
        return [
            'id' => $user->ID,
            'display_name' => $user->display_name,
            'email' => $user->user_email,
            'roles' => $user->roles,
        ];
    }

    /**
     * Revoke the token carried by the request's Authorization header.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     */
    private function revoke_request_token(WP_REST_Request $request): void
    {
        $record = $this->request_token($request);

        if ($record) {
            ApiToken::delete($record->id);
        }
    }

    /**
     * The token record carried by the request's Authorization header.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return object|null
     */
    private function request_token(WP_REST_Request $request)
    {
        $header = (string) $request->get_header('Authorization');

        if ($header === '' || ! str_starts_with($header, 'Bearer ')) {
            return null;
        }

        return ApiToken::find_by_token(substr($header, 7));
    }
}
