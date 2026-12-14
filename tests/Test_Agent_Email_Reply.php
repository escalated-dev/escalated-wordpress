<?php

/**
 * Agent reply by email: a staff member answers a notification from their
 * own mailbox and the reply posts on the ticket as them
 * (docs/agent-email-replies.md). Ported from escalated-laravel's
 * AgentEmailReplyTest.
 */

use Escalated\Escalated;
use Escalated\Mail\Inbound_Message;
use Escalated\Mail\Message_Id_Util;
use Escalated\Mail\Sender_Authentication;
use Escalated\Models\Department;
use Escalated\Models\Reply;
use Escalated\Models\Setting;
use Escalated\Models\Ticket;
use Escalated\Services\InboundEmailService;
use Escalated\Services\TicketService;

require_once __DIR__.'/Support/Agent_Reply_Test_Helpers.php';

class Test_Agent_Email_Reply extends WP_UnitTestCase
{
    private const SECRET = 'test-secret';

    private const DOMAIN = 'support.example.com';

    private int $customer;

    private int $agent;

    private object $ticket;

    public function set_up(): void
    {
        parent::set_up();
        \Escalated\Activator::activate();
        Agent_Reply_Test_Helpers::clean();

        update_option('escalated_email_inbound_secret', self::SECRET);
        update_option('escalated_email_domain', self::DOMAIN);
        Setting::set('agent_replies_enabled', '1');
        // The authserv-id dmarc_pass() writes: our own receiving server.
        Setting::set('agent_replies_trusted_authserv_ids', 'mx.support.example.com');

        $this->customer = $this->factory->user->create(['role' => 'subscriber', 'display_name' => 'Sam Customer', 'user_email' => 'sam@customer.test']);
        $this->agent = $this->factory->user->create(['role' => 'escalated_agent', 'display_name' => 'Dana Agent', 'user_email' => 'dana@example.com']);
        $this->ticket = (new TicketService)->create($this->customer, [
            'subject' => 'Printer on fire',
            'description' => 'Smoke everywhere.',
            'channel' => 'web',
        ]);

        reset_phpmailer_instance();
    }

    public function tear_down(): void
    {
        delete_option('escalated_email_inbound_secret');
        delete_option('escalated_email_domain');
        remove_all_filters('escalated_inbound_email_config');
        parent::tear_down();
    }

    public function test_posts_an_agent_reply_on_the_ticket_and_mails_the_customer_once(): void
    {
        $inbound = $this->process($this->agent_email($this->agent_address()));

        $reply = $this->sole_reply();
        $this->assertSame('processed', $inbound->status);
        $this->assertSame((int) $this->ticket->id, (int) $inbound->ticket_id);
        $this->assertSame((int) $reply->id, (int) $inbound->reply_id);
        $this->assertSame($this->agent, (int) $reply->author_id);
        $this->assertSame(0, (int) $reply->is_internal_note);
        $this->assertSame("<p>The replacement ships Monday.</p>\n", $reply->body);
        $this->assertSame(1, $this->ticket_count());

        $this->assertSame(1, $this->mails_to('sam@customer.test', 'Re: ['));
        $this->assertSame(0, $this->rejection_notices_to('dana@example.com'));
    }

    public function test_finds_the_agent_address_in_delivered_to_when_the_adapter_reports_another_recipient(): void
    {
        $inbound = $this->process($this->agent_email('support@'.self::DOMAIN, [
            'headers' => ['Delivered-To' => $this->agent_address()],
        ]));

        $this->assertSame('processed', $inbound->status);
        $this->assertSame(1, $this->reply_count());
    }

    public function test_keeps_todays_behaviour_for_an_agent_writing_to_the_requester_address(): void
    {
        $requester_address = Message_Id_Util::build_reply_to((int) $this->ticket->id, self::SECRET, self::DOMAIN);

        $inbound = $this->process($this->agent_email($requester_address));

        $this->assertSame('processed', $inbound->status);
        $this->assertNotSame((int) $this->ticket->id, (int) $inbound->ticket_id);
        $this->assertSame(2, $this->ticket_count());
        $this->assertSame(0, $this->reply_count());
    }

