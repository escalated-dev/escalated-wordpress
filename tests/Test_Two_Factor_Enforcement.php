<?php

/**
 * Two-factor enforcement (ADR 2026-10-29-configurable-access-features, port
 * checklist "Two-factor"). On WordPress the challenge sits between the
 * WordPress login and the Escalated screens, and the pass is kept in the
 * WordPress login session.
 */

use Escalated\Activator;
use Escalated\Admin\Admin_Two_Factor;
use Escalated\Cli\TwoFactorCommand;
use Escalated\Escalated;
use Escalated\Models\ApiToken;
use Escalated\Models\Setting;
use Escalated\Models\TwoFactor;
use Escalated\Services\TwoFactorService;
use Escalated\Support\AccessFeatures;
use Escalated\Support\TwoFactorGate;

class Test_Two_Factor_Enforcement extends WP_UnitTestCase
{
    private WP_REST_Server $server;

    public function set_up(): void
    {
        parent::set_up();
        \Escalated\Activator::activate();
        global $wp_rest_server;
        $this->server = $wp_rest_server = new WP_REST_Server;
        do_action('rest_api_init');
    }

    public function tear_down(): void
    {
        global $wp_rest_server;
        $wp_rest_server = null;
        $_GET = [];
        $_POST = [];
        unset($_COOKIE[LOGGED_IN_COOKIE]);
        parent::tear_down();
    }

    private function on(): void
    {
        add_filter('escalated_access_two_factor', '__return_true');
    }

    /** Sign in: a new WordPress login session for the user. */
    private function login(int $user_id): string
    {
        $expiration = time() + DAY_IN_SECONDS;
        $token = WP_Session_Tokens::get_instance($user_id)->create($expiration);
        $_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie($user_id, $expiration, 'logged_in', $token);
        wp_set_current_user($user_id);

        return $token;
    }

    /** Enrol the user (confirmed) and return the secret and recovery codes. */
    private function enrol(int $user_id): array
    {
        $service = new TwoFactorService;
        $secret = $service->generate_secret();
        $codes = $service->generate_recovery_codes();
        $id = TwoFactor::create(['user_id' => $user_id, 'secret' => $secret, 'recovery_codes' => $codes]);
        TwoFactor::confirm(TwoFactor::find($id), 0);

        return [$secret, $codes];
    }

    private function code(string $secret, int $offset = 0): string
    {
        return (new TwoFactorService)->generate_totp($secret, (int) floor(time() / 30) + $offset);
    }

    /** Where an Escalated wp-admin screen sends the user, or null to let them in. */
    private function visit(string $page): ?string
    {
        $_GET = ['page' => $page];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['HTTP_HOST'] = 'example.org';
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page='.$page;
        add_filter('wp_redirect', static function ($location) {
            throw new RuntimeException('redirect:'.$location);
        });
        try {
            TwoFactorGate::guard_admin();

            return null;
        } catch (RuntimeException $e) {
            return substr($e->getMessage(), strlen('redirect:'));
        } finally {
            remove_all_filters('wp_redirect');
            $_GET = [];
        }
    }

    private function rest_as_cookie(string $method, string $route): WP_REST_Response
    {
        return $this->server->dispatch(new WP_REST_Request($method, '/escalated/v1/'.$route));
    }

    // ---------------------------------------------------------------- switch

    public function test_switch_off_nobody_is_challenged_and_the_screens_answer_404(): void
    {
        $this->assertFalse(AccessFeatures::two_factor());
        Setting::set('two_factor', '1');
        $this->assertFalse(AccessFeatures::two_factor(), 'a setting does not flip the switch');

        $admin = $this->factory->user->create(['role' => 'administrator']);
        $this->enrol($admin);
        $this->login($admin);

        $this->assertNull($this->visit('escalated'), 'enrolled user challenged with the switch off');
        $this->assertSame(200, $this->rest_as_cookie('GET', 'admin/kb/articles')->get_status());
        $this->assertFalse(AccessFeatures::shared()['two_factor']);

        foreach (['render', 'render_challenge'] as $screen) {
            try {
                (new Admin_Two_Factor)->$screen();
                $this->fail($screen.' rendered with the switch off');
            } catch (WPDieException $e) {
                $this->assertSame(404, $e->getCode());
            }
        }
        $_POST = ['escalated_two_factor_action' => 'setup'];
        try {
            (new Admin_Two_Factor)->handle_actions();
            $this->fail('setup ran with the switch off');
        } catch (WPDieException $e) {
            $this->assertSame(404, $e->getCode());
        }

        $token = \Escalated\Models\ApiToken::create_token($admin, '2fa', ['*'])['token'];
        $request = new WP_REST_Request('GET', '/escalated/v1/admin/two-factor');
        $request->set_header('Authorization', 'Bearer '.$token);
        $this->assertSame(404, $this->server->dispatch($request)->get_status());

        // The enrolment is kept for when the switch is turned on.
        $this->assertNotNull(TwoFactor::confirmed_for_user($admin));
    }

