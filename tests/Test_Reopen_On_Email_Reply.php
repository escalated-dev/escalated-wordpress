<?php

/**
 * reopen_on_requester_reply / reopen_on_agent_reply: what an emailed reply
 * does to a resolved or closed ticket. Ported from escalated-laravel's
 * ReopenOnEmailReplyTest and RequesterQuotedReplyTest.
 */

use Escalated\Escalated;
use Escalated\Mail\Inbound_Message;
use Escalated\Mail\Message_Id_Util;
use Escalated\Mail\Sender_Authentication;
use Escalated\Models\Reply;
use Escalated\Models\Setting;
use Escalated\Models\Ticket;
use Escalated\Services\InboundEmailService;
use Escalated\Services\TicketService;

require_once __DIR__.'/Support/Agent_Reply_Test_Helpers.php';

class Test_Reopen_On_Email_Reply extends WP_UnitTestCase
{
    private const SECRET = 'test-secret';

    private const DOMAIN = 'support.example.com';

    private int $customer;

    private int $agent;

    public function set_up(): void
    {
        parent::set_up();
        \Escalated\Activator::activate();
        Agent_Reply_Test_Helpers::clean();

        update_option('escalated_email_inbound_secret', self::SECRET);
        update_option('escalated_email_domain', self::DOMAIN);
        Setting::set('agent_replies_enabled', '1');
        Setting::set('agent_replies_trusted_authserv_ids', 'mx.test');

        $this->customer = $this->factory->user->create(['role' => 'subscriber', 'user_email' => 'sam@customer.test']);
        $this->agent = $this->factory->user->create(['role' => 'escalated_agent', 'user_email' => 'dana@example.com']);
    }

    public function tear_down(): void
    {
        delete_option('escalated_email_inbound_secret');
        delete_option('escalated_email_domain');
        remove_all_filters('escalated_inbound_email_config');
        parent::tear_down();
    }

    /**
     * @dataProvider modes
     */
    public function test_follows_the_reopen_setting_for_each_kind_of_reply_and_each_value(string $kind, string $mode, string $from, string $expected): void
    {
        Setting::set("reopen_on_{$kind}_reply", $mode);
        $ticket = $this->ticket_in($from);

        $this->emailed_reply($kind, $ticket);

        $this->assertSame($expected, Ticket::find((int) $ticket->id)->status);
    }

    public function modes(): array
    {
        return [
            'requester, always, resolved' => ['requester', 'always', 'resolved', 'reopened'],
            'requester, always, closed' => ['requester', 'always', 'closed', 'reopened'],
            'requester, resolved_only, resolved' => ['requester', 'resolved_only', 'resolved', 'reopened'],
            'requester, resolved_only, closed' => ['requester', 'resolved_only', 'closed', 'closed'],
            'requester, never, resolved' => ['requester', 'never', 'resolved', 'resolved'],
            'requester, never, closed' => ['requester', 'never', 'closed', 'closed'],
            'agent, always, resolved' => ['agent', 'always', 'resolved', 'reopened'],
            'agent, always, closed' => ['agent', 'always', 'closed', 'reopened'],
            'agent, resolved_only, resolved' => ['agent', 'resolved_only', 'resolved', 'reopened'],
            'agent, resolved_only, closed' => ['agent', 'resolved_only', 'closed', 'closed'],
            'agent, never, resolved' => ['agent', 'never', 'resolved', 'resolved'],
            'agent, never, closed' => ['agent', 'never', 'closed', 'closed'],
        ];
    }

    public function test_reopens_on_requester_replies_and_leaves_agent_replies_alone_by_default(): void
    {
        $requester_ticket = $this->ticket_in('closed');
        $agent_ticket = $this->ticket_in('resolved');

        $this->emailed_reply('requester', $requester_ticket);
        $this->emailed_reply('agent', $agent_ticket);

        $this->assertSame('reopened', Ticket::find((int) $requester_ticket->id)->status);
        $this->assertSame('resolved', Ticket::find((int) $agent_ticket->id)->status);
    }

    public function test_falls_back_to_the_defaults_when_configuration_holds_an_unknown_value(): void
    {
        add_filter('escalated_inbound_email_config', static fn ($value, $key) => str_starts_with($key, 'reopen_on_') ? 'sometimes' : $value, 10, 2);
        $requester_ticket = $this->ticket_in('resolved');
        $agent_ticket = $this->ticket_in('resolved');

        $this->emailed_reply('requester', $requester_ticket);
        $this->emailed_reply('agent', $agent_ticket);

        $this->assertSame('reopened', Ticket::find((int) $requester_ticket->id)->status);
        $this->assertSame('resolved', Ticket::find((int) $agent_ticket->id)->status);
    }

    /**
     * @dataProvider overrides
     */
    public function test_lets_the_settings_page_override_configuration(string $kind, string $configured, string $saved, string $expected): void
    {
        add_filter('escalated_inbound_email_config', static fn ($value, $key) => $key === "reopen_on_{$kind}_reply" ? $configured : $value, 10, 2);
        Setting::set("reopen_on_{$kind}_reply", $saved);
        $ticket = $this->ticket_in('resolved');

        $this->emailed_reply($kind, $ticket);

        $this->assertSame($expected, Ticket::find((int) $ticket->id)->status);
    }

