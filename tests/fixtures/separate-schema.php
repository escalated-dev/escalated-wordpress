<?php

// Create the plugin's tables on its own connection in a process that has not
// loaded WordPress's upgrade file. A copy of what that file does to globals
// stands in for it. Prints "ok", or what went wrong.
class wpdb
{
    public $prefix;

    public function __construct(public string $name)
    {
        $this->prefix = $name.'_';
    }

    public function get_charset_collate()
    {
        return "COLLATE {$this->name}";
    }
}

$directory = sys_get_temp_dir().'/escalated_'.bin2hex(random_bytes(6)).'/';
mkdir($directory.'wp-admin/includes', 0777, true);
$upgrade = $directory.'wp-admin/includes/upgrade.php';
file_put_contents($upgrade, '<?php global $wpdb, $charset_collate; $charset_collate = $wpdb->get_charset_collate();');
define('ABSPATH', $directory);

function dbDelta($sql, $execute = true)
{
    global $wpdb, $created, $wrong;
    $created++;
    if ($wpdb->name !== 'plugin' || ! str_contains($sql, 'CREATE TABLE plugin_escalated_') || ! str_ends_with($sql, 'COLLATE plugin;')) {
        $wrong[] = "{$wpdb->name}: ".substr($sql, 0, 60).' ... '.substr($sql, -30);
    }

    return [];
}

$includes = dirname(__DIR__, 2).'/includes/';
foreach (['class-escalated.php', 'class-activator.php', 'Services/TicketAccess.php', 'Services/TicketSnoozeService.php', 'Models/SavedView.php'] as $file) {
    require_once $includes.$file;
}

$wpdb = $site = new wpdb('site');
$created = 0;
$wrong = [];
(new ReflectionProperty(Escalated\Escalated::class, 'db'))->setValue(null, new wpdb('plugin'));
$snooze = (new ReflectionClass(Escalated\Services\TicketSnoozeService::class))->newInstanceWithoutConstructor();
$create = [
    'first' => fn () => (new ReflectionMethod(Escalated\Activator::class, 'create_tables'))->invoke(null),
    'newsletters' => fn () => Escalated\Activator::create_newsletter_tables(),
    'saved views' => fn () => Escalated\Models\SavedView::ensure_table(),
    'snoozing' => fn () => (new ReflectionMethod($snooze, 'ensure_meta_table'))->invoke($snooze),
];
foreach ($create as $name => $run) {
    $before = $created;
    $run();
    if ($created === $before || $wpdb !== $site) {
        $wrong[] = "{$name}: ".($wpdb === $site ? 'no tables' : 'the global connection was replaced');
    }
}

unlink($upgrade);
rmdir($directory.'wp-admin/includes');
rmdir($directory.'wp-admin');
rmdir($directory);
echo $wrong === [] ? 'ok' : implode("\n", array_slice($wrong, 0, 5));
