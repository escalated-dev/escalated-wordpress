<?php

use PHPUnit\Framework\TestCase;

class Test_Uninstall extends TestCase
{
    public function test_uninstall_removes_versions_and_mail_secret(): void
    {
        $fixture = __DIR__.'/fixtures/uninstall-options.php';
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($fixture), $output, $status);
        $this->assertSame(0, $status);
        $this->assertSame(['host_option'], json_decode(implode('', $output), true, flags: JSON_THROW_ON_ERROR));
    }
}
