<?php

use Escalated\Models\ApiToken;
use Escalated\Support\BrowserExtensions;

require_once __DIR__.'/Support/Mcp_Test_Case.php';

class Test_Browser_Extensions extends Mcp_Test_Case
{
    private const ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const URI = 'https://'.self::ID.'.chromiumapp.org/';

    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

    private function request(string $route, array $body = [], string $token = ''): WP_REST_Response
    {
        $request = new WP_REST_Request($route === 'meta' ? 'GET' : 'POST', '/escalated/v1/'.$route);
        if ($token !== '') {
            $request->set_header('Authorization', 'Bearer '.$token);
        }
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode($body));

        return $this->server->dispatch($request);
    }

    private function params(): array
    {
        return ['redirect_uri' => self::URI, 'state' => 'example', 'code_challenge_method' => 'S256',
            'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', 'client_name' => str_repeat('x', 70)];
    }

    private function approve(): string
    {
        wp_set_current_user($this->agent);
        $result = BrowserExtensions::decision($this->params() + ['decision' => 'approve', '_wpnonce' => wp_create_nonce('escalated_extension')]);
        $this->assertSame(302, $result['status']);
        $this->assertStringStartsWith(self::URI.'?code=', $result['redirect']);
        parse_str(wp_parse_url($result['redirect'], PHP_URL_QUERY), $query);
        $this->assertSame('example', $query['state']);

        return $query['code'];
    }

    private function exchange(string $code, ?string $verifier = self::VERIFIER): WP_REST_Response
    {
        return $this->request('auth/exchange', ['code' => $code, 'code_verifier' => $verifier, 'redirect_uri' => self::URI]);
    }

    public function test_public_discovery_does_not_expose_the_version_to_unknown_tokens(): void
    {
        $response = $this->request('meta', [], 'unknown');
        $this->assertSame(200, $response->get_status());
        $this->assertSame('wordpress', $response->get_data()['backend']);
        $this->assertSame('Authorization', $response->get_headers()['Vary']);
        $this->assertSame('no-store', $response->get_headers()['Cache-Control']);
        $this->assertArrayNotHasKey('backend_version', $response->get_data());
        $this->assertContains('auth.exchange', $response->get_data()['features']);
    }

    public function test_only_staff_can_approve_and_a_nonce_and_exact_callback_are_required(): void
    {
        wp_set_current_user($this->agent);
        foreach (["\n", '?other', 'extra'] as $suffix) {
            $bad = BrowserExtensions::decision(['redirect_uri' => self::URI.$suffix] + $this->params());
            $this->assertSame(400, $bad['status']);
            $this->assertArrayNotHasKey('redirect', $bad);
        }
        $this->assertSame(403, BrowserExtensions::decision($this->params() + ['decision' => 'approve'])['status']);
        $denied = BrowserExtensions::decision($this->params() + ['decision' => 'deny', '_wpnonce' => wp_create_nonce('escalated_extension')]);
        $this->assertSame(self::URI.'?error=access_denied&state=example', $denied['redirect']);
        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
        $this->assertSame(403, BrowserExtensions::decision($this->params() + ['decision' => 'approve', '_wpnonce' => wp_create_nonce('escalated_extension')])['status']);
    }

    public function test_exchange_once_and_revoke_on_replay(): void
    {
        $code = $this->approve();
        $this->assertSame(422, $this->exchange($code, null)->get_status());
        $response = $this->exchange($code);
        $this->assertSame(200, $response->get_status());
        $token = $response->get_data()['token'];
        $row = ApiToken::find_by_token($token);
        $this->assertSame('browser_extension', $row->kind);
        $this->assertSame(self::ID, $row->extension_id);
        $this->assertSame('Browser extension ('.str_repeat('x', 64).')', $row->name);
        $this->assertSame(hash('sha256', $token), $row->token);
        $this->assertSame(400, $this->exchange($code)->get_status());
        $this->assertNull(ApiToken::find_by_token($token));
    }

    public function test_bad_verifier_consumes_the_code_and_tokens_can_revoke_themselves(): void
    {
        $code = $this->approve();
        $this->assertSame(400, $this->exchange($code, str_repeat('a', 43))->get_status());
        $this->assertSame(400, $this->exchange($code)->get_status());
        $response = $this->exchange($this->approve());
        $this->assertSame(200, $response->get_status());
        $token = $response->get_data()['token'];
        $this->assertSame(ESCALATED_VERSION, $this->request('meta', [], $token)->get_data()['backend_version']);
        $this->assertSame(204, $this->request('auth/revoke', [], $token)->get_status());
        $this->assertSame(401, $this->request('auth/revoke', [], $token)->get_status());
    }
}
