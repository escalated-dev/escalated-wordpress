<?php

use Escalated\Activator;
use Escalated\Admin\Admin_Settings;
use Escalated\Cron\ImapPoll;
use Escalated\Escalated;
use Escalated\Mail\ImapMailbox;
use Escalated\Mail\Inbound_Message;
use Escalated\Mail\Sender_Authentication;
use Escalated\Models\Setting;

class Test_Imap_Poll extends WP_UnitTestCase
{
    public function test_admin_saves_a_password_verbatim_and_disables_polling_for_invalid_hosts(): void
    {
        $settings = new Admin_Settings;
        $input = [
            'inbound_email_enabled' => '1',
            'inbound_email_imap_enabled' => '1',
            'inbound_email_server' => 'mail.example.org',
            'inbound_email_username' => 'support',
            'inbound_email_password' => 'abc%20def',
            'inbound_email_encryption' => 'tls',
            'inbound_email_port' => '143',
        ];
        $settings->persist($input);
        $this->assertSame('abc%20def', Setting::get('inbound_email_password'));
        $this->assertSame('escalated_every_minute', wp_get_schedule('escalated_poll_imap'));
        $input['inbound_email_password'] = '********';
        $input['inbound_email_server'] = 'new.example.org';
        $this->assertArrayHasKey('inbound_email_imap_enabled', $settings->persist($input));
        $this->assertSame('mail.example.org', Setting::get('inbound_email_server'));
        $this->assertFalse(wp_next_scheduled('escalated_poll_imap'));
        $input['inbound_email_password'] = 'another password';
        $input['inbound_email_server'] = 'not a host';
        $this->assertArrayHasKey('inbound_email_imap_enabled', $settings->persist($input));
        $this->assertFalse(wp_next_scheduled('escalated_poll_imap'));
    }

    public function test_multipart_mail_keeps_ordered_delivery_and_authentication_headers(): void
    {
        $header = "From: bob@example.org\r\nTo: help@example.org\r\n".
            "Delivered-To: inbox@example.org\r\nDelivered-To: second@example.org\r\n".
            "Authentication-Results: mx.example.org;\r\n dmarc=fail header.from=example.org\r\n".
            "Authentication-Results: mx.example.org; dmarc=pass header.from=example.org\r\n".
            "Subject: =?UTF-8?Q?Hello_=C3=A9?=\r\nIn-Reply-To: <parent@example.org>\r\n";
        $structure = (object) ['type' => 1, 'parts' => [
            (object) ['type' => 1, 'parts' => [
                (object) ['type' => 0, 'subtype' => 'PLAIN', 'encoding' => 4],
                (object) ['type' => 0, 'subtype' => 'HTML', 'encoding' => 0],
            ]],
            (object) ['type' => 3, 'subtype' => 'PDF', 'encoding' => 3, 'dparameters' => [
                (object) ['attribute' => 'filename', 'value' => 'file.pdf'],
            ]],
        ]];
        $message = ImapMailbox::parse($header, $structure, static fn ($part) => [
            '1.1' => 'Hello=21', '1.2' => '<b>Hello!</b>', '2' => 'YWJj',
        ][$part], '<fallback@example.org>');
        $this->assertSame('bob@example.org', $message->fromEmail);
        $this->assertSame('Hello é', $message->subject);
        $this->assertSame('Hello!', $message->bodyText);
        $this->assertSame('<b>Hello!</b>', $message->bodyHtml);
        $this->assertSame('abc', $message->attachments[0]['content']);
        $this->assertSame('file.pdf', $message->attachments[0]['name']);
        $this->assertSame('<fallback@example.org>', $message->messageId);
        $this->assertSame('<parent@example.org>', $message->inReplyTo);
        $this->assertSame(['help@example.org', 'inbox@example.org', 'second@example.org'], $message->recipient_addresses());
        $this->assertFalse(Sender_Authentication::passes($message->authentication, 'example.org', ['mx.example.org']));
        $this->assertNotNull($message->authentication);
    }

    public function test_an_interrupted_acknowledgement_does_not_open_a_second_ticket(): void
    {
        Setting::set('inbound_email_enabled', '1');
        Setting::set('inbound_email_imap_enabled', '1');
        $mailbox = new class extends ImapMailbox
        {
            public array $seen = [];

            public function poll(callable $deliver): void
            {
                foreach (['failed', 'accepted', 'accepted'] as $key) {
                    $message = new Inbound_Message('bob@example.org', null, 'help@example.org', 'Mailbox test', 'Hello', null, "<$key@imap.example.org>");
                    if ($deliver($message)) {
                        $this->seen[] = $key;
                    }
                }
            }
        };
        $db = Escalated::db();
        $db->insert(Escalated::table('inbound_emails'), [
            'message_id' => '<failed@imap.example.org>', 'from_email' => 'bob@example.org',
            'to_email' => 'help@example.org', 'subject' => 'Failed', 'adapter' => 'imap',
            'status' => 'failed', 'created_at' => current_time('mysql'),
        ]);
        $query = 'SELECT COUNT(*) FROM '.Escalated::table('tickets');
        $before = (int) $db->get_var($query);
        (new ImapPoll($mailbox))->run();
        $this->assertSame(['accepted', 'accepted'], $mailbox->seen);
        $this->assertSame($before + 1, (int) $db->get_var($query));
        Setting::set('inbound_email_imap_enabled', '0');
        (new ImapPoll($mailbox))->run();
        $this->assertCount(2, $mailbox->seen);
    }

    public function test_polling_needs_a_receipt_before_creating_a_ticket(): void
    {
        $message = new Inbound_Message('bob@example.org', null, 'help@example.org', 'No receipt', 'Hello', null, '<unlogged@imap.example.org>');
        $block = static fn ($sql) => str_starts_with($sql, 'INSERT INTO `'.Escalated::table('inbound_emails').'`') ? '' : $sql;
        $query = 'SELECT COUNT(*) FROM '.Escalated::table('tickets');
        $before = (int) Escalated::db()->get_var($query);
        add_filter('query', $block);
        try {
            (new \Escalated\Services\InboundEmailService)->process($message, 'imap');
        } finally {
            remove_filter('query', $block);
        }
        $this->assertSame($before, (int) Escalated::db()->get_var($query));
    }

    public function test_existing_webhook_sites_must_opt_in_to_polling(): void
    {
        $schedule = new ReflectionMethod(Activator::class, 'schedule_cron_events');
        Setting::set('inbound_email_enabled', '1');
        Setting::set('inbound_email_server', 'mail.example.org');
        Setting::set('inbound_email_username', 'support');
        Setting::set('inbound_email_password', 'example');
        Setting::set('inbound_email_encryption', 'ssl');
        Setting::set('inbound_email_port', '993');
        Setting::delete('inbound_email_imap_enabled');
        $schedule->invoke(null);
        $this->assertFalse(wp_next_scheduled('escalated_poll_imap'));

        Setting::set('inbound_email_imap_enabled', '1');
        $schedule->invoke(null);
        $this->assertSame('escalated_every_minute', wp_get_schedule('escalated_poll_imap'));

        Setting::set('inbound_email_enabled', '0');
        $schedule->invoke(null);
        $this->assertFalse(wp_next_scheduled('escalated_poll_imap'));
    }
}