    // ------------------------------------------------------------- challenge

    public function test_enrolled_staff_are_sent_to_the_challenge_from_agent_and_admin_screens(): void
    {
        $this->on();
        $this->assertTrue(AccessFeatures::shared()['two_factor']);
        $admin = $this->factory->user->create(['role' => 'administrator']);
        [$secret] = $this->enrol($admin);
        $this->login($admin);

        $challenge = admin_url('admin.php?page='.TwoFactorGate::CHALLENGE_PAGE);
        $this->assertSame($challenge, $this->visit('escalated'), 'ticket list');
        $this->assertSame($challenge, $this->visit('escalated-settings'), 'settings');

        // JSON clients get 403 two_factor_required.
        $response = $this->rest_as_cookie('GET', 'admin/kb/articles');
        $this->assertSame(403, $response->get_status());
        $this->assertTrue($response->get_data()['data']['two_factor_required']);

        // The challenge page and its form.
        $_GET = ['page' => TwoFactorGate::CHALLENGE_PAGE];
        ob_start();
        (new Admin_Two_Factor)->render_challenge();
        $html = ob_get_clean();
        $this->assertStringContainsString('action="'.esc_url($challenge).'"', $html);
        $this->assertStringContainsString('name="recovery_code"', $html);

        // A wrong code is an error on code; a valid one returns to the page
        // asked for and lets the user in.
        $this->assertStringContainsString('error=code', Admin_Two_Factor::verify($admin, ['code' => '000000']));
        $this->assertSame('http://example.org/wp-admin/admin.php?page=escalated-settings', Admin_Two_Factor::verify($admin, ['code' => $this->code($secret)]));
        $this->assertNull($this->visit('escalated'));
        $this->assertSame(200, $this->rest_as_cookie('GET', 'admin/kb/articles')->get_status());

        // The same code (same time step) is refused in a new session.
        $this->login($admin);
        $this->assertStringContainsString('error=code', Admin_Two_Factor::verify($admin, ['code' => $this->code($secret)]));
    }

    public function test_a_new_login_is_challenged_again_and_a_pass_is_one_users(): void
    {
        $this->on();
        $agent = $this->factory->user->create(['role' => 'escalated_agent']);
        [$secret] = $this->enrol($agent);
        $this->login($agent);
        Admin_Two_Factor::verify($agent, ['code' => $this->code($secret)]);
        $this->assertNull($this->visit('escalated'));

        $this->login($agent);
        $this->assertNotNull($this->visit('escalated'), 'a new login was not challenged');

        $other = $this->factory->user->create(['role' => 'escalated_agent']);
        $this->enrol($other);
        wp_set_current_user($other);
        $this->assertFalse(TwoFactorGate::passed($other));
    }

    public function test_a_recovery_code_works_once(): void
    {
        $this->on();
        $agent = $this->factory->user->create(['role' => 'escalated_agent']);
        [, $codes] = $this->enrol($agent);
        $this->login($agent);

        $this->assertStringNotContainsString('error=', Admin_Two_Factor::verify($agent, ['recovery_code' => strtolower($codes[0])]));
        $this->assertTrue(TwoFactorGate::passed($agent));

        $this->login($agent);
        $this->assertStringContainsString('error=recovery_code', Admin_Two_Factor::verify($agent, ['recovery_code' => $codes[0]]));
        $this->assertSame(7, TwoFactor::remaining_recovery_codes(TwoFactor::for_user($agent)));
    }

