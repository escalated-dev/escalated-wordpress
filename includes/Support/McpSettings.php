<?php

namespace Escalated\Support;

use Escalated\Models\ApiToken;
use Escalated\Models\Setting;

/**
 * The MCP server's admin settings (Escalated > MCP server, docs/mcp.md),
 * read from the Escalated settings table. Until an admin saves them,
 * configuration is the fallback: the constant ESCALATED_MCP_<NAME> in
 * wp-config.php, else the environment variable of the same name, then the
 * `escalated_mcp_config` filter. Same keys and defaults as escalated-laravel.
 */
final class McpSettings
{
    public const ENABLED = 'mcp_enabled';

    public const ALLOW_CUSTOMER_REPLIES = 'mcp_allow_customer_replies';

    public const ALLOW_TICKET_UPDATES = 'mcp_allow_ticket_updates';

    /** The api_tokens.kind of the tokens made on the connect page. */
    public const TOKEN_KIND = ApiToken::KIND_MCP;

    /** Prefix of the names of those tokens. */
    public const TOKEN_NAME_PREFIX = 'MCP: ';

    /** The wp-admin page where agents connect an assistant. */
    public const CONNECT_PAGE = 'escalated-ai-assistants';

    /** The wp-admin page with these settings. */
    public const SETTINGS_PAGE = 'escalated-mcp';

    /** Setting key => [config name, default]. */
    private const DEFAULTS = [
        self::ENABLED => ['enabled', false],
        self::ALLOW_CUSTOMER_REPLIES => ['allow_customer_replies', false],
        self::ALLOW_TICKET_UPDATES => ['allow_ticket_updates', true],
    ];

    public static function enabled(): bool
    {
        return self::bool(self::ENABLED);
    }

    public static function allow_customer_replies(): bool
    {
        return self::bool(self::ALLOW_CUSTOMER_REPLIES);
    }

    public static function allow_ticket_updates(): bool
    {
        return self::bool(self::ALLOW_TICKET_UPDATES);
    }

    /** @return array{mcp_enabled: bool, mcp_allow_customer_replies: bool, mcp_allow_ticket_updates: bool} */
    public static function all(): array
    {
        return [
            self::ENABLED => self::enabled(),
            self::ALLOW_CUSTOMER_REPLIES => self::allow_customer_replies(),
            self::ALLOW_TICKET_UPDATES => self::allow_ticket_updates(),
        ];
    }

    /** @param  array<string, bool>  $values */
    public static function save(array $values): void
    {
        foreach (array_keys(self::DEFAULTS) as $key) {
            if (array_key_exists($key, $values)) {
                Setting::set($key, $values[$key] ? '1' : '0');
            }
        }
    }

    /** The endpoint URL an MCP client connects to. */
    public static function endpoint_url(): string
    {
        return rest_url('escalated/v1/mcp');
    }

    public static function connect_url(): string
    {
        return admin_url('admin.php?page='.self::CONNECT_PAGE);
    }

    public static function settings_url(): string
    {
        return admin_url('admin.php?page='.self::SETTINGS_PAGE);
    }

    /**
     * Browser origins, besides this site's, that may call the endpoint:
     * ESCALATED_MCP_ALLOWED_ORIGINS (an array, or a comma-separated string)
     * and the `escalated_mcp_allowed_origins` filter.
     *
     * @return list<string>
     */
    public static function allowed_origins(): array
    {
        $configured = defined('ESCALATED_MCP_ALLOWED_ORIGINS') ? constant('ESCALATED_MCP_ALLOWED_ORIGINS') : getenv('ESCALATED_MCP_ALLOWED_ORIGINS');
        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }
        $origins = apply_filters('escalated_mcp_allowed_origins', is_array($configured) ? $configured : []);

        return array_values(array_filter(array_map(static fn ($origin) => is_string($origin) ? trim($origin) : '', (array) $origins)));
    }

    private static function bool(string $key): bool
    {
        [$name, $default] = self::DEFAULTS[$key];

        $stored = Setting::get($key);
        if ($stored !== null) {
            return filter_var($stored, FILTER_VALIDATE_BOOLEAN);
        }

        $constant = 'ESCALATED_MCP_'.strtoupper($name);
        if (defined($constant)) {
            $value = filter_var(constant($constant), FILTER_VALIDATE_BOOLEAN);
        } else {
            $env = getenv($constant);
            $value = $env === false ? $default : filter_var($env, FILTER_VALIDATE_BOOLEAN);
        }

        return (bool) apply_filters('escalated_mcp_config', $value, $name);
    }
}
