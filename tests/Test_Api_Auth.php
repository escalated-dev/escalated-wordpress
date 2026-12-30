<?php

/**
 * Tests for the general JSON API auth endpoints (WP-native auth + API tokens).
 */

use Escalated\Api\Auth_Controller;
use Escalated\Models\ApiToken;
use Escalated\Models\Setting;
use Escalated\Models\TwoFactor;
use Escalated\Services\TwoFactorService;
use Escalated\Support\MobileLoginLimiter;
use Escalated\Support\SignInTokens;

class Test_Api_Auth extends WP_UnitTestCase
{
    private function controller(): Auth_Controller
    {
        return new Auth_Controller;
    }

    private function login_request(string $username, string $password): WP_REST_Request
    {
        $request = new WP_REST_Request('POST', '/escalated/v1/auth/login');
        $request->set_param('username', $username);
        $request->set_param('password', $password);

        return $request;
    }

    public function test_login_issues_token_for_valid_credentials()
    {
        self::factory()->user->create([
            'user_login' => 'pat',
            'user_pass' => 'secret123',
            'user_email' => 'pat@example.com',
        ]);

        $response = $this->controller()->login($this->login_request('pat', 'secret123'));

        $this->assertNotWPError($response);
        $data = $response->get_data();
        $this->assertNotEmpty($data['token']);
        $this->assertSame('pat@example.com', $data['user']['email']);
    }

    public function test_login_rejects_invalid_credentials()
    {
        self::factory()->user->create(['user_login' => 'pat3', 'user_pass' => 'secret123']);

        $response = $this->controller()->login($this->login_request('pat3', 'wrong'));

        $this->assertWPError($response);
        $this->assertSame(401, $response->get_error_data()['status']);
    }

    public function test_login_requires_credentials()
    {
        $response = $this->controller()->login($this->login_request('', ''));

        $this->assertWPError($response);
        $this->assertSame(422, $response->get_error_data()['status']);
    }

    public function test_me_returns_user_and_logout_revokes_token()
    {
        self::factory()->user->create([
            'user_login' => 'pat4',
            'user_pass' => 'secret123',
            'user_email' => 'pat4@example.com',
        ]);
        $token = $this->controller()->login($this->login_request('pat4', 'secret123'))->get_data()['token'];

        $me = new WP_REST_Request('GET', '/escalated/v1/auth/me');
        $me->set_header('Authorization', 'Bearer '.$token);
        $this->assertSame('pat4@example.com', $this->controller()->me($me)->get_data()['user']['email']);

        $logout = new WP_REST_Request('POST', '/escalated/v1/auth/logout');
        $logout->set_header('Authorization', 'Bearer '.$token);
        $this->assertTrue($this->controller()->logout($logout)->get_data()['success']);
        $this->assertNull(ApiToken::find_by_token($token));
    }

    private function user(string $login, string $role = 'subscriber'): int
    {
        return self::factory()->user->create([
            'role' => $role,
            'user_login' => $login,
            'user_pass' => 'secret123',
            'user_email' => $login.'@example.com',
        ]);
    }

    private function dispatch(string $method, string $route, array $params, ?string $token = null): WP_REST_Response
    {
        $request = new WP_REST_Request($method, '/escalated/v1/'.$route);
        if ($token !== null) {
            $request->set_header('Authorization', 'Bearer '.$token);
        }
        $request->set_body_params($params);

        return rest_do_request($request);
    }

    private function sign_in(string $username, string $password, array $extra = []): WP_REST_Response
    {
        return $this->dispatch('POST', 'auth/login', ['username' => $username, 'password' => $password] + $extra);
    }