    public function test_rejects_a_reply_from_another_from_address_and_tells_the_agent_at_their_stored_address(): void
    {
        $inbound = $this->process($this->agent_email($this->agent_address(), ['fromEmail' => 'attacker@evil.test']));

        $this->assertSame('rejected', $inbound->status);
        $this->assertSame(InboundEmailService::REJECT_SENDER_MISMATCH, $inbound->error_message);
        $this->assertSame(1, $this->ticket_count());
        $this->assertSame(0, $this->reply_count());
        $this->assertSame(1, $this->rejection_notices_to('dana@example.com'));
        $this->assertSame(0, $this->rejection_notices_to('attacker@evil.test'));
        $this->assertSame(0, $this->mails_to('sam@customer.test'));
    }

    public function test_the_rejection_notice_is_auto_generated_and_has_no_reply_address(): void
    {
        $this->process($this->agent_email($this->agent_address(), ['fromEmail' => 'attacker@evil.test']));

        $notice = $this->notices_to('dana@example.com')[0];
        $this->assertStringContainsString('Auto-Submitted: auto-generated', $notice['header']);
        $this->assertStringNotContainsString('Reply-To:', $notice['header']);
        $this->assertStringNotContainsString('Message-ID: <ticket-', $notice['header']);
        $this->assertStringContainsString('does not match your account', $notice['body']);
        $this->assertStringContainsString('ticket_id='.$this->ticket->id, $notice['body']);
    }

    public function test_rejects_a_reply_that_fails_dmarc_while_authentication_is_required(): void
    {
        $failed = Sender_Authentication::from_authentication_results('mx.support.example.com; spf=fail smtp.mailfrom=example.com; dkim=none; dmarc=fail header.from=example.com');

        $inbound = $this->process($this->agent_email($this->agent_address(), ['authentication' => $failed]));

        $this->assertSame('rejected', $inbound->status);
        $this->assertSame(InboundEmailService::REJECT_NOT_AUTHENTICATED, $inbound->error_message);
        $this->assertSame(0, $this->reply_count());
        $this->assertSame(1, $this->ticket_count());
        $this->assertSame(1, $this->rejection_notices_to('dana@example.com'));
    }

    public function test_rejects_a_reply_with_no_authentication_results_while_authentication_is_required(): void
    {
        $inbound = $this->process($this->agent_email($this->agent_address(), ['authentication' => null]));

        $this->assertSame('rejected', $inbound->status);
        $this->assertSame('not_authenticated', $inbound->error_message);
    }

    public function test_rejects_header_results_while_no_trusted_authserv_id_is_configured_and_says_setup_is_unfinished(): void
    {
        Setting::delete('agent_replies_trusted_authserv_ids');

        // A passing header, as the sender could have written it themselves.
        $inbound = $this->process($this->agent_email($this->agent_address()));

        $this->assertSame('rejected', $inbound->status);
        $this->assertSame(InboundEmailService::REJECT_AUTHENTICATION_NOT_CONFIGURED, $inbound->error_message);
        $this->assertSame(0, $this->reply_count());
        $this->assertSame(1, $this->ticket_count());
        $this->assertStringContainsString('An administrator needs to finish the setup', $this->notices_to('dana@example.com')[0]['body']);
    }

    public function test_accepts_header_results_from_a_trusted_authserv_id_set_on_the_settings_page(): void
    {
        Setting::set('agent_replies_trusted_authserv_ids', 'mx.other.test, MX.Support.Example.com');

        $inbound = $this->process($this->agent_email($this->agent_address()));

        $this->assertSame('processed', $inbound->status);
        $this->assertSame(1, $this->reply_count());
    }

    public function test_rejects_header_results_from_an_authserv_id_that_is_not_trusted(): void
    {
        $forged = Sender_Authentication::from_authentication_results('mx.attacker.test; dmarc=pass header.from=example.com');

        $inbound = $this->process($this->agent_email($this->agent_address(), ['authentication' => $forged]));

        $this->assertSame('rejected', $inbound->status);
        $this->assertSame(InboundEmailService::REJECT_NOT_AUTHENTICATED, $inbound->error_message);
        $this->assertSame(0, $this->reply_count());
    }