    public function test_the_challenge_is_throttled(): void
    {
        $this->on();
        $agent = $this->factory->user->create(['role' => 'escalated_agent']);
        [$secret] = $this->enrol($agent);
        $this->login($agent);

        for ($i = 0; $i < TwoFactorGate::ATTEMPTS_PER_MINUTE; $i++) {
            $this->assertStringContainsString('error=code', Admin_Two_Factor::verify($agent, ['code' => '000000']));
        }
        $this->assertStringContainsString('error=throttled', Admin_Two_Factor::verify($agent, ['code' => $this->code($secret)]));
        $this->assertFalse(TwoFactorGate::passed($agent));
    }

    // ------------------------------------------------------------- enrolment

    public function test_an_agent_enrols_through_the_screen(): void
    {
        $this->on();
        $agent = $this->factory->user->create(['role' => 'escalated_agent', 'user_email' => 'agent@example.com']);
        $this->login($agent);

        $this->assertTrue(Admin_Two_Factor::apply('setup', $agent, [])['ok']);
        ob_start();
        (new Admin_Two_Factor)->render();
        $html = ob_get_clean();
        $this->assertStringContainsString('otpauth://totp/', $html);
        $this->assertSame(1, preg_match('/secret=([A-Z2-7]+)/', $html, $m));
        $secret = $m[1];
        $this->assertSame(8, substr_count($html, '<li><code>'));

        // Shown once.
        ob_start();
        (new Admin_Two_Factor)->render();
        $this->assertStringNotContainsString('otpauth://', ob_get_clean());

        // Stored sealed.
        $this->assertStringNotContainsString($secret, (string) TwoFactor::for_user($agent)->secret);

        $this->assertSame('code', Admin_Two_Factor::apply('confirm', $agent, ['code' => '000000'])['error']);
        $this->assertTrue(Admin_Two_Factor::apply('confirm', $agent, ['code' => $this->code($secret)])['ok']);
        $this->assertNotNull(TwoFactor::confirmed_for_user($agent));
        // Confirming passes the challenge for this session.
        $this->assertNull($this->visit('escalated'));

        // The screen asks for the code that disabling needs.
        ob_start();
        (new Admin_Two_Factor)->render();
        $html = ob_get_clean();
        $this->assertStringContainsString('id="escalated-2fa-disable-code" name="code"', $html);
        $this->assertStringContainsString('id="escalated-2fa-disable-recovery" name="recovery_code"', $html);
        $this->assertTrue(Admin_Two_Factor::apply('disable', $agent, ['code' => $this->code($secret, 1)])['ok']);
        $this->assertNull(TwoFactor::for_user($agent));
    }

    public function test_disabling_without_a_valid_code_is_refused(): void
    {
        $this->on();
        $agent = $this->factory->user->create(['role' => 'escalated_agent']);
        [$secret, $codes] = $this->enrol($agent);
        $this->login($agent);

        $this->assertSame('code', Admin_Two_Factor::apply('disable', $agent, [])['error'] ?? null);
        $this->assertSame('code', Admin_Two_Factor::apply('disable', $agent, ['code' => 'abcdef'])['error']);
        $this->assertSame('recovery_code', Admin_Two_Factor::apply('disable', $agent, ['recovery_code' => 'AAAA'])['error']);

        // A code that passed the challenge does not work again.
        $code = $this->code($secret);
        $this->assertStringNotContainsString('error=', Admin_Two_Factor::verify($agent, ['code' => $code]));
        $this->assertSame('code', Admin_Two_Factor::apply('disable', $agent, ['code' => $code])['error']);

        // The challenge and disabling share five attempts a minute.
        $this->assertSame('throttled', Admin_Two_Factor::apply('disable', $agent, ['recovery_code' => $codes[0]])['error']);
        $this->assertStringContainsString('error=throttled', Admin_Two_Factor::verify($agent, ['recovery_code' => $codes[0]]));
        $this->assertSame(8, TwoFactor::remaining_recovery_codes(TwoFactor::confirmed_for_user($agent)));
    }

