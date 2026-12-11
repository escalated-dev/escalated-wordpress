<?php

/**
 * Internal notes are never emailed by the reply notification.
 *
 * TicketService::add_note() fires escalated_internal_note_added, which only
 * sends the note.created webhook (no body). But anything that fires
 * escalated_reply_created with an internal note used to reach
 * NotificationService::notify_reply_created(), which mailed the note body to
 * the admin, the assigned agent and every follower except the requester.
 * Any user can be a follower, so a non-staff follower could read the note.
 * escalated-laravel never emails internal notes; this matches it.
 *
 * Mail is captured by the WordPress test suite's mock mailer.
 */

use Escalated\Models\Reply;
use Escalated\Models\Setting;
use Escalated\Models\Ticket;
use Escalated\Services\AssignmentService;
use Escalated\Services\NotificationService;
use Escalated\Services\TicketService;

class Test_Internal_Note_Emails extends WP_UnitTestCase
{
    private const NOTE = 'Customer is on the watch list, do not refund.';

    private TicketService $tickets;

    private int $requester_id;

    private int $agent_id;

    private int $follower_id;

    public function set_up(): void
    {
        parent::set_up();

        \Escalated\Activator::activate();

        $this->tickets = new TicketService;
        $this->requester_id = $this->factory->user->create(['role' => 'subscriber']);
        $this->agent_id = $this->factory->user->create(['role' => 'escalated_agent']);
        // A follower who is not staff: any user can be added as one.
        $this->follower_id = $this->factory->user->create(['role' => 'subscriber']);

        reset_phpmailer_instance();
    }

    public function tear_down(): void
    {
        reset_phpmailer_instance();

        parent::tear_down();
    }

    public function test_internal_note_fired_as_a_reply_is_not_emailed_to_a_non_staff_follower(): void
    {
        $ticket = $this->ticket_with_follower();

        $this->fire_reply_created_with_note($ticket);

        $this->assertNull(
            $this->mail_to(get_userdata($this->follower_id)->user_email),
            'An internal note was emailed to a follower who is not staff.'
        );
    }

    public function test_internal_note_fired_as_a_reply_is_not_emailed_to_anyone(): void
    {
        $ticket = $this->ticket_with_follower();
        $staff_follower = $this->factory->user->create(['role' => 'escalated_agent']);
        $this->tickets->follow((int) $ticket->id, $staff_follower);

        $this->fire_reply_created_with_note($ticket);

        $this->assertSame([], $this->sent_bodies_containing(self::NOTE));
        $this->assertSame([], tests_retrieve_phpmailer_instance()->mock_sent);
    }

    public function test_internal_note_is_not_emailed_with_ticket_access_on(): void
    {
        Setting::set('visibility', 'department');
        wp_set_current_user($this->factory->user->create(['role' => 'administrator']));
        $ticket = $this->ticket_with_follower();

        $this->fire_reply_created_with_note($ticket);

        $this->assertSame([], tests_retrieve_phpmailer_instance()->mock_sent);
    }

    public function test_notify_reply_created_called_directly_with_a_note_sends_nothing(): void
    {
        $ticket = $this->ticket_with_follower();
        $note = Reply::find(Reply::create([
            'ticket_id' => (int) $ticket->id,
            'author_id' => $this->agent_id,
            'body' => self::NOTE,
            'is_internal_note' => 1,
            'type' => 'note',
        ]));

        $sent = 0;
        $count = static function () use (&$sent) {
            $sent++;
        };
        add_action('escalated_notification_reply_created_sent', $count);
        try {
            (new NotificationService)->notify_reply_created($note, Ticket::find((int) $ticket->id));
        } finally {
            remove_action('escalated_notification_reply_created_sent', $count);
        }

        $this->assertSame([], tests_retrieve_phpmailer_instance()->mock_sent);
        $this->assertSame(0, $sent);
    }

    public function test_adding_a_note_sends_no_email(): void
    {
        $ticket = $this->ticket_with_follower();

        $this->tickets->add_note((int) $ticket->id, $this->agent_id, self::NOTE);

        $this->assertSame([], tests_retrieve_phpmailer_instance()->mock_sent);
    }

    public function test_public_reply_still_emails_the_requester_and_followers(): void
    {
        $ticket = $this->ticket_with_follower();

        $this->tickets->reply((int) $ticket->id, $this->agent_id, 'Here is the fix.');

        foreach ([$this->requester_id, $this->follower_id] as $user_id) {
            $mail = $this->mail_to(get_userdata($user_id)->user_email);
            $this->assertNotNull($mail, 'No reply email was sent to user '.$user_id.'.');
            $this->assertStringContainsString('Here is the fix.', $mail->body);
            $this->assertStringNotContainsString('[Internal Note]', $mail->body);
        }
    }

    public function test_customer_reply_still_emails_the_assigned_agent(): void
    {
        $ticket = $this->ticket_with_follower();
        (new AssignmentService)->assign((int) $ticket->id, $this->agent_id);
        reset_phpmailer_instance();

        $this->tickets->reply((int) $ticket->id, $this->requester_id, 'Still broken.');

        $mail = $this->mail_to(get_userdata($this->agent_id)->user_email);
        $this->assertNotNull($mail, 'No reply email was sent to the assigned agent.');
        $this->assertStringContainsString('Still broken.', $mail->body);
        $this->assertNull($this->mail_to(get_userdata($this->requester_id)->user_email));
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function ticket_with_follower(): object
    {
        $ticket = $this->tickets->create($this->requester_id, [
            'subject' => 'Refund request',
            'description' => 'Please refund my order.',
            'priority' => 'medium',
            'channel' => 'web',
        ]);
        $this->tickets->follow((int) $ticket->id, $this->follower_id);
        reset_phpmailer_instance();

        return $ticket;
    }

    /**
     * Store an internal note and fire escalated_reply_created with it, the
     * way an integration or a future code path could.
     */
    private function fire_reply_created_with_note(object $ticket): void
    {
        $note_id = Reply::create([
            'ticket_id' => (int) $ticket->id,
            'author_id' => $this->agent_id,
            'body' => self::NOTE,
            'is_internal_note' => 1,
            'type' => 'note',
        ]);

        do_action('escalated_reply_created', Reply::find($note_id), Ticket::find((int) $ticket->id));
    }

    /**
     * The first captured email addressed to $address, or null.
     */
    private function mail_to(string $address): ?object
    {
        foreach (tests_retrieve_phpmailer_instance()->mock_sent as $sent) {
            foreach ($sent['to'] as $recipient) {
                if (strcasecmp($recipient[0], $address) === 0) {
                    return (object) $sent;
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function sent_bodies_containing(string $needle): array
    {
        $bodies = array_column(tests_retrieve_phpmailer_instance()->mock_sent, 'body');

        return array_values(array_filter($bodies, static fn ($body) => str_contains((string) $body, $needle)));
    }
}
