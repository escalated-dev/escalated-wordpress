<?php

namespace Escalated\Support;

use Escalated\Models\ApiToken;

/**
 * Signs a user out of the apps they signed in to with their password
 * (auth/login, auth/register) when that password is reset or changed, after
 * escalated-laravel's DeleteMobileTokens. API tokens made in wp-admin, browser
 * extension and AI assistant tokens stay until they are revoked.
 */
final class SignInTokens
{
    /** Runs again for a user whose tokens could not be deleted. */
    public const RETRY_HOOK = 'escalated_end_sign_ins';

    public static function register(): void
    {
        add_action(self::RETRY_HOOK, [self::class, 'end']);
        add_action('after_password_reset', [self::class, 'password_reset']);
        add_action('profile_update', [self::class, 'profile_updated'], 10, 2);
        add_action('wp_set_password', [self::class, 'password_set'], 10, 3);
    }

    /** @param  \WP_User  $user */
    public static function password_reset($user): void
    {
        self::end((int) $user->ID);
    }

    /** @param  \WP_User  $old  The user before the update. */
    public static function profile_updated($user_id, $old): void
    {
        $user = get_userdata((int) $user_id);
        // When the user cannot be read, the password may have changed.
        if (! $user || $user->user_pass !== $old->user_pass) {
            self::end((int) $user_id);
        }
    }

    /**
     * Password forms of other plugins call wp_set_password() themselves. So
     * does WordPress when it stores the same password with a newer hash at
     * sign-in, which changes nothing here. It passes the old user since 6.7;
     * before that, setting the same password again also signs the apps out.
     * WordPress 6.0 and 6.1 do not have this hook.
     */
    public static function password_set($password, $user_id, $old = null): void
    {
        if ($old instanceof \WP_User && wp_check_password((string) $password, $old->user_pass, (int) $user_id)) {
            return;
        }
        self::end((int) $user_id);
    }

    /**
     * End the user's app sign-ins. When the database refuses, log it and try
     * again in a minute until it works. That also ends a sign-in made in the
     * meantime, as it cannot be told from the older ones.
     */
    public static function end($user_id): void
    {
        $user_id = (int) $user_id;
        if (ApiToken::delete_sign_in_tokens($user_id)) {
            // A retry from an earlier failure would end newer sign-ins.
            wp_clear_scheduled_hook(self::RETRY_HOOK, [$user_id]);

            return;
        }
        error_log(sprintf('Escalated: could not end the app sign-ins of user %d after a password change. Trying again in a minute.', $user_id));
        wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::RETRY_HOOK, [$user_id]);
    }
}
