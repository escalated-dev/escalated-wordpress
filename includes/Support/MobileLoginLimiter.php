<?php

namespace Escalated\Support;

use Escalated\Escalated;
use Escalated\Services\GuestRateLimiter;

/**
 * Limits on failed sign-ins through POST auth/login, after
 * escalated-laravel's MobileLoginLimiter:
 *
 * - per account and client address, a few a minute;
 * - per account from everywhere, a much higher number an hour, so many
 *   addresses cannot share the work. An address that has signed in to the
 *   account before is not held to this one, so failures elsewhere do not
 *   lock its owner out there.
 *
 * An IPv6 client counts by its /64 network in both, as devices change their
 * address within it. Counters are transients and the client address is
 * REMOTE_ADDR; see GuestRateLimiter about sites behind a proxy.
 */
final class MobileLoginLimiter
{
    public const FAILURES_PER_MINUTE = 5;

    public const ACCOUNT_FAILURES_PER_HOUR = 500;

    /** Seconds to wait for another attempt that is being counted. */
    private const LOCK_WAIT = 3;

    /** Seconds an address that signed in is remembered. */
    public const KNOWN_FOR = 30 * DAY_IN_SECONDS;

    /**
     * Count an attempt. Seconds to wait when it is over a limit, else null.
     * Counted before the password is checked.
     *
     * @param  string  $account  The account's email, or what was typed when
     *                           there is no such account.
     */
    public static function attempt(string $account): ?int
    {
        $wait = self::hit(self::key('pair', $account, true), self::FAILURES_PER_MINUTE, MINUTE_IN_SECONDS);
        if ($wait !== null) {
            return $wait;
        }
        if (get_transient(self::key('known', $account, true))) {
            self::hit(self::key('all', $account), PHP_INT_MAX, HOUR_IN_SECONDS);

            return null;
        }

        return self::hit(self::key('all', $account), self::ACCOUNT_FAILURES_PER_HOUR, HOUR_IN_SECONDS);
    }

    public static function succeeded(string $account): void
    {
        delete_transient(self::key('pair', $account, true));
        set_transient(self::key('known', $account, true), 1, self::KNOWN_FOR);
    }

    /**
     * Count one attempt in a fixed window. Seconds until the window ends when
     * it is already full, else null. A database lock makes simultaneous
     * attempts count one after another; an attempt that cannot get it in time
     * has to be made again.
     */
    public static function hit(string $key, int $limit, int $seconds): ?int
    {
        $db = Escalated::db();
        $lock = self::lock_name($key);
        // Null where the database has no such locks: count without one.
        $locked = $db->get_var($db->prepare('SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_WAIT));
        if ($locked !== null && (int) $locked !== 1) {
            return 1;
        }
        try {
            return self::count($key, $limit, $seconds);
        } finally {
            if ($locked !== null) {
                $db->query($db->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }
    }

    /** Lock names are shared by every site on the database server. */
    public static function lock_name(string $key): string
    {
        return 'escalated_'.md5(DB_NAME.Escalated::table('api_tokens').$key);
    }

    private static function count(string $key, int $limit, int $seconds): ?int
    {
        $now = time();
        $window = get_transient($key);
        if (! is_array($window) || (int) ($window['reset'] ?? 0) <= $now) {
            $window = ['count' => 0, 'reset' => $now + $seconds];
        }
        $wait = max(1, (int) $window['reset'] - $now);
        if ((int) $window['count'] >= $limit) {
            return $wait;
        }
        $window['count'] = (int) $window['count'] + 1;
        set_transient($key, $window, $wait);

        return null;
    }

    private static function key(string $kind, string $account, bool $with_address = false): string
    {
        return 'escalated_login_'.$kind.'_'.md5(strtolower(trim($account)).($with_address ? '|'.self::address() : ''));
    }

    private static function address(): string
    {
        $ip = GuestRateLimiter::client_ip();
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? (string) inet_pton($ip) : '';
        if ($packed === '' || str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return $ip;
        }

        return bin2hex(substr($packed, 0, 8));
    }
}
