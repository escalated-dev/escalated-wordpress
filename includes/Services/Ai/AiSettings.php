<?php

namespace Escalated\Services\Ai;

use Escalated\Models\AiConnection;
use Escalated\Models\Setting;

/**
 * AI assist settings (docs/ai-assist.md).
 *
 * Each `ai_<key>` admin setting lives in the Escalated settings table; until
 * an admin saves one, configuration is the fallback: the constant
 * `ESCALATED_AI_<KEY>` (wp-config.php), else the environment variable of the
 * same name, then the `escalated_ai_config` filter. Same keys and defaults as
 * escalated-laravel.
 */
class AiSettings
{
    public const FEATURES = ['suggest_reply', 'summarize', 'rewrite'];

    /** Setting key => [type, default]. The default applies when configuration has no value either. */
    public const KEYS = [
        'ai_enabled' => ['bool', false],
        'ai_default_connection_id' => ['int_or_null', null],
        'ai_feature_suggest_reply' => ['bool', true],
        'ai_feature_summarize' => ['bool', true],
        'ai_feature_rewrite' => ['bool', true],
        'ai_instructions' => ['string', ''],
        'ai_include_internal_notes' => ['bool', false],
        'ai_include_customer_email' => ['bool', false],
        'ai_knowledge_base' => ['bool', true],
        'ai_max_output_tokens' => ['int', 800],
        'ai_temperature' => ['float', 0.3],
        'ai_requests_per_minute' => ['int', 10],
        'ai_log_content' => ['bool', false],
    ];

    /** Configuration only (no admin setting): seconds to wait for the provider, and the ticket context size. */
    public const CONFIG_ONLY = [
        'timeout' => 60,
        'max_context_characters' => 24000,
    ];

    /**
     * @return mixed typed as KEYS says
     */
    public function get(string $key)
    {
        if (! array_key_exists($key, self::KEYS)) {
            throw new \InvalidArgumentException("Unknown AI setting [{$key}].");
        }
        [$type, $default] = self::KEYS[$key];

        $stored = Setting::get($key);
        $value = $stored ?? self::config(substr($key, 3), $default);

        switch ($type) {
            case 'bool':
                return is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN);
            case 'int':
                return (int) $value;
            case 'float':
                return (float) $value;
            case 'int_or_null':
                return ($value === null || $value === '') ? null : (int) $value;
            default:
                return (string) $value;
        }
    }

    /**
     * A configuration value: ESCALATED_AI_<KEY> constant, else environment
     * variable, else $default; the `escalated_ai_config` filter has the last word.
     *
     * @param  mixed  $default
     * @return mixed
     */
    public static function config(string $key, $default = null)
    {
        $name = 'ESCALATED_AI_'.strtoupper($key);
        if (defined($name)) {
            $value = constant($name);
        } else {
            $env = getenv($name);
            $value = $env !== false ? $env : $default;
        }

        return apply_filters('escalated_ai_config', $value, $key);
    }

    public static function timeout(): int
    {
        return max(1, (int) self::config('timeout', self::CONFIG_ONLY['timeout']));
    }

    public static function max_context_characters(): int
    {
        return max(2000, (int) self::config('max_context_characters', self::CONFIG_ONLY['max_context_characters']));
    }

    /** @return array<string, mixed> every setting, typed */
    public function all(): array
    {
        $values = [];
        foreach (array_keys(self::KEYS) as $key) {
            $values[$key] = $this->get($key);
        }

        return $values;
    }

    /** @param array<string, mixed> $values */
    public function save(array $values): void
    {
        foreach ($values as $key => $value) {
            if (! array_key_exists($key, self::KEYS)) {
                continue;
            }
            if (is_bool($value)) {
                $value = $value ? '1' : '0';
            } elseif ($value === null) {
                $value = '';
            }
            Setting::set($key, (string) $value);
        }
    }

    public function enabled(): bool
    {
        return (bool) $this->get('ai_enabled');
    }

    public function feature_enabled(string $feature): bool
    {
        return $this->enabled() && in_array($feature, self::FEATURES, true) && $this->get('ai_feature_'.$feature);
    }

    /**
     * The connection every feature uses: the admin's default when it is
     * active, otherwise (no default chosen) the oldest active connection. A
     * default that was switched off is not replaced by another connection.
     */
    public function connection(): ?AiConnection
    {
        $id = $this->get('ai_default_connection_id');

        if ($id !== null) {
            $connection = AiConnection::find($id);

            return $connection && $connection->is_active ? $connection : null;
        }

        return AiConnection::first_active();
    }

    /**
     * The ticket screen's `ai` value (escalated-laravel's page prop): null
     * unless AI assist is on and has a connection to use, so the screen shows
     * no AI controls otherwise.
     *
     * @return array{enabled: true, features: array{suggest_reply: bool, summarize: bool, rewrite: bool}}|null
     */
    public function page_prop(): ?array
    {
        if (! $this->enabled() || $this->connection() === null) {
            return null;
        }

        $features = [];
        foreach (self::FEATURES as $feature) {
            $features[$feature] = (bool) $this->get('ai_feature_'.$feature);
        }

        return ['enabled' => true, 'features' => $features];
    }
}
