<?php

namespace Escalated\Models;

use Escalated\Activator;
use Escalated\Escalated;
use Escalated\Support\TwoFactorUnavailable;

/**
 * Per-user two-factor authentication record.
 *
 * Stored in the `escalated_two_factors` table (one row per user, keyed
 * unique on user_id), mirroring how {@see ApiToken} models the
 * `escalated_api_tokens` table with static $wpdb helpers.
 *
 * At-rest protection:
 *   - `secret` is reversibly encrypted (AES-256-CBC keyed off the site
 *     salts) because the raw base32 secret is required to compute TOTP
 *     codes on every verification.
 *   - `recovery_codes` is a JSON array of SHA-256 hashes — one-way, like
 *     ApiToken hashes its tokens. Plain codes are surfaced to the user
 *     exactly once at generation time and can never be read back.
 */
class TwoFactor
{
    /**
     * Get the table name.
     *
     * @return string
     */
    public static function table()
    {
        return Escalated::table('two_factors');
    }

    /**
     * The first row of a prepared query, or null when there is none.
     * get_row() also answers null for a query that failed.
     *
     * @throws TwoFactorUnavailable
     */
    private static function row(string $query): ?object
    {
        $wpdb = \Escalated\Escalated::db();
        self::written($wpdb->query($query));

        return $wpdb->last_result[0] ?? null;
    }

    /**
     * The result of a query, unless it failed.
     *
     * @param  int|bool  $result
     *
     * @throws TwoFactorUnavailable
     */
    private static function written($result): int
    {
        if ($result === false) {
            if (! static::has_all_columns()) {
                Activator::recheck_tables();
            }
            throw new TwoFactorUnavailable('The two-factor enrolment could not be read or saved.');
        }

        return (int) $result;
    }

