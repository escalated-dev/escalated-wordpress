<?php

/**
 * Tests for two-factor authentication: the TOTP service (RFC 6238), the
 * TwoFactor model (at-rest encryption + single-use recovery codes), and the
 * REST controller flow (setup → confirm → verify → disable).
 */

use Escalated\Admin\Admin_Two_Factor;
use Escalated\Models\ApiToken;
use Escalated\Models\AuditLog;
use Escalated\Models\TwoFactor;
use Escalated\Services\TwoFactorService;
use Escalated\Support\TwoFactorGate;
use Escalated\Support\TwoFactorUnavailable;

class Test_Two_Factor extends WP_UnitTestCase
{
    private WP_REST_Server $server;

    public function set_up(): void
    {
        parent::set_up();

        \Escalated\Activator::activate();
        // The two-factor routes answer 404 while the switch is off.
        add_filter('escalated_access_two_factor', '__return_true');

        global $wp_rest_server;
        $this->server = $wp_rest_server = new WP_REST_Server;
        do_action('rest_api_init');
    }

    public function tear_down(): void
    {
        remove_all_filters('escalated_access_two_factor');
        global $wp_rest_server;
        $wp_rest_server = null;
        parent::tear_down();
    }

    // ---------------------------------------------------------------------
    // TwoFactorService — pure TOTP algorithm
    // ---------------------------------------------------------------------

    private function service(): TwoFactorService
    {
        return new TwoFactorService;
    }

    public function test_generate_secret_is_32_char_base32(): void
    {
        $secret = $this->service()->generate_secret();

        $this->assertSame(32, strlen($secret));
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
    }

    /**
     * RFC 6238 Appendix B test vectors (SHA1 seed "12345678901234567890",
     * base32 "GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ"). The published 8-digit
     * values truncated to the low 6 digits.
     */
    public function test_generate_totp_matches_rfc6238_vectors(): void
    {
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $service = $this->service();

        $vectors = [
            1 => '287082',          // T = 59
            37037036 => '081804',   // T = 1111111109
            41152263 => '005924',   // T = 1234567890
            66666666 => '279037',   // T = 2000000000
            666666666 => '353130',  // T = 20000000000
        ];

        foreach ($vectors as $time_slice => $expected) {
            $this->assertSame(
                $expected,
                $service->generate_totp($secret, $time_slice),
                "TOTP for time slice {$time_slice} should match the RFC 6238 vector."
            );
        }
    }

    public function test_verify_accepts_current_code(): void
    {
        $service = $this->service();
        $secret = $service->generate_secret();
        $code = $service->generate_totp($secret, (int) floor(time() / 30));

        $this->assertTrue($service->verify($secret, $code));
    }

    public function test_verify_tolerates_one_period_of_drift(): void
    {
        $service = $this->service();
        $secret = $service->generate_secret();
        $slice = (int) floor(time() / 30);

        $this->assertTrue($service->verify($secret, $service->generate_totp($secret, $slice - 1)));
        $this->assertTrue($service->verify($secret, $service->generate_totp($secret, $slice + 1)));
    }

    public function test_verify_rejects_wrong_code(): void
    {
        $service = $this->service();
        $secret = $service->generate_secret();
        $slice = (int) floor(time() / 30);

        // Build the set of codes the verifier would currently accept, then
        // pick one guaranteed not in it — deterministic, no flakiness.
        $accepted = [
            $service->generate_totp($secret, $slice - 1),
            $service->generate_totp($secret, $slice),
            $service->generate_totp($secret, $slice + 1),
        ];

        $wrong = null;
        for ($i = 0; $i < 20; $i++) {
            $candidate = str_pad((string) $i, 6, '0', STR_PAD_LEFT);
            if (! in_array($candidate, $accepted, true)) {
                $wrong = $candidate;
                break;
            }
        }

        $this->assertNotNull($wrong);
        $this->assertFalse($service->verify($secret, $wrong));
    }

    public function test_verify_rejects_non_numeric_and_wrong_length(): void
    {
        $service = $this->service();
        $secret = $service->generate_secret();

        $this->assertFalse($service->verify($secret, 'abcdef'));
        $this->assertFalse($service->verify($secret, '12345'));
        $this->assertFalse($service->verify($secret, ''));
    }

    public function test_qr_uri_is_well_formed(): void
    {
        $service = $this->service();
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $uri = $service->generate_qr_uri($secret, 'agent@example.com');

        $this->assertStringStartsWith('otpauth://totp/', $uri);
        $this->assertStringContainsString('secret='.$secret, $uri);
        $this->assertStringContainsString('algorithm=SHA1', $uri);
        $this->assertStringContainsString('digits=6', $uri);
        $this->assertStringContainsString('period=30', $uri);
    }

