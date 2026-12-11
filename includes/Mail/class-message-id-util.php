<?php

namespace Escalated\Mail;

/**
 * Pure helpers for RFC 5322 Message-ID threading and signed Reply-To
 * addresses. Mirrors the NestJS reference
 * `escalated-nestjs/src/services/email/message-id.ts` and the Spring
 * `dev.escalated.services.email.MessageIdUtil`.
 *
 * Coexists with the existing `Email_Threading` class during the migration
 * window. New outbound paths should prefer this util so inbound Reply-To
 * verification has something to check against.
 *
 * ## Message-ID format
 *   <ticket-{ticketId}@{domain}>             initial ticket email
 *   <ticket-{ticketId}-reply-{replyId}@{domain}>  agent reply
 *
 * ## Signed Reply-To format
 *   reply+{ticketId}.{hmac8}@{domain}
 *
 * The signed Reply-To carries ticket identity even when clients strip our
 * Message-ID / In-Reply-To headers — the inbound provider webhook can
 * verify the HMAC prefix before routing a reply to its ticket.
 *
 * ## Agent Reply-To format (agent reply by email)
 *   reply+{ticketId}.a{userId}.{mac16}@{domain}
 *
 * Given only to a staff member's notifications, and only while agent
 * replies by email are on. It names the ticket and the recipient, and the
 * MAC (the first 16 hex characters of HMAC-SHA256 over
 * "{ticketId}|{userId}|agent") binds the two, so it cannot be edited to
 * point at another ticket or another person. The requester format above
 * is unchanged.
 */
class Message_Id_Util
{
    /**
     * Hex characters of HMAC-SHA256 kept in an agent Reply-To (64 bits).
     * Long enough that guessing one is not practical, short enough that
     * the local part stays under the 64-character limit for most ids.
     */
    public const AGENT_MAC_LENGTH = 16;

    /**
     * User ids that may appear in an agent Reply-To. WordPress ids are
     * integers; the pattern is the one every Escalated backend uses.
     */
    private const AGENT_USER_ID_PATTERN = '[A-Za-z0-9-]{1,64}';

    /**
     * Build an RFC 5322 Message-ID. Pass `null` for `$reply_id` on the
     * initial ticket email; the `-reply-{id}` tail is appended only when
     * `$reply_id` is non-null.
     */
    public static function build_message_id(int $ticket_id, ?int $reply_id, string $domain): string
    {
        $body = $reply_id !== null
            ? sprintf('ticket-%d-reply-%d', $ticket_id, $reply_id)
            : sprintf('ticket-%d', $ticket_id);

        return sprintf('<%s@%s>', $body, $domain);
    }

    /**
     * Extract the ticket id from a Message-ID we issued. Accepts the
     * header value with or without angle brackets. Returns `null` when
     * the input doesn't match our shape.
     */
    public static function parse_ticket_id_from_message_id(?string $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (preg_match('/ticket-(\d+)(?:-reply-\d+)?@/i', $raw, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    /**
     * Build a signed Reply-To address.
     */
    public static function build_reply_to(int $ticket_id, string $secret, string $domain): string
    {
        return sprintf('reply+%d.%s@%s', $ticket_id, self::sign($ticket_id, $secret), $domain);
    }

    /**
     * Verify a reply-to address (full `local@domain` or just the local
     * part). Returns the ticket id on success, `null` otherwise.
     */
    public static function verify_reply_to(?string $address, string $secret): ?int
    {
        if ($address === null || $address === '') {
            return null;
        }
        $at = strpos($address, '@');
        $local = $at !== false ? substr($address, 0, $at) : $address;
        if (! preg_match('/^reply\+(\d+)\.([a-f0-9]{8})$/i', $local, $m)) {
            return null;
        }
        $ticket_id = (int) $m[1];
        $expected = self::sign($ticket_id, $secret);

        return hash_equals(strtolower($expected), strtolower($m[2])) ? $ticket_id : null;
    }

    /**
     * Build an agent Reply-To address of the form
     * `reply+{ticketId}.a{userId}.{mac16}@{domain}`, or null when the user
     * id cannot be written into an address.
     *
     * @param  int|string  $user_id
     */
    public static function build_agent_reply_to(int $ticket_id, $user_id, string $secret, string $domain): ?string
    {
        $user_id = (string) $user_id;
        if (! preg_match('/^'.self::AGENT_USER_ID_PATTERN.'$/', $user_id)) {
            return null;
        }

        return sprintf('reply+%d.a%s.%s@%s', $ticket_id, $user_id, self::sign_agent($ticket_id, $user_id, $secret), $domain);
    }

    /**
     * Whether an address has the agent Reply-To shape. Says nothing about
     * whether its MAC is valid: use verify_agent_reply_to() for that.
     */
    public static function is_agent_reply_to(?string $address): bool
    {
        return self::parse_agent_reply_to($address) !== null;
    }

    /**
     * Verify an agent Reply-To (full address or local part). Returns
     * `[ticketId, userId]` when the MAC matches, null otherwise. The MAC is
     * compared in constant time and ignoring case; the user id is returned
     * as written in the address.
     *
     * @return array{0: int, 1: string}|null
     */
    public static function verify_agent_reply_to(?string $address, string $secret): ?array
    {
        if ($secret === '') {
            return null;
        }
        $parsed = self::parse_agent_reply_to($address);
        if ($parsed === null) {
            return null;
        }
        [$ticket_id, $user_id, $mac] = $parsed;

        return hash_equals(self::sign_agent($ticket_id, $user_id, $secret), strtolower($mac))
            ? [$ticket_id, $user_id]
            : null;
    }

    /**
     * @return array{0: int, 1: string, 2: string}|null
     */
    private static function parse_agent_reply_to(?string $address): ?array
    {
        if ($address === null || $address === '') {
            return null;
        }
        $at = strrpos($address, '@');
        $local = $at !== false ? substr($address, 0, $at) : $address;
        $pattern = '/^reply\+(\d+)\.a('.self::AGENT_USER_ID_PATTERN.')\.([a-f0-9]{'.self::AGENT_MAC_LENGTH.'})$/i';
        if (! preg_match($pattern, $local, $m)) {
            return null;
        }

        return [(int) $m[1], $m[2], $m[3]];
    }

    /**
     * MAC for an agent Reply-To: HMAC-SHA256 over "{ticketId}|{userId}|agent",
     * first AGENT_MAC_LENGTH hex characters. The "agent" suffix keeps it from
     * ever equalling a MAC made for another purpose with the same key.
     */
    private static function sign_agent(int $ticket_id, string $user_id, string $secret): string
    {
        return substr(hash_hmac('sha256', $ticket_id.'|'.$user_id.'|agent', $secret), 0, self::AGENT_MAC_LENGTH);
    }

    /**
     * 8-character HMAC-SHA256 prefix over the ticket id.
     */
    private static function sign(int $ticket_id, string $secret): string
    {
        return substr(hash_hmac('sha256', (string) $ticket_id, $secret), 0, 8);
    }
}
