<?php

use Escalated\Escalated;
use Escalated\Models\Setting;
use Escalated\Support\InboundEmailSettings;

/**
 * Shared by the reply-by-email tests.
 */
final class Agent_Reply_Test_Helpers
{
    /**
     * Activator::activate() runs DDL, which commits the test transaction, so
     * rows from earlier tests survive. Start each test from empty tables and
     * default settings.
     */
    public static function clean(): void
    {
        $db = Escalated::db();
        foreach (['tickets', 'replies', 'inbound_emails', 'attachments', 'ticket_activities', 'departments', 'department_agent', 'ticket_followers'] as $table) {
            $db->query('DELETE FROM '.Escalated::table($table));
        }

        $keys = array_merge(
            array_keys(InboundEmailSettings::BOOLEANS),
            InboundEmailSettings::LISTS,
            array_keys(InboundEmailSettings::REOPEN),
            ['visibility', 'notification_ticket_reply', 'notification_new_ticket']
        );
        foreach ($keys as $key) {
            Setting::delete($key);
        }

        $db->query("DELETE FROM {$db->options} WHERE option_name LIKE '\\_transient\\_%escalated\\_agent\\_reply\\_notices\\_%'");
    }

    /**
     * Emails the mock mailer captured for $address, optionally only those
     * whose subject contains $subject_contains.
     *
     * @return list<array>
     */
    public static function mails_to(string $address, string $subject_contains = ''): array
    {
        $found = [];
        foreach (tests_retrieve_phpmailer_instance()->mock_sent as $mail) {
            foreach ($mail['to'] as $recipient) {
                if (strcasecmp($recipient[0], $address) === 0
                    && ($subject_contains === '' || str_contains((string) $mail['subject'], $subject_contains))) {
                    $found[] = $mail;
                }
            }
        }

        return $found;
    }
}