    public function test_a_setup_that_was_cancelled_or_replaced_since_it_was_read_is_not_confirmed(): void
    {
        $user = $this->factory->user->create(['role' => 'escalated_agent']);
        foreach (['cancelled', 'replaced'] as $change) {
            $this->assertTrue(TwoFactor::set_up($user, 'JBSWY3DPEHPK3PXP', []));
            $read = TwoFactor::pending_for_user($user);
            $change === 'cancelled' ? TwoFactor::empty_as_read($read) : TwoFactor::set_up($user, 'KRSXG5CTMVRXEZLU', []);
            $this->assertFalse(TwoFactor::confirm($read, 1), $change);
            $this->assertNull(TwoFactor::confirmed_for_user($user), $change);
        }
    }

    public function test_a_confirmed_enrolment_without_a_secret_still_counts(): void
    {
        $user = $this->factory->user->create(['role' => 'escalated_agent']);
        $this->enrol($user);
        \Escalated\Escalated::db()->update(TwoFactor::table(), ['secret' => ''], ['user_id' => $user]);
        $this->assertNotNull(TwoFactor::for_user($user));
    }

    public function test_disabling_takes_a_recovery_code_and_keeps_it_when_the_removal_fails(): void
    {
        $this->on();
        $agent = $this->factory->user->create(['role' => 'escalated_agent']);
        [, $codes] = $this->enrol($agent);
        $this->login($agent);

        $fail = static fn ($query) => str_starts_with($query, 'DELETE FROM `'.TwoFactor::table().'`') ? '' : $query;
        add_filter('query', $fail);
        $this->assertSame('failed', Admin_Two_Factor::apply('disable', $agent, ['recovery_code' => $codes[0]])['error']);
        remove_filter('query', $fail);
        $this->assertSame(8, TwoFactor::remaining_recovery_codes(TwoFactor::confirmed_for_user($agent)));

        $this->assertTrue(Admin_Two_Factor::apply('disable', $agent, ['recovery_code' => strtolower($codes[0])])['ok']);
        $this->assertNull(TwoFactor::for_user($agent));
    }

    public function test_a_failed_read_lets_in_only_a_session_that_passed_the_challenge(): void
    {
        global $wpdb;
        $agent = $this->factory->user->create(['role' => 'escalated_agent']);
        [$secret] = $this->enrol($agent);
        $unenrolled = $this->factory->user->create(['role' => 'escalated_agent']);
        $broken = static fn ($query) => str_contains($query, 'FROM '.TwoFactor::table()) ? 'NOT A QUERY' : $query;
        $suppressed = $wpdb->suppress_errors(true);
        $challenge = admin_url('admin.php?page='.TwoFactorGate::CHALLENGE_PAGE);

        // Two-factor off: nothing is read.
        $this->login($agent);
        add_filter('query', $broken);
        $this->assertNull($this->visit('escalated'));

        $this->on();
        foreach ([$agent, $unenrolled] as $user_id) {
            $this->login($user_id);
            $this->assertSame($challenge, $this->visit('escalated'));
            $this->assertSame($challenge, $this->visit(TwoFactorGate::ENROL_PAGE));
            $this->assertSame(403, $this->rest_as_cookie('GET', 'admin/kb/articles')->get_status());

            // No loop, and no pass: the challenge says that something failed.
            $this->assertNull($this->visit(TwoFactorGate::CHALLENGE_PAGE));
            ob_start();
            (new Admin_Two_Factor)->render_challenge();
            $this->assertStringContainsString('Something went wrong.', ob_get_clean());
            $this->assertSame(add_query_arg('error', 'failed', $challenge), Admin_Two_Factor::verify($user_id, ['code' => $this->code($secret)]));
            $this->assertFalse(TwoFactorGate::passed($user_id));
            foreach (['setup', 'confirm', 'disable'] as $action) {
                $this->assertSame('failed', Admin_Two_Factor::apply($action, $user_id, ['code' => $this->code($secret)])['error']);
            }
        }

        // Reads work again.
        remove_filter('query', $broken);
        $this->assertNull($this->visit('escalated'), 'the unenrolled user goes on');
        $this->login($agent);
        $this->assertStringNotContainsString('error=', Admin_Two_Factor::verify($agent, ['code' => $this->code($secret)]));

        // A session that has passed is not interrupted.
        add_filter('query', $broken);
        $this->assertNull($this->visit('escalated'));
        remove_filter('query', $broken);
        $wpdb->suppress_errors($suppressed);
    }

