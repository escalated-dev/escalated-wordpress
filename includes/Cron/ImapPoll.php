<?php

namespace Escalated\Cron;

use Escalated\Escalated;
use Escalated\Mail\ImapMailbox;
use Escalated\Mail\Inbound_Message;
use Escalated\Models\Setting;
use Escalated\Services\InboundEmailService;

final class ImapPoll
{
    public const HOOK = 'escalated_poll_imap';

    public function __construct(private ImapMailbox $mailbox = new ImapMailbox) {}

    private static function enabled(): bool
    {
        return Setting::get_bool('inbound_email_imap_enabled') && Setting::get_bool('inbound_email_enabled');
    }

    public static function schedule(): void
    {
        $scheduled = wp_next_scheduled(self::HOOK);
        if (! self::enabled() || ! ImapMailbox::configured()) {
            if ($scheduled) {
                wp_clear_scheduled_hook(self::HOOK);
            }
        } elseif (! $scheduled) {
            wp_schedule_event(time(), 'escalated_every_minute', self::HOOK);
        }
    }

    public function run(): void
    {
        if (! self::enabled()) {
            return;
        }

        $db = Escalated::db();
        $table = Escalated::table('inbound_emails');
        $lock = 'escalated-imap-'.md5($table);
        if ((int) $db->get_var($db->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
            return;
        }

        try {
            $service = new InboundEmailService;
            $this->mailbox->poll(static function (Inbound_Message $message) use ($service, $db, $table): bool {
                $service->process($message, 'imap');
                // A previous poll may have finished before it could mark the UID read.
                $receipt = $db->get_row($db->prepare("SELECT status, ticket_id FROM {$table} WHERE message_id = %s", $message->messageId));

                return $receipt && (in_array($receipt->status, ['ignored', 'rejected'], true)
                    || ($receipt->status === 'processed' && $receipt->ticket_id));
            });
        } finally {
            $db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
}
