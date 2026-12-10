<?php

/**
 * Which Reply-To each recipient's copy of a notification carries, and what
 * the reply-by-email options add to the body. Ported from
 * escalated-laravel's AgentReplyAddressNotificationTest; this plugin sends
 * two notifications (new ticket, new reply), both covered.
 */

use Escalated\Mail\Message_Id_Util;
use Escalated\Models\Setting;
use Escalated\Models\Ticket;
use Escalated\Services\TicketService;

require_once __DIR__.'/Support/Agent_Reply_Test_Helpers.php';

class Test_Agent_Reply_Notifications extends WP_UnitTestCase
{
    private const SECRET = 'test-secret';

    private const DOMAIN = 'support.example.com';

    private const MARKER = '##- Reply above this line -##';

    private const HINT = 'Reply to this email to answer the customer, or start with #note for an internal note.';

    private int $customer;

    private int $agent;

    private int $admin;

    public function set_up(): void
    {
        parent::set_up();
        \Escalated\Activator::activate();
        Agent_Reply_Test_Helpers::clean();

        update_option('escalated_email_inbound_secret', self::SECRET);
        update_option('escalated_email_domain', self::DOMAIN);

        $this->customer = $this->factory->user->create(['role' => 'subscriber', 'user_email' => 'sam@customer.test']);
        $this->agent = $this->factory->user->create(['role' => 'escalated_agent', 'user_email' => 'dana@example.com']);
        $this->admin = $this->factory->user->create(['role' => 'administrator', 'user_email' => 'boss@example.com']);
        update_option('admin_email', 'boss@example.com');

        reset_phpmailer_instance();
    }

    public function tear_down(): void
    {
        delete_option('escalated_email_inbound_secret');
        delete_option('escalated_email_domain');
        parent::tear_down();
    }

    public function test_gives_every_recipient_todays_reply_to_while_agent_replies_are_off(): void
    {
        $ticket = $this->conversation();
        $expected = $this->requester_address($ticket);

        foreach (['boss@example.com', 'dana@example.com', 'sam@customer.test'] as $address) {
            $mails = Agent_Reply_Test_Helpers::mails_to($address);
            $this->assertNotEmpty($mails, $address);
            foreach ($mails as $mail) {
                $this->assertSame($expected, $this->reply_to_of($mail), $address.': '.$mail['subject']);
            }
        }
    }

    public function test_gives_a_staff_recipient_their_own_reply_to_while_agent_replies_are_on(): void
    {
        Setting::set('agent_replies_enabled', '1');

        $ticket = $this->conversation();

        $this->assert_reply_to_for_all('boss@example.com', Message_Id_Util::build_agent_reply_to((int) $ticket->id, $this->admin, self::SECRET, self::DOMAIN));
        $this->assert_reply_to_for_all('dana@example.com', Message_Id_Util::build_agent_reply_to((int) $ticket->id, $this->agent, self::SECRET, self::DOMAIN));
        $this->assert_reply_to_for_all('sam@customer.test', $this->requester_address($ticket));
    }

    public function test_keeps_the_requester_reply_to_for_a_staff_member_who_is_the_requester(): void
    {
        Setting::set('agent_replies_enabled', '1');
        $other_agent = $this->factory->user->create(['role' => 'escalated_agent']);
        $ticket = (new TicketService)->create($this->agent, ['subject' => 'My own laptop', 'description' => 'Broken.', 'channel' => 'web']);
        reset_phpmailer_instance();

        (new TicketService)->reply((int) $ticket->id, $other_agent, 'On it.');

        $this->assert_reply_to_for_all('dana@example.com', $this->requester_address($ticket));
    }

    public function test_keeps_the_requester_reply_to_for_a_recipient_who_is_not_staff(): void
    {
        Setting::set('agent_replies_enabled', '1');
        $follower = $this->factory->user->create(['role' => 'subscriber', 'user_email' => 'follower@customer.test']);
        $ticket = $this->new_ticket();
        (new TicketService)->follow((int) $ticket->id, $follower);
        reset_phpmailer_instance();

        (new TicketService)->reply((int) $ticket->id, $this->agent, 'On it.');

        $this->assert_reply_to_for_all('follower@customer.test', $this->requester_address($ticket));
    }

