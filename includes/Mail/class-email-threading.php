<?php

/**
 * Email Threading - adds In-Reply-To, References, and Message-ID headers
 * to outbound WordPress emails for proper email threading support.
 *
 * Delegates to Message_Id_Util for header generation so the format
 * matches the canonical NestJS reference and inbound Reply-To
 * verification has something to check against.
 */

namespace Escalated\Mail;

class Email_Threading
{
    /**
     * The ticket (and reply) the emails being sent now are about, one entry
     * per hook dispatch in progress, innermost last. An entry is pushed when
     * escalated_ticket_created or escalated_reply_created starts (priority
     * 5) and popped when it ends (PHP_INT_MAX), so every email sent by the
     * listeners in between, one per recipient, gets the same headers, and
     * mail sent after the hook gets none.
     *
     * @var list<array{ticket: ?object, reply: ?object}>
     */
    private static array $stack = [];

    /**
     * Register WordPress hooks for email threading.
     */
    public function register(): void
    {
        add_filter('wp_mail', [$this, 'add_threading_headers'], 10, 1);
        add_action('escalated_reply_created', [$this, 'set_reply_context'], 5, 2);
        add_action('escalated_ticket_created', [$this, 'set_ticket_context'], 5, 1);
        add_action('escalated_reply_created', [$this, 'end_context'], PHP_INT_MAX, 2);
        add_action('escalated_ticket_created', [$this, 'end_context'], PHP_INT_MAX, 1);
    }

    /**
     * Start a ticket context for the emails sent while the current hook
     * runs. Tolerates non-object args (e.g. listeners firing with `null`):
     * an empty context is pushed, so end_context() still pairs up and no
     * headers are added.
     */
    public function set_ticket_context($ticket): void
    {
        self::$stack[] = ['ticket' => is_object($ticket) ? $ticket : null, 'reply' => null];
    }

    /**
     * Start a reply context for the emails sent while the current hook runs.
     */
    public function set_reply_context($reply, $ticket = null): void
    {
        $valid = is_object($reply) && is_object($ticket);
        self::$stack[] = ['ticket' => $valid ? $ticket : null, 'reply' => $valid ? $reply : null];
    }

    /**
     * End the context the matching set_*_context() call started. Takes the
     * hook's arguments only so it is registered with the same count; they
     * are not used.
     */
    public function end_context(...$hook_args): void
    {
        array_pop(self::$stack);
    }

    /**
     * Run $callback with no ticket context, so mail it sends carries no
     * threading headers and no signed Reply-To (used for the notice that an
     * agent's emailed reply was rejected).
     *
     * @return mixed What $callback returns.
     */
    public static function without_context(callable $callback)
    {
        self::$stack[] = ['ticket' => null, 'reply' => null];
        try {
            return $callback();
        } finally {
            array_pop(self::$stack);
        }
    }

    /**
     * Add threading headers to outbound WordPress emails.
     *
     * @param  array  $args  The wp_mail arguments.
     * @return array Modified wp_mail arguments.
     */
    public function add_threading_headers(array $args): array
    {
        $context = self::$stack === [] ? null : self::$stack[count(self::$stack) - 1];
        if ($context === null || $context['ticket'] === null) {
            return $args;
        }

        $ticket = $context['ticket'];
        $reply = $context['reply'];
        $domain = self::get_email_domain();

        $headers = is_array($args['headers']) ? $args['headers'] : [];
        if (is_string($args['headers'])) {
            $headers = explode("\n", $args['headers']);
            $headers = array_filter(array_map('trim', $headers));
        }

        $message_id = self::generate_message_id($ticket, $reply, $domain);
        $headers[] = sprintf('Message-ID: %s', $message_id);

        if ($reply) {
            // Thread the reply off the ticket root.
            $root = self::generate_ticket_message_id($ticket, $domain);
            $headers[] = sprintf('In-Reply-To: %s', $root);
            $headers[] = sprintf('References: %s', $root);
        }

        // Signed Reply-To so the inbound webhook can verify ticket
        // identity even when clients strip the Message-ID chain. A staff
        // recipient gets an address bound to them while agent replies by
        // email are on; everyone else gets the ticket's address.
        $reply_to = self::agent_reply_to_for($ticket, $args['to'] ?? null, $domain)
            ?? self::get_signed_reply_to($ticket, $domain);
        if ($reply_to !== null) {
            $headers[] = sprintf('Reply-To: %s', $reply_to);
        }

        $args['headers'] = $headers;

        return $args;
    }

    /**
     * Whether an email about $ticket to $recipient carries an agent
     * Reply-To, so a reply from that mailbox posts on the ticket as them.
     *
     * @param  string|array|null  $recipient  wp_mail's `to`.
     */
    public static function uses_agent_reply_address(object $ticket, $recipient): bool
    {
        return self::agent_reply_to_for($ticket, $recipient) !== null;
    }