    public function test_accepts_ses_verdicts_with_no_trusted_authserv_id_configured(): void
    {
        Setting::delete('agent_replies_trusted_authserv_ids');
        $ses = Sender_Authentication::from_ses_receipt(['spfVerdict' => ['status' => 'PASS'], 'dkimVerdict' => ['status' => 'PASS'], 'dmarcVerdict' => ['status' => 'PASS']], 'dana@example.com');

        $inbound = $this->process($this->agent_email($this->agent_address(), ['authentication' => $ses]));

        $this->assertSame('processed', $inbound->status);
        $this->assertSame(1, $this->reply_count());
    }

    public function test_accepts_an_unauthenticated_reply_when_authentication_is_not_required(): void
    {
        Setting::set('agent_replies_require_authentication', '0');

        $inbound = $this->process($this->agent_email($this->agent_address(), ['authentication' => null]));

        $this->assertSame('processed', $inbound->status);
        $this->assertSame(1, $this->reply_count());
    }

    /**
     * @dataProvider tampered_addresses
     */
    public function test_rejects_a_tampered_or_re_pointed_address_without_a_notice(string $case): void
    {
        $other = $this->factory->user->create(['role' => 'escalated_agent', 'user_email' => 'other@example.com']);
        $address = $this->agent_address();
        $address = match ($case) {
            'tampered MAC' => preg_replace('/\.[a-f0-9]{16}@/', '.0123456789abcdef@', $address),
            'another user id' => str_replace(".a{$this->agent}.", ".a{$other}.", $address),
            'another ticket id' => str_replace("reply+{$this->ticket->id}.", 'reply+'.($this->ticket->id + 1).'.', $address),
        };

        $inbound = $this->process($this->agent_email($address));

        $this->assertSame('rejected', $inbound->status);
        $this->assertSame(InboundEmailService::REJECT_INVALID_ADDRESS, $inbound->error_message);
        $this->assertSame(1, $this->ticket_count());
        $this->assertSame(0, $this->reply_count());
        $this->assertSame(0, count($this->all_notices()));
    }

    public function tampered_addresses(): array
    {
        return [
            'tampered MAC' => ['tampered MAC'],
            'another user id' => ['another user id'],
            'another ticket id' => ['another ticket id'],
        ];
    }

    public function test_rejects_an_address_naming_a_user_who_does_not_exist_without_a_notice(): void
    {
        $address = Message_Id_Util::build_agent_reply_to((int) $this->ticket->id, 999999, self::SECRET, self::DOMAIN);

        $inbound = $this->process($this->agent_email($address));

        $this->assertSame('rejected', $inbound->status);
        $this->assertSame(InboundEmailService::REJECT_UNKNOWN_USER, $inbound->error_message);
        $this->assertSame(0, count($this->all_notices()));
    }

    public function test_rejects_an_address_naming_a_ticket_that_no_longer_exists(): void
    {
        $address = Message_Id_Util::build_agent_reply_to(999999, $this->agent, self::SECRET, self::DOMAIN);

        $inbound = $this->process($this->agent_email($address));

        $this->assertSame('rejected', $inbound->status);
        $this->assertSame(InboundEmailService::REJECT_TICKET_NOT_FOUND, $inbound->error_message);
        $this->assertSame(1, $this->rejection_notices_to('dana@example.com'));
        $this->assertSame(1, $this->ticket_count());
    }

