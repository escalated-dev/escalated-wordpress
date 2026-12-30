<?php

// Run the uninstall entry point with an in-memory option store and no database.
// With the argument "separate", Escalated's tables have their own connection.
// With "failing", contacts cannot be updated; with "unreadable", the settings
// cannot be read.
define('WP_UNINSTALL_PLUGIN', true);

$options = array_fill_keys([
    'escalated_version',
    'escalated_schema_version',
    'escalated_two_factor_table_retry_at',
    'escalated_incomplete_tables',
    'escalated_scheduler_heartbeat',
    'escalated_email_inbound_secret',
    'escalated_imap_offset',
    'host_option',
], true);

function delete_option($name)
{
    global $options;
    unset($options[$name]);
}

function remove_role($name) {}

function get_role($name)
{
    return null;
}

class wpdb
{
    public static array $queries = [];

    public $prefix = 'example_';

    public $last_error = '';

    public function __construct(private string $user, private string $password, private string $name, private string $host) {}

    public function set_prefix($prefix)
    {
        $this->prefix = $prefix;
    }

    public function get_var($sql)
    {
        if (($GLOBALS['argv'][1] ?? '') === 'unreadable') {
            $this->last_error = 'Lost connection';

            return null;
        }

        return str_contains($sql, "{$this->prefix}escalated_settings") ? '["bounced@example.test"]' : null;
    }

    public function prepare($sql, ...$values)
    {
        return vsprintf(str_replace('%s', "'%s'", $sql), $values);
    }

    public function query($sql)
    {
        self::$queries["{$this->user}:{$this->password}@{$this->host}/{$this->name}"][] = $sql;

        return ($GLOBALS['argv'][1] ?? '') === 'failing' && str_starts_with($sql, 'UPDATE') ? false : 1;
    }
}

foreach (['DB_USER' => 'wp', 'DB_PASSWORD' => 'secret', 'DB_HOST' => 'localhost'] as $name => $value) {
    define($name, $value);
}
if (($argv[1] ?? '') === 'separate') {
    define('ESCALATED_DB_NAME', 'support');
    define('ESCALATED_DB_USER', 'support_user');
    define('ESCALATED_DB_PREFIX', 'desk_');
}
$wpdb = new wpdb(DB_USER, DB_PASSWORD, 'wordpress', DB_HOST);

require dirname(__DIR__, 2).'/uninstall.php';

echo json_encode(['options' => array_keys($options), 'queries' => wpdb::$queries]);
