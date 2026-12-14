<?php

namespace Escalated\Services;

use Escalated\Escalated;
use Escalated\Mail\Email_Threading;
use Escalated\Mail\Inbound_Message;
use Escalated\Mail\Message_Id_Util;
use Escalated\Mail\Quoted_Reply;
use Escalated\Mail\Sender_Authentication;
use Escalated\Models\Setting;
use Escalated\Models\Ticket;
use Escalated\Support\InboundEmailSettings;

class InboundEmailService
{
    /*
     * Why an agent's emailed reply was refused. Stored on the inbound email
     * (status "rejected", reason in error_message). The first two never send
     * a notice: the address was forged or names nobody, so there is no one
     * trustworthy to tell.
     */
    public const REJECT_INVALID_ADDRESS = 'invalid_address';

    public const REJECT_UNKNOWN_USER = 'unknown_user';

    public const REJECT_TICKET_NOT_FOUND = 'ticket_not_found';

    public const REJECT_SENDER_MISMATCH = 'sender_mismatch';

    public const REJECT_NO_ACCESS = 'no_access';

    public const REJECT_DOMAIN_NOT_ALLOWED = 'domain_not_allowed';

    public const REJECT_NOT_AUTHENTICATED = 'not_authenticated';

    /** Header-based sender results, but no trusted authserv-id configured. */
    public const REJECT_AUTHENTICATION_NOT_CONFIGURED = 'authentication_not_configured';

    public const REJECT_EMPTY_BODY = 'empty_body';

    private const SILENT_REJECTIONS = [self::REJECT_INVALID_ADDRESS, self::REJECT_UNKNOWN_USER];

    /** Rejection notices one staff member can receive per hour. */
    private const REJECTION_NOTICES_PER_HOUR = 3;

    /** First line that turns an agent's emailed reply into an internal note. */
    public const NOTE_COMMAND = '#note';