    public function test_rejects_a_reply_from_an_agent_who_lost_access_to_the_tickets_department(): void
    {
        Setting::set('visibility', 'department');
        $department = (int) Department::create(['name' => 'Billing', 'slug' => 'billing-'.wp_generate_password(6, false, false)]);
        Ticket::update((int) $this->ticket->id, ['department_id' => $department]);

        $inbound = $this->process($this->agent_email($this->agent_address()));

        $this->assertSame('rejected', $inbound->status);
        $this->assertSame(InboundEmailService::REJECT_NO_ACCESS, $inbound->error_message);
        $this->assertSame(0, $this->reply_count());
        $this->assertSame(1, $this->rejection_notices_to('dana@example.com'));
        $this->assertStringNotContainsString('ticket_id=', $this->notices_to('dana@example.com')[0]['body'], 'No link to a ticket they cannot open.');

        // Back in the department, the same kind of reply posts.
        Department::add_agent($department, $this->agent);
        $this->assertSame('processed', $this->process($this->agent_email($this->agent_address()))->status);
    }

    public function test_rejects_a_reply_from_someone_who_is_no_longer_staff(): void
    {
        (new WP_User($this->agent))->set_role('subscriber');

        $inbound = $this->process($this->agent_email($this->agent_address()));

        $this->assertSame('rejected', $inbound->status);
        $this->assertSame('no_access', $inbound->error_message);
    }

    public function test_rejects_a_reply_from_a_domain_that_is_not_allowed(): void
    {
        Setting::set('agent_replies_allowed_domains', 'corp.example.net');

        $inbound = $this->process($this->agent_email($this->agent_address()));

        $this->assertSame('rejected', $inbound->status);
        $this->assertSame('domain_not_allowed', $inbound->error_message);

        Setting::set('agent_replies_allowed_domains', 'example.com, corp.example.net');
        $this->assertSame('processed', $this->process($this->agent_email($this->agent_address()))->status);
    }

    /**
     * @dataProvider quoted_replies
     */
    public function test_saves_only_the_new_text_of_an_agent_reply_with_quoted_history(string $fixture, string $expected): void
    {
        $body = (string) file_get_contents(__DIR__.'/fixtures/email-replies/'.$fixture);

        $this->process($this->agent_email($this->agent_address(), ['bodyText' => $body]));

        // Stored as the wp-admin reply box stores text: escaped paragraphs, through wp_kses_post().
        $this->assertSame(wp_kses_post(wpautop(esc_html($expected))), $this->sole_reply()->body);
    }

    public function quoted_replies(): array
    {
        return [
            'Gmail' => ['gmail.txt', "I've reset the printer queue. Can you try again and let me know?\n\nDana"],
            'Outlook' => ['outlook.txt', "Hi Sam,\n\nThe replacement ships Monday.\n\nRegards,\nDana Agent"],
            'Apple Mail' => ['apple-macos.txt', "Will do, I'll send the label today."],
        ];
    }

    public function test_saves_only_the_new_markup_of_an_html_only_agent_reply(): void
    {
        $html = (string) file_get_contents(__DIR__.'/fixtures/email-replies/outlook.html');

        $this->process($this->agent_email($this->agent_address(), ['bodyText' => null, 'bodyHtml' => $html]));

        $body = $this->sole_reply()->body;
        $this->assertStringContainsString('<i>Monday</i>', $body);
        $this->assertStringNotContainsString('From:', $body);
        $this->assertStringNotContainsString('Reply above this line', $body);
    }

    public function test_rejects_an_agent_reply_with_nothing_above_the_quote(): void
    {
        $inbound = $this->process($this->agent_email($this->agent_address(), [
            'bodyText' => "On Tue, Dec 9, 2026 at 10:15 AM Acme <x@y.test> wrote:\n> ##- Reply above this line -##\n> old",
        ]));

        $this->assertSame('rejected', $inbound->status);
        $this->assertSame('empty_body', $inbound->error_message);
        $this->assertSame(0, $this->reply_count());
    }

    public function test_saves_a_note_reply_as_an_internal_note_and_does_not_mail_the_customer(): void
    {
        $this->process($this->agent_email($this->agent_address(), [
            'bodyText' => "\n#note\nCustomer is on the legacy plan, check billing first.\n\nOn Tue, Dec 9, 2026 at 10:15 AM Acme <x@y.test> wrote:\n> old",
        ]));

        $reply = $this->sole_reply();
        $this->assertSame(1, (int) $reply->is_internal_note);
        $this->assertSame("<p>Customer is on the legacy plan, check billing first.</p>\n", $reply->body);
        $this->assertSame($this->agent, (int) $reply->author_id);
        $this->assertSame(0, $this->mails_to('sam@customer.test'));
    }