    public function test_an_incomplete_table_is_tried_again_on_its_own_and_two_factor_works_after_it(): void
    {
        global $wpdb;
        // Escalated's tables on their own connection, so that changing them
        // does not commit this test's transaction.
        $connection = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $connection->set_prefix('upgrade_'.bin2hex(random_bytes(4)).'_');
        $connection->suppress_errors(true);
        $property = new ReflectionProperty(Escalated::class, 'db');
        $property->setAccessible(true);
        $original = Escalated::db();
        $property->setValue(null, $connection);

        $retry = 'escalated_two_factor_table_retry_at';
        $failing = '';
        $tried = 0;
        add_filter('query', static function ($query) use (&$failing, &$tried) {
            if (preg_match('/^ALTER TABLE \S*two_factors ADD COLUMN `?(\w+)/', $query, $m)) {
                $tried++;

                return $failing !== '' && str_starts_with($m[1], $failing) ? 'NOT A QUERY' : $query;
            }

            return $query;
        });
        $admin_role = get_role('administrator');

        try {
            Activator::activate();
            $this->assertFalse(get_option($retry));
            $this->on();
            $agent = $this->factory->user->create(['role' => 'escalated_agent']);
            [$secret, $codes] = $this->enrol($agent);
            $agent_bearer = ApiToken::create_token($agent, 't', ['*'])['token'];
            $new = $this->factory->user->create(['role' => 'escalated_agent']);
            $bearer = ApiToken::create_token($new, 't', ['*'])['token'];
            $new_secret = (new TwoFactorService)->generate_secret();
            TwoFactor::create(['user_id' => $new, 'secret' => $new_secret, 'recovery_codes' => []]);
            $confirm = function (int $step) use ($bearer, $new_secret): int {
                $request = new WP_REST_Request('POST', '/escalated/v1/admin/two-factor/confirm');
                $request->set_header('Authorization', 'Bearer '.$bearer);
                $request->set_body_params(['code' => $this->code($new_secret, $step)]);

                return $this->server->dispatch($request)->get_status();
            };
            $cancelling = $this->factory->user->create(['role' => 'escalated_agent']);

            // The columns that cannot be added, those missing before, and how
            // the plugin is updated.
            $upgrades = [
                ['last_used_step', ['last_used_step'], [Activator::class, 'maybe_upgrade']],
                ['attempts', ['attempts', 'attempts_reset_at'], [Activator::class, 'maybe_upgrade']],
                ['attempts_reset_at', [], [Activator::class, 'activate']],
            ];
            foreach ($upgrades as [$failing, $missing, $upgrade]) {
                foreach ($missing as $column) {
                    $connection->query('ALTER TABLE '.TwoFactor::table().' DROP COLUMN '.$column);
                }
                update_option('escalated_version', '1.0.0');
                update_option('escalated_schema_version', 'earlier');
                $upgrade();
                $this->assertSame(ESCALATED_VERSION, get_option('escalated_version'));
                $this->assertSame(Activator::SCHEMA_VERSION.Activator::INCOMPLETE, get_option('escalated_schema_version'));
                $this->assertEqualsWithDelta(time() + MINUTE_IN_SECONDS, (int) get_option($retry), 5);

                $tried = 0;
                Activator::maybe_upgrade();
                $this->assertSame(0, $tried, 'tried again within the wait');

                // Nobody passes the challenge or gets a setup confirmed.
                $this->login($agent);
                $this->assertStringContainsString('error=failed', Admin_Two_Factor::verify($agent, ['code' => $this->code($secret)]));
                $this->assertNotNull($this->visit('escalated'));
                $this->assertSame(500, $confirm(0));
                $this->assertSame('failed', Admin_Two_Factor::apply('confirm', $new, ['code' => $this->code($new_secret)])['error']);
                $this->assertNotNull(TwoFactor::pending_for_user($new));

                // A recovery code is refused everywhere and not used up.
                $code = ['recovery_code' => $codes[0]];
                $this->assertStringContainsString('error=failed', Admin_Two_Factor::verify($agent, $code));
                $this->assertSame('failed', Admin_Two_Factor::apply('disable', $agent, $code)['error']);
                foreach ([['POST', '/verify', ['code' => $codes[0]]], ['POST', '/recovery-codes', $code], ['DELETE', '', $code]] as [$method, $path, $body]) {
                    $request = new WP_REST_Request($method, '/escalated/v1/admin/two-factor'.$path);
                    $request->set_header('Authorization', 'Bearer '.$agent_bearer);
                    $request->set_header('Content-Type', 'application/json');
                    $request->set_body(wp_json_encode($body));
                    $this->assertSame(500, $this->server->dispatch($request)->get_status(), $failing.' '.$method.$path);
                }
                $this->assertSame(count($codes), TwoFactor::remaining_recovery_codes(TwoFactor::confirmed_for_user($agent)));

                // An unfinished setup can be cancelled.
                $this->assertTrue(TwoFactor::set_up($cancelling, $new_secret, []));
                $this->assertTrue(Admin_Two_Factor::apply('disable', $cancelling, [])['ok'], $failing);
                $this->assertNull(TwoFactor::for_user($cancelling));
            }

            // The time of the next retry cannot be stored: the upgrade is not
            // recorded, also when it was before, and runs again.
            $broken = static fn ($query) => str_starts_with($query, 'INSERT') && str_contains($query, $retry) ? 'NOT A QUERY' : $query;
            foreach (['1.0.0' => 'maybe_upgrade', ESCALATED_VERSION => 'activate'] as $version => $upgrade) {
                delete_option($retry);
                update_option('escalated_version', $version);
                update_option('escalated_schema_version', Activator::SCHEMA_VERSION);
                add_filter('query', $broken);
                $suppressed = $wpdb->suppress_errors(true);
                Activator::$upgrade();
                $wpdb->suppress_errors($suppressed);
                remove_filter('query', $broken);
                $this->assertFalse(get_option($retry));
                $this->assertSame($version, get_option('escalated_version'));
                $this->assertSame(Activator::SCHEMA_VERSION.Activator::INCOMPLETE, get_option('escalated_schema_version'));
            }
            Activator::maybe_upgrade();
            $this->assertSame(Activator::SCHEMA_VERSION.Activator::INCOMPLETE, get_option('escalated_schema_version'));
            $this->assertNotFalse(get_option($retry));

            // A retry leaves the rest of the upgrade alone.
            $admin_role->remove_cap('escalated_webhook_manage');
            update_option($retry, time());
            $tried = 0;
            Activator::maybe_upgrade();
            $this->assertSame(1, $tried);
            $this->assertEqualsWithDelta(time() + MINUTE_IN_SECONDS, (int) get_option($retry), 5);

            // Another request read the same due time, or was the first to try
            // and ended early: nothing within the minute, then one try.
            $claim = 'two_factor_table_retry_at';
            $this->assertEqualsWithDelta(time() + MINUTE_IN_SECONDS, Setting::get_int($claim), 5);
            update_option($retry, time());
            $tried = 0;
            Activator::maybe_upgrade();
            $this->assertSame(0, $tried);
            Setting::set($claim, (string) time());
            Activator::maybe_upgrade();
            $this->assertSame(1, $tried);

            // Another one completed the table after this one read the options.
            update_option($retry, time());
            $stale = wp_load_alloptions();
            $wpdb->delete($wpdb->options, ['option_name' => $retry]);
            wp_cache_set('alloptions', $stale, 'options');
            $tried = 0;
            Activator::maybe_upgrade();
            $this->assertSame(0, $tried);
            $this->assertFalse(get_option($retry));

            // The settings cannot be written to: tried without the claim, and
            // again after a minute.
            $broken = static fn ($query) => str_contains($query, Setting::table()) ? 'NOT A QUERY' : $query;
            update_option($retry, time());
            Setting::set($claim, (string) time());
            add_filter('query', $broken);
            Activator::maybe_upgrade();
            Activator::maybe_upgrade();
            remove_filter('query', $broken);
            $this->assertSame(1, $tried);
            $this->assertEqualsWithDelta(time() + MINUTE_IN_SECONDS, (int) get_option($retry), 5);

            // Then the change is possible.
            $failing = '';
            update_option($retry, time());
            Activator::maybe_upgrade();
            $this->assertFalse(get_option($retry));
            $this->assertSame(Activator::SCHEMA_VERSION, get_option('escalated_schema_version'));
            $this->assertFalse($admin_role->has_cap('escalated_webhook_manage'));
            $this->login($agent);
            $this->assertStringNotContainsString('error=', Admin_Two_Factor::verify($agent, ['code' => $this->code($secret)]));
            $this->assertNull($this->visit('escalated'));
            $this->assertSame(200, $confirm(1));
            $this->assertNotNull(TwoFactor::confirmed_for_user($new));

            // Nothing more to do, and no query to find that out.
            $queries = $wpdb->num_queries + $connection->num_queries;
            Activator::maybe_upgrade();
            $this->assertSame($queries, $wpdb->num_queries + $connection->num_queries);
        } finally {
            $admin_role->add_cap('escalated_webhook_manage');
            $property->setValue(null, $original);
            $connection->close();
        }
    }