    /**
     * Process an inbound email message.
     *
     * Skips an email that was already processed (providers redeliver), logs the
     * email, finds the ticket it replies to, and either adds a reply to that
     * ticket or creates a new one.
     *
     * A thread match alone is not enough to post on a ticket: the sender must
     * also be the ticket's requester, and the reply is posted as that
     * requester, never as a user named by the unauthenticated From header.
     * Anything else becomes a new ticket, so no mail is lost.
     *
     * The exception is mail sent to a staff member's own signed Reply-To
     * while agent replies by email are on: it is posted as that staff member
     * after the checks in process_agent_reply(), or rejected, and never
     * opens a ticket.
     *
     * @param  Inbound_Message  $message  The email, as parsed by an inbound adapter.
     * @param  string  $adapter  The inbound email adapter name (mailgun, postmark, ses or imap).
     * @return object|null The ticket that was created or replied to, or null for a
     *                     redelivered email or a failure.
     */
    public function process(Inbound_Message $message, string $adapter): ?object
    {
        $wpdb = \Escalated\Escalated::db();

        $inbound_table = Escalated::table('inbound_emails');
        $now = current_time('mysql');
        $message_id = $this->message_ids_in($message->messageId)[0] ?? null;

        // message_id is a UNIQUE column, so a redelivered email cannot be
        // logged a second time. Look for it before inserting.
        if ($message_id !== null) {
            $seen = (int) $wpdb->get_var(
                $wpdb->prepare("SELECT COUNT(*) FROM {$inbound_table} WHERE message_id = %s", $message_id)
            );

            if ($seen > 0) {
                return null;
            }
        }

        // Log the inbound email.
        $inbound_data = [
            'message_id' => $message_id,
            'from_email' => sanitize_email($message->fromEmail),
            'from_name' => sanitize_text_field($message->fromName ?? ''),
            'to_email' => sanitize_email($message->toEmail),
            'subject' => sanitize_text_field($message->subject),
            'body_text' => wp_kses_post($message->bodyText ?? ''),
            'body_html' => wp_kses_post($message->bodyHtml ?? ''),
            'raw_headers' => wp_kses_post(wp_json_encode($message->headers)),
            'status' => 'pending',
            'adapter' => sanitize_text_field($adapter),
            'created_at' => $now,
        ];

        $inbound_id = $wpdb->insert($inbound_table, $inbound_data) ? (int) $wpdb->insert_id : 0;
        // An unread UID will be polled again. Without a receipt it cannot be deduplicated.
        if ($adapter === 'imap' && ! $inbound_id) {
            return null;
        }

        try {
            // A reply sent to a staff member's own Reply-To (agent reply by
            // email). Handled completely here: it either posts on the ticket
            // as that staff member or is rejected, and never opens a ticket.
            $agent_address = $this->agent_reply_address($message);
            if ($agent_address !== null) {
                $ticket = $this->process_agent_reply($message, $agent_address, $inbound_id);
                if ($ticket) {
                    do_action('escalated_inbound_email_processed', $ticket, $message, $adapter);
                }

                return $ticket;
            }

            // Try to find an existing ticket this email belongs to.
            $ticket = $this->find_ticket_by_email($message);
            $author = $ticket ? $this->resolve_reply_author($ticket, $message) : false;
            $reply = null;

            if ($ticket && $author !== false) {
                // Add reply to existing ticket as its requester.
                $reply = $this->add_reply_to_ticket($ticket, $message, $author);
                if ($adapter === 'imap' && ! $reply) {
                    $this->mark_inbound($inbound_id, 'failed', 'reply_failed');

                    return null;
                }

                $wpdb->update(
                    $inbound_table,
                    [
                        'ticket_id' => $ticket->id,
                        'reply_id' => $reply ? $reply->id : null,
                        'status' => 'processed',
                        'processed_at' => current_time('mysql'),
                    ],
                    ['id' => $inbound_id]
                );
            } else {
                // Create a new ticket, as the sender if they are a registered user.
                $user = $this->find_user_by_email(sanitize_email($message->fromEmail));
                $ticket = $this->create_new_ticket($message, $user);

                $wpdb->update(
                    $inbound_table,
                    [
                        'ticket_id' => $ticket ? $ticket->id : null,
                        'status' => 'processed',
                        'processed_at' => current_time('mysql'),
                    ],
                    ['id' => $inbound_id]
                );
            }

            // Process attachments if present.
            if (! empty($message->attachments) && $ticket) {
                $attachable_type = $reply ? 'reply' : 'ticket';
                $attachable_id = $reply ? (int) $reply->id : (int) $ticket->id;

                $this->store_inbound_attachments($attachable_type, $attachable_id, $message->attachments);
            }

            do_action('escalated_inbound_email_processed', $ticket, $message, $adapter);

            return $ticket;

        } catch (\Exception $e) {
            $wpdb->update(
                $inbound_table,
                [
                    'status' => 'failed',
                    'error_message' => sanitize_text_field($e->getMessage()),
                    'processed_at' => current_time('mysql'),
                ],
                ['id' => $inbound_id]
            );

            do_action('escalated_inbound_email_failed', $inbound_id, $e->getMessage(), $message);

            return null;
        }
    }

    /**
     * Find the ticket an inbound email replies to.
     *
     * Follows the inbound resolution chain from the email-threading domain
     * model. Message-IDs and ticket references are guessable, so once an
     * inbound secret is configured (and outbound mail therefore carries the
     * signed Reply-To) only path 3 is used:
     *
     *   3. The recipient is a signed reply+{id}.{hmac8}@domain address.
     *
     * Without a secret, the first match wins:
     *
     *   1. In-Reply-To holds a Message-ID we issued (<ticket-{id}@domain>).
     *   2. References holds one.
     *   4. The subject holds a ticket reference such as [ESC-00001].
     *   5. In-Reply-To or References matches the Message-ID of an earlier
     *      inbound email, which covers Message-IDs from before the canonical
     *      format.
     *
     * Either way, process() only accepts the email as a reply when it comes
     * from the ticket's requester.
     *
     * @param  Inbound_Message  $message  Inbound email.
     * @return object|null The matching ticket, or null if not found.
     */
    public function find_ticket_by_email(Inbound_Message $message): ?object
    {
        $wpdb = \Escalated\Escalated::db();

        // 3: with a secret, only a signed Reply-To address identifies a ticket.
        $secret = Email_Threading::get_inbound_secret();
        if ($secret !== '') {
            return $this->find_ticket(Message_Id_Util::verify_reply_to(trim($message->toEmail), $secret));
        }

        // In-Reply-To first, then References, for priorities 1, 2 and 5.
        $thread_message_ids = array_merge(
            $this->message_ids_in($message->inReplyTo),
            $this->message_ids_in($message->references)
        );

        // 1 and 2: a Message-ID we issued.
        foreach ($thread_message_ids as $thread_message_id) {
            $ticket = $this->find_ticket(Message_Id_Util::parse_ticket_id_from_message_id($thread_message_id));
            if ($ticket) {
                return $ticket;
            }
        }

        // 4: a ticket reference in the subject, like [ESC-00001].
        if (preg_match('/\[([A-Z]+-\d{5,})\]/', $message->subject, $matches)) {
            $ticket = Ticket::find_by_reference($matches[1]);
            if ($ticket) {
                return $ticket;
            }
        }

        // 5: the Message-ID of an earlier inbound email.
        $inbound_table = Escalated::table('inbound_emails');

        foreach ($thread_message_ids as $thread_message_id) {
            $ticket_id = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT ticket_id FROM {$inbound_table} WHERE message_id = %s AND ticket_id IS NOT NULL LIMIT 1",
                    $thread_message_id
                )
            );