    public function test_changing_the_email_needs_the_current_password(): void
    {
        $id = $this->user('mailer');
        $token = ApiToken::create_token($id, 'Reader', ['agent'])['token'];
        $change = fn (array $params) => $this->dispatch('PUT', 'auth/profile', $params, $token)->get_status();

        $this->assertSame(422, $change(['email' => 'new@example.com']));
        $this->assertSame(422, $change(['email' => 'new@example.com', 'current_password' => 'wrong']));
        $this->assertSame('mailer@example.com', get_userdata($id)->user_email);

        // Neither another field nor the same address needs it.
        $this->assertSame(200, $change(['display_name' => 'Mailer', 'email' => 'mailer@example.com']));

        $this->assertSame(200, $change(['email' => 'new@example.com', 'current_password' => 'secret123']));
        $this->assertSame('new@example.com', get_userdata($id)->user_email);
    }

    public function test_a_token_revoked_during_a_profile_change_is_refused(): void
    {
        $id = $this->user('mailer3');
        $token = ApiToken::create_token($id, 'Reader', ['agent'])['token'];
        // Runs between the permission check and the change.
        $revoke = static function ($result) use ($token) {
            ApiToken::delete((int) ApiToken::find_by_token($token)->id);

            return $result;
        };
        add_filter('rest_dispatch_request', $revoke, 1);
        try {
            $response = $this->dispatch('PUT', 'auth/profile', ['email' => 'new@example.com', 'current_password' => 'secret123'], $token);
        } finally {
            remove_filter('rest_dispatch_request', $revoke, 1);
        }

        $this->assertSame(401, $response->get_status());
        $this->assertSame('mailer3@example.com', get_userdata($id)->user_email);
    }

    public function test_guesses_at_the_current_password_are_limited(): void
    {
        $id = $this->user('mailer2');
        $token = ApiToken::create_token($id, 'Reader', ['agent'])['token'];
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(422, $this->dispatch('PUT', 'auth/profile', ['email' => 'new@example.com', 'current_password' => 'wrong'], $token)->get_status());
        }

        $response = $this->dispatch('PUT', 'auth/profile', ['email' => 'new@example.com', 'current_password' => 'secret123'], $token);