    public function test_the_challenge_page_sends_on_a_user_with_nothing_to_answer(): void
    {
        global $wpdb;
        $this->on();
        $challenge = TwoFactorGate::CHALLENGE_PAGE;
        $enrol = admin_url('admin.php?page='.TwoFactorGate::ENROL_PAGE);
        $agent = $this->factory->user->create(['role' => 'escalated_agent']);
        $this->login($agent);
        $this->assertSame(admin_url('admin.php?page=escalated'), $this->visit($challenge));

        // Sent here by a failed read, kept while it fails, then sent on.
        $broken = static fn ($query) => str_contains($query, 'FROM '.TwoFactor::table()) ? 'NOT A QUERY' : $query;
        foreach (['0' => 'http://example.org/wp-admin/admin.php?page=escalated-reports', '1' => $enrol] as $required => $to) {
            Setting::set('two_factor_required', (string) $required);
            $suppressed = $wpdb->suppress_errors(true);
            add_filter('query', $broken);
            $this->assertSame(admin_url('admin.php?page='.$challenge), $this->visit('escalated-reports'));
            $this->assertNull($this->visit($challenge));
            remove_filter('query', $broken);
            $wpdb->suppress_errors($suppressed);
            $this->assertSame($to, $this->visit($challenge));
        }
        $this->assertNull($this->visit(TwoFactorGate::ENROL_PAGE), 'the enrolment screen does not send back');

        // An enrolled user stays until the challenge is passed.
        [$secret] = $this->enrol($agent);
        $this->assertNull($this->visit($challenge));
        Admin_Two_Factor::verify($agent, ['code' => $this->code($secret)]);
        $this->assertNotNull($this->visit($challenge));
        $this->assertNull($this->visit('escalated'));
    }

