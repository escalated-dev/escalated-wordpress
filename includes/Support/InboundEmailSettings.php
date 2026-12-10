<?php

namespace Escalated\Support;

use Escalated\Mail\Email_Threading;
use Escalated\Models\Setting;

/**
 * Replies-by-email options an admin can change on the Settings page
 * (docs/agent-email-replies.md). Same keys and defaults as
 * escalated-laravel.
 *
 * Each one reads the Escalated settings table first. Until an admin saves
 * the Settings page, configuration is the fallback: the constant
 * ESCALATED_<KEY> in wp-config.php (for example
 * ESCALATED_AGENT_REPLIES_ENABLED), else the environment variable of the
 * same name, then the `escalated_inbound_email_config` filter.
 *
 * Setting key                           Default
 * agent_replies_enabled                 false
 * agent_replies_require_authentication  true
 * agent_replies_allowed_domains         '' (any domain)
 * agent_replies_notify_on_rejection     true
 * agent_replies_trusted_authserv_ids    '' (no Authentication-Results header is trusted)
 * reopen_on_requester_reply             always
 * reopen_on_agent_reply                 never
 * strip_quoted_requester_replies        false
 */
final class InboundEmailSettings
{
    public const AGENT_REPLIES_ENABLED = 'agent_replies_enabled';

    public const AGENT_REPLIES_REQUIRE_AUTHENTICATION = 'agent_replies_require_authentication';

    public const AGENT_REPLIES_ALLOWED_DOMAINS = 'agent_replies_allowed_domains';

    public const AGENT_REPLIES_NOTIFY_ON_REJECTION = 'agent_replies_notify_on_rejection';

    public const AGENT_REPLIES_TRUSTED_AUTHSERV_IDS = 'agent_replies_trusted_authserv_ids';

    public const REOPEN_ON_REQUESTER_REPLY = 'reopen_on_requester_reply';

    public const REOPEN_ON_AGENT_REPLY = 'reopen_on_agent_reply';

    public const STRIP_QUOTED_REQUESTER_REPLIES = 'strip_quoted_requester_replies';

    /** Reopen a resolved or closed ticket. */
    public const REOPEN_ALWAYS = 'always';

    /** Reopen a resolved ticket; leave a closed one closed. */
    public const REOPEN_RESOLVED_ONLY = 'resolved_only';

    /** Never change the status. */
    public const REOPEN_NEVER = 'never';

    public const REOPEN_MODES = [self::REOPEN_ALWAYS, self::REOPEN_RESOLVED_ONLY, self::REOPEN_NEVER];

    /** The yes/no settings and their defaults. */
    public const BOOLEANS = [
        self::AGENT_REPLIES_ENABLED => false,
        self::AGENT_REPLIES_REQUIRE_AUTHENTICATION => true,
        self::AGENT_REPLIES_NOTIFY_ON_REJECTION => true,
        self::STRIP_QUOTED_REQUESTER_REPLIES => false,
    ];

    /** The lists, stored as text separated by commas, spaces or new lines. */
    public const LISTS = [self::AGENT_REPLIES_ALLOWED_DOMAINS, self::AGENT_REPLIES_TRUSTED_AUTHSERV_IDS];

    /** The reopen settings and their defaults. */
    public const REOPEN = [
        self::REOPEN_ON_REQUESTER_REPLY => self::REOPEN_ALWAYS,
        self::REOPEN_ON_AGENT_REPLY => self::REOPEN_NEVER,
    ];

    public static function agent_replies_enabled(): bool
    {
        return self::bool(self::AGENT_REPLIES_ENABLED);
    }

    public static function agent_replies_require_authentication(): bool
    {
        return self::bool(self::AGENT_REPLIES_REQUIRE_AUTHENTICATION);
    }

    public static function agent_replies_notify_on_rejection(): bool
    {
        return self::bool(self::AGENT_REPLIES_NOTIFY_ON_REJECTION);
    }

    /**
     * Sender domains allowed to post agent replies, lower-cased. Empty
     * means any domain.
     *
     * @return list<string>
     */
    public static function agent_replies_allowed_domains(): array
    {
        return self::parse_domains(self::raw(self::AGENT_REPLIES_ALLOWED_DOMAINS, ''));
    }

    /**
     * Authentication-Results authserv-ids to trust, lower-cased: the names
     * your own receiving mail server writes. Empty means no header is
     * trusted, so agent replies through Mailgun or Postmark cannot pass
     * sender authentication. SES verdicts do not need it.
     *
     * @return list<string>
     */
    public static function trusted_authserv_ids(): array
    {
        return self::parse_domains(self::raw(self::AGENT_REPLIES_TRUSTED_AUTHSERV_IDS, ''));
    }

    /**
     * How an emailed reply changes a resolved or closed ticket.
     *
     * @param  'requester'|'agent'  $kind
     * @return 'always'|'resolved_only'|'never'
     */
    public static function reopen_on_reply(string $kind): string
    {
        $key = $kind === 'requester' ? self::REOPEN_ON_REQUESTER_REPLY : self::REOPEN_ON_AGENT_REPLY;
        $default = self::REOPEN[$key];

        $stored = Setting::get($key);
        if (in_array($stored, self::REOPEN_MODES, true)) {
            return $stored;
        }

        $configured = self::configured($key, $default);

        return in_array($configured, self::REOPEN_MODES, true) ? $configured : $default;
    }