    /**
     * The agent Reply-To for an email to one staff member who is not the
     * ticket's requester, or null: for anyone else, for an email to several
     * addresses, and while agent replies by email are off or no inbound
     * secret is set.
     *
     * The recipient is found by email address, the way the notifications
     * address their emails.
     *
     * @param  string|array|null  $recipient  wp_mail's `to`.
     */
    public static function agent_reply_to_for(object $ticket, $recipient, ?string $domain = null): ?string
    {
        if (! \Escalated\Support\InboundEmailSettings::agent_replies_active() || empty($ticket->id)) {
            return null;
        }

        $address = self::single_address($recipient);
        if ($address === null) {
            return null;
        }

        $user = get_user_by('email', $address);
        if (! $user instanceof \WP_User) {
            return null;
        }

        $is_requester = (! empty($ticket->requester_id) && (int) $ticket->requester_id === (int) $user->ID)
            || (! empty($ticket->guest_email) && strcasecmp(trim((string) $ticket->guest_email), $address) === 0);
        if ($is_requester || ! \Escalated\Services\TicketAccess::is_staff((int) $user->ID)) {
            return null;
        }

        return Message_Id_Util::build_agent_reply_to(
            (int) $ticket->id,
            (int) $user->ID,
            self::get_inbound_secret(),
            $domain ?? self::get_email_domain()
        );
    }

    /**
     * The one address in wp_mail's `to` ("a@b", "Name <a@b>" or a
     * one-element array), or null for none or several.
     *
     * @param  string|array|null  $recipient
     */
    private static function single_address($recipient): ?string
    {
        if (is_array($recipient)) {
            if (count($recipient) !== 1) {
                return null;
            }
            $recipient = reset($recipient);
        }
        if (! is_string($recipient) || str_contains($recipient, ',')) {
            return null;
        }
        if (preg_match('/<([^<>]+)>/', $recipient, $m)) {
            $recipient = $m[1];
        }
        $recipient = trim($recipient);

        return is_email($recipient) ? $recipient : null;
    }

    /**
     * Generate a Message-ID for a ticket (the thread anchor).
     */
    public static function generate_ticket_message_id(object $ticket, string $domain): string
    {
        return Message_Id_Util::build_message_id((int) $ticket->id, null, $domain);
    }

    /**
     * Generate a Message-ID for a specific email. Initial ticket
     * notifications use the anchor form; replies use the reply form
     * that includes the reply id.
     */
    public static function generate_message_id(object $ticket, ?object $reply, string $domain): string
    {
        if ($reply) {
            return Message_Id_Util::build_message_id((int) $ticket->id, (int) $reply->id, $domain);
        }

        return self::generate_ticket_message_id($ticket, $domain);
    }

    /**
     * Return the signed Reply-To address for a ticket, or null when
     * no inbound secret is configured.
     *
     * @return string|null Full `reply+{id}.{hmac8}@{domain}` address.
     */
    public static function get_signed_reply_to(object $ticket, ?string $domain = null): ?string
    {
        $secret = self::get_inbound_secret();
        if ($secret === '') {
            return null;
        }

        return Message_Id_Util::build_reply_to(
            (int) $ticket->id,
            $secret,
            $domain ?? self::get_email_domain()
        );
    }

    /**
     * Get the email domain for Message-ID generation. Resolution:
     *   1. escalated_email_domain option (admin-configurable)
     *   2. ESCALATED_EMAIL_DOMAIN PHP constant
     *   3. WordPress site_url() host
     *   4. 'localhost'
     */
    public static function get_email_domain(): string
    {
        $configured = get_option('escalated_email_domain', '');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }
        if (defined('ESCALATED_EMAIL_DOMAIN') && ESCALATED_EMAIL_DOMAIN !== '') {
            return (string) ESCALATED_EMAIL_DOMAIN;
        }
        $site_url = wp_parse_url(site_url(), PHP_URL_HOST);

        return $site_url ?: 'localhost';
    }

    /**
     * Return the HMAC secret used to sign Reply-To addresses. Empty
     * string means "Reply-To signing disabled".
     */
    public static function get_inbound_secret(): string
    {
        $configured = get_option('escalated_email_inbound_secret', '');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }
        if (defined('ESCALATED_EMAIL_INBOUND_SECRET') && ESCALATED_EMAIL_INBOUND_SECRET !== '') {
            return (string) ESCALATED_EMAIL_INBOUND_SECRET;
        }

        return '';
    }

    /**
     * Get the current ticket context (for testing).
     */
    public static function get_current_ticket(): ?object
    {
        return self::$stack === [] ? null : self::$stack[count(self::$stack) - 1]['ticket'];
    }

    /**
     * Reset the context (useful for testing).
     */
    public static function reset_context(): void
    {
        self::$stack = [];
    }
}