    /** @dataProvider failing_writes */
    public function test_the_challenge_reports_a_failed_write(string $needle, string $field): void
    {
        global $wpdb;
        $this->on();
        $agent = $this->factory->user->create(['role' => 'escalated_agent']);
        [$secret, $codes] = $this->enrol($agent);
        $this->login($agent);
        $value = $field === 'code' ? $this->code($secret) : $codes[0];
        $broken = static fn ($query) => str_contains($query, $needle) ? 'NOT A QUERY' : $query;
        add_filter('query', $broken);
        $suppressed = $wpdb->suppress_errors(true);
        $this->assertStringContainsString('error=failed', Admin_Two_Factor::verify($agent, [$field => $value]));
        $wpdb->suppress_errors($suppressed);
        remove_filter('query', $broken);
        $this->assertFalse(TwoFactorGate::passed($agent));
        $this->assertSame(0, \Escalated\Models\AuditLog::count(['action' => 'two_factor.challenge_failed']));

        $this->assertStringNotContainsString('error=', Admin_Two_Factor::verify($agent, [$field => $value]));
    }

    public static function failing_writes(): array
    {
        return [
            'count' => ['SET attempts', 'code'],
            'time step' => ['SET last_used_step', 'code'],
            'recovery code' => ['SET `recovery_codes`', 'recovery_code'],
        ];
    }