    public function test_generate_recovery_codes_shape(): void
    {
        $codes = $this->service()->generate_recovery_codes();

        $this->assertCount(8, $codes);
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^[0-9A-F]{8}-[0-9A-F]{8}$/', $code);
        }
        // All codes are distinct.
        $this->assertSame($codes, array_values(array_unique($codes)));
    }

    // ---------------------------------------------------------------------
    // TwoFactor model — encryption at rest + single-use recovery codes
    // ---------------------------------------------------------------------

    public function test_secret_is_encrypted_at_rest_and_recoverable(): void
    {
        global $wpdb;

        $secret = $this->service()->generate_secret();
        $id = TwoFactor::create([
            'user_id' => 1,
            'secret' => $secret,
            'recovery_codes' => ['AAAAAAAA-BBBBBBBB'],
        ]);
        $this->assertIsInt($id);

        $raw = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM '.TwoFactor::table().' WHERE id = %d', $id)
        );

        // Stored secret must not be the plaintext.
        $this->assertNotSame($secret, $raw->secret);
        $this->assertStringNotContainsString($secret, $raw->secret);

        // But it decrypts back to the original.
        $this->assertSame($secret, TwoFactor::secret_of($raw));
    }

    public function test_recovery_codes_stored_as_hashes_not_plaintext(): void
    {
        global $wpdb;

        $plain = 'DEADBEEF-CAFEBABE';
        $id = TwoFactor::create([
            'user_id' => 2,
            'secret' => 'SECRETSECRETSECR',
            'recovery_codes' => [$plain],
        ]);

        $raw = $wpdb->get_row(
            $wpdb->prepare('SELECT recovery_codes FROM '.TwoFactor::table().' WHERE id = %d', $id)
        );

        $this->assertStringNotContainsString($plain, $raw->recovery_codes);
        $this->assertStringContainsString(TwoFactor::hash_recovery_code($plain), $raw->recovery_codes);
    }

    public function test_recovery_code_is_single_use(): void
    {
        $codes = ['AAAA1111-BBBB2222', 'CCCC3333-DDDD4444'];
        $id = TwoFactor::create([
            'user_id' => 3,
            'secret' => 'SECRETSECRETSECR',
            'recovery_codes' => $codes,
        ]);
        TwoFactor::confirm(TwoFactor::find($id), 0);

        $this->assertSame(2, TwoFactor::remaining_recovery_codes(TwoFactor::find($id)));

        // First use succeeds.
        $this->assertTrue(TwoFactor::consume_recovery_code($id, 'AAAA1111-BBBB2222'));
        $this->assertSame(1, TwoFactor::remaining_recovery_codes(TwoFactor::find($id)));

        // Re-using the same code fails.
        $this->assertFalse(TwoFactor::consume_recovery_code($id, 'AAAA1111-BBBB2222'));

        // A different valid code still works.
        $this->assertTrue(TwoFactor::consume_recovery_code($id, 'CCCC3333-DDDD4444'));
        $this->assertSame(0, TwoFactor::remaining_recovery_codes(TwoFactor::find($id)));
    }

    public function test_recovery_code_is_refused_when_the_row_changed_after_it_was_read(): void
    {
        $id = TwoFactor::create([
            'user_id' => 6,
            'secret' => 'SECRETSECRETSECR',
            'recovery_codes' => ['AAAA1111-BBBB2222', 'CCCC3333-DDDD4444'],
        ]);
        TwoFactor::confirm(TwoFactor::find($id), 0);

        // Run another request between the read and the write.
        $between = static function (callable $other): void {
            $done = false;
            add_filter('query', static function ($query) use (&$done, $other) {
                if (! $done && str_starts_with($query, 'UPDATE `'.TwoFactor::table().'`')) {
                    $done = true;
                    $other();
                }

                return $query;
            });
        };

        $first = null;
        $between(static function () use ($id, &$first): void {
            $first = TwoFactor::consume_recovery_code($id, 'AAAA1111-BBBB2222');
        });
        $this->assertFalse(TwoFactor::consume_recovery_code($id, 'AAAA1111-BBBB2222'));
        $this->assertTrue($first);
        $this->assertSame(1, TwoFactor::remaining_recovery_codes(TwoFactor::find($id)));

        $between(static fn () => TwoFactor::delete($id));
        $this->assertFalse(TwoFactor::consume_recovery_code($id, 'CCCC3333-DDDD4444'));
        $this->assertNull(TwoFactor::find($id));
        $this->assertFalse(TwoFactor::consume_recovery_code($id, 'CCCC3333-DDDD4444'));
    }

    public function test_recovery_code_is_tried_again_when_another_code_was_used(): void
    {
        $id = TwoFactor::create([
            'user_id' => 7,
            'secret' => 'SECRETSECRETSECR',
            'recovery_codes' => ['CODE-1', 'CODE-2', 'CODE-3', 'CODE-4', 'CODE-5'],
        ]);
        TwoFactor::confirm(TwoFactor::find($id), 0);

        // Another code is used between the read and the write, `$times` times.
        $others = ['CODE-2', 'CODE-3', 'CODE-4', 'CODE-5'];
        $times = 0;
        $busy = false;
        add_filter('query', static function ($query) use (&$others, &$times, &$busy, $id) {
            if (! $busy && $times > 0 && str_starts_with($query, 'UPDATE `'.TwoFactor::table().'`')) {
                $busy = true;
                $times--;
                TwoFactor::consume_recovery_code($id, array_shift($others));
                $busy = false;
            }

            return $query;
        });

        $times = 3;
        try {
            TwoFactor::consume_recovery_code($id, 'CODE-1');
            $this->fail('A code that could not be used up was answered as used or not valid.');
        } catch (TwoFactorUnavailable) {
            $this->assertSame(2, TwoFactor::remaining_recovery_codes(TwoFactor::find($id)));
        }

        $times = 1;
        $this->assertSame(0, TwoFactor::use_recovery_code($id, 'CODE-1'));
        $this->assertFalse(TwoFactor::consume_recovery_code($id, 'CODE-1'));
    }

    public function test_verify_counts_the_codes_left_without_reading_again(): void
    {
        [$user_id, $token] = $this->enrolled_user();
        $saved = false;
        add_filter('query', static function ($query) use (&$saved) {
            if ($saved && str_starts_with($query, 'SELECT * FROM '.TwoFactor::table())) {
                return 'NOT A QUERY';
            }
            $saved = $saved || str_contains($query, 'SET `recovery_codes`');

            return $query;
        });

        $response = $this->server->dispatch($this->request('POST', '/escalated/v1/admin/two-factor/verify', $token, ['code' => 'AAAA1111-BBBB2222']));

        $this->assertSame(200, $response->get_status());
        $this->assertSame(1, $response->get_data()['recovery_codes_remaining']);
    }

    public function test_recovery_code_match_is_case_insensitive(): void
    {
        $id = TwoFactor::create([
            'user_id' => 4,
            'secret' => 'SECRETSECRETSECR',
            'recovery_codes' => ['ABCD1234-EF567890'],
        ]);

        $this->assertTrue(TwoFactor::consume_recovery_code($id, 'abcd1234-ef567890'));
    }

    public function test_confirm_sets_confirmed_state(): void
    {
        $id = TwoFactor::create([
            'user_id' => 5,
            'secret' => 'SECRETSECRETSECR',
            'recovery_codes' => ['AAAA1111-BBBB2222'],
        ]);

        $this->assertFalse(TwoFactor::is_confirmed(TwoFactor::find($id)));
        TwoFactor::confirm(TwoFactor::find($id), 0);
        $this->assertTrue(TwoFactor::is_confirmed(TwoFactor::find($id)));
    }

    // ---------------------------------------------------------------------
    // REST controller — full self-service flow
    // ---------------------------------------------------------------------

    private function authed_user(): array
    {
        $user_id = $this->factory->user->create(['role' => 'escalated_agent']);
        $result = ApiToken::create_token($user_id, 'test-2fa', ['*']);

        return [$user_id, $result['token']];
    }

    private function request(string $method, string $route, ?string $token = null, array $body = []): WP_REST_Request
    {
        $request = new WP_REST_Request($method, $route);
        if ($token !== null) {
            $request->set_header('Authorization', 'Bearer '.$token);
        }
        if (! empty($body)) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body(wp_json_encode($body));
        }

        return $request;
    }

    public function test_status_requires_authentication(): void
    {
        $response = $this->server->dispatch(
            $this->request('GET', '/escalated/v1/admin/two-factor')
        );

        $this->assertSame(401, $response->get_status());
    }

    public function test_setup_returns_secret_qr_and_recovery_codes(): void
    {
        [, $token] = $this->authed_user();

        $response = $this->server->dispatch(
            $this->request('POST', '/escalated/v1/admin/two-factor/setup', $token)
        );

        $this->assertSame(201, $response->get_status());
        $data = $response->get_data();
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $data['secret']);
        $this->assertStringStartsWith('otpauth://totp/', $data['qr_uri']);
        $this->assertCount(8, $data['recovery_codes']);
    }

    public function test_full_enable_verify_and_disable_flow(): void
    {
        [, $token] = $this->authed_user();
        $service = $this->service();

        // 1. Setup.
        $setup = $this->server->dispatch(
            $this->request('POST', '/escalated/v1/admin/two-factor/setup', $token)
        );
        $this->assertSame(201, $setup->get_status());
        $secret = $setup->get_data()['secret'];
        $recovery_codes = $setup->get_data()['recovery_codes'];

        // Status: pending, not enabled.
        $status = $this->server->dispatch(
            $this->request('GET', '/escalated/v1/admin/two-factor', $token)
        )->get_data();
        $this->assertFalse($status['enabled']);
        $this->assertTrue($status['pending']);
        $this->assertFalse($status['disable_requires_code']);

        // 2. Confirm with a valid current code.
        $code = $service->generate_totp($secret, (int) floor(time() / 30));
        $confirm = $this->server->dispatch(
            $this->request('POST', '/escalated/v1/admin/two-factor/confirm', $token, ['code' => $code])
        );
        $this->assertSame(200, $confirm->get_status());
        $this->assertTrue($confirm->get_data()['enabled']);

        // Status: enabled.
        $status = $this->server->dispatch(
            $this->request('GET', '/escalated/v1/admin/two-factor', $token)
        )->get_data();
        $this->assertTrue($status['enabled']);
        $this->assertFalse($status['pending']);
        $this->assertSame(8, $status['recovery_codes_remaining']);
        $this->assertTrue($status['disable_requires_code']);

        // 3. Verify (challenge) with a TOTP code. The confirm code's time step
        // is spent (a code works once), so use the next step's, which the
        // one-step drift window accepts.
        $code = $service->generate_totp($secret, (int) floor(time() / 30) + 1);
        $verify = $this->server->dispatch(
            $this->request('POST', '/escalated/v1/admin/two-factor/verify', $token, ['code' => $code])
        );
        $this->assertSame(200, $verify->get_status());
        $this->assertSame('totp', $verify->get_data()['method']);

        // 4. Verify with a recovery code — consumed, single-use.
        $verify = $this->server->dispatch(
            $this->request('POST', '/escalated/v1/admin/two-factor/verify', $token, ['code' => $recovery_codes[0]])
        );
        $this->assertSame(200, $verify->get_status());
        $this->assertSame('recovery_code', $verify->get_data()['method']);
        $this->assertSame(7, $verify->get_data()['recovery_codes_remaining']);

        // Same recovery code rejected the second time.
        $verify = $this->server->dispatch(
            $this->request('POST', '/escalated/v1/admin/two-factor/verify', $token, ['code' => $recovery_codes[0]])
        );
        $this->assertSame(422, $verify->get_status());

        // 5. Disable, with an unused code.
        $disable = $this->server->dispatch(
            $this->request('DELETE', '/escalated/v1/admin/two-factor', $token, ['recovery_code' => $recovery_codes[1]])
        );
        $this->assertSame(200, $disable->get_status());

        $status = $this->server->dispatch(
            $this->request('GET', '/escalated/v1/admin/two-factor', $token)
        )->get_data();
        $this->assertFalse($status['enabled']);
        $this->assertFalse($status['disable_requires_code']);
    }

    public function test_disable_needs_a_valid_code(): void
    {
        [$user_id, $token] = $this->authed_user();
        $id = TwoFactor::create([
            'user_id' => $user_id,
            'secret' => $this->service()->generate_secret(),
            'recovery_codes' => ['AAAA1111-BBBB2222'],
        ]);
        TwoFactor::confirm(TwoFactor::find($id), 0);

        foreach ([
            [[], 'escalated_invalid_code'],
            [['code' => 'abcdef'], 'escalated_invalid_code'],
            [['code' => ['1']], 'escalated_invalid_code'],
            [['recovery_code' => 'CCCC3333-DDDD4444'], 'escalated_invalid_recovery_code'],
            [['recovery_code' => ['1']], 'escalated_invalid_recovery_code'],
        ] as [$body, $error]) {
            $response = $this->server->dispatch($this->request('DELETE', '/escalated/v1/admin/two-factor', $token, $body));
            $this->assertSame(422, $response->get_status());
            $this->assertSame($error, $response->get_data()['code']);
        }

        // Five attempts a minute: the sixth is refused, even with a valid code.
        $response = $this->server->dispatch($this->request('DELETE', '/escalated/v1/admin/two-factor', $token, ['recovery_code' => 'AAAA1111-BBBB2222']));
        $this->assertSame(429, $response->get_status());
        $this->assertNotNull(TwoFactor::confirmed_for_user($user_id));
        $this->assertSame(1, TwoFactor::remaining_recovery_codes(TwoFactor::find($id)));
    }

    public function test_the_code_routes_share_one_limit(): void
    {
        [$user_id, $token] = $this->authed_user();
        $id = TwoFactor::create([
            'user_id' => $user_id,
            'secret' => $this->service()->generate_secret(),
            'recovery_codes' => ['AAAA1111-BBBB2222'],
        ]);
        TwoFactor::confirm(TwoFactor::find($id), 0);
        $routes = [['POST', '/verify'], ['POST', '/recovery-codes'], ['DELETE', '']];

        foreach ([0, 0, 0, 1, 2] as $i) {
            $response = $this->server->dispatch($this->request($routes[$i][0], '/escalated/v1/admin/two-factor'.$routes[$i][1], $token, ['code' => 'abcdef']));
            $this->assertSame(422, $response->get_status());
        }
        foreach ($routes as [$method, $path]) {
            $response = $this->server->dispatch($this->request($method, '/escalated/v1/admin/two-factor'.$path, $token, ['code' => 'AAAA1111-BBBB2222']));
            $this->assertSame(429, $response->get_status());
        }
        $this->assertSame(1, TwoFactor::remaining_recovery_codes(TwoFactor::confirmed_for_user($user_id)));
    }

    /** A confirmed enrolment with two recovery codes. */
    private function enrolled_user(): array
    {
        [$user_id, $token] = $this->authed_user();
        $id = TwoFactor::create([
            'user_id' => $user_id,
            'secret' => $this->service()->generate_secret(),
            'recovery_codes' => ['AAAA1111-BBBB2222', 'CCCC3333-DDDD4444'],
        ]);
        TwoFactor::confirm(TwoFactor::find($id), 0);

        return [$user_id, $token];
    }

    public function test_codes_are_read_from_the_body_only(): void
    {
        foreach (['', '/recovery-codes'] as $path) {
            [$user_id, $token] = $this->enrolled_user();
            $method = $path === '' ? 'DELETE' : 'POST';
            $send = function (string $token, array $query, string $type = '', string $body = '') use ($method, $path): int {
                $request = $this->request($method, '/escalated/v1/admin/two-factor'.$path, $token);
                $request->set_query_params($query);
                if ($type !== '') {
                    $request->set_header('Content-Type', $type);
                    $request->set_body($body);
                    if ($method === 'POST' && $type !== 'application/json') {
                        // PHP parses the form body of a POST itself.
                        parse_str($body, $form);
                        $request->set_body_params($form);
                    }
                }

                return $this->server->dispatch($request)->get_status();
            };

            $this->assertSame(422, $send($token, ['recovery_code' => 'AAAA1111-BBBB2222']));
            $this->assertSame(422, $send($token, ['recovery_code' => 'AAAA1111-BBBB2222'], 'application/json', '{}'));
            $this->assertSame(2, TwoFactor::remaining_recovery_codes(TwoFactor::confirmed_for_user($user_id)));
            $this->assertSame(200, $send($token, [], 'application/x-www-form-urlencoded', 'recovery_code=AAAA1111-BBBB2222'));

            [, $token] = $this->enrolled_user();
            $this->assertSame(200, $send($token, [], 'application/json', '{"recovery_code":"AAAA1111-BBBB2222"}'));
        }
    }

    public function test_the_attempt_count_ends_after_a_minute(): void
    {
        global $wpdb;
        [$user_id] = $this->enrolled_user();
        $record = TwoFactor::for_user($user_id);
        $attempts = static fn (): int => (int) TwoFactor::for_user($user_id)->attempts;

        $this->assertSame('code', TwoFactorGate::disable($user_id, ['code' => 'abcdef']));
        $this->assertSame(1, $attempts());

        for ($i = 2; $i <= TwoFactorGate::ATTEMPTS_PER_MINUTE; $i++) {
            $this->assertTrue(TwoFactorGate::allow_attempt($record));
        }
        $this->assertFalse(TwoFactorGate::allow_attempt($record));
        $this->assertSame(TwoFactorGate::ATTEMPTS_PER_MINUTE, $attempts());

        $wpdb->update(TwoFactor::table(), ['attempts_reset_at' => time()], ['user_id' => $user_id]);
        $this->assertTrue(TwoFactorGate::allow_attempt($record));
        $this->assertSame(1, $attempts());
    }

    /** Run a callback while the queries that contain a text fail. */
    private function while_failing(string $needle, callable $run)
    {
        global $wpdb;
        $broken = static fn ($query) => str_contains($query, $needle) ? 'NOT A QUERY' : $query;
        add_filter('query', $broken);
        $suppressed = $wpdb->suppress_errors(true);
        try {
            return $run();
        } finally {
            $wpdb->suppress_errors($suppressed);
            remove_filter('query', $broken);
        }
    }

    /** @dataProvider failing_queries */
    public function test_a_failed_query_is_an_error_and_not_a_refused_code(string $needle, array $routes, array $fields = ['recovery_code', 'code']): void
    {
        foreach ($routes as [$method, $path]) {
            [$user_id, $token] = $this->enrolled_user();
            $secret = TwoFactor::secret_of(TwoFactor::for_user($user_id));
            $code = $this->service()->generate_totp($secret, (int) floor(time() / 30));
            foreach ($fields as $field) {
                $value = $field === 'code' ? $code : 'AAAA1111-BBBB2222';
                // `verify` takes both kinds in `code`.
                $body = [$path === '/verify' ? 'code' : $field => $value];
                $response = $this->while_failing($needle, fn () => $this->server->dispatch(
                    $this->request($method, '/escalated/v1/admin/two-factor'.$path, $token, $body)
                ));
                $this->assertSame(500, $response->get_status(), $method.$path.' '.$field);
            }
            $record = TwoFactor::confirmed_for_user($user_id);
            $this->assertSame(0, (int) $record->last_used_step);
            $this->assertSame(2, TwoFactor::remaining_recovery_codes($record));
        }
        foreach (['disable_failed', 'recovery_codes_failed', 'challenge_failed'] as $action) {
            $this->assertSame(0, AuditLog::count(['action' => 'two_factor.'.$action]));
        }
    }

    public static function failing_queries(): array
    {
        $table = TwoFactor::table();
        $verify = ['POST', '/verify'];
        $replace = ['POST', '/recovery-codes'];
        $disable = ['DELETE', ''];

        return [
            'read' => ["SELECT * FROM {$table} ", [$verify, $replace, $disable]],
            'count' => ['SET attempts', [$verify, $replace, $disable]],
            'recovery codes' => ['SET `recovery_codes`', [$verify, $replace], ['recovery_code']],
            'time step' => ['SET last_used_step', [$verify], ['code']],
            'removal' => ["DELETE FROM `{$table}`", [$disable]],
        ];
    }

    public function test_a_setup_that_is_not_saved_is_not_reported_as_enabled(): void
    {
        [$user_id, $token] = $this->authed_user();
        $insert = 'INSERT INTO `'.TwoFactor::table().'`';
        $setup = $this->while_failing($insert, static fn () => Admin_Two_Factor::apply('setup', $user_id, []));
        $this->assertSame(['ok' => false, 'error' => 'failed'], $setup);

        $secret = $this->service()->generate_secret();
        TwoFactor::create(['user_id' => $user_id, 'secret' => $secret, 'recovery_codes' => []]);
        $code = $this->service()->generate_totp($secret, (int) floor(time() / 30));
        $rest = fn (): int => $this->server->dispatch(
            $this->request('POST', '/escalated/v1/admin/two-factor/confirm', $token, ['code' => $code])
        )->get_status();
        $this->assertSame(500, $this->while_failing('SET `confirmed_at`', $rest));
        $confirm = $this->while_failing('SET `confirmed_at`', static fn () => Admin_Two_Factor::apply('confirm', $user_id, ['code' => $code]));
        $this->assertSame(['ok' => false, 'error' => 'failed'], $confirm);
        $this->assertNotNull(TwoFactor::pending_for_user($user_id));
        $this->assertSame(0, AuditLog::count(['action' => 'two_factor.enabled']));

        // The code was not used up, and is now.
        $this->assertSame(200, $rest());
        $this->assertFalse($this->service()->verify_and_consume(TwoFactor::confirmed_for_user($user_id), $code));
    }

    /** @dataProvider unreadable_secrets */
    public function test_an_unreadable_secret_is_an_error_and_recovery_codes_still_work(callable $break): void
    {
        $code = '123456';
        $recovery = 'AAAA1111-BBBB2222';
        $rest = fn (string $method, string $path) => fn (int $user_id, string $token, array $body): bool|string => match ($this->server->dispatch(
            $this->request($method, '/escalated/v1/admin/two-factor'.$path, $token, $path === '/verify' ? ['code' => reset($body)] : $body)
        )->get_status()) {
            200 => true,
            500 => 'failed',
            default => 'other',
        };
        $paths = [
            'verify' => $rest('POST', '/verify'),
            'recovery-codes' => $rest('POST', '/recovery-codes'),
            'DELETE' => $rest('DELETE', ''),
            'challenge' => static function (int $user_id, string $token, array $body): bool|string {
                parse_str((string) wp_parse_url(Admin_Two_Factor::verify($user_id, $body), PHP_URL_QUERY), $query);

                return $query['error'] ?? true;
            },
            'disable' => static function (int $user_id, string $token, array $body): bool|string {
                $result = Admin_Two_Factor::apply('disable', $user_id, $body);

                return $result['error'] ?? true;
            },
        ];
        foreach ($paths as $name => $path) {
            [$user_id, $token] = $this->enrolled_user();
            $break($user_id);
            $this->assertSame('failed', $path($user_id, $token, ['code' => $code]), $name);
            $this->assertNotNull(TwoFactor::confirmed_for_user($user_id));
            $this->assertTrue($path($user_id, $token, ['recovery_code' => $recovery]), $name);
        }

        // A setup from before cannot be confirmed; a new one can.
        [$user_id, $token] = $this->authed_user();
        TwoFactor::create(['user_id' => $user_id, 'secret' => $this->service()->generate_secret(), 'recovery_codes' => []]);
        $break($user_id);
        $this->assertSame('failed', $rest('POST', '/confirm')($user_id, $token, ['code' => $code]));
        $this->assertSame('failed', Admin_Two_Factor::apply('confirm', $user_id, ['code' => $code])['error']);
        $this->assertNotNull(TwoFactor::pending_for_user($user_id));
        $this->assertTrue(Admin_Two_Factor::apply('setup', $user_id, [])['ok']);
        $secret = TwoFactor::secret_of(TwoFactor::pending_for_user($user_id));
        $this->assertTrue($rest('POST', '/confirm')($user_id, $token, ['code' => $this->service()->generate_totp($secret, (int) floor(time() / 30))]));
    }

    public static function unreadable_secrets(): array
    {
        $store = static fn (string $secret) => static function (int $user_id) use ($secret): void {
            global $wpdb;
            $wpdb->update(TwoFactor::table(), ['secret' => $secret], ['user_id' => $user_id]);
        };

        return [
            'encrypted with other salts' => [static function (int $user_id) use ($store): void {
                $other = static fn (string $salt): string => $salt.'other';
                add_filter('salt', $other);
                $sealed = TwoFactor::encrypt('SECRETSECRETSECR');
                remove_filter('salt', $other);
                $store($sealed)($user_id);
            }],
            // Other salts can also give a readable, wrong text.
            'not a secret' => [static fn (int $user_id) => $store(TwoFactor::encrypt("\x00\xff not base32 \x01"))($user_id)],
        ];
    }

    public function test_disabling_is_audited_once_and_only_when_an_enrolment_was_removed(): void
    {
        $audited = static fn (): int => AuditLog::count(['action' => 'two_factor.disabled']);
        $disables = [
            fn (int $user_id, string $token) => $this->assertSame(200, $this->server->dispatch(
                $this->request('DELETE', '/escalated/v1/admin/two-factor', $token, ['recovery_code' => 'AAAA1111-BBBB2222'])
            )->get_status()),
            fn (int $user_id) => $this->assertTrue(Admin_Two_Factor::apply('disable', $user_id, ['recovery_code' => 'AAAA1111-BBBB2222'])['ok']),
        ];
        foreach ($disables as $i => $disable) {
            // Another request removes it first.
            [$user_id, $token] = $this->enrolled_user();
            $this->before_the_change(static fn () => TwoFactor::delete_for_user($user_id));
            $disable($user_id, $token);
            $this->assertSame($i, $audited());

            // Removed here, and then there is nothing left to remove.
            [$user_id, $token] = $this->enrolled_user();
            $disable($user_id, $token);
            $disable($user_id, $token);
            $this->assertSame($i + 1, $audited());
        }
    }

    /** The queries that save a change. */
    private const CHANGE = '/^(DELETE FROM|UPDATE) `\w*two_factors`/';

    /** Run another request once, just before the change is saved. */
    private function before_the_change(callable $other, string $before = self::CHANGE): void
    {
        $done = false;
        add_filter('query', static function ($query) use (&$done, $other, $before) {
            if (! $done && preg_match($before, $query)) {
                $done = true;
                $other();
            }

            return $query;
        });
    }

    public function test_a_change_is_checked_again_when_the_enrolment_changed_after_it_was_read(): void
    {
        $changes = [
            static fn (int $user_id, array $input) => TwoFactorGate::disable($user_id, $input),
            static fn (int $user_id, array $input) => TwoFactorGate::replace_recovery_codes($user_id, $input, ['NEW']),
        ];
        foreach ($changes as $change) {
            // The same TOTP code passes the challenge first.
            [$user_id] = $this->enrolled_user();
            $record = TwoFactor::for_user($user_id);
            $code = $this->service()->generate_totp(TwoFactor::secret_of($record), (int) floor(time() / 30));
            $this->before_the_change(fn () => $this->assertTrue($this->service()->verify_and_consume($record, $code)));
            $this->assertSame('code', $change($user_id, ['code' => $code]));
            $this->assertSame(2, TwoFactor::remaining_recovery_codes(TwoFactor::confirmed_for_user($user_id)));

            // The same recovery code does.
            [$user_id] = $this->enrolled_user();
            $id = TwoFactor::for_user($user_id)->id;
            $this->before_the_change(fn () => $this->assertTrue(TwoFactor::consume_recovery_code($id, 'AAAA1111-BBBB2222')));
            $this->assertSame('recovery_code', $change($user_id, ['recovery_code' => 'AAAA1111-BBBB2222']));
            $this->assertSame(1, TwoFactor::remaining_recovery_codes(TwoFactor::confirmed_for_user($user_id)));

            // Another code was used: this one is still valid.
            [$user_id] = $this->enrolled_user();
            $id = TwoFactor::for_user($user_id)->id;
            $this->before_the_change(fn () => $this->assertTrue(TwoFactor::consume_recovery_code($id, 'CCCC3333-DDDD4444')));
            $this->assertNull($change($user_id, ['recovery_code' => 'AAAA1111-BBBB2222']));
        }

        // An unfinished setup is confirmed: it needs a code now.
        [$user_id] = $this->authed_user();
        $id = TwoFactor::create(['user_id' => $user_id, 'secret' => $this->service()->generate_secret(), 'recovery_codes' => []]);
        $this->before_the_change(static fn () => TwoFactor::confirm(TwoFactor::find($id), 0));
        $this->assertSame('code', TwoFactorGate::disable($user_id, []));
        $this->assertSame(1, (int) TwoFactor::confirmed_for_user($user_id)->attempts);

        // An enrolment is replaced by a new one before the attempt is
        // counted: the new one stays and has no attempt.
        [$user_id] = $this->enrolled_user();
        $new = null;
        $this->before_the_change(static function () use ($user_id, &$new): void {
            TwoFactor::delete_for_user($user_id);
            $new = TwoFactor::create(['user_id' => $user_id, 'secret' => 'SECRETSECRETSECR', 'recovery_codes' => ['AAAA1111-BBBB2222']]);
            TwoFactor::confirm(TwoFactor::find($new), 0);
        }, '/^UPDATE '.TwoFactor::table().'\s+SET attempts/');
        $this->assertSame('failed', TwoFactorGate::disable($user_id, ['recovery_code' => 'AAAA1111-BBBB2222']));
        $this->assertSame((int) $new, (int) TwoFactor::confirmed_for_user($user_id)?->id);
        $this->assertSame(0, (int) TwoFactor::for_user($user_id)->attempts);

        // So does a new setup that replaced one before the removal.
        [$user_id] = $this->authed_user();
        $setup = ['user_id' => $user_id, 'secret' => $this->service()->generate_secret(), 'recovery_codes' => []];
        $new = TwoFactor::create($setup);
        $this->before_the_change(static function () use ($setup, &$new): void {
            TwoFactor::delete($new);
            $new = TwoFactor::create($setup);
        });
        $this->assertSame('failed', TwoFactorGate::disable($user_id, []));
        $this->assertSame((int) $new, (int) TwoFactor::for_user($user_id)?->id);
        // So does one saved over it, in the same row.
        $this->before_the_change(fn () => $this->assertTrue(TwoFactor::set_up($user_id, 'SECRETSECRETSECR', ['NEW'])));
        $this->assertSame('failed', TwoFactorGate::disable($user_id, []));
        $record = TwoFactor::pending_for_user($user_id);
        $this->assertSame((int) $new, (int) $record?->id);
        $this->assertSame('SECRETSECRETSECR', TwoFactor::secret_of($record));
        // Or it is removed.
        $this->before_the_change(static fn () => TwoFactor::delete($new));
        $this->assertNull(TwoFactorGate::disable($user_id, []));
        $this->assertNull(TwoFactor::for_user($user_id));
    }

    public function test_new_recovery_codes_are_only_for_the_enrolment_that_was_read(): void
    {
        $replace = fn (string $token): array => (array) $this->server->dispatch($this->request(
            'POST', '/escalated/v1/admin/two-factor/recovery-codes', $token, ['recovery_code' => 'AAAA1111-BBBB2222']
        ))->get_data();

        // The enrolment is replaced by a new one right after it is read.
        [$user_id, $token] = $this->enrolled_user();
        $queries = 0;
        add_filter('query', static function ($query) use (&$queries, $user_id) {
            if (str_contains($query, TwoFactor::table()) && ++$queries === 2) {
                TwoFactor::delete_for_user($user_id);
                TwoFactor::confirm(TwoFactor::find(TwoFactor::create(['user_id' => $user_id, 'secret' => 'SECRETSECRETSECR', 'recovery_codes' => ['NEW']])), 0);
            }

            return $query;
        });
        $this->assertSame('escalated_two_factor_recovery_codes_failed', $replace($token)['code']);
        $record = TwoFactor::confirmed_for_user($user_id);
        $this->assertSame(0, (int) $record->attempts);
        $this->assertNotNull(TwoFactor::recovery_hashes_without($record, 'NEW'));

        // Without a confirmed enrolment there is nothing to replace.
        [$user_id, $token] = $this->authed_user();
        $this->assertSame('escalated_two_factor_not_enabled', $replace($token)['code']);
        TwoFactor::create(['user_id' => $user_id, 'secret' => 'SECRETSECRETSECR', 'recovery_codes' => ['AAAA1111-BBBB2222']]);
        $this->assertSame('escalated_two_factor_not_enabled', $replace($token)['code']);
        $record = TwoFactor::pending_for_user($user_id);
        $this->assertSame(0, (int) $record->attempts);
        $this->assertNotNull(TwoFactor::recovery_hashes_without($record, 'AAAA1111-BBBB2222'));
    }

    public function test_a_second_confirmation_changes_nothing(): void
    {
        $slice = (int) floor(time() / 30);
        // The other request uses the same code, or a later one.
        foreach ([$slice, $slice + 1] as $i => $other) {
            [$user_id, $token] = $this->authed_user();
            $secret = $this->service()->generate_secret();
            $confirm = fn (int $step): WP_REST_Response => $this->server->dispatch($this->request(
                'POST', '/escalated/v1/admin/two-factor/confirm', $token, ['code' => $this->service()->generate_totp($secret, $step)]
            ));
            $second = [
                fn () => $this->assertSame('escalated_no_pending_setup', $confirm($slice)->get_data()['code']),
                fn () => $this->assertSame('no_pending', Admin_Two_Factor::apply('confirm', $user_id, ['code' => $this->service()->generate_totp($secret, $slice)])['error']),
            ];
            foreach ($second as $j => $run) {
                TwoFactor::delete_for_user($user_id);
                TwoFactor::create(['user_id' => $user_id, 'secret' => $secret, 'recovery_codes' => []]);
                // It confirms first, and then a wrong code is tried.
                $this->before_the_change(function () use ($confirm, $other, $user_id): void {
                    $this->assertSame(200, $confirm($other)->get_status());
                    $this->assertSame('code', TwoFactorGate::disable($user_id, ['code' => 'abcdef']));
                }, '/SET `confirmed_at`/');
                $run();

                // Both confirmations and the wrong code are counted.
                $record = TwoFactor::confirmed_for_user($user_id);
                $this->assertSame(3, (int) $record->attempts);
                $this->assertSame($other, (int) $record->last_used_step);
                $this->assertSame(2 * $i + $j + 1, AuditLog::count(['action' => 'two_factor.enabled']));
            }
        }
    }

    public function test_replacing_the_recovery_codes_uses_up_the_code(): void
    {
        [$user_id] = $this->enrolled_user();
        $secret = TwoFactor::secret_of(TwoFactor::for_user($user_id));
        $input = ['code' => $this->service()->generate_totp($secret, (int) floor(time() / 30))];

        $this->assertNull(TwoFactorGate::replace_recovery_codes($user_id, $input, ['NEW']));
        $this->assertSame('code', TwoFactorGate::disable($user_id, $input));
    }

    public function test_disable_removes_an_unfinished_setup_without_a_code(): void
    {
        [$user_id, $token] = $this->authed_user();
        $this->server->dispatch($this->request('POST', '/escalated/v1/admin/two-factor/setup', $token));
        $this->assertNotNull(TwoFactor::pending_for_user($user_id));

        $response = $this->server->dispatch($this->request('DELETE', '/escalated/v1/admin/two-factor', $token));

        $this->assertSame(200, $response->get_status());
        $this->assertNull(TwoFactor::for_user($user_id));
    }

    /** A code the verifier rejects now, and still in the next time step. */
    private function wrong_code(string $secret): string
    {
        $slice = (int) floor(time() / 30);
        $accepted = array_map(fn (int $step): string => $this->service()->generate_totp($secret, $step), range($slice - 1, $slice + 2));
        for ($i = 0; in_array(sprintf('%06d', $i), $accepted, true); $i++);

        return sprintf('%06d', $i);
    }

    public function test_confirm_rejects_wrong_code(): void
    {
        [, $token] = $this->authed_user();

        $setup = $this->server->dispatch(
            $this->request('POST', '/escalated/v1/admin/two-factor/setup', $token)
        );
        $secret = $setup->get_data()['secret'];

        $wrong = $this->wrong_code($secret);
        $confirm = $this->server->dispatch(
            $this->request('POST', '/escalated/v1/admin/two-factor/confirm', $token, ['code' => $wrong])
        );

        $this->assertSame(422, $confirm->get_status());

        // Still not enabled.
        $status = $this->server->dispatch(
            $this->request('GET', '/escalated/v1/admin/two-factor', $token)
        )->get_data();
        $this->assertFalse($status['enabled']);
    }

    public function test_verify_before_enabled_returns_error(): void
    {
        [, $token] = $this->authed_user();

        $verify = $this->server->dispatch(
            $this->request('POST', '/escalated/v1/admin/two-factor/verify', $token, ['code' => '123456'])
        );

        $this->assertSame(422, $verify->get_status());
    }

    public function test_confirm_does_not_take_the_code_from_the_url(): void
    {
        [$user_id, $token] = $this->authed_user();
        $setup = $this->server->dispatch($this->request('POST', '/escalated/v1/admin/two-factor/setup', $token));
        $code = $this->service()->generate_totp($setup->get_data()['secret'], (int) floor(time() / 30));
        $request = $this->request('POST', '/escalated/v1/admin/two-factor/confirm', $token);
        $request->set_query_params(['code' => $code]);

        $this->assertSame(422, $this->server->dispatch($request)->get_status());
        $this->assertNotNull(TwoFactor::pending_for_user($user_id));
    }

    public function test_verify_does_not_take_the_code_from_the_url(): void
    {
        [$user_id, $token] = $this->enrolled_user();
        $verify = function (string $query, ?string $body) use ($token): int {
            $request = $this->request('POST', '/escalated/v1/admin/two-factor/verify', $token, $body === null ? [] : ['code' => $body]);
            $request->set_query_params(['code' => $query]);

            return $this->server->dispatch($request)->get_status();
        };

        $this->assertSame(422, $verify('AAAA1111-BBBB2222', null));
        $this->assertSame(422, $verify('AAAA1111-BBBB2222', 'EEEE5555-FFFF6666'));
        $this->assertSame(2, TwoFactor::remaining_recovery_codes(TwoFactor::confirmed_for_user($user_id)));
        $this->assertSame(200, $verify('abcdef', 'AAAA1111-BBBB2222'));

        // A form body works as before.
        $form = $this->request('POST', '/escalated/v1/admin/two-factor/verify', $token);
        $form->set_body_params(['code' => 'CCCC3333-DDDD4444']);
        $this->assertSame(200, $this->server->dispatch($form)->get_status());
    }

    public function test_confirming_a_setup_has_the_same_limit_and_setting_up_again_keeps_the_count(): void
    {
        $limit = 'Too many attempts. Wait a minute and try again.';
        $rest = function (string $token, string $code): string {
            $response = $this->server->dispatch($this->request('POST', '/escalated/v1/admin/two-factor/confirm', $token, ['code' => $code]));

            return $response->get_status().' '.($response->get_data()['message'] ?? '');
        };
        $code = function (int $user_id): string {
            return $this->service()->generate_totp(TwoFactor::secret_of(TwoFactor::pending_for_user($user_id)), (int) floor(time() / 30));
        };
        $again = [
            'set up again' => static fn (int $user_id) => null,
            'cancelled first' => fn (int $user_id) => $this->assertTrue(Admin_Two_Factor::apply('disable', $user_id, [])['ok']),
        ];
        foreach ($again as $name => $before) {
            [$user_id, $token] = $this->authed_user();
            for ($i = 0; $i < TwoFactorGate::ATTEMPTS_PER_MINUTE; $i++) {
                $before($user_id);
                $this->assertTrue(Admin_Two_Factor::apply('setup', $user_id, [])['ok'], $name);
                $wrong = $this->wrong_code(TwoFactor::secret_of(TwoFactor::pending_for_user($user_id)));
                $this->assertSame($i % 2 === 0
                    ? '422 Invalid verification code.'
                    : 'code', $i % 2 === 0 ? $rest($token, $wrong) : Admin_Two_Factor::apply('confirm', $user_id, ['code' => $wrong])['error'], $name);
            }
            $before($user_id);
            $this->assertSame(201, $this->server->dispatch($this->request('POST', '/escalated/v1/admin/two-factor/setup', $token))->get_status());
            $this->assertSame('429 '.$limit, $rest($token, $code($user_id)), $name);
            $this->assertSame('throttled', Admin_Two_Factor::apply('confirm', $user_id, ['code' => $code($user_id)])['error'], $name);
            $this->assertNotNull(TwoFactor::pending_for_user($user_id));

            // A minute later it works, and that attempt counts too.
            global $wpdb;
            $wpdb->update(TwoFactor::table(), ['attempts_reset_at' => time()], ['user_id' => $user_id]);
            $this->assertSame('200 Two-factor authentication enabled.', $rest($token, $code($user_id)), $name);
            $this->assertSame(1, (int) TwoFactor::for_user($user_id)->attempts);
        }
    }

    public function test_a_setup_does_not_replace_an_enrolment_confirmed_meanwhile(): void
    {
        [$user_id] = $this->enrolled_user();
        $before = TwoFactor::for_user($user_id);

        $this->assertFalse(TwoFactor::set_up($user_id, 'SECRETSECRETSECR', ['NEW']));
        $this->assertEquals($before, TwoFactor::for_user($user_id));
    }

    public function test_every_screen_says_to_wait_when_the_limit_is_reached(): void
    {
        $wait = 'Too many attempts. Wait a minute and try again.';
        [$user_id, $token] = $this->enrolled_user();
        for ($i = 0; $i < TwoFactorGate::ATTEMPTS_PER_MINUTE; $i++) {
            TwoFactorGate::allow_attempt(TwoFactor::for_user($user_id));
        }
        foreach ([['POST', '/verify'], ['POST', '/recovery-codes'], ['DELETE', '']] as [$method, $path]) {
            $response = $this->server->dispatch($this->request($method, '/escalated/v1/admin/two-factor'.$path, $token, ['code' => '123456']));
            $this->assertSame([429, $wait], [$response->get_status(), $response->get_data()['message']]);
        }

        wp_set_current_user($user_id);
        $_GET = ['error' => 'throttled'];
        foreach (['render', 'render_challenge'] as $screen) {
            ob_start();
            (new Admin_Two_Factor)->$screen();
            $this->assertStringContainsString($wait, (string) ob_get_clean(), $screen);
        }
        $_GET = [];
    }

    public function test_regenerate_recovery_codes_replaces_old_set(): void
    {
        [$user_id, $token] = $this->authed_user();

        // Enable directly through the model for a focused test.
        $secret = $this->service()->generate_secret();
        $id = TwoFactor::create([
            'user_id' => $user_id,
            'secret' => $secret,
            'recovery_codes' => ['OLDOLDOL-DOLDOLDO'],
        ]);
        TwoFactor::confirm(TwoFactor::find($id), 0);

        $route = '/escalated/v1/admin/two-factor/recovery-codes';
        foreach ([
            [[], 'escalated_invalid_code'],
            [['code' => 'abcdef'], 'escalated_invalid_code'],
            [['recovery_code' => 'CCCC3333-DDDD4444'], 'escalated_invalid_recovery_code'],
        ] as [$body, $error]) {
            $response = $this->server->dispatch($this->request('POST', $route, $token, $body));
            $this->assertSame(422, $response->get_status());
            $this->assertSame($error, $response->get_data()['code']);
        }
        $this->assertSame(1, TwoFactor::remaining_recovery_codes(TwoFactor::find($id)));

        $code = $this->service()->generate_totp($secret, (int) floor(time() / 30));
        $response = $this->server->dispatch($this->request('POST', $route, $token, ['code' => $code]));

        $this->assertSame(200, $response->get_status());
        $new_codes = $response->get_data()['recovery_codes'];
        $this->assertCount(8, $new_codes);

        // The old code no longer works; a new one does.
        $this->assertFalse(TwoFactor::consume_recovery_code($id, 'OLDOLDOL-DOLDOLDO'));
        $this->assertTrue(TwoFactor::consume_recovery_code($id, $new_codes[0]));
    }

    public function test_setup_blocked_when_already_enabled(): void
    {
        [$user_id, $token] = $this->authed_user();

        $id = TwoFactor::create([
            'user_id' => $user_id,
            'secret' => $this->service()->generate_secret(),
            'recovery_codes' => ['AAAA1111-BBBB2222'],
        ]);
        TwoFactor::confirm(TwoFactor::find($id), 0);

        $response = $this->server->dispatch(
            $this->request('POST', '/escalated/v1/admin/two-factor/setup', $token)
        );

        $this->assertSame(409, $response->get_status());
    }
}