    public function overrides(): array
    {
        return [
            'requester: configured always, setting never' => ['requester', 'always', 'never', 'resolved'],
            'agent: configured never, setting always' => ['agent', 'never', 'always', 'reopened'],
        ];
    }

    public function test_configuration_applies_until_the_settings_page_is_saved(): void
    {
        add_filter('escalated_inbound_email_config', static fn ($value, $key) => $key === 'reopen_on_agent_reply' ? 'always' : $value, 10, 2);
        $ticket = $this->ticket_in('closed');

        $this->emailed_reply('agent', $ticket);

        $this->assertSame('reopened', Ticket::find((int) $ticket->id)->status);
    }

    public function test_does_not_reopen_for_an_internal_note_sent_by_email(): void
    {
        Setting::set('reopen_on_agent_reply', 'always');
        $ticket = $this->ticket_in('resolved');

        (new InboundEmailService)->process(new Inbound_Message(
            fromEmail: 'dana@example.com',
            fromName: null,
            toEmail: Message_Id_Util::build_agent_reply_to((int) $ticket->id, $this->agent, self::SECRET, self::DOMAIN),
            subject: 'RE: hello',
            bodyText: "#note\nChecked the logs.",
            bodyHtml: null,
            messageId: '<'.uniqid('', true).'@mail.test>',
            authentication: Sender_Authentication::from_authentication_results('mx.test; dmarc=pass header.from=example.com'),
        ), 'mailgun');

        $this->assertSame('resolved', Ticket::find((int) $ticket->id)->status);
        $this->assertSame(1, (int) Escalated::db()->get_var(Escalated::db()->prepare(
            'SELECT is_internal_note FROM '.Reply::table().' WHERE ticket_id = %d',
            $ticket->id
        )));
    }

    // =========================================================================
    // Requester quote stripping
    // =========================================================================

    public function test_keeps_a_requesters_quoted_history_by_default(): void
    {
        $ticket = $this->ticket_in('open');
        $body = (string) file_get_contents(__DIR__.'/fixtures/email-replies/apple-ios.txt');

        $this->emailed_reply('requester', $ticket, $body);

        $this->assertStringContainsString('wrote:', $this->reply_body($ticket));
    }

    public function test_cuts_a_requesters_quoted_history_when_the_option_is_on(): void
    {
        Setting::set('strip_quoted_requester_replies', '1');
        $ticket = $this->ticket_in('open');
        $body = (string) file_get_contents(__DIR__.'/fixtures/email-replies/apple-ios.txt');

        $this->emailed_reply('requester', $ticket, $body);

        $this->assertSame(wpautop(esc_html("Thanks, that fixed it.\n\nSent from my iPhone")), $this->reply_body($ticket));
    }

    public function test_keeps_a_requesters_reply_written_below_the_quote(): void
    {
        Setting::set('strip_quoted_requester_replies', '1');
        $ticket = $this->ticket_in('open');

        $this->emailed_reply('requester', $ticket, "On Tue, Dec 9, 2026 at 10:15 AM Acme <a@b.c> wrote:\n> old\n\nMy answer below the quote.");

        $this->assertStringContainsString('My answer below the quote.', $this->reply_body($ticket));
    }

    public function test_cuts_a_requesters_html_reply_when_the_option_is_on(): void
    {
        Setting::set('strip_quoted_requester_replies', '1');
        $ticket = $this->ticket_in('open');
        $html = (string) file_get_contents(__DIR__.'/fixtures/email-replies/gmail.html');

        $this->emailed_reply('requester', $ticket, null, $html);

        $body = $this->reply_body($ticket);
        $this->assertStringContainsString('<b>Can you try again</b>', $body);
        $this->assertStringNotContainsString('gmail_quote', $body);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function ticket_in(string $status): object
    {
        $ticket = (new TicketService)->create($this->customer, ['subject' => 'Hello', 'description' => 'Hi.', 'channel' => 'web']);
        Ticket::update((int) $ticket->id, ['status' => $status]);

        return Ticket::find((int) $ticket->id);
    }

    private function emailed_reply(string $kind, object $ticket, ?string $text = 'One more thing.', ?string $html = null): void
    {
        $to = $kind === 'agent'
            ? Message_Id_Util::build_agent_reply_to((int) $ticket->id, $this->agent, self::SECRET, self::DOMAIN)
            : Message_Id_Util::build_reply_to((int) $ticket->id, self::SECRET, self::DOMAIN);

        (new InboundEmailService)->process(new Inbound_Message(
            fromEmail: $kind === 'agent' ? 'dana@example.com' : 'sam@customer.test',
            fromName: null,
            toEmail: $to,
            subject: 'RE: hello',
            bodyText: $text,
            bodyHtml: $html,
            messageId: '<'.uniqid('', true).'@mail.test>',
            authentication: Sender_Authentication::from_authentication_results('mx.test; dmarc=pass header.from='.($kind === 'agent' ? 'example.com' : 'customer.test')),
        ), 'mailgun');

        $this->assertSame(1, (int) Escalated::db()->get_var(Escalated::db()->prepare(
            'SELECT COUNT(*) FROM '.Reply::table().' WHERE ticket_id = %d',
            $ticket->id
        )), "The {$kind} reply was not posted.");
    }

    private function reply_body(object $ticket): string
    {
        return (string) Escalated::db()->get_var(Escalated::db()->prepare(
            'SELECT body FROM '.Reply::table().' WHERE ticket_id = %d',
            $ticket->id
        ));
    }
}