        $this->assertSame(429, $response->get_status());
        $this->assertGreaterThan(0, (int) $response->get_headers()['Retry-After']);
        $this->assertSame('mailer2@example.com', get_userdata($id)->user_email);
    }

    public function test_failed_sign_ins_are_limited_per_account_and_address(): void
    {
        $this->user('limited');
        $this->user('other');
        for ($i = 0; $i < 5; $i++) {
            // The login name and the email count together.
            $this->assertSame(401, $this->sign_in($i % 2 ? 'limited' : 'Limited@example.com', 'wrong')->get_status());
        }

        $this->assertSame(429, $this->sign_in('limited', 'secret123')->get_status());
        $this->assertSame(200, $this->sign_in('other', 'secret123')->get_status());
        $address = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        try {
            $this->assertSame(200, $this->sign_in('limited', 'secret123')->get_status());
        } finally {
            $_SERVER['REMOTE_ADDR'] = $address;
        }
    }

    public function test_failed_sign_ins_are_limited_per_account_from_everywhere(): void
    {
        $address = $_SERVER['REMOTE_ADDR'] ?? null;
        try {
            // The owner's address has signed in before.
            $_SERVER['REMOTE_ADDR'] = '2001:db8:1:1::1';
            MobileLoginLimiter::succeeded('all@example.com');
            for ($i = 0; $i < MobileLoginLimiter::ACCOUNT_FAILURES_PER_HOUR; $i++) {
                $_SERVER['REMOTE_ADDR'] = '10.0.'.intdiv($i, 250).'.'.($i % 250);
                $this->assertNull(MobileLoginLimiter::attempt('all@example.com'));
            }
            $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
            $this->assertNotNull(MobileLoginLimiter::attempt('all@example.com'));

            // Known by its /64 network.
            $_SERVER['REMOTE_ADDR'] = '2001:db8:1:1::2';
            $this->assertNull(MobileLoginLimiter::attempt('all@example.com'));
        } finally {
            $_SERVER['REMOTE_ADDR'] = $address;
        }
    }

    public function test_simultaneous_attempts_are_counted_one_at_a_time(): void
    {
        $key = 'escalated_login_test';
        $lock = MobileLoginLimiter::lock_name($key);
        $other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $this->assertSame('1', $other->get_var($other->prepare('SELECT GET_LOCK(%s, 0)', $lock)));
        $this->assertNotNull(MobileLoginLimiter::hit($key, 1, 60), 'went on while another attempt was being counted');
        $this->assertFalse(get_transient($key));

        $other->query($other->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        $this->assertNull(MobileLoginLimiter::hit($key, 1, 60));
        $this->assertNotNull(MobileLoginLimiter::hit($key, 1, 60));
        $this->assertSame('1', $other->get_var($other->prepare('SELECT IS_FREE_LOCK(%s)', $lock)));
        $other->close();
    }

    public function test_accounts_without_an_email_are_limited_separately(): void
    {
        foreach (['noemail1', 'noemail2'] as $login) {
            $this->assertIsInt(wp_insert_user(['user_login' => $login, 'user_pass' => 'secret123']));
        }
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(401, $this->sign_in('noemail1', 'wrong')->get_status());
        }

        $this->assertSame(429, $this->sign_in('noemail1', 'secret123')->get_status());
        $this->assertSame(200, $this->sign_in('noemail2', 'secret123')->get_status());
    }

    public function test_a_refresh_that_cannot_be_stored_keeps_the_token(): void
    {
        $this->user('refresher');
        $token = $this->sign_in('refresher', 'secret123')->get_data()['token'];
        $table = ApiToken::table();
        $fail = static fn ($sql) => preg_match('/^\s*UPDATE/i', $sql) && str_contains($sql, "`{$table}` SET `token`") ? '' : $sql;
        add_filter('query', $fail);
        try {
            $this->assertSame(500, $this->dispatch('POST', 'auth/refresh', [], $token)->get_status());
        } finally {
            remove_filter('query', $fail);
        }

        $this->assertSame(200, $this->dispatch('POST', 'auth/refresh', [], $token)->get_status());
        $this->assertSame(401, $this->dispatch('POST', 'auth/refresh', [], $token)->get_status());
    }

    public function test_a_sign_in_whose_token_cannot_be_stored_is_an_error(): void
    {
        $this->user('unstored');
        $table = ApiToken::table();
        $fail = static fn ($sql) => preg_match('/^\s*INSERT/i', $sql) && str_contains($sql, $table) ? '' : $sql;
        add_filter('query', $fail);
        try {
            $response = $this->sign_in('unstored', 'secret123');
        } finally {
            remove_filter('query', $fail);
        }

        $this->assertSame(500, $response->get_status());
        $this->assertArrayNotHasKey('token', $response->get_data());
    }

    public function test_too_many_codes_at_sign_in_say_when_to_try_again(): void
    {
        add_filter('escalated_access_two_factor', '__return_true');
        $id = $this->user('codes', 'escalated_agent');
        $service = new TwoFactorService;
        $record = TwoFactor::find(TwoFactor::create(['user_id' => $id, 'secret' => $service->generate_secret(), 'recovery_codes' => $service->generate_recovery_codes()]));
        TwoFactor::confirm($record, 0);
        for ($i = 0; $i < 5; $i++) {
            TwoFactor::count_attempt($record, 5, 60);
        }

        $response = $this->sign_in('codes', 'secret123', ['code' => '000000']);
        $this->assertSame(429, $response->get_status());
        $retry_after = $response->get_data()['retry_after'];
        $this->assertGreaterThan(0, $retry_after);
        $this->assertLessThanOrEqual(60, $retry_after);
        $this->assertSame((string) $retry_after, $response->get_headers()['Retry-After']);

        // The database fails when the time to wait is looked up.
        global $wpdb;
        $reads = 0;
        $fail = static function ($sql) use (&$reads) {
            return str_contains($sql, TwoFactor::table()) && str_contains($sql, 'confirmed_at IS NOT NULL') && ++$reads === 2 ? 'SELECT broken FROM' : $sql;
        };
        $suppress = $wpdb->suppress_errors(true);
        add_filter('query', $fail);
        try {
            $this->assertSame(500, $this->sign_in('codes', 'secret123', ['code' => '000000'])->get_status());
            $this->assertSame(2, $reads);
        } finally {
            remove_filter('query', $fail);
            $wpdb->suppress_errors($suppress);
        }
    }

    public function test_a_staff_sign_in_needs_the_second_factor(): void
    {
        add_filter('escalated_access_two_factor', '__return_true');
        $id = $this->user('second', 'escalated_agent');
        $service = new TwoFactorService;
        $secret = $service->generate_secret();
        $codes = $service->generate_recovery_codes();
        TwoFactor::confirm(TwoFactor::find(TwoFactor::create(['user_id' => $id, 'secret' => $secret, 'recovery_codes' => $codes])), 0);
        $code = $service->generate_totp($secret, (int) floor(time() / 30));

        $without = $this->sign_in('second', 'secret123');
        $this->assertSame(403, $without->get_status());
        $this->assertTrue($without->get_data()['data']['two_factor_required']);
        $this->assertSame(422, $this->sign_in('second', 'secret123', ['code' => '000000'])->get_status());
        // Without the right password the code is neither checked nor used.
        $this->assertSame(401, $this->sign_in('second', 'wrong', ['code' => $code])->get_status());
        $this->assertSame([], ApiToken::for_user($id));

        $this->assertSame(200, $this->sign_in('second', 'secret123', ['code' => $code])->get_status());
        $this->assertSame(422, $this->sign_in('second', 'secret123', ['code' => $code])->get_status(), 'a code worked twice');
        $this->assertSame(200, $this->sign_in('second', 'secret123', ['recovery_code' => $codes[0]])->get_status());
    }

    public function test_required_two_factor_refuses_staff_who_have_not_set_it_up_and_no_one_else(): void
    {
        add_filter('escalated_access_two_factor', '__return_true');
        Setting::set('two_factor_required', '1');
        $id = $this->user('unenrolled', 'escalated_agent');
        $this->user('customer');

        $this->assertSame(403, $this->sign_in('unenrolled', 'secret123')->get_status());
        $this->assertSame([], ApiToken::for_user($id));
        $this->assertSame(200, $this->sign_in('customer', 'secret123')->get_status());
    }

    public function test_registration_follows_the_two_factor_rule_when_new_accounts_are_staff(): void
    {
        add_filter('escalated_access_two_factor', '__return_true');
        Setting::set('two_factor_required', '1');
        update_option('users_can_register', 1);
        $register = fn (string $email) => $this->dispatch('POST', 'auth/register', ['email' => $email, 'password' => 'secret123']);

        update_option('default_role', 'escalated_agent');
        $this->assertSame(403, $register('new-staff@example.com')->get_status());
        $this->assertSame([], ApiToken::for_user(get_user_by('email', 'new-staff@example.com')->ID));

        update_option('default_role', 'subscriber');
        $response = $register('new-customer@example.com');
        $this->assertSame(201, $response->get_status());
        $this->assertNotNull(ApiToken::find_by_token($response->get_data()['token']));
    }

    /** @dataProvider failing_revocations */
    public function test_app_sign_ins_that_could_not_be_ended_are_ended_later(string $statement): void
    {
        $id = $this->user('later');
        $token = $this->sign_in('later', 'secret123')->get_data()['token'];
        $table = ApiToken::table();
        $fail = static fn ($sql) => str_starts_with(ltrim($sql), $statement) && str_contains($sql, $table) ? '' : $sql;
        add_filter('query', $fail);
        try {
            reset_password(get_userdata($id), 'another456');
        } finally {
            remove_filter('query', $fail);
        }

        $this->assertNotNull(ApiToken::find_by_token($token));
        $this->assertNotFalse(wp_next_scheduled(SignInTokens::RETRY_HOOK, [$id]));
        do_action(SignInTokens::RETRY_HOOK, $id);
        $this->assertNull(ApiToken::find_by_token($token));
    }

    public function test_a_later_success_cancels_the_retry(): void
    {
        $id = $this->user('cancel');
        $other = $this->user('other');
        wp_schedule_single_event(time() + MINUTE_IN_SECONDS, SignInTokens::RETRY_HOOK, [$id]);
        wp_schedule_single_event(time() + MINUTE_IN_SECONDS, SignInTokens::RETRY_HOOK, [$other]);

        reset_password(get_userdata($id), 'another456');

        $this->assertFalse(wp_next_scheduled(SignInTokens::RETRY_HOOK, [$id]));
        $this->assertNotFalse(wp_next_scheduled(SignInTokens::RETRY_HOOK, [$other]));
    }

    public function test_app_sign_ins_end_when_the_changed_user_cannot_be_read(): void
    {
        $id = $this->user('unread');
        $token = $this->sign_in('unread', 'secret123')->get_data()['token'];
        $old = get_userdata($id);
        clean_user_cache($id);
        global $wpdb;
        $fail = static fn ($sql) => str_starts_with(ltrim($sql), 'SELECT') && str_contains($sql, $wpdb->users) ? '' : $sql;
        add_filter('query', $fail);
        try {
            SignInTokens::profile_updated($id, $old);
        } finally {
            remove_filter('query', $fail);
            clean_user_cache($id);
        }

        $this->assertNull(ApiToken::find_by_token($token));
    }

    public function failing_revocations(): array
    {
        return ['lookup' => ['SELECT'], 'deletion' => ['DELETE']];
    }

    /** @dataProvider password_changes */
    public function test_a_new_password_ends_app_sign_ins_and_keeps_other_tokens(callable $change): void
    {
        if ($this->dataName() === 'another plugin' && version_compare($GLOBALS['wp_version'], '6.2-alpha', '<')) {
            $this->markTestSkipped('wp_set_password() has a hook since WordPress 6.2.');
        }
        $id = $this->user('reset', 'escalated_agent');
        $signed_in = $this->sign_in('reset', 'secret123')->get_data()['token'];
        $refreshed = $this->dispatch('POST', 'auth/refresh', [], $signed_in)->get_data()['token'];
        $integration = ApiToken::create_token($id, 'Integration', ['agent'])['token'];
        $assistant = ApiToken::create_token($id, 'Assistant', ['agent'], ApiToken::KIND_MCP)['token'];
        $other = ApiToken::create_token($this->user('bystander'), ApiToken::SIGN_IN_NAME, ['customer'])['token'];

        $change($id);

        $this->assertNull(ApiToken::find_by_token($refreshed));
        foreach ([$integration, $assistant, $other] as $kept) {
            $this->assertNotNull(ApiToken::find_by_token($kept));
        }
    }

    public function password_changes(): array
    {
        return [
            'reset' => [static fn (int $id) => reset_password(get_userdata($id), 'another456')],
            'profile' => [static fn (int $id) => wp_update_user(['ID' => $id, 'user_pass' => 'another456'])],
            'another plugin' => [static fn (int $id) => wp_set_password('another456', $id)],
        ];
    }

    public function test_other_profile_changes_and_a_rehash_keep_app_sign_ins(): void
    {
        $id = $this->user('steady');
        $token = $this->sign_in('steady', 'secret123')->get_data()['token'];

        wp_update_user(['ID' => $id, 'display_name' => 'Steady']);
        $this->assertNotNull(ApiToken::find_by_token($token));

        // The hook exists since WordPress 6.2 and tells who the user was
        // before since 6.7.
        wp_set_password('secret123', $id);
        $kept = ApiToken::find_by_token($token) !== null;
        $this->assertSame(version_compare($GLOBALS['wp_version'], '6.7-alpha', '>=') || version_compare($GLOBALS['wp_version'], '6.2-alpha', '<'), $kept);
    }
}
