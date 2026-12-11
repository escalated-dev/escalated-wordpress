<?php

use Escalated\Support\SecretBox;

/**
 * SecretBox: authenticated encryption at rest for AI keys and logged content.
 */
class Test_Secret_Box extends WP_UnitTestCase
{
    public function test_round_trips_and_never_stores_the_plain_text(): void
    {
        $sealed = SecretBox::seal('sk-very-secret', 'ctx');

        $this->assertStringStartsWith('esb1:', $sealed);
        $this->assertStringNotContainsString('sk-very-secret', $sealed);
        $this->assertSame('sk-very-secret', SecretBox::open($sealed, 'ctx'));
        $this->assertNotSame($sealed, SecretBox::seal('sk-very-secret', 'ctx'), 'Each seal uses a fresh nonce.');
    }

    public function test_refuses_another_context_a_tampered_value_and_plain_text(): void
    {
        $sealed = SecretBox::seal('secret', 'one');

        $this->assertNull(SecretBox::open($sealed, 'two'));

        $raw = base64_decode(substr($sealed, 5));
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
        $this->assertNull(SecretBox::open('esb1:'.base64_encode($raw), 'one'));

        $this->assertNull(SecretBox::open('secret', 'one'));
        $this->assertNull(SecretBox::open(null, 'one'));
        $this->assertNull(SecretBox::open('esb1:not base64!', 'one'));
    }
}