    public function test_required_two_factor_sends_unenrolled_staff_to_enrol(): void
    {
        $this->on();
        $agent = $this->factory->user->create(['role' => 'escalated_agent']);
        $this->login($agent);
        $this->assertNull($this->visit('escalated'), 'not required: unenrolled staff pass');

        // An admin requires it (the enrolment screen posts only this setting).
        $admin = $this->factory->user->create(['role' => 'administrator']);
        $this->assertTrue(Admin_Two_Factor::apply('require', $admin, ['two_factor_required' => '1'])['ok']);
        $this->assertSame('forbidden', Admin_Two_Factor::apply('require', $agent, ['two_factor_required' => '0'])['error']);
        $this->assertTrue(TwoFactorGate::required());

        // A setting that was not saved is not reported as saved.
        global $wpdb;
        $broken = static fn ($query) => str_starts_with($query, 'INSERT') && str_contains($query, 'two_factor_required') ? 'NOT A QUERY' : $query;
        add_filter('query', $broken);
        $suppressed = $wpdb->suppress_errors(true);
        $this->assertSame(['ok' => false, 'error' => 'failed'], Admin_Two_Factor::apply('require', $admin, ['two_factor_required' => '0']));
        $wpdb->suppress_errors($suppressed);
        remove_filter('query', $broken);
        $this->assertTrue(TwoFactorGate::required());

        $enrol = admin_url('admin.php?page='.TwoFactorGate::ENROL_PAGE);
        $this->login($agent);
        $this->assertSame($enrol, $this->visit('escalated'));
        $this->assertSame($enrol, $this->visit('escalated-reports'));
        $this->assertNull($this->visit(TwoFactorGate::ENROL_PAGE), 'the enrolment screen itself');
        $this->assertSame(403, $this->rest_as_cookie('GET', 'admin/kb/articles')->get_status());

        // Customers are not sent to enrol.
        $customer = $this->factory->user->create(['role' => 'subscriber']);
        $this->login($customer);
        $this->assertNull($this->visit('escalated'));

        // The setting wins over the config default.
        add_filter('escalated_access_two_factor_required', '__return_true');
        Setting::set('two_factor_required', '0');
        $this->assertFalse(TwoFactorGate::required());
        Setting::set('two_factor_required', '');
        $this->assertTrue(TwoFactorGate::required(), 'config default when no setting is saved');
    }

    public function test_api_token_requests_are_not_challenged_and_reset_clears_an_enrolment(): void
    {
        $this->on();
        $agent = $this->factory->user->create(['role' => 'escalated_agent']);
        $this->enrol($agent);
        $token = \Escalated\Models\ApiToken::create_token($agent, 'cli', ['*'])['token'];
        $request = new WP_REST_Request('GET', '/escalated/v1/tickets');
        $request->set_header('Authorization', 'Bearer '.$token);
        $this->assertSame(200, $this->server->dispatch($request)->get_status());

        $this->assertTrue(TwoFactorCommand::reset_user($agent));
        $this->assertNull(TwoFactor::for_user($agent));
    }

    public function test_the_reset_command_reports_a_failed_deletion(): void
    {
        global $wpdb;
        require_once __DIR__.'/fixtures/wp-cli.php';
        $agent = $this->factory->user->create(['role' => 'escalated_agent', 'user_login' => 'locked_out']);
        $this->enrol($agent);
        $audited = static fn (): int => \Escalated\Models\AuditLog::count(['action' => 'two_factor.reset']);

        $broken = static fn ($query) => str_starts_with($query, 'DELETE FROM `'.TwoFactor::table()) ? 'NOT A QUERY' : $query;
        add_filter('query', $broken);
        $suppressed = $wpdb->suppress_errors(true);
        WP_CLI::$output = [];
        (new TwoFactorCommand)->reset(['locked_out']);
        $wpdb->suppress_errors($suppressed);
        remove_filter('query', $broken);
        $this->assertSame([['error', 'Two-factor could not be reset for locked_out.']], WP_CLI::$output);
        $this->assertNotNull(TwoFactor::confirmed_for_user($agent));
        $this->assertSame(0, $audited());

        WP_CLI::$output = [];
        (new TwoFactorCommand)->reset(['locked_out']);
        $this->assertSame([['success', 'Two-factor reset for locked_out.']], WP_CLI::$output);
        $this->assertNull(TwoFactor::for_user($agent));
        $this->assertSame(1, $audited());
    }

    public function test_switch_reads_the_environment(): void
    {
        putenv('ESCALATED_TWO_FACTOR=1');
        try {
            $this->assertTrue(AccessFeatures::two_factor());
        } finally {
            putenv('ESCALATED_TWO_FACTOR');
        }
        $this->assertFalse(AccessFeatures::two_factor());
    }
}
