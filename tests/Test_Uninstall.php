<?php

use PHPUnit\Framework\TestCase;

class Test_Uninstall extends TestCase
{
    /** @dataProvider connections */
    public function test_uninstall_removes_options_and_only_the_plugins_own_tables(string $argument, string $connection, string $prefix): void
    {
        $fixture = __DIR__.'/fixtures/uninstall-options.php';
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($fixture).' '.$argument, $output, $status);
        $this->assertSame(0, $status);
        $result = json_decode(implode('', $output), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['host_option'], $result['options']);
        $this->assertSame([$connection], array_keys($result['queries']));
        $this->assertContains("DROP TABLE IF EXISTS {$prefix}escalated_two_factors", $result['queries'][$connection]);
        $this->assertSame([], array_values(array_filter(self::tables_of_removed_rows(), fn ($table) => ! in_array("DROP TABLE IF EXISTS {$prefix}{$table}", $result['queries'][$connection], true))));
        $first = array_shift($result['queries'][$connection]);
        $this->assertStringStartsWith("UPDATE {$prefix}escalated_contacts SET marketing_opt_out_at = ", $first);
        $this->assertStringContainsString("email = 'bounced@example.test'", $first);
        foreach ($result['queries'][$connection] as $query) {
            $this->assertStringStartsWith("DROP TABLE IF EXISTS {$prefix}escalated_", $query);
        }
    }

    /**
     * @testWith ["failing"]
     *           ["unreadable"]
     */
    public function test_the_bounced_addresses_stay_when_their_contacts_cannot_be_opted_out(string $case): void
    {
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/fixtures/uninstall-options.php').' '.$case, $output, $status);
        $this->assertSame(0, $status);
        $queries = json_decode(implode('', $output), true, flags: JSON_THROW_ON_ERROR)['queries']['wp:secret@localhost/wordpress'];
        $this->assertContains('DROP TABLE IF EXISTS example_escalated_tickets', $queries);
        $this->assertNotContains('DROP TABLE IF EXISTS example_escalated_settings', $queries);
        $this->assertContains("DELETE FROM example_escalated_settings WHERE option_key <> 'newsletter.suppressed_emails'", $queries);
    }

    /** Every table with the id of a ticket, reply, tag, department or side conversation. */
    private static function tables_of_removed_rows(): array
    {
        $schema = file_get_contents(dirname(__DIR__).'/includes/class-activator.php');
        preg_match_all('/CREATE TABLE \{\$prefix\}(\w+) \((.*?)\) \$charset_collate/s', $schema, $tables, PREG_SET_ORDER);
        $tables = array_filter($tables, fn ($table) => preg_match('/^\s*((ticket|tag|department|side_conversation|reply)_id|attachable_id|auditable_id)\s/m', $table[2]) === 1);
        self::assertGreaterThan(10, count($tables));

        // TicketSnoozeService creates the last one.
        return [...array_map(fn ($table) => 'escalated_'.$table[1], array_values($tables)), 'escalated_ticket_meta'];
    }

    public static function connections(): array
    {
        return [
            'WordPress database' => ['shared', 'wp:secret@localhost/wordpress', 'example_'],
            'separate database' => ['separate', 'support_user:secret@localhost/support', 'desk_'],
        ];
    }
}
