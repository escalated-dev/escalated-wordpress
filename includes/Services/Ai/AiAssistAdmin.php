<?php

namespace Escalated\Services\Ai;

use Escalated\Models\AiConnection;
use Escalated\Models\AiRequest;
use Escalated\Models\AuditLog;
use Escalated\Services\SecretMask;

/**
 * Admin > AI assist (docs/ai-assist.md): the settings, the provider
 * connections, "Test connection", "Fetch models" and the usage log. The REST
 * routes and the wp-admin screen both call this, so they validate alike.
 * Validation and messages follow escalated-laravel's AiAssistSettingsController.
 *
 * API keys go in and never come out: callers see `api_key_set` only, and a
 * blank (or masked) key on edit keeps the stored one.
 */
class AiAssistAdmin
{
    public const USAGE_LIMIT = 100;

    public const KEY_AGAIN = 'Enter the API key again when you change the server it is sent to.';

    private const BOOLEAN_SETTINGS = [
        'ai_enabled', 'ai_feature_suggest_reply', 'ai_feature_summarize', 'ai_feature_rewrite',
        'ai_include_internal_notes', 'ai_include_customer_email', 'ai_knowledge_base', 'ai_log_content',
    ];

    protected AiSettings $settings;

    protected AiDrivers $drivers;

    public function __construct(?AiSettings $settings = null, ?AiDrivers $drivers = null)
    {
        $this->settings = $settings ?? new AiSettings;
        $this->drivers = $drivers ?? new AiDrivers;
    }

    /**
     * What the admin screen shows (escalated-laravel's page props).
     *
     * @return array{settings: array<string, mixed>, connections: list<array<string, mixed>>, drivers: list<string>, usage: list<array<string, mixed>>}
     */
    public function page_data(): array
    {
        return [
            'settings' => $this->settings->all(),
            'connections' => array_map(static fn (AiConnection $c) => $c->to_admin_array(), AiConnection::all()),
            'drivers' => AiConnection::DRIVERS,
            'usage' => $this->usage_rows(),
        ];
    }

