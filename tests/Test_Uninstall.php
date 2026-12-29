<?php

use PHPUnit\Framework\TestCase;

class Test_Uninstall extends TestCase
{
    public function test_uninstall_removes_versions_mail_secret_and_two_factor_enrolments(): void
    {
        $fixture = __DIR__.'/fixtures/uninstall-options.php';
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($fixture), $output, $status);
        $this->assertSame(0, $status);
        $result = json_decode(implode('', $output), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['host_option'], $result['options']);
        $this->assertContains('DROP TABLE IF EXISTS example_escalated_two_factors', $result['queries']);
    }
}
