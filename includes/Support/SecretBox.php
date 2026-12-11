<?php

namespace Escalated\Support;

/**
 * Authenticated encryption at rest for small secrets (AI provider keys, logged
 * AI prompts and answers).
 *
 * libsodium's secretbox (XSalsa20-Poly1305): PHP ships ext-sodium and
 * WordPress ships sodium_compat, so this needs no new dependency. The key is
 * derived from the site's `auth` salt and a context label, so a value sealed
 * for one purpose cannot be opened as another, and a database dump without
 * wp-config.php does not reveal the secrets.
 *
 * Sealed values look like `esb1:<base64 nonce + ciphertext>`. Changing the
 * auth salt makes existing values unreadable: open() then returns null and
 * the admin enters the secret again.
 */
final class SecretBox
{
    private const PREFIX = 'esb1:';

    public static function seal(string $plain, string $context): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plain, $nonce, self::key($context));

        return self::PREFIX.base64_encode($nonce.$cipher);
    }

    /** The plain text, or null when the value is empty, not sealed, tampered with or sealed for another context. */
    public static function open(?string $sealed, string $context): ?string
    {
        if ($sealed === null || ! str_starts_with($sealed, self::PREFIX)) {
            return null;
        }

        $raw = base64_decode(substr($sealed, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }

        try {
            $plain = sodium_crypto_secretbox_open(
                substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                self::key($context)
            );
        } catch (\Throwable $e) {
            return null;
        }

        return $plain === false ? null : $plain;
    }

    public static function is_sealed(?string $value): bool
    {
        return is_string($value) && str_starts_with($value, self::PREFIX);
    }

    private static function key(string $context): string
    {
        return hash_hmac('sha256', 'escalated-secret-box|'.$context, wp_salt('auth'), true);
    }
}
