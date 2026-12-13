<?php

/**
 * Escalated > AI assist for admins (docs/ai-assist.md): settings,
 * connections, test, model list and the usage log, over the REST routes and
 * the wp-admin form. A port of escalated-laravel's AdminAiAssistSettingsTest.
 * Provider calls are answered by a pre_http_request fake.
 */

use Escalated\Admin\Admin_Ai_Assist;
use Escalated\Escalated;
use Escalated\Models\AiConnection;
use Escalated\Models\AiRequest;
use Escalated\Models\Setting;
use Escalated\Services\Ai\AiSettings;

class Test_Ai_Assist_Admin extends WP_UnitTestCase
{
    public const KEY = 'sk-admin-test-1234567890abcdef';

    private WP_REST_Server $server;

    private int $admin;

    /** @var list<array{url: string, args: array}> */
    private array $sent = [];

    /** @var array<string, array> url prefix => answer */
    private array $routes = [];

    public function set_up(): void
    {
        parent::set_up();
        \Escalated\Activator::activate();
        Escalated::db()->query('DELETE FROM '.AiConnection::table());
        Escalated::db()->query('DELETE FROM '.AiRequest::table());
        foreach (array_keys(AiSettings::KEYS) as $key) {
            Setting::delete($key);
        }
        $this->admin = self::factory()->user->create(['role' => 'administrator']);

        global $wp_rest_server;
        $this->server = $wp_rest_server = new WP_REST_Server;
        do_action('rest_api_init');

        add_filter('pre_http_request', [$this, 'fake_http'], 10, 3);
    }

    public function tear_down(): void
    {
        remove_filter('pre_http_request', [$this, 'fake_http'], 10);
        remove_all_filters('escalated_ai_config');
        global $wp_rest_server;
        $wp_rest_server = null;
        wp_set_current_user(0);
        parent::tear_down();
    }

    public function fake_http($preempt, $args, $url)
    {
        $this->sent[] = ['url' => $url, 'args' => $args];
        foreach ($this->routes as $prefix => $answer) {
            if ($prefix === '*' || str_starts_with($url, $prefix)) {
                return $answer;
            }
        }

        return self::json(500, ['error' => ['message' => 'unexpected request']]);
    }

    private static function json(int $status, $body): array
    {
        return [
            'headers' => [],
            'body' => is_string($body) ? $body : wp_json_encode($body),
            'response' => ['code' => $status, 'message' => ''],
            'cookies' => [],
            'filename' => null,
        ];
    }

    private function connection(array $attributes = []): AiConnection
    {
        $connection = new AiConnection;
        $connection->name = $attributes['name'] ?? 'OpenAI';
        $connection->driver = $attributes['driver'] ?? 'openai_compatible';
        $connection->base_url = $attributes['base_url'] ?? 'https://api.openai.com/v1';
        $connection->model = $attributes['model'] ?? 'gpt-test';
        $connection->is_active = $attributes['is_active'] ?? true;
        $connection->api_key = $attributes['api_key'] ?? self::KEY;
        $connection->save();

        return $connection;
    }

    private function call(string $method, string $route, array $body = [], ?int $user = null): WP_REST_Response
    {
        wp_set_current_user($user ?? $this->admin);
        $request = new WP_REST_Request($method, '/escalated/v1/admin/settings/ai'.$route);
        if ($body !== []) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body(wp_json_encode($body));
        }