    /**
     * Whether quoted history is cut from a requester's emailed reply. An
     * agent's emailed reply is always cut.
     */
    public static function strip_quoted_requester_replies(): bool
    {
        return self::bool(self::STRIP_QUOTED_REQUESTER_REPLIES);
    }

    /**
     * Whether notifications carry the "reply above this line" marker. Only
     * when something cuts at it, so mail is unchanged for installs that use
     * neither option.
     */
    public static function reply_marker_enabled(): bool
    {
        return self::agent_replies_enabled() || self::strip_quoted_requester_replies();
    }

    /**
     * Whether agent addresses are handed out and accepted: the option is on
     * and an inbound secret is set to sign them with.
     */
    public static function agent_replies_active(): bool
    {
        return self::agent_replies_enabled() && Email_Threading::get_inbound_secret() !== '';
    }

    /**
     * Every setting with its current value, as the Settings page shows it
     * (lists as text separated by ", "), the same shape escalated-laravel
     * gives its settings page.
     *
     * @return array<string, bool|string>
     */
    public static function all(): array
    {
        $values = [];
        foreach (array_keys(self::BOOLEANS) as $key) {
            $values[$key] = self::bool($key);
        }
        $values[self::AGENT_REPLIES_ALLOWED_DOMAINS] = implode(', ', self::agent_replies_allowed_domains());
        $values[self::AGENT_REPLIES_TRUSTED_AUTHSERV_IDS] = implode(', ', self::trusted_authserv_ids());
        $values[self::REOPEN_ON_REQUESTER_REPLY] = self::reopen_on_reply('requester');
        $values[self::REOPEN_ON_AGENT_REPLY] = self::reopen_on_reply('agent');

        return $values;
    }

    /**
     * Save posted values. Keys that are missing keep their stored value. An
     * unknown reopen mode, or a list with an entry that is not a domain
     * (allowed domains) or a mail server name (authserv-ids), is not saved
     * and comes back as an error. Lists are stored as Laravel stores them:
     * lower-cased, separated by ", ".
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string> Errors keyed by setting.
     */
    public static function save(array $input): array
    {
        $errors = [];
        foreach (array_keys(self::BOOLEANS) as $key) {
            if (array_key_exists($key, $input)) {
                Setting::set($key, filter_var($input[$key], FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
            }
        }
        foreach (self::LISTS as $key) {
            if (! array_key_exists($key, $input)) {
                continue;
            }
            $items = is_scalar($input[$key]) ? self::parse_domains((string) $input[$key]) : null;
            $invalid = $items === null ? ['?'] : self::invalid_entries($key, $items);
            if ($invalid !== []) {
                $errors[$key] = implode(', ', $invalid);

                continue;
            }
            Setting::set($key, implode(', ', $items));
        }
        foreach (array_keys(self::REOPEN) as $key) {
            if (! array_key_exists($key, $input)) {
                continue;
            }
            if (! in_array($input[$key], self::REOPEN_MODES, true)) {
                $errors[$key] = is_scalar($input[$key]) ? (string) $input[$key] : '?';

                continue;
            }
            Setting::set($key, (string) $input[$key]);
        }

        return $errors;
    }

    /**
     * Entries that are not a domain name (allowed domains) or a mail server
     * name (authserv-ids), with the rules escalated-laravel validates.
     *
     * @param  list<string>  $items  Already parsed with parse_domains().
     * @return list<string>
     */
    public static function invalid_entries(string $key, array $items): array
    {
        $pattern = $key === self::AGENT_REPLIES_ALLOWED_DOMAINS
            ? '/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/'
            : '/^[a-z0-9](?:[a-z0-9._-]{0,251}[a-z0-9])?$/';

        return array_values(array_filter($items, static fn ($item) => ! preg_match($pattern, $item)));
    }

    /**
     * Split a list of domains or authserv-ids on commas, semicolons and
     * white space; lower-case each and drop a leading "@" or trailing ".".
     *
     * @param  mixed  $value  A string, or an array from configuration.
     * @return list<string>
     */
    public static function parse_domains($value): array
    {
        $items = is_array($value) ? $value : preg_split('/[\s,;]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique(array_filter(array_map(
            static fn ($item) => strtolower(trim((string) $item, " \t\n\r\0\x0B@.")),
            $items ?: []
        ), static fn ($item) => $item !== '')));
    }

    private static function bool(string $key): bool
    {
        $stored = Setting::get($key);
        if ($stored !== null) {
            return filter_var($stored, FILTER_VALIDATE_BOOLEAN);
        }

        return filter_var(self::configured($key, self::BOOLEANS[$key]), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return mixed
     */
    private static function raw(string $key, $default)
    {
        $stored = Setting::get($key);

        return $stored !== null ? $stored : self::configured($key, $default);
    }

    /**
     * The configured fallback: constant, then environment variable, then
     * the filter.
     *
     * @return mixed
     */
    private static function configured(string $key, $default)
    {
        $name = 'ESCALATED_'.strtoupper($key);
        if (defined($name)) {
            $value = constant($name);
        } else {
            $env = getenv($name);
            $value = $env === false ? $default : $env;
        }

        return apply_filters('escalated_inbound_email_config', $value, $key);
    }
}