    /**
     * Validate and save the settings present in $input.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string> errors by field; nothing is saved when there are any
     */
    public function update_settings(array $input): array
    {
        $errors = [];
        $values = [];

        foreach (self::BOOLEAN_SETTINGS as $key) {
            if (array_key_exists($key, $input)) {
                $bool = self::boolean($input[$key]);
                if ($bool === null) {
                    $errors[$key] = 'Must be true or false.';
                } else {
                    $values[$key] = $bool;
                }
            }
        }

        if (array_key_exists('ai_default_connection_id', $input)) {
            $id = $input['ai_default_connection_id'];
            if ($id === null || $id === '') {
                $values['ai_default_connection_id'] = null;
            } elseif (! is_numeric($id) || (int) $id != $id) {
                $errors['ai_default_connection_id'] = 'Must be a whole number.';
            } else {
                $values['ai_default_connection_id'] = (int) $id;
            }
        }

        if (array_key_exists('ai_instructions', $input)) {
            $text = $input['ai_instructions'];
            if ($text !== null && ! is_string($text)) {
                $errors['ai_instructions'] = 'Must be text.';
            } elseif (mb_strlen((string) $text) > 5000) {
                $errors['ai_instructions'] = 'Keep the instructions under 5,000 characters.';
            } else {
                $values['ai_instructions'] = str_replace(["\r\n", "\r"], "\n", (string) $text);
            }
        }

        foreach ([
            'ai_max_output_tokens' => [50, 32000, 'int'],
            'ai_temperature' => [0, 2, 'float'],
            'ai_requests_per_minute' => [1, 600, 'int'],
        ] as $key => [$min, $max, $type]) {
            if (! array_key_exists($key, $input)) {
                continue;
            }
            $value = $input[$key];
            if (! is_numeric($value) || ($type === 'int' && (int) $value != $value)) {
                $errors[$key] = $type === 'int' ? 'Must be a whole number.' : 'Must be a number.';
            } elseif ($value < $min || $value > $max) {
                $errors[$key] = sprintf('Must be between %s and %s.', $min, $max);
            } else {
                $values[$key] = $type === 'int' ? (int) $value : (float) $value;
            }
        }

        if ($errors !== []) {
            return $errors;
        }

        if (array_key_exists('ai_default_connection_id', $values) && $values['ai_default_connection_id'] !== null
            && AiConnection::find($values['ai_default_connection_id']) === null) {
            return ['ai_default_connection_id' => 'Choose one of the connections below.'];
        }

        if (($values['ai_enabled'] ?? false) && ! AiConnection::any_active()) {
            return ['ai_enabled' => 'Add an active connection before turning AI assist on.'];
        }

        $before = $this->settings->all();
        $this->settings->save($values);
        $this->audit($before, $this->settings->all());

        return [];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: ?AiConnection, 1: array<string, string>}
     */
    public function store_connection(array $input): array
    {
        [$data, $errors] = $this->validate_connection($input);
        if ($errors !== []) {
            return [null, $errors];
        }

        $connection = new AiConnection;
        $this->fill($connection, $data);
        $key = self::key_from($input);
        $connection->api_key = $key !== '' ? $key : null;
        $connection->save();
        AuditLog::record('ai_connection.created', 'AiConnection', $connection->id, null, $connection->to_admin_array());

        return [$connection, []];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string> errors by field; nothing is saved when there are any
     */
    public function update_connection(AiConnection $connection, array $input): array
    {
        [$data, $errors] = $this->validate_connection($input);
        if ($errors !== []) {
            return $errors;
        }

        $before = $connection->to_admin_array();
        $saved_base_url = $connection->base_url;
        $this->fill($connection, $data);

        if (self::boolean($input['clear_api_key'] ?? false) === true) {
            $connection->api_key = null;
        } elseif (($key = self::key_from($input)) !== '') {
            $connection->api_key = $key;
        } elseif ($connection->has_api_key() && self::moves_key($saved_base_url, $connection->base_url)) {
            return ['api_key' => self::KEY_AGAIN];
        }

        $connection->save();
        AuditLog::record('ai_connection.updated', 'AiConnection', $connection->id, $before, $connection->to_admin_array());

        return [];
    }

    public function destroy_connection(AiConnection $connection): void
    {
        if ($this->settings->get('ai_default_connection_id') === (int) $connection->id) {
            $this->settings->save(['ai_default_connection_id' => null]);
        }

        $before = $connection->to_admin_array();
        $connection->delete();
        AuditLog::record('ai_connection.deleted', 'AiConnection', $before['id'], $before, null);
    }

    /**
     * Send a one-line prompt. Takes a saved connection (`connection_id`), the
     * form's unsaved fields, or both (a blank key then uses the saved one).
     * Not logged.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: int, 1: array<string, mixed>} status and JSON body
     */
    public function test(array $input): array
    {
        [$connection, $failure] = $this->connection_from_input($input, true);
        if ($connection === null) {
            return $failure;
        }

        $started = hrtime(true);

        try {
            $result = $this->drivers->for($connection)->complete(
                $connection,
                'You are checking that an API connection works. Answer with the single word OK.',
                'Reply with OK.',
                max(16, min(200, (int) $this->settings->get('ai_max_output_tokens'))),
                (float) $this->settings->get('ai_temperature'),
            );
        } catch (AiProviderException $e) {
            return [200, ['ok' => false, 'message' => $e->getMessage()]];
        }

        return [200, [
            'ok' => true,
            'message' => 'Connected. The model answered in '.(int) ((hrtime(true) - $started) / 1000000).' ms.',
            'model' => $result->model ?? $connection->model,
        ]];
    }

    /**
     * GET {base}/models, for the "Fetch models" button.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: int, 1: array<string, mixed>} status and JSON body
     */
    public function models(array $input): array
    {
        [$connection, $failure] = $this->connection_from_input($input, false);
        if ($connection === null) {
            return $failure;
        }

        try {
            return [200, ['models' => $this->drivers->for($connection)->models($connection)]];
        } catch (AiProviderException $e) {
            return [422, ['message' => $e->getMessage()]];
        }
    }

    /**
     * The last 100 requests, newest first. Never the prompt or response text.
     *
     * @return list<array<string, mixed>>
     */
    public function usage_rows(): array
    {
        $rows = AiRequest::latest(self::USAGE_LIMIT);
        $names = [];
        $connections = [];
        foreach (AiConnection::all() as $connection) {
            $connections[(int) $connection->id] = $connection->name;
        }

        $usage = [];
        foreach ($rows as $row) {
            $agent = null;
            if ($row->user_id !== null) {
                $id = (int) $row->user_id;
                if (! array_key_exists($id, $names)) {
                    $user = get_userdata($id);
                    $names[$id] = $user ? (string) $user->display_name : '#'.$id;
                }
                $agent = $names[$id];
            }

            $usage[] = [
                'id' => (int) $row->id,
                'created_at' => $row->created_at ? mysql_to_rfc3339((string) $row->created_at) : null,
                'agent' => $agent,
                'feature' => (string) $row->feature,
                'connection' => $row->ai_connection_id !== null ? ($connections[(int) $row->ai_connection_id] ?? null) : null,
                'model' => $row->model,
                'input_tokens' => $row->input_tokens !== null ? (int) $row->input_tokens : null,
                'output_tokens' => $row->output_tokens !== null ? (int) $row->output_tokens : null,
                'duration_ms' => $row->duration_ms !== null ? (int) $row->duration_ms : null,
                'status' => (string) $row->status,
                'error' => $row->error,
            ];
        }

        return $usage;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    protected function validate_connection(array $input): array
    {
        $errors = [];
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        $driver = is_string($input['driver'] ?? null) ? $input['driver'] : '';
        $base_url = is_string($input['base_url'] ?? null) ? trim($input['base_url']) : '';
        $model = is_string($input['model'] ?? null) ? trim($input['model']) : '';
        $key = $input['api_key'] ?? null;

        if ($name === '') {
            $errors['name'] = 'Enter a name.';
        } elseif (mb_strlen($name) > 100) {
            $errors['name'] = 'Keep the name under 100 characters.';
        }
        if (! in_array($driver, AiConnection::DRIVERS, true)) {
            $errors['driver'] = 'Choose a driver.';
        }
        if ($base_url === '') {
            $errors['base_url'] = 'Enter the base URL.';
        } elseif (mb_strlen($base_url) > 500 || ! self::is_http_url($base_url)) {
            $errors['base_url'] = 'Enter a full http or https URL.';
        }
        if ($key !== null && (! is_string($key) || mb_strlen($key) > 2000)) {
            $errors['api_key'] = 'The API key is too long.';
        }
        if ($model === '') {
            $errors['model'] = 'Enter a model.';
        } elseif (mb_strlen($model) > 200) {
            $errors['model'] = 'Keep the model under 200 characters.';
        }
        $active = true;
        if (array_key_exists('is_active', $input)) {
            $active = self::boolean($input['is_active']);
            if ($active === null) {
                $errors['is_active'] = 'Must be true or false.';
            }
        }

        return [[
            'name' => $name,
            'driver' => $driver,
            'base_url' => rtrim($base_url, '/'),
            'model' => $model,
            'is_active' => (bool) $active,
        ], $errors];
    }

    /** @param array<string, mixed> $data */
    private function fill(AiConnection $connection, array $data): void
    {
        $connection->name = $data['name'];
        $connection->driver = $data['driver'];
        $connection->base_url = $data['base_url'];
        $connection->model = $data['model'];
        $connection->is_active = $data['is_active'];
    }

    /**
     * The connection to test or list models for, or the error answer.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: ?AiConnection, 1: array{0: int, 1: array<string, mixed>}}
     */
    protected function connection_from_input(array $input, bool $require_model): array
    {
        $id = $input['connection_id'] ?? null;
        $has_id = $id !== null && $id !== '';
        $errors = [];

        if ($has_id && (! is_numeric($id) || (int) $id != $id)) {
            $errors['connection_id'] = 'Must be a whole number.';
        }
        foreach (['driver', 'base_url', 'model', 'api_key'] as $field) {
            if (isset($input[$field]) && ! is_string($input[$field])) {
                $errors[$field] = 'Must be text.';
            }
        }
        $driver = isset($input['driver']) && is_string($input['driver']) ? trim($input['driver']) : '';
        $base_url = isset($input['base_url']) && is_string($input['base_url']) ? trim($input['base_url']) : '';
        $model = isset($input['model']) && is_string($input['model']) ? trim($input['model']) : '';

        if ($driver !== '' && ! in_array($driver, AiConnection::DRIVERS, true)) {
            $errors['driver'] = 'Choose a driver.';
        } elseif ($driver === '' && ! $has_id) {
            $errors['driver'] = 'Choose a driver.';
        }
        if ($base_url !== '' && (mb_strlen($base_url) > 500 || ! self::is_http_url($base_url))) {
            $errors['base_url'] = 'Enter a full http or https URL.';
        } elseif ($base_url === '' && ! $has_id) {
            $errors['base_url'] = 'Enter the base URL.';
        }
        if ($require_model && $model === '' && ! $has_id) {
            $errors['model'] = 'Enter a model.';
        }
        if (mb_strlen($model) > 200) {
            $errors['model'] = 'Keep the model under 200 characters.';
        }
        if ($errors !== []) {
            return [null, [422, ['message' => reset($errors), 'errors' => $errors]]];
        }

        $saved = $has_id ? AiConnection::find((int) $id) : null;
        if ($has_id && $saved === null) {
            return [null, [404, ['message' => 'Connection not found.']]];
        }

        $connection = $saved ? clone $saved : new AiConnection;
        $connection->id = null;
        if ($driver !== '') {
            $connection->driver = $driver;
        }
        if ($base_url !== '') {
            $connection->base_url = rtrim($base_url, '/');
        }
        if ($model !== '') {
            $connection->model = $model;
        }
        $key = self::key_from($input);
        if ($key !== '') {
            $connection->api_key = $key;
        } elseif ($saved && $saved->has_api_key() && self::moves_key($saved->base_url, $connection->base_url)) {
            return [null, [422, ['message' => self::KEY_AGAIN]]];
        }
        if ($require_model && trim($connection->model) === '') {
            return [null, [422, ['message' => 'Enter a model first.']]];
        }

        return [$connection, [200, []]];
    }

    /**
     * Whether a saved key would go to a different server than it was saved
     * for. A key is never sent to a new scheme, host or port unless the admin
     * types it again, so an admin who cannot read the key cannot redirect it
     * somewhere they can.
     */
    public static function moves_key(?string $from, ?string $to): bool
    {
        $server = static function (?string $url): string {
            $parts = wp_parse_url((string) $url);

            return strtolower(($parts['scheme'] ?? '').'://'.($parts['host'] ?? '').':'.($parts['port'] ?? ''));
        };

        return $server($from) !== $server($to);
    }

    /**
     * The key the admin typed, or '' for "keep the stored key".
     *
     * @param  array<string, mixed>  $input
     */
    protected static function key_from(array $input): string
    {
        $key = is_string($input['api_key'] ?? null) ? trim($input['api_key']) : '';

        return SecretMask::is_masked($key) ? '' : $key;
    }

    protected static function is_http_url(string $url): bool
    {
        $parts = wp_parse_url($url);

        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && is_array($parts)
            && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            && ! empty($parts['host']);
    }

    /**
     * Laravel's boolean rule: true, false, 1, 0, "1", "0" (and "true" /
     * "false" from JSON-ish forms). Null for anything else.
     *
     * @param  mixed  $value
     */
    public static function boolean($value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 1 || $value === '1' || $value === 'true') {
            return true;
        }
        if ($value === 0 || $value === '0' || $value === 'false' || $value === '') {
            return false;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(array $before, array $after): void
    {
        $old = [];
        $new = [];
        foreach ($after as $key => $value) {
            if (($before[$key] ?? null) !== $value) {
                $old[$key] = $before[$key] ?? null;
                $new[$key] = $value;
            }
        }
        if ($new !== []) {
            AuditLog::record('settings.updated', 'Settings', null, $old, $new);
        }
    }
}