    public function test_note_in_an_html_reply_also_makes_an_internal_note(): void
    {
        $this->process($this->agent_email($this->agent_address(), [
            'bodyText' => null,
            'bodyHtml' => '<div>#NOTE<br>Check <b>billing</b> first.</div><div class="gmail_quote">On Tue Acme wrote:<blockquote>old</blockquote></div>',
        ]));

        $reply = $this->sole_reply();
        $this->assertSame(1, (int) $reply->is_internal_note);
        $this->assertStringContainsString('<b>billing</b>', $reply->body);
        $this->assertStringNotContainsString('#NOTE', $reply->body);
        $this->assertStringNotContainsString('old', $reply->body);
    }

    public function test_a_note_needs_the_internal_note_capability(): void
    {
        $user = new WP_User($this->agent);
        $user->add_cap('escalated_reply_create_internal', false);

        $inbound = $this->process($this->agent_email($this->agent_address(), ['bodyText' => "#note\nPrivate."]));

        $this->assertSame('rejected', $inbound->status);
        $this->assertSame('no_access', $inbound->error_message);
        $this->assertSame(0, $this->reply_count());
    }

    public function test_treats_note_only_as_an_exact_first_line(): void
    {
        $this->process($this->agent_email($this->agent_address(), ['bodyText' => "See #note below\n#note"]));

        $this->assertSame(0, (int) $this->sole_reply()->is_internal_note);
    }

    public function test_stores_attachments_on_the_agent_reply(): void
    {
        $this->process($this->agent_email($this->agent_address(), [
            'attachments' => [['name' => 'label.pdf', 'type' => 'application/pdf', 'content' => '%PDF-1.4 bytes', 'size' => 14]],
        ]));

        $reply = $this->sole_reply();
        $count = (int) Escalated::db()->get_var(Escalated::db()->prepare(
            'SELECT COUNT(*) FROM '.Escalated::table('attachments').' WHERE attachable_type = %s AND attachable_id = %d',
            'reply',
            $reply->id
        ));
        $this->assertSame(1, $count);
    }

    public function test_ignores_an_out_of_office_reply_from_an_agent_without_a_notice(): void
    {
        $inbound = $this->process($this->agent_email($this->agent_address(), [
            'headers' => ['Auto-Submitted' => 'auto-replied'],
            'bodyText' => 'I am out of the office until Monday.',
            'authentication' => null,
        ]));

        $this->assertSame('ignored', $inbound->status);
        $this->assertSame(0, $this->reply_count());
        $this->assertSame(1, $this->ticket_count());
        $this->assertSame(0, count($this->all_notices()));
    }

    public function test_rate_limits_rejection_notices_per_person(): void
    {
        foreach (range(1, 5) as $i) {
            $this->process($this->agent_email($this->agent_address(), ['fromEmail' => "spoof{$i}@evil.test"]));
        }

        $rejected = (int) Escalated::db()->get_var('SELECT COUNT(*) FROM '.Escalated::table('inbound_emails')." WHERE status = 'rejected'");
        $this->assertSame(5, $rejected);
        $this->assertSame(3, $this->rejection_notices_to('dana@example.com'));
    }

    public function test_sends_no_rejection_notice_when_notices_are_turned_off(): void
    {
        Setting::set('agent_replies_notify_on_rejection', '0');

        $inbound = $this->process($this->agent_email($this->agent_address(), ['fromEmail' => 'x@evil.test']));

        $this->assertSame('rejected', $inbound->status);
        $this->assertSame(0, count($this->all_notices()));
    }

    public function test_reserves_agent_addresses_while_the_feature_is_off(): void
    {
        Setting::set('agent_replies_enabled', '0');

        $inbound = $this->process($this->agent_email($this->agent_address()));

        $this->assertSame('rejected', $inbound->status);
        $this->assertSame(InboundEmailService::REJECT_INVALID_ADDRESS, $inbound->error_message);
        $this->assertSame(1, $this->ticket_count());
        $this->assertSame(0, $this->reply_count());
    }