        return rest_ensure_response($this->server->dispatch($request));
    }

    private function raw_key(int $id): ?string
    {
        return Escalated::db()->get_var(Escalated::db()->prepare('SELECT api_key FROM '.AiConnection::table().' WHERE id = %d', $id));
    }

    private function connections(): array
    {
        return AiConnection::all();
    }

    public function test_the_page_data_has_every_setting_at_its_default_and_no_key(): void
    {
        $connection = $this->connection();

        $response = $this->call('GET', '');
        $this->assertSame(200, $response->get_status());
        $data = $response->get_data();

        $this->assertSame([
            'ai_enabled' => false,
            'ai_default_connection_id' => null,
            'ai_feature_suggest_reply' => true,
            'ai_feature_summarize' => true,
            'ai_feature_rewrite' => true,
            'ai_instructions' => '',
            'ai_include_internal_notes' => false,
            'ai_include_customer_email' => false,
            'ai_knowledge_base' => true,
            'ai_max_output_tokens' => 800,
            'ai_temperature' => 0.3,
            'ai_requests_per_minute' => 10,
            'ai_log_content' => false,
        ], $data['settings']);
        $this->assertSame([[
            'id' => $connection->id,
            'name' => 'OpenAI',
            'driver' => 'openai_compatible',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-test',
            'is_active' => true,
            'api_key_set' => true,
        ]], $data['connections']);
        $this->assertSame(['openai_compatible', 'anthropic'], $data['drivers']);
        $this->assertSame([], $data['usage']);

        $json = wp_json_encode($data);
        $this->assertStringNotContainsString(self::KEY, $json);
        $this->assertStringNotContainsString((string) $this->raw_key($connection->id), $json);
    }

    public function test_the_wp_admin_screen_renders_without_the_key(): void
    {
        $this->connection();
        wp_set_current_user($this->admin);

        ob_start();
        (new Admin_Ai_Assist)->render();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('Turn on AI assist', $html);
        $this->assertStringContainsString('Test connection', $html);
        $this->assertStringContainsString('OpenAI', $html);
        $this->assertStringNotContainsString(self::KEY, $html);
    }

    public function test_reads_configuration_as_the_fallback_until_a_setting_is_saved(): void
    {
        add_filter('escalated_ai_config', static fn ($value, $key) => ['requests_per_minute' => 25, 'instructions' => 'From config'][$key] ?? $value, 10, 2);
        $settings = new AiSettings;

        $this->assertSame(25, $settings->get('ai_requests_per_minute'));
        $this->assertSame('From config', $settings->get('ai_instructions'));

        $settings->save(['ai_requests_per_minute' => 5]);
        $this->assertSame(5, $settings->get('ai_requests_per_minute'));
    }

    public function test_saves_settings(): void
    {
        $connection = $this->connection();

        $response = $this->call('POST', '', [
            'ai_enabled' => true,
            'ai_default_connection_id' => $connection->id,
            'ai_feature_suggest_reply' => true,
            'ai_feature_summarize' => false,
            'ai_feature_rewrite' => true,
            'ai_instructions' => 'Sign off as Support.',
            'ai_include_internal_notes' => true,
            'ai_include_customer_email' => false,
            'ai_knowledge_base' => false,
            'ai_max_output_tokens' => 1200,
            'ai_temperature' => 0.7,
            'ai_requests_per_minute' => 30,
            'ai_log_content' => true,
        ]);
        $this->assertSame(200, $response->get_status());

        $settings = (new AiSettings)->all();
        $this->assertTrue($settings['ai_enabled']);
        $this->assertSame($connection->id, $settings['ai_default_connection_id']);
        $this->assertFalse($settings['ai_feature_summarize']);
        $this->assertSame('Sign off as Support.', $settings['ai_instructions']);
        $this->assertTrue($settings['ai_include_internal_notes']);
        $this->assertFalse($settings['ai_knowledge_base']);
        $this->assertSame(1200, $settings['ai_max_output_tokens']);
        $this->assertSame(0.7, $settings['ai_temperature']);
        $this->assertSame(30, $settings['ai_requests_per_minute']);
        $this->assertTrue($settings['ai_log_content']);
    }

    public function test_the_wp_admin_form_saves_settings_and_connections(): void
    {
        wp_set_current_user($this->admin);
        $screen = new Admin_Ai_Assist;

        $result = $screen->process('store_connection', [
            'name' => 'Local', 'driver' => 'openai_compatible', 'base_url' => 'http://localhost:11434/v1',
            'api_key' => '', 'model' => 'llama3.2', 'is_active' => '1',
        ]);
        $this->assertSame([], $result['errors']);
        $this->assertCount(1, $this->connections());

        $result = $screen->process('save_settings', ['ai_enabled' => '1', 'ai_feature_rewrite' => '0', 'ai_temperature' => '0.5', 'unknown' => 'x']);
        $this->assertSame([], $result['errors']);
        $this->assertTrue((new AiSettings)->get('ai_enabled'));
        $this->assertFalse((new AiSettings)->get('ai_feature_rewrite'));
        $this->assertSame(0.5, (new AiSettings)->get('ai_temperature'));
        $this->assertNull(Setting::get('unknown'));

        $result = $screen->process('save_settings', ['ai_requests_per_minute' => '0']);
        $this->assertArrayHasKey('ai_requests_per_minute', $result['errors']);
    }

    public function test_refuses_to_turn_on_without_an_active_connection_or_with_an_unknown_default(): void
    {
        $response = $this->call('POST', '', ['ai_enabled' => true]);
        $this->assertSame(422, $response->get_status());
        $this->assertArrayHasKey('ai_enabled', $response->get_data()['errors']);
        $this->assertNull(Setting::get('ai_enabled'));

        $response = $this->call('POST', '', ['ai_default_connection_id' => 999]);
        $this->assertArrayHasKey('ai_default_connection_id', $response->get_data()['errors']);

        $response = $this->call('POST', '', ['ai_temperature' => 5, 'ai_requests_per_minute' => 0]);
        $this->assertArrayHasKey('ai_temperature', $response->get_data()['errors']);
        $this->assertArrayHasKey('ai_requests_per_minute', $response->get_data()['errors']);
    }

    public function test_adds_a_connection_with_the_key_encrypted_at_rest(): void
    {
        $response = $this->call('POST', '/connections', [
            'name' => 'OpenRouter',
            'driver' => 'openai_compatible',
            'base_url' => 'https://openrouter.ai/api/v1/',
            'api_key' => self::KEY,
            'model' => 'openai/gpt-test',
        ]);
        $this->assertSame(201, $response->get_status());
        $this->assertStringNotContainsString(self::KEY, wp_json_encode($response->get_data()));

        [$connection] = $this->connections();
        $this->assertSame('https://openrouter.ai/api/v1', $connection->base_url);
        $this->assertTrue($connection->is_active);
        $this->assertSame(self::KEY, $connection->api_key);
        $raw = (string) $this->raw_key($connection->id);
        $this->assertStringStartsWith('esb1:', $raw);
        $this->assertStringNotContainsString(self::KEY, $raw);
    }

    public function test_adds_a_local_connection_without_a_key(): void
    {
        $this->assertSame(201, $this->call('POST', '/connections', [
            'name' => 'Ollama', 'driver' => 'openai_compatible', 'base_url' => 'http://localhost:11434/v1', 'model' => 'llama3.2',
        ])->get_status());

        $this->assertFalse($this->connections()[0]->has_api_key());
        $this->assertNull($this->raw_key($this->connections()[0]->id));
    }

    public function test_validates_connections(): void
    {
        $response = $this->call('POST', '/connections', [
            'name' => '', 'driver' => 'gemini_native', 'base_url' => 'ftp://example.com', 'model' => '',
        ]);
        $this->assertSame(422, $response->get_status());
        foreach (['name', 'driver', 'base_url', 'model'] as $field) {
            $this->assertArrayHasKey($field, $response->get_data()['errors']);
        }
        $this->assertSame([], $this->connections());
    }

    public function test_keeps_the_stored_key_when_blank_or_masked_and_replaces_or_clears_it_on_request(): void
    {
        $connection = $this->connection();
        $fields = ['name' => 'Renamed', 'driver' => 'openai_compatible', 'base_url' => 'https://api.openai.com/v1', 'model' => 'gpt-new', 'is_active' => true];

        $this->assertSame(200, $this->call('PUT', '/connections/'.$connection->id, $fields + ['api_key' => ''])->get_status());
        $fresh = AiConnection::find($connection->id);
        $this->assertSame('Renamed', $fresh->name);
        $this->assertSame('gpt-new', $fresh->model);
        $this->assertSame(self::KEY, $fresh->api_key);

        $this->call('PUT', '/connections/'.$connection->id, $fields + ['api_key' => '********']);
        $this->assertSame(self::KEY, AiConnection::find($connection->id)->api_key);

        $this->call('PUT', '/connections/'.$connection->id, $fields + ['api_key' => 'sk-new-key']);
        $this->assertSame('sk-new-key', AiConnection::find($connection->id)->api_key);

        $this->call('PUT', '/connections/'.$connection->id, $fields + ['clear_api_key' => true]);
        $this->assertFalse(AiConnection::find($connection->id)->has_api_key());
    }

    public function test_deletes_a_connection_and_clears_it_as_the_default(): void
    {
        $connection = $this->connection();
        (new AiSettings)->save(['ai_default_connection_id' => $connection->id]);

        $this->assertSame(200, $this->call('DELETE', '/connections/'.$connection->id)->get_status());

        $this->assertSame([], $this->connections());
        $this->assertNull((new AiSettings)->get('ai_default_connection_id'));
    }

    public function test_tests_a_saved_connection_with_a_one_line_prompt_and_never_returns_the_key(): void
    {
        $this->routes = ['*' => self::json(200, ['model' => 'gpt-test', 'choices' => [['message' => ['content' => 'OK']]]])];
        $connection = $this->connection();

        $response = $this->call('POST', '/test', ['connection_id' => $connection->id]);
        $this->assertSame(200, $response->get_status());
        $this->assertTrue($response->get_data()['ok']);
        $this->assertSame('gpt-test', $response->get_data()['model']);
        $this->assertStringNotContainsString(self::KEY, wp_json_encode($response->get_data()));

        $this->assertSame('Bearer '.self::KEY, $this->sent[0]['args']['headers']['Authorization']);
        $this->assertStringContainsString('OK', json_decode($this->sent[0]['args']['body'], true)['messages'][1]['content']);
        $this->assertSame(0, (int) Escalated::db()->get_var('SELECT COUNT(*) FROM '.AiRequest::table()));
    }

    public function test_tests_unsaved_form_values_using_the_saved_key_when_left_blank(): void
    {
        $this->routes = ['*' => self::json(200, ['content' => [['type' => 'text', 'text' => 'OK']]])];
        $connection = $this->connection(['name' => 'Anthropic', 'driver' => 'anthropic', 'base_url' => 'https://api.anthropic.com', 'model' => 'claude-old']);

        $response = $this->call('POST', '/test', [
            'connection_id' => $connection->id,
            'driver' => 'anthropic',
            'base_url' => 'https://api.anthropic.com/v1',
            'model' => 'claude-test',
            'api_key' => '',
        ]);
        $this->assertTrue($response->get_data()['ok']);

        $this->assertSame('https://api.anthropic.com/v1/messages', $this->sent[0]['url']);
        $this->assertSame(self::KEY, $this->sent[0]['args']['headers']['x-api-key']);
        $this->assertSame('claude-test', json_decode($this->sent[0]['args']['body'], true)['model']);
        $this->assertSame('claude-old', AiConnection::find($connection->id)->model);
    }

    public function test_reports_the_provider_error_from_a_test(): void
    {
        $this->routes = ['*' => self::json(404, ['error' => ['message' => 'The model `gpt-nope` does not exist']])];

        $response = $this->call('POST', '/test', [
            'driver' => 'openai_compatible', 'base_url' => 'https://api.openai.com/v1', 'model' => 'gpt-nope', 'api_key' => 'sk-x',
        ]);
        $this->assertSame(200, $response->get_status());
        $this->assertFalse($response->get_data()['ok']);
        $this->assertSame('The provider answered 404: The model `gpt-nope` does not exist', $response->get_data()['message']);
    }

    public function test_fetches_the_model_list_from_either_driver(): void
    {
        $this->routes = [
            'https://api.openai.com/v1/models' => self::json(200, ['data' => [['id' => 'gpt-b'], ['id' => 'gpt-a'], ['id' => 'gpt-a']]]),
            'https://api.anthropic.com/v1/models' => self::json(200, ['data' => [['id' => 'claude-z', 'type' => 'model'], ['id' => 'claude-a', 'type' => 'model']]]),
        ];
        $connection = $this->connection();

        $this->assertSame(['models' => ['gpt-a', 'gpt-b']], $this->call('POST', '/models', ['connection_id' => $connection->id])->get_data());
        $this->assertSame(['models' => ['claude-a', 'claude-z']], $this->call('POST', '/models', [
            'driver' => 'anthropic', 'base_url' => 'https://api.anthropic.com', 'api_key' => 'sk-ant-x',
        ])->get_data());

        $last = end($this->sent);
        $this->assertSame('GET', $last['args']['method']);
        $this->assertSame(8 * 1024 * 1024 + 1, $last['args']['limit_response_size'] ?? null);
        $this->assertStringStartsWith('https://api.anthropic.com/v1/models', $last['url']);
        $this->assertSame('sk-ant-x', $last['args']['headers']['x-api-key']);
        $this->assertSame('2023-06-01', $last['args']['headers']['anthropic-version']);
    }

    public function test_answers_422_when_the_model_list_cannot_be_fetched(): void
    {
        $this->routes = ['*' => self::json(502, '<html>Bad gateway</html>')];

        $response = $this->call('POST', '/models', ['driver' => 'openai_compatible', 'base_url' => 'https://example.test/v1']);
        $this->assertSame(422, $response->get_status());
        $this->assertSame('The provider answered 502.', $response->get_data()['message']);
    }

    public function test_lists_the_last_100_requests_without_their_content(): void
    {
        $connection = $this->connection();
        $agent = self::factory()->user->create(['role' => 'escalated_agent', 'display_name' => 'Agent Smith']);
        foreach (range(1, 101) as $n) {
            AiRequest::create([
                'user_id' => $agent, 'ai_connection_id' => $connection->id, 'feature' => 'summarize', 'model' => 'gpt-test',
                'input_tokens' => 10, 'output_tokens' => 5, 'duration_ms' => 400, 'status' => 'success',
                'prompt' => 'PROMPT TEXT', 'response' => 'RESPONSE TEXT',
            ]);
        }

        $response = $this->call('GET', '/usage');
        $this->assertSame(200, $response->get_status());
        $data = $response->get_data()['data'];
        $this->assertCount(100, $data);
        foreach (['agent' => 'Agent Smith', 'feature' => 'summarize', 'connection' => 'OpenAI', 'model' => 'gpt-test',
            'input_tokens' => 10, 'output_tokens' => 5, 'duration_ms' => 400, 'status' => 'success', 'error' => null] as $key => $value) {
            $this->assertSame($value, $data[0][$key], $key);
        }
        $json = wp_json_encode($response->get_data());
        $this->assertStringNotContainsString('PROMPT TEXT', $json);
        $this->assertStringNotContainsString('RESPONSE TEXT', $json);
    }

    public function test_keeps_agents_out_of_the_admin_ai_routes(): void
    {
        $agent = self::factory()->user->create(['role' => 'escalated_agent']);
        $connection = $this->connection();

        $this->assertSame(403, $this->call('GET', '', [], $agent)->get_status());
        $this->assertSame(403, $this->call('POST', '', ['ai_enabled' => true], $agent)->get_status());
        $this->assertSame(403, $this->call('POST', '/test', ['connection_id' => $connection->id], $agent)->get_status());
        $this->assertSame(403, $this->call('POST', '/models', ['connection_id' => $connection->id], $agent)->get_status());
        $this->assertSame(403, $this->call('GET', '/usage', [], $agent)->get_status());
        $this->assertSame(401, $this->call('GET', '', [], 0)->get_status());

        $this->assertSame([], $this->sent);
    }

    public function test_never_sends_a_saved_key_to_a_different_server_without_it_being_typed_again(): void
    {
        $connection = $this->connection();
        $fields = ['name' => 'OpenAI', 'driver' => 'openai_compatible', 'model' => 'gpt-test', 'is_active' => true];

        $response = $this->call('POST', '/test', ['connection_id' => $connection->id, 'base_url' => 'https://attacker.example/v1']);
        $this->assertSame(422, $response->get_status());
        $this->assertSame('Enter the API key again when you change the server it is sent to.', $response->get_data()['message']);

        $this->assertSame(422, $this->call('POST', '/models', ['connection_id' => $connection->id, 'base_url' => 'https://attacker.example/v1'])->get_status());
        $this->assertSame(422, $this->call('POST', '/models', ['connection_id' => $connection->id, 'base_url' => 'https://api.openai.com:8443/v1'])->get_status());
        $this->assertSame(422, $this->call('POST', '/models', ['connection_id' => $connection->id, 'base_url' => 'http://api.openai.com/v1'])->get_status());

        $response = $this->call('PUT', '/connections/'.$connection->id, $fields + ['base_url' => 'https://attacker.example/v1']);
        $this->assertSame(422, $response->get_status());
        $this->assertArrayHasKey('api_key', $response->get_data()['errors']);
        $this->assertSame('https://api.openai.com/v1', AiConnection::find($connection->id)->base_url);

        $this->assertSame([], $this->sent);

        // A new path on the same server keeps the key, and so does a new key on a new server.
        $this->assertSame(200, $this->call('PUT', '/connections/'.$connection->id, $fields + ['base_url' => 'https://api.openai.com/v2'])->get_status());
        $this->assertSame(self::KEY, AiConnection::find($connection->id)->api_key);
        $this->assertSame(200, $this->call('PUT', '/connections/'.$connection->id, $fields + ['base_url' => 'https://other.example/v1', 'api_key' => 'sk-other'])->get_status());
        $this->assertSame('sk-other', AiConnection::find($connection->id)->api_key);
    }
}