    /**
     * Find a record by ID.
     *
     * @param  int  $id
     * @return object|null
     */
    public static function find($id)
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        return static::row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id)
        );
    }

    /**
     * Get the (single) two-factor record for a user, if any. A cancelled
     * setup (empty_as_read()) is not one.
     *
     * @param  int  $user_id
     * @return object|null
     */
    public static function for_user($user_id)
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        return static::row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE user_id = %d AND (secret <> '' OR confirmed_at IS NOT NULL)", (int) $user_id)
        );
    }

    /**
     * Get the pending (not-yet-confirmed) record for a user, if any.
     *
     * @param  int  $user_id
     * @return object|null
     */
    public static function pending_for_user($user_id)
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        return static::row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE user_id = %d AND confirmed_at IS NULL AND secret <> ''",
                (int) $user_id
            )
        );
    }

    /**
     * Get the confirmed (fully enabled) record for a user, if any.
     *
     * @param  int  $user_id
     * @return object|null
     */
    public static function confirmed_for_user($user_id)
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        return static::row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE user_id = %d AND confirmed_at IS NOT NULL",
                (int) $user_id
            )
        );
    }

    /**
     * Create a two-factor record.
     *
     * Encrypts `secret` and hashes any `recovery_codes` array before
     * persisting.
     *
     * @return int|false Inserted ID or false on failure.
     */
    public static function create(array $data)
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();
        $now = current_time('mysql');

        if (isset($data['secret'])) {
            $data['secret'] = static::encrypt((string) $data['secret']);
        }

        if (isset($data['recovery_codes']) && is_array($data['recovery_codes'])) {
            $data['recovery_codes'] = static::encode_recovery_codes($data['recovery_codes']);
        }

        $data['created_at'] = $now;
        $data['updated_at'] = $now;

        $result = $wpdb->insert($table, $data);

        return $result !== false ? $wpdb->insert_id : false;
    }

    /**
     * Save a setup that waits for its first code, in place of an unfinished
     * one: its row stays, so setting up again does not reset the attempts.
     *
     * @param  string[]  $codes  The plain recovery codes.
     * @return bool False when it was not saved, or the user has a confirmed one.
     */
    public static function set_up(int $user_id, string $secret, array $codes): bool
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();
        $now = current_time('mysql');
        $encrypted = static::encrypt($secret);
        if ($encrypted === '') {
            return false;
        }

        $saved = $wpdb->query($wpdb->prepare(
            "INSERT INTO `{$table}` (user_id, secret, recovery_codes, created_at, updated_at) VALUES (%d, %s, %s, %s, %s)
             ON DUPLICATE KEY UPDATE secret = IF(confirmed_at IS NULL, VALUES(secret), secret),
                 recovery_codes = IF(confirmed_at IS NULL, VALUES(recovery_codes), recovery_codes),
                 updated_at = IF(confirmed_at IS NULL, VALUES(updated_at), updated_at)",
            $user_id,
            $encrypted,
            static::encode_recovery_codes($codes),
            $now,
            $now
        ));

        // Read back: the count of changed rows depends on the connection's
        // flags, and the row of a confirmed enrolment stays as it is.
        return $saved !== false && static::pending_for_user($user_id)?->secret === $encrypted;
    }

    /**
     * Update a record. Encrypts/hashes secret + recovery_codes when present.
     *
     * @param  int  $id
     * @return bool
     */
    public static function update($id, array $data)
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        if (isset($data['secret'])) {
            $data['secret'] = static::encrypt((string) $data['secret']);
        }

        if (isset($data['recovery_codes']) && is_array($data['recovery_codes'])) {
            $data['recovery_codes'] = static::encode_recovery_codes($data['recovery_codes']);
        }

        $data['updated_at'] = current_time('mysql');

        return $wpdb->update($table, $data, ['id' => (int) $id]) !== false;
    }

    /**
     * Mark a pending record confirmed (2FA fully enabled) and record the time
     * step of the code that confirmed it, only if the record is still as it
     * was read: false when it is gone or already confirmed.
     *
     * @throws TwoFactorUnavailable when it could not be saved.
     */
    public static function confirm(object $record, int $step): bool
    {
        $now = current_time('mysql');

        return self::written(\Escalated\Escalated::db()->update(static::table(), [
            'confirmed_at' => $now,
            'last_used_step' => $step,
            'updated_at' => $now,
        ], ['confirmed_at' => null] + static::as_read($record))) === 1;
    }

    /**
     * Delete a record by ID.
     *
     * @param  int  $id
     * @return bool
     */
    public static function delete($id)
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        return $wpdb->delete($table, ['id' => (int) $id]) !== false;
    }

    /**
     * Delete all records for a user.
     *
     * @param  int  $user_id
     * @return bool
     */
    public static function delete_for_user($user_id)
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        return $wpdb->delete($table, ['user_id' => (int) $user_id]) !== false;
    }

    /**
     * Whether the given record is confirmed.
     *
     * @param  object|null  $record
     * @return bool
     */
    public static function is_confirmed($record)
    {
        return $record !== null && ! empty($record->confirmed_at);
    }

    /**
     * Decrypt and return the raw base32 secret from a record.
     *
     * @param  object  $record
     * @return string
     */
    public static function secret_of($record)
    {
        return static::decrypt((string) $record->secret);
    }

    /**
     * Consume a single-use recovery code for a record.
     *
     * If the code matches a stored hash it is removed from the set and the
     * record persisted, returning true. Otherwise returns false and the set
     * is left untouched.
     *
     * @param  int  $id
     * @param  string  $plain_code
     * @return bool
     */
    public static function consume_recovery_code($id, $plain_code)
    {
        return static::use_recovery_code((int) $id, (string) $plain_code) !== null;
    }

    /**
     * consume_recovery_code(), returning how many codes are left, or null for
     * a code that is not valid. The update is conditional on the codes just
     * read, so two requests racing with one code cannot both pass. When
     * another code was used in between, this one is tried again.
     *
     * @throws TwoFactorUnavailable
     */
    public static function use_recovery_code(int $id, string $plain_code): ?int
    {
        $wpdb = \Escalated\Escalated::db();

        for ($try = 0; $try < 3; $try++) {
            $record = static::find($id);
            $hashes = $record ? static::recovery_hashes_without($record, $plain_code) : null;
            if ($hashes === null) {
                return null;
            }

            $updated = self::written($wpdb->update(
                static::table(),
                [
                    'recovery_codes' => wp_json_encode($hashes),
                    'updated_at' => current_time('mysql'),
                ],
                ['id' => $id, 'recovery_codes' => $record->recovery_codes]
            ));
            if ($updated === 1) {
                return count($hashes);
            }
        }

        throw new TwoFactorUnavailable('The recovery codes kept changing.');
    }

    /**
     * The stored hashes without a recovery code, or null when it is not one
     * of them. Nothing is saved.
     *
     * @return string[]|null
     */
    public static function recovery_hashes_without(object $record, string $plain_code): ?array
    {
        $hashes = static::decode_recovery_hashes($record->recovery_codes);
        $index = array_search(static::hash_recovery_code($plain_code), $hashes, true);
        if ($index === false) {
            return null;
        }
        unset($hashes[$index]);

        return array_values($hashes);
    }

    /**
     * Delete a record only if it is still as it was read: false when a code
     * was used, or a setup confirmed, since. One statement, so it needs no
     * transaction.
     */
    public static function delete_as_read(object $record): bool
    {
        return self::written(\Escalated\Escalated::db()->delete(static::table(), static::as_read($record))) === 1;
    }

    /**
     * Cancel an unfinished setup only if it is still as it was read. Its row
     * stays without a secret, so that a new setup does not reset the attempts.
     */
    public static function empty_as_read(object $record): bool
    {
        return self::written(\Escalated\Escalated::db()->update(static::table(), [
            'secret' => '',
            'recovery_codes' => static::encode_recovery_codes([]),
            'updated_at' => current_time('mysql'),
        ], static::as_read($record))) === 1;
    }

    /**
     * Replace the recovery codes only if the record is still as it was read,
     * and record the time step of the code that allowed it, if any.
     *
     * @param  string[]  $codes  The new plain codes.
     */
    public static function replace_codes_as_read(object $record, array $codes, ?int $step): bool
    {
        return self::written(\Escalated\Escalated::db()->update(static::table(), [
            'recovery_codes' => static::encode_recovery_codes($codes),
            'last_used_step' => $step ?? $record->last_used_step,
            'updated_at' => current_time('mysql'),
        ], static::as_read($record))) === 1;
    }

    /**
     * What using a code, confirming a setup or replacing it changes, without
     * a column that could not be added yet (has_all_columns()).
     */
    private static function as_read(object $record): array
    {
        return array_intersect_key((array) $record, array_flip(['id', 'secret', 'confirmed_at', 'last_used_step', 'recovery_codes']));
    }

    /**
     * Record a TOTP time step as used: true only when it is later than the
     * last one accepted (a conditional update, so a race cannot reuse it).
     */
    public static function claim_step(int $id, int $step): bool
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        $updated = self::written($wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET last_used_step = %d, updated_at = %s WHERE id = %d AND (last_used_step IS NULL OR last_used_step < %d)",
            $step,
            current_time('mysql'),
            $id,
            $step
        )));

        return $updated === 1;
    }

    /**
     * Count an attempt with a code: false past `$limit` attempts in `$window`
     * seconds. The count is on the enrolment's row and changes in one
     * statement, so simultaneous requests cannot exceed the limit. A row that
     * is gone has no code to try and is not limited.
     *
     * @throws TwoFactorUnavailable also while has_all_columns() is false, so
     *                              that every kind of code is refused then.
     */
    public static function count_attempt(object $record, int $limit, int $window): bool
    {
        if (! property_exists($record, 'last_used_step')) {
            Activator::recheck_tables();
            throw new TwoFactorUnavailable('The two-factor table is incomplete.');
        }
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();
        $now = time();

        $counted = self::written($wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET attempts = CASE WHEN attempts_reset_at > %d THEN attempts + 1 ELSE 1 END,
                 attempts_reset_at = CASE WHEN attempts_reset_at > %d THEN attempts_reset_at ELSE %d END
             WHERE id = %d AND (attempts_reset_at <= %d OR attempts < %d)",
            $now,
            $now,
            $now + $window,
            // By id, as every other write: updating by user_id can deadlock
            // with a removal.
            (int) $record->id,
            $now,
            $limit
        )));

        return $counted === 1 || static::find($record->id) === null;
    }

    /** Whether the columns added since the table's first version exist. */
    public static function has_all_columns(): bool
    {
        $columns = \Escalated\Escalated::db()->get_col('SHOW COLUMNS FROM '.static::table());

        return array_diff(['last_used_step', 'attempts', 'attempts_reset_at'], $columns) === [];
    }

    /**
     * Number of unused recovery codes remaining on a record.
     *
     * @param  object  $record
     * @return int
     */
    public static function remaining_recovery_codes($record)
    {
        return count(static::decode_recovery_hashes($record->recovery_codes));
    }

    /**
     * Encode a list of plain recovery codes into a JSON array of hashes.
     *
     * @param  string[]  $codes
     * @return string
     */
    protected static function encode_recovery_codes(array $codes)
    {
        $hashes = array_map([static::class, 'hash_recovery_code'], $codes);

        return wp_json_encode(array_values($hashes));
    }

    /**
     * Decode the stored recovery_codes column into an array of hashes.
     *
     * @param  string|null  $stored
     * @return string[]
     */
    protected static function decode_recovery_hashes($stored)
    {
        if (empty($stored)) {
            return [];
        }

        $decoded = json_decode($stored, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Hash a recovery code for storage/comparison (case-insensitive).
     *
     * @param  string  $code
     * @return string
     */
    public static function hash_recovery_code($code)
    {
        return hash('sha256', strtoupper(trim($code)));
    }

    /**
     * Encrypt a value for at-rest storage.
     *
     * @return string Base64(iv . ciphertext).
     */
    public static function encrypt(string $plaintext): string
    {
        $key = static::encryption_key();
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plaintext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);

        if ($cipher === false) {
            return '';
        }

        return base64_encode($iv.$cipher);
    }

    /**
     * Decrypt a value produced by {@see encrypt()}.
     */
    public static function decrypt(string $ciphertext): string
    {
        $raw = base64_decode($ciphertext, true);

        if ($raw === false || strlen($raw) <= 16) {
            return '';
        }

        $key = static::encryption_key();
        $iv = substr($raw, 0, 16);
        $cipher = substr($raw, 16);
        $plain = openssl_decrypt($cipher, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);

        return $plain === false ? '' : $plain;
    }

    /**
     * Derive a stable 32-byte encryption key from the WordPress salts.
     */
    protected static function encryption_key(): string
    {
        $salt = function_exists('wp_salt') ? wp_salt('auth') : 'escalated-fallback-salt';

        return hash('sha256', $salt.'|escalated_two_factor', true);
    }
}
