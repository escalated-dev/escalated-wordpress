<?php

// Run the uninstall entry point with an in-memory option store and no database.
define('WP_UNINSTALL_PLUGIN', true);

$options = array_fill_keys([
    'escalated_version',
    'escalated_schema_version',
    'escalated_two_factor_table_retry_at',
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

$wpdb = new class
{
    public $prefix = 'example_';

    public $queries = [];

    public function query($sql)
    {
        $this->queries[] = $sql;
    }
};

require dirname(__DIR__, 2).'/uninstall.php';

echo json_encode(['options' => array_keys($options), 'queries' => $wpdb->queries]);