            $ticket = $this->find_ticket($ticket_id === null ? null : (int) $ticket_id);
            if ($ticket) {
                return $ticket;
            }
        }

        return null;
    }

    /**
     * Decide who a threaded inbound email may post as.
     *
     * Returns null (a guest reply) when the From address is the ticket's guest
     * email, the requester's WP_User when it is the requester's email, and
     * false for anyone else. Staff identity is never derived from the From
     * header: an agent replying to the ticket's address is not the requester,
     * so the message becomes a new ticket instead. (Agents answer by email
     * through their own signed address; see process_agent_reply().)
     *
     * @param  object  $ticket  The matched ticket.
     * @param  Inbound_Message  $message  Inbound email.
     * @return \WP_User|null|false
     */
    public function resolve_reply_author(object $ticket, Inbound_Message $message)
    {
        $sender = $this->normalize_email($message->fromEmail);
        if ($sender === '') {
            return false;
        }

        if (! empty($ticket->guest_email) && $this->normalize_email($ticket->guest_email) === $sender) {
            return null;
        }

        if (! empty($ticket->requester_id)) {
            $requester = get_user_by('id', (int) $ticket->requester_id);
            if ($requester instanceof \WP_User && $this->normalize_email($requester->user_email) === $sender) {
                return $requester;
            }
        }

        return false;
    }

    private function normalize_email(?string $email): string
    {
        return strtolower(trim((string) $email));
    }

    /**
     * Find a WordPress user by email address.
     *
     * @param  string  $email  Email address to look up.
     * @return \WP_User|null The WordPress user, or null if not found.
     */
    public function find_user_by_email(string $email): ?\WP_User
    {
        if (empty($email)) {
            return null;
        }

        $user = get_user_by('email', $email);

        return $user instanceof \WP_User ? $user : null;
    }

    /**
     * Add a reply to an existing ticket from an inbound email.
     *
     * If the ticket is resolved or closed, it will be reopened before adding the reply.
     *
     * @param  object  $ticket  The existing ticket object.
     * @param  Inbound_Message  $message  Inbound email.
     * @param  \WP_User|null  $user  The ticket's requester, or null for a guest reply. Callers
     *                               must pass the requester, never a user found by From.
     * @return object|null The created reply, or null on failure.
     */
    public function add_reply_to_ticket(object $ticket, Inbound_Message $message, ?\WP_User $user): ?object
    {
        $ticket_service = new TicketService;
        $body = $this->get_sanitized_body($message, InboundEmailSettings::strip_quoted_requester_replies());

        // Reopen a resolved or closed ticket as reopen_on_requester_reply
        // says (default: always, as before).
        $this->reopen_after_reply($ticket, 'requester', $user ? (int) $user->ID : null);

        if ($user) {
            return $ticket_service->reply((int) $ticket->id, $user->ID, $body);
        }

        // Guest reply: create reply directly without an author_id.
        $now = current_time('mysql');
        $reply_id = \Escalated\Models\Reply::create([
            'ticket_id' => (int) $ticket->id,
            'author_id' => null,
            'body' => wp_kses_post($body),
            'is_internal_note' => 0,
            'type' => 'reply',
            'metadata' => wp_json_encode([
                'guest_email' => sanitize_email($message->fromEmail),
                'guest_name' => sanitize_text_field($message->fromName ?? ''),
                'channel' => 'email',
            ]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if (! $reply_id) {
            return null;
        }

        $reply = \Escalated\Models\Reply::find($reply_id);
        do_action('escalated_reply_created', $reply, $ticket);

        return $reply;
    }

    /**
     * Create a new ticket from an inbound email.
     *
     * If a WordPress user is found for the sender, creates an authenticated ticket.
     * Otherwise, creates a guest ticket with the sender's email and name.
     *
     * @param  Inbound_Message  $message  Inbound email.
     * @param  \WP_User|null  $user  The WordPress user who sent the email, or null for guest.
     * @return object|null The created ticket, or null on failure.
     */
    public function create_new_ticket(Inbound_Message $message, ?\WP_User $user): ?object
    {
        $ticket_service = new TicketService;
        $body = $this->get_sanitized_body($message);
        $subject = $this->sanitize_subject($message->subject);

        if (empty($subject)) {
            $subject = __('(No Subject)', 'escalated');
        }

        $ticket_data = [
            'subject' => $subject,
            'description' => $body,
            'channel' => 'email',
            'metadata' => [
                'from_email' => sanitize_email($message->fromEmail),
                'message_id' => $this->message_ids_in($message->messageId)[0] ?? '',
                'source' => 'inbound_email',
            ],
        ];

        if ($user) {
            return $ticket_service->create($user->ID, $ticket_data);
        }

        // Guest ticket.
        $ticket_data['guest_name'] = sanitize_text_field($message->fromName ?? '');
        $ticket_data['guest_email'] = sanitize_email($message->fromEmail);

        return $ticket_service->create_guest($ticket_data);
    }

    /**
     * Sanitize an email subject line.
     *
     * Removes common prefixes (RE:, FW:, Fwd:) and ticket reference brackets.
     *
     * @param  string  $subject  The raw email subject.
     * @return string The cleaned subject line.
     */
    public function sanitize_subject(string $subject): string
    {
        // Remove RE:/FW:/Fwd: prefixes (case-insensitive, repeated).
        $subject = preg_replace('/^(\s*(RE|FW|FWD)\s*:\s*)+/i', '', $subject);

        // Remove ticket reference brackets like [ESC-00001].
        $subject = preg_replace('/\s*\[[A-Z]+-\d{5,}\]\s*/', ' ', $subject);

        return sanitize_text_field(trim($subject));
    }

    /**
     * Get a sanitized email body, preferring plain text over HTML.
     *
     * Falls back to HTML body with tags stripped if plain text is not available.
     *
     * With $strip_quotes, quoted history is cut first (Quoted_Reply).
     *
     * @param  Inbound_Message  $message  Inbound email.
     * @return string The sanitized email body content.
     */
    public function get_sanitized_body(Inbound_Message $message, bool $strip_quotes = false): string
    {
        // Prefer plain text body.
        if (! empty($message->bodyText)) {
            $body = trim($strip_quotes ? Quoted_Reply::strip_text($message->bodyText) : $message->bodyText);
            if (! empty($body)) {
                // Convert plain text line breaks to HTML paragraphs.
                return wpautop(esc_html($body));
            }
        }

        // Fall back to HTML body.
        if (! empty($message->bodyHtml)) {
            return wp_kses_post($strip_quotes ? Quoted_Reply::strip_html($message->bodyHtml) : $message->bodyHtml);
        }

        return '';
    }

    /**
     * Reopen a resolved or closed ticket after an emailed reply, as the
     * reopen setting for this kind of reply says: always (resolved or
     * closed), resolved_only, or never.
     *
     * @param  'requester'|'agent'  $kind
     */
    private function reopen_after_reply(object $ticket, string $kind, ?int $causer_id): void
    {
        $status = (string) ($ticket->status ?? '');
        $reopen = match (InboundEmailSettings::reopen_on_reply($kind)) {
            InboundEmailSettings::REOPEN_ALWAYS => in_array($status, ['resolved', 'closed'], true),
            InboundEmailSettings::REOPEN_RESOLVED_ONLY => $status === 'resolved',
            default => false,
        };

        if (! $reopen) {
            return;
        }

        try {
            (new TicketService)->reopen((int) $ticket->id, $causer_id);
        } catch (\InvalidArgumentException $e) {
            // The status transition is not allowed: leave it as it is.
        }
    }

    // =========================================================================
    // Agent reply by email (docs/agent-email-replies.md)
    // =========================================================================

    /**
     * The agent Reply-To this message was sent to, if any. Only looked for
     * while agent replies are on and an inbound secret is set; otherwise
     * such a message takes today's path. The shape is enough to claim the
     * message: whether the MAC is valid is decided in process_agent_reply(),
     * so a forged address is rejected rather than opening a ticket.
     */
    private function agent_reply_address(Inbound_Message $message): ?string
    {
        if (! InboundEmailSettings::agent_replies_active()) {
            return null;
        }

        foreach ($message->recipient_addresses() as $address) {
            if (Message_Id_Util::is_agent_reply_to($address)) {
                return $address;
            }
        }

        return null;
    }

    /**
     * Post a staff member's emailed reply on the ticket, or reject it.
     *
     * An out-of-office or other automatic reply is ignored first (status
     * "ignored", no notice). Identity comes from the signed address alone.
     * Every one of these must hold, in this order, or the message is
     * rejected with the reason shown:
     *
     *   1. the address MAC verifies                  invalid_address (no notice)
     *   2. the user it names exists                  unknown_user (no notice)
     *   3. the ticket it names exists                ticket_not_found
     *   4. From equals the user's stored email       sender_mismatch
     *   5. the user is staff, holds the reply
     *      capability and may see the ticket
     *      (department visibility, account scoping)  no_access
     *   6. From's domain is allowed, when a list is
     *      set (agent_replies_allowed_domains)       domain_not_allowed
     *   7. sender authentication passes, when
     *      agent_replies_require_authentication      not_authenticated, or
     *      (header results with no trusted
     *      authserv-id configured)                   authentication_not_configured
     *   8. text is left after cutting quoted history empty_body
     *
     * A first non-empty line of exactly "#note" (any case) makes it an
     * internal note, which also needs the internal-note capability
     * (no_access otherwise).
     *
     * @return object|null The ticket when the reply was posted, null otherwise.
     */
    private function process_agent_reply(Inbound_Message $message, string $address, int $inbound_id): ?object
    {
        if ($this->is_auto_reply($message)) {
            $this->mark_inbound($inbound_id, 'ignored', 'auto_reply');

            return null;
        }

        $verified = Message_Id_Util::verify_agent_reply_to($address, Email_Threading::get_inbound_secret());
        if ($verified === null) {
            $this->reject_agent_reply($inbound_id, self::REJECT_INVALID_ADDRESS);

            return null;
        }
        [$ticket_id, $user_id] = $verified;

        // The id is compared as written, so "007" cannot match user 7.
        $agent = ctype_digit($user_id) ? get_user_by('id', (int) $user_id) : false;
        if (! $agent instanceof \WP_User || (string) $agent->ID !== $user_id) {
            $this->reject_agent_reply($inbound_id, self::REJECT_UNKNOWN_USER, null, null, $ticket_id);

            return null;
        }

        $ticket = TicketAccess::without_restriction(static fn () => Ticket::find($ticket_id));
        if (! $ticket) {
            $this->reject_agent_reply($inbound_id, self::REJECT_TICKET_NOT_FOUND, $agent, null, $ticket_id);

            return null;
        }

        $reason = $this->agent_reply_check($message, $agent, $ticket);
        if ($reason !== null) {
            $this->reject_agent_reply($inbound_id, $reason, $agent, $ticket);

            return null;
        }

        [$body, $is_note] = $this->agent_reply_body($message);
        if ($is_note && ! user_can($agent, 'escalated_reply_create_internal')) {
            $this->reject_agent_reply($inbound_id, self::REJECT_NO_ACCESS, $agent, $ticket);

            return null;
        }
        if (trim(html_entity_decode(wp_strip_all_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === '') {
            $this->reject_agent_reply($inbound_id, self::REJECT_EMPTY_BODY, $agent, $ticket);

            return null;
        }

        // Through TicketService, so escalated_reply_created fires and the
        // customer is mailed exactly as for a reply typed in wp-admin. A note
        // fires escalated_internal_note_added instead and mails no customer.
        $service = new TicketService;
        $reply = $is_note
            ? $service->add_note((int) $ticket->id, (int) $agent->ID, $body)
            : $service->reply((int) $ticket->id, (int) $agent->ID, $body);

        if (! empty($message->attachments)) {
            $this->store_inbound_attachments('reply', (int) $reply->id, $message->attachments);
        }

        if (! $is_note) {
            $fresh = TicketAccess::without_restriction(static fn () => Ticket::find((int) $ticket->id));
            $this->reopen_after_reply($fresh ?: $ticket, 'agent', (int) $agent->ID);
        }

        Escalated::db()->update(
            Escalated::table('inbound_emails'),
            [
                'ticket_id' => (int) $ticket->id,
                'reply_id' => (int) $reply->id,
                'status' => 'processed',
                'processed_at' => current_time('mysql'),
            ],
            ['id' => $inbound_id]
        );

        return $ticket;
    }

    /**
     * Checks 4 to 7 of process_agent_reply(): the rejection reason, or null.
     */
    private function agent_reply_check(Inbound_Message $message, \WP_User $agent, object $ticket): ?string
    {
        $stored_email = $this->normalize_email($agent->user_email);
        if ($stored_email === '' || $this->normalize_email($message->fromEmail) !== $stored_email) {
            return self::REJECT_SENDER_MISMATCH;
        }

        if (! TicketAccess::is_staff((int) $agent->ID)
            || ! user_can($agent, 'escalated_reply_create')
            || ! TicketAccess::can_receive((int) $ticket->id, (int) $agent->ID)) {
            return self::REJECT_NO_ACCESS;
        }

        $allowed_domains = InboundEmailSettings::agent_replies_allowed_domains();
        if ($allowed_domains !== [] && ! in_array($message->from_domain(), $allowed_domains, true)) {
            return self::REJECT_DOMAIN_NOT_ALLOWED;
        }

        if (InboundEmailSettings::agent_replies_require_authentication()) {
            $result = Sender_Authentication::evaluate(
                $message->authentication,
                $message->from_domain(),
                InboundEmailSettings::trusted_authserv_ids()
            );
            if ($result === Sender_Authentication::RESULT_NOT_CONFIGURED) {
                return self::REJECT_AUTHENTICATION_NOT_CONFIGURED;
            }
            if ($result !== Sender_Authentication::RESULT_PASS) {
                return self::REJECT_NOT_AUTHENTICATED;
            }
        }

        return null;
    }

    /**
     * The HTML to post for an agent's emailed reply, with quoted history
     * cut, and whether it is an internal note.
     *
     * @return array{0: string, 1: bool}
     */
    private function agent_reply_body(Inbound_Message $message): array
    {
        if (! empty($message->bodyText)) {
            [$text, $is_note] = $this->extract_note_command(Quoted_Reply::strip_text($message->bodyText, false));
            $text = trim($text);

            return [$text === '' ? '' : wpautop(esc_html($text)), $is_note];
        }

        if (! empty($message->bodyHtml)) {
            [$html, $is_note] = $this->extract_note_command_from_html(Quoted_Reply::strip_html($message->bodyHtml, false));

            return [wp_kses_post($html), $is_note];
        }

        return ['', false];
    }

    /**
     * @return array{0: string, 1: bool}
     */
    private function extract_note_command(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            if (strcasecmp(trim($line), self::NOTE_COMMAND) !== 0) {
                return [$text, false];
            }
            unset($lines[$index]);

            return [trim(implode("\n", $lines)), true];
        }

        return [$text, false];
    }

    /**
     * @return array{0: string, 1: bool}
     */
    private function extract_note_command_from_html(string $html): array
    {
        $plain = (string) preg_replace('/<br\s*\/?>|<\/(p|div|li|h[1-6])>/i', "\n", $html);
        $plain = html_entity_decode(wp_strip_all_tags($plain, false), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        [, $is_note] = $this->extract_note_command($plain);
        if (! $is_note) {
            return [$html, false];
        }

        return [(string) preg_replace('/'.preg_quote(self::NOTE_COMMAND, '/').'\s*(<br\s*\/?>)?/i', '', $html, 1), true];
    }

    /**
     * An out-of-office or other automatic reply: RFC 3834 Auto-Submitted
     * other than "no", Precedence bulk/junk/auto_reply, X-Autoreply or
     * X-Autorespond.
     */
    private function is_auto_reply(Inbound_Message $message): bool
    {
        $headers = array_change_key_case($message->headers, CASE_LOWER);
        $header = static fn (string $name): string => is_scalar($headers[$name] ?? null) ? strtolower(trim((string) $headers[$name])) : '';

        $auto_submitted = trim(explode(';', $header('auto-submitted'), 2)[0]);
        if ($auto_submitted !== '' && $auto_submitted !== 'no') {
            return true;
        }

        if (in_array($header('precedence'), ['bulk', 'junk', 'auto_reply'], true)) {
            return true;
        }

        return $header('x-autoreply') !== '' || $header('x-autorespond') !== '';
    }

    /**
     * Mark an agent's emailed reply rejected, and tell the staff member at
     * their stored address (at most three notices an hour), unless the
     * reason is one that sends no notice or notices are turned off.
     */
    private function reject_agent_reply(int $inbound_id, string $reason, ?\WP_User $agent = null, ?object $ticket = null, ?int $ticket_id = null): void
    {
        $this->mark_inbound($inbound_id, 'rejected', $reason, $ticket ? (int) $ticket->id : null);

        /**
         * Fires when an agent's emailed reply is rejected.
         *
         * @param  int  $inbound_id  The inbound_emails row.
         * @param  string  $reason  One of the InboundEmailService::REJECT_* codes.
         * @param  int|null  $user_id  The staff member the address names, when known.
         * @param  int|null  $ticket_id  The ticket the address names.
         */
        do_action('escalated_agent_email_reply_rejected', $inbound_id, $reason, $agent ? (int) $agent->ID : null, $ticket ? (int) $ticket->id : $ticket_id);

        if ($agent === null || in_array($reason, self::SILENT_REJECTIONS, true) || ! InboundEmailSettings::agent_replies_notify_on_rejection()) {
            return;
        }

        $stored_email = trim((string) $agent->user_email);
        if (! is_email($stored_email)) {
            return;
        }

        // A loop of rejections (a misconfigured forwarder, say) sends at most
        // a few notices an hour per person.
        if (! $this->take_rejection_notice((int) $agent->ID)) {
            return;
        }

        $reference = $ticket ? (string) $ticket->reference : '#'.($ticket_id ?? '?');
        $url = $ticket && $reason !== self::REJECT_NO_ACCESS
            ? admin_url('admin.php?page=escalated&action=view&ticket_id='.(int) $ticket->id)
            : null;

        $this->send_rejection_notice($stored_email, $reference, $reason, $url);
    }

    /**
     * Count one rejection notice for a staff member; false once they have
     * had REJECTION_NOTICES_PER_HOUR in the current hour.
     */
    private function take_rejection_notice(int $user_id): bool
    {
        $key = 'escalated_agent_reply_notices_'.$user_id;
        $now = time();
        $window = get_transient($key);
        if (! is_array($window) || (int) ($window['until'] ?? 0) <= $now) {
            $window = ['count' => 0, 'until' => $now + HOUR_IN_SECONDS];
        }
        if ((int) $window['count'] >= self::REJECTION_NOTICES_PER_HOUR) {
            return false;
        }
        $window['count'] = (int) $window['count'] + 1;
        set_transient($key, $window, max(1, (int) $window['until'] - $now));

        return true;
    }

    /**
     * The sentence a rejection notice gives for a reason code.
     */
    public static function rejection_reason_text(string $reason): string
    {
        $reasons = [
            self::REJECT_SENDER_MISMATCH => __('it was sent from an address that does not match your account.', 'escalated'),
            self::REJECT_NOT_AUTHENTICATED => __('your mail server did not prove the message came from your domain (DMARC, or SPF and DKIM, did not pass).', 'escalated'),
            self::REJECT_AUTHENTICATION_NOT_CONFIGURED => __('sender checks for replies by email are not set up yet. An administrator needs to finish the setup under Escalated > Settings > Replies by email.', 'escalated'),
            self::REJECT_DOMAIN_NOT_ALLOWED => __('replies by email are not accepted from your email domain.', 'escalated'),
            self::REJECT_NO_ACCESS => __('you no longer have access to this ticket.', 'escalated'),
            self::REJECT_TICKET_NOT_FOUND => __('the ticket no longer exists.', 'escalated'),
            self::REJECT_EMPTY_BODY => __('no new text was found above the quoted message.', 'escalated'),
        ];

        return $reasons[$reason] ?? $reason;
    }

    /**
     * Tell a staff member that their emailed reply did not post, and why.
     *
     * Sent only to the address stored on their account, never to the From
     * address of the rejected message, and marked auto-generated so an
     * out-of-office responder does not answer it. It carries no threading
     * headers and no signed Reply-To, so replying to it cannot post on a
     * ticket.
     */
    private function send_rejection_notice(string $email, string $reference, string $reason, ?string $url): void
    {
        /* translators: %s: ticket reference */
        $subject = sprintf(__('Your reply to %s did not post', 'escalated'), $reference);
        /* translators: 1: ticket reference, 2: the reason, a sentence starting in lower case */
        $body = sprintf(__('Your emailed reply to ticket %1$s did not post: %2$s', 'escalated'), $reference, self::rejection_reason_text($reason))."\n\n";
        $body .= __('Open the ticket to reply there instead.', 'escalated')."\n";
        if ($url !== null) {
            /* translators: %s: ticket URL */
            $body .= "\n".sprintf(__('View ticket: %s', 'escalated'), $url)."\n";
        }

        $headers = [
            'Content-Type: text/plain; charset=UTF-8',
            (new NotificationService)->from_header(),
            'Auto-Submitted: auto-generated',
        ];

        Email_Threading::without_context(static fn () => wp_mail($email, $subject, $body, $headers));
    }

    private function mark_inbound(int $inbound_id, string $status, string $reason, ?int $ticket_id = null): void
    {
        $data = [
            'status' => $status,
            'error_message' => $reason,
            'processed_at' => current_time('mysql'),
        ];
        if ($ticket_id !== null) {
            $data['ticket_id'] = $ticket_id;
        }

        Escalated::db()->update(Escalated::table('inbound_emails'), $data, ['id' => $inbound_id]);
    }

    /**
     * Store raw inbound email attachments.
     *
     * The bytes go to the private attachment store under a random name via
     * AttachmentService::store_contents(); the sender's file name is kept only
     * as the download name, and its claimed MIME type is ignored.
     *
     * @param  string  $attachable_type  The parent type (e.g., 'reply', 'ticket').
     * @param  int  $attachable_id  The parent record ID.
     * @param  array  $attachments  Attachments as the inbound adapters produce them, each
     *                              with keys: name, type, content (raw bytes), size.
     * @return array Array of created attachment records (false entries for failures).
     */
    public function store_inbound_attachments(string $attachable_type, int $attachable_id, array $attachments): array
    {
        $service = new AttachmentService;
        $max_attachments = (int) Setting::get('max_attachments_per_reply', 5);
        $results = [];
        $count = 0;

        foreach ($attachments as $attachment) {
            if ($count >= $max_attachments) {
                break;
            }

            $content = $attachment['content'] ?? '';
            $results[] = is_string($content)
                ? $service->store_contents($attachable_type, $attachable_id, (string) ($attachment['name'] ?? ''), $content)
                : false;

            $count++;
        }

        return $results;
    }

    /**
     * The Message-IDs in a Message-ID, In-Reply-To or References header: each
     * <...> token, or the whitespace-separated values when there are none.
     *
     * sanitize_text_field() is not used on these: it removes "<id@host>"
     * entirely, as if it were an HTML tag. They are stored and compared as
     * printable ASCII without whitespace, at most 255 characters.
     *
     * @return array<int, string>
     */
    private function message_ids_in(?string $header): array
    {
        $header = (string) $header;

        $tokens = preg_match_all('/<[^<>]+>/', $header, $matches)
            ? $matches[0]
            : preg_split('/\s+/', trim($header), -1, PREG_SPLIT_NO_EMPTY);

        $message_ids = [];
        foreach ($tokens as $token) {
            $token = substr((string) preg_replace('/[^\x21-\x7E]/', '', $token), 0, 255);
            if ($token !== '') {
                $message_ids[] = $token;
            }
        }

        return $message_ids;
    }

    /**
     * A ticket by id, or null for no id or no such ticket.
     */
    private function find_ticket(?int $ticket_id): ?object
    {
        if ($ticket_id === null || $ticket_id <= 0) {
            return null;
        }

        return Ticket::find($ticket_id) ?: null;
    }
}