    public function test_reserves_agent_addresses_without_an_inbound_secret(): void
    {
        delete_option('escalated_email_inbound_secret');

        $inbound = $this->process($this->agent_email($this->agent_address()));

        $this->assertSame('rejected', $inbound->status);
        $this->assertSame(InboundEmailService::REJECT_INVALID_ADDRESS, $inbound->error_message);
        $this->assertSame(1, $this->ticket_count());
        $this->assertSame(0, $this->reply_count());
    }

    public function test_the_settings_page_value_wins_over_configuration(): void
    {
        Setting::delete('agent_replies_enabled');
        add_filter('escalated_inbound_email_config', static fn ($value, $key) => $key === 'agent_replies_enabled' ? false : $value, 10, 2);
        $this->assertSame('rejected', $this->process($this->agent_email($this->agent_address()))->status);
        $this->assertSame(0, $this->reply_count());

        Setting::set('agent_replies_enabled', '1');

        $this->assertSame('processed', $this->process($this->agent_email($this->agent_address()))->status);
        $this->assertSame(1, $this->reply_count());
    }

    public function test_leaves_a_resolved_ticket_resolved_after_an_agent_reply_by_default(): void
    {
        Ticket::update((int) $this->ticket->id, ['status' => 'resolved']);

        $this->process($this->agent_email($this->agent_address()));

        $this->assertSame('resolved', Ticket::find((int) $this->ticket->id)->status);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function agent_address(): string
    {
        return Message_Id_Util::build_agent_reply_to((int) $this->ticket->id, $this->agent, self::SECRET, self::DOMAIN);
    }

    private function agent_email(string $to, array $overrides = []): Inbound_Message
    {
        $fields = array_merge([
            'fromEmail' => 'dana@example.com',
            'fromName' => 'Dana Agent',
            'toEmail' => $to,
            'subject' => 'RE: [ESC-00042] Printer on fire',
            'bodyText' => 'The replacement ships Monday.',
            'bodyHtml' => null,
            'messageId' => '<'.uniqid('agent-', true).'@example.com>',
            'authentication' => Sender_Authentication::from_authentication_results('mx.support.example.com; dmarc=pass header.from=example.com'),
        ], $overrides);

        return new Inbound_Message(...$fields);
    }

    /**
     * Process a message and return its inbound_emails row.
     */
    private function process(Inbound_Message $message): object
    {
        (new InboundEmailService)->process($message, 'postmark');

        return Escalated::db()->get_row(Escalated::db()->prepare(
            'SELECT * FROM '.Escalated::table('inbound_emails').' WHERE message_id = %s',
            $message->messageId
        ));
    }

    private function sole_reply(): object
    {
        $rows = Escalated::db()->get_results(Escalated::db()->prepare(
            'SELECT * FROM '.Reply::table().' WHERE ticket_id = %d',
            $this->ticket->id
        ));
        $this->assertCount(1, $rows);

        return $rows[0];
    }

    private function reply_count(): int
    {
        return (int) Escalated::db()->get_var(Escalated::db()->prepare(
            'SELECT COUNT(*) FROM '.Reply::table().' WHERE ticket_id = %d',
            $this->ticket->id
        ));
    }

    private function ticket_count(): int
    {
        return (int) Escalated::db()->get_var('SELECT COUNT(*) FROM '.Ticket::table());
    }

    private function mails_to(string $address, string $subject_contains = ''): int
    {
        return count(Agent_Reply_Test_Helpers::mails_to($address, $subject_contains));
    }

    private function notices_to(string $address): array
    {
        return Agent_Reply_Test_Helpers::mails_to($address, 'did not post');
    }

    private function rejection_notices_to(string $address): int
    {
        return count($this->notices_to($address));
    }

    private function all_notices(): array
    {
        return array_values(array_filter(
            tests_retrieve_phpmailer_instance()->mock_sent,
            static fn ($mail) => str_contains((string) $mail['subject'], 'did not post')
        ));
    }
}
