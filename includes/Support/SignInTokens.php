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
    public static function register(): void
    {
        add_action('after_password_reset', [self::class, 'password_reset']);
        add_action('profile_update', [self::class, 'profile_updated'], 10, 2);
        add_action('wp_set_password', [self::class, 'password_set'], 10, 3);
    }

    /** @param  \WP_User  $user */
    public static function password_reset($user): void
    {
        ApiToken::delete_sign_in_tokens((int) $user->ID);
    }

    /** @param  \WP_User  $old  The user before the update. */
    public static function profile_updated($user_id, $old): void
    {
        $user = get_userdata((int) $user_id);
        if ($user && $user->user_pass !== $old->user_pass) {
            ApiToken::delete_sign_in_tokens((int) $user_id);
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
        ApiToken::delete_sign_in_tokens((int) $user_id);
    }
}
