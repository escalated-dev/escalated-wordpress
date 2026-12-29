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
        foreach ($result['queries'][$connection] as $query) {
            $this->assertStringStartsWith("DROP TABLE IF EXISTS {$prefix}escalated_", $query);
        }
    }

    public static function connections(): array
    {
        return [
            'WordPress database' => ['shared', 'wp:secret@localhost/wordpress', 'example_'],
            'separate database' => ['separate', 'support_user:secret@localhost/support', 'desk_'],
        ];
    }
}
