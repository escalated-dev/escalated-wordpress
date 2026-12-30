<?php

namespace Escalated\Models;

use Escalated\Escalated;

class ApiToken
{
    /**
     * Get the table name.
     *
     * @return string
     */
    public static function table()
    {
        return Escalated::table('api_tokens');
    }

    /**
     * Find an API token record by ID.
     *
     * @param  int  $id
     * @return object|null
     */
    public static function find($id)
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id)
        );
    }

    /**
     * Create a new API token record.
     *
     * @return int|false Inserted ID or false on failure.
     */
    public static function create(array $data)
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();
        $now = current_time('mysql');

        // Encode abilities if passed as an array.
        if (isset($data['abilities']) && is_array($data['abilities'])) {
            $data['abilities'] = wp_json_encode($data['abilities']);
        }

        $data['created_at'] = $now;
        $data['updated_at'] = $now;

        $result = $wpdb->insert($table, $data);

        return $result !== false ? $wpdb->insert_id : false;
    }

    /**
     * Update an API token record.
     *
     * @param  int  $id
     * @return bool
     */
    public static function update($id, array $data)
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        // Encode abilities if passed as an array.
        if (isset($data['abilities']) && is_array($data['abilities'])) {
            $data['abilities'] = wp_json_encode($data['abilities']);
        }

        $data['updated_at'] = current_time('mysql');

        return $wpdb->update($table, $data, ['id' => $id]) !== false;
    }

    /**
     * Delete an API token record.
     *
     * @param  int  $id
     * @return bool
     */
    public static function delete($id)
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        return $wpdb->delete($table, ['id' => $id]) !== false;
    }

    /**
     * Get all API tokens with optional filters.
     *
     * @return array
     */
    public static function all(array $filters = [])
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();
        $where = ['1=1'];
        $values = [];

        if (! empty($filters['user_id'])) {
            $where[] = 'user_id = %d';
            $values[] = (int) $filters['user_id'];
        }

        $where_clause = implode(' AND ', $where);
        $sql = "SELECT * FROM {$table} WHERE {$where_clause} ORDER BY created_at DESC";

        if (! empty($values)) {
            $sql = $wpdb->prepare($sql, $values);
        }

        return $wpdb->get_results($sql) ?: [];
    }

    /**
     * Generate and store a new API token for a user.
     *
     * @param  int  $user_id
     * @param  string  $name  Human-readable token name.
     * @param  array  $abilities  Allowed abilities. Default ['*'] for all.
     * @param  string|null  $kind  What made the token: null for the API tokens
     *                             screen and sign-in, self::KIND_MCP for the
     *                             "Connect an AI assistant" page.
     * @return array|false {
     *
     * @type string $token  The plain-text token (only available at creation time).
     * @type object $record The stored database record.
     *              } or false on failure.
     */
    public static function create_token($user_id, $name, $abilities = ['*'], $kind = null)
    {
        // Generate a random 64-character token.
        $plain_token = bin2hex(random_bytes(32));

        // Store the SHA-256 hash.
        $token_hash = hash('sha256', $plain_token);

        $data = [
            'user_id' => (int) $user_id,
            'name' => $name,
            'token' => $token_hash,
            'abilities' => $abilities,
        ];
        if ($kind !== null) {
            $data['kind'] = (string) $kind;
        }

        $id = static::create($data);

        if ($id === false) {
            return false;
        }

        $record = static::find($id);

        return [
            'token' => $plain_token,
            'record' => $record,
        ];
    }

    /**
     * Find an API token record by plain-text token.
     *
     * Hashes the token with SHA-256 and looks up the hash.
     *
     * @param  string  $plain_token
     * @return object|null
     */
    public static function find_by_token($plain_token)
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();
        $token_hash = hash('sha256', $plain_token);

        $record = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE token = %s", $token_hash)
        );

        if ($record) {
            return $record;
        }

        $legacy_record = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE token = %s", $plain_token)
        );

        if (! $legacy_record) {
            return null;
        }

        static::update($legacy_record->id, ['token' => $token_hash]);
        $legacy_record->token = $token_hash;

        return $legacy_record;
    }

    /**
     * Check if a token record has a specific ability.
     *
     * @param  object  $record  The API token record.
     * @param  string  $ability  The ability to check for.
     * @return bool
     */
    public static function has_ability($record, $ability)
    {
        $abilities = json_decode($record->abilities, true);

        if (! is_array($abilities)) {
            return false;
        }

        // Wildcard means all abilities are granted.
        if (in_array('*', $abilities, true)) {
            return true;
        }

        return in_array($ability, $abilities, true);
    }

    /**
     * The name of the tokens the password sign-in (auth/login, auth/register)
     * issues. Tokens made by hand cannot take it.
     */
    public const SIGN_IN_NAME = 'flutter-app';

    /**
     * Whether the password sign-in issued the token. Its name says so, and
     * no other kind of token has only the `customer` ability.
     */
    public static function is_sign_in(object $record): bool
    {
        return empty($record->kind)
            && ($record->name === self::SIGN_IN_NAME || json_decode((string) $record->abilities, true) === ['customer']);
    }

    /**
     * Sign a user out of the apps they signed in to with their password.
     * Tokens made on the API tokens screen, for a browser extension or for an
     * AI assistant stay until they are revoked. False when a token could not
     * be looked up or deleted.
     */
    public static function delete_sign_in_tokens(int $user_id): bool
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();
        // get_results() does not tell a failed query from an empty result.
        if ($wpdb->query($wpdb->prepare("SELECT * FROM {$table} WHERE user_id = %d", $user_id)) === false) {
            return false;
        }

        $done = true;
        foreach ($wpdb->last_result as $record) {
            if (self::is_sign_in($record)) {
                $done = static::delete($record->id) && $done;
            }
        }

        return $done;
    }

    /**
     * Replace the token's secret on the same row, so deleting the token by id
     * also ends a refresh made meanwhile. Null when this secret is no longer
     * valid: the token was deleted or already refreshed. False when it could
     * not be saved and the old secret still works.
     */
    public static function rotate(object $record): string|false|null
    {
        $plain_token = bin2hex(random_bytes(32));
        $rotated = \Escalated\Escalated::db()->update(
            static::table(),
            ['token' => hash('sha256', $plain_token), 'updated_at' => current_time('mysql')],
            ['id' => $record->id, 'token' => $record->token]
        );

        if ($rotated === false) {
            return false;
        }

        return $rotated ? $plain_token : null;
    }

    /**
     * The kind of the tokens the "Connect an AI assistant" page makes. They
     * work only on the MCP endpoint (docs/mcp.md). Other tokens have no kind.
     */
    public const KIND_MCP = 'mcp';

    /** Whether the token was made for an MCP client. */
    public static function is_mcp($record): bool
    {
        return is_object($record) && isset($record->kind) && $record->kind === self::KIND_MCP;
    }

    /**
     * The abilities a token can be issued with, as in escalated-laravel:
     * `agent` for the agent routes, `admin` for the admin routes and `*`
     * for both.
     */
    public const ABILITIES = ['*', 'agent', 'admin'];

    /**
     * Scoped abilities the wp-admin token form issued before 1.6.9, and
     * what each still grants on the agent routes: 'agent' grants them all,
     * 'read' only GET/HEAD requests, 'reply' GET/HEAD plus replies and
     * notes. None of them grants the admin routes.
     */
    public const LEGACY_ABILITIES = [
        'tickets:write' => 'agent',
        'tickets:read' => 'read',
        'reports:read' => 'read',
        'replies:write' => 'reply',
    ];

    /**
     * Whether a token may call a route of the given level.
     *
     * @param  object  $record  The API token record.
     * @param  string  $level  'agent' or 'admin'.
     * @param  string  $method  The HTTP method of the request.
     * @param  string  $route  The matched REST route (e.g. /escalated/v1/tickets/ABC/reply).
     */
    public static function allows($record, string $level, string $method = 'GET', string $route = ''): bool
    {
        $abilities = json_decode((string) $record->abilities, true);

        if (! is_array($abilities)) {
            return false;
        }

        if (in_array('*', $abilities, true) || in_array($level, $abilities, true)) {
            return true;
        }

        if ($level !== 'agent') {
            return false;
        }

        $reading = in_array(strtoupper($method), ['GET', 'HEAD'], true);
        $replying = strtoupper($method) === 'POST' && preg_match('#/tickets/[^/]+/(reply|note)$#', $route) === 1;

        foreach ($abilities as $ability) {
            $grant = is_string($ability) ? (self::LEGACY_ABILITIES[$ability] ?? null) : null;
            if ($grant === 'agent' || ($grant !== null && $reading) || ($grant === 'reply' && $replying)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Update the last used timestamp and IP for a token.
     *
     * @param  int  $id
     * @param  string  $ip  Client IP address.
     * @return bool
     */
    public static function update_last_used($id, $ip)
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        return $wpdb->update(
            $table,
            [
                'last_used_at' => current_time('mysql'),
                'last_used_ip' => $ip,
                'updated_at' => current_time('mysql'),
            ],
            ['id' => $id]
        ) !== false;
    }

    /**
     * Get all tokens for a specific user.
     *
     * @param  int  $user_id
     * @return array
     */
    public static function for_user($user_id)
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE user_id = %d ORDER BY created_at DESC",
                $user_id
            )
        ) ?: [];
    }

    /**
     * Delete all expired tokens.
     *
     * @return int|false Number of deleted rows or false on error.
     */
    public static function delete_expired()
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();
        $now = current_time('mysql');

        return $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$table} WHERE expires_at IS NOT NULL AND expires_at < %s",
                $now
            )
        );
    }
}