    public function test_sets_no_reply_to_without_an_inbound_secret_even_with_agent_replies_on(): void
    {
        Setting::set('agent_replies_enabled', '1');
        delete_option('escalated_email_inbound_secret');

        $this->conversation();

        foreach (tests_retrieve_phpmailer_instance()->mock_sent as $mail) {
            $this->assertNull($this->reply_to_of($mail), $mail['subject']);
            $this->assertStringNotContainsString('#note', $mail['body']);
        }
    }

    public function test_adds_no_marker_or_hint_to_the_mail_while_the_options_are_off(): void
    {
        $this->conversation();

        $sent = tests_retrieve_phpmailer_instance()->mock_sent;
        $this->assertNotEmpty($sent);
        foreach ($sent as $mail) {
            $this->assertStringNotContainsString('##-', $mail['body']);
            $this->assertStringNotContainsString('#note', $mail['body']);
        }
    }

    public function test_shows_the_customers_words_the_marker_and_the_agent_hint_in_agent_notifications(): void
    {
        Setting::set('agent_replies_enabled', '1');

        $this->conversation();

        $new = Agent_Reply_Test_Helpers::mails_to('boss@example.com', 'New Ticket')[0]['body'];
        $reply = Agent_Reply_Test_Helpers::mails_to('dana@example.com', 'Re: [')[0]['body'];
        $customer_copy = Agent_Reply_Test_Helpers::mails_to('sam@customer.test', 'Re: [')[0]['body'];

        $this->assertStringStartsWith(self::MARKER, $reply);
        $this->assertStringContainsString(self::HINT, $reply);
        $this->assertStringContainsString('It is still smoking.', $reply);
        $this->assertStringContainsString(self::HINT, $new);
        $this->assertStringContainsString('The printer is on fire.', $new);
        $this->assertStringStartsWith(self::MARKER, $customer_copy);
        $this->assertStringNotContainsString('#note', $customer_copy);
    }

    public function test_adds_the_marker_for_requesters_when_only_requester_stripping_is_on(): void
    {
        Setting::set('strip_quoted_requester_replies', '1');

        $this->conversation();

        $customer_copy = Agent_Reply_Test_Helpers::mails_to('sam@customer.test', 'Re: [')[0];
        $this->assertStringStartsWith(self::MARKER, $customer_copy['body']);
        $this->assertSame(0, substr_count(Agent_Reply_Test_Helpers::mails_to('dana@example.com', 'Re: [')[0]['body'], '#note'), 'No agent addresses, so no hint.');
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * The customer opens a ticket (the site admin is told), it is assigned
     * to the agent, the customer replies (the agent is told) and the agent
     * answers (the customer is told).
     */
    private function conversation(): object
    {
        $ticket = $this->new_ticket();
        Ticket::update((int) $ticket->id, ['assigned_to' => $this->agent]);
        (new TicketService)->reply((int) $ticket->id, $this->customer, 'It is still smoking.');
        (new TicketService)->reply((int) $ticket->id, $this->agent, 'A new one ships Monday.');

        return $ticket;
    }

    private function new_ticket(): object
    {
        return (new TicketService)->create($this->customer, [
            'subject' => 'Printer on fire',
            'description' => 'The printer is on fire.',
            'channel' => 'web',
        ]);
    }

    private function requester_address(object $ticket): string
    {
        return Message_Id_Util::build_reply_to((int) $ticket->id, self::SECRET, self::DOMAIN);
    }

    private function assert_reply_to_for_all(string $address, string $expected): void
    {
        $mails = Agent_Reply_Test_Helpers::mails_to($address);
        $this->assertNotEmpty($mails, "No mail to {$address}.");
        foreach ($mails as $mail) {
            $this->assertSame($expected, $this->reply_to_of($mail), $address.': '.$mail['subject']);
        }
    }

    private function reply_to_of(array $mail): ?string
    {
        if (! preg_match('/^Reply-To:\s*(.+)$/mi', (string) $mail['header'], $m)) {
            return null;
        }

        return trim($m[1], " \t\r\n<>");
    }
}
