<?php

namespace Escalated\Services\Newsletter;

use Escalated\Models\Contact;
use Escalated\Models\Newsletter\Newsletter;
use Escalated\Models\Newsletter\NewsletterDelivery;
use Escalated\Models\Newsletter\NewsletterList;

class NewsletterPlanner
{
    public function __construct(
        private readonly ContactSegmentResolver $segments,
        private readonly BounceSuppressionStore $bounces,
    ) {}

    /**
     * Save a newsletter as sending and plan it in one transaction. A dispatch
     * run in between would find no deliveries and count it as sent, and a
     * failure leaves it as it was.
     *
     * @param  callable(): ?object  $save  Saves it and returns it (id and
     *                                     target_list_id), or null when it was
     *                                     not saved.
     *
     * @throws \Throwable when it could not be planned
     */
    public function save_and_plan(callable $save): void
    {
        $wpdb = \Escalated\Escalated::db();
        if ($wpdb->query('START TRANSACTION') === false) {
            throw new \RuntimeException('The newsletter could not be planned.');
        }
        try {
            $newsletter = $save();
            if ($newsletter) {
                $this->plan($newsletter);
            }
            if ($wpdb->query('COMMIT') === false) {
                throw new \RuntimeException('The newsletter could not be planned.');
            }
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');

            throw $e;
        }
    }

    /** @throws \RuntimeException when the database refuses */
    public function plan(object $newsletter): void
    {
        Newsletter::update((int) $newsletter->id, ['status' => 'sending']);
        $this->check();

        $list = NewsletterList::find((int) $newsletter->target_list_id);
        $this->check();
        if (! $list) {
            Newsletter::update((int) $newsletter->id, ['summary_total' => 0]);

            return;
        }

        $contact_ids = $this->segments->resolve_sendable($list);
        $this->check();
        if ($contact_ids === []) {
            Newsletter::update((int) $newsletter->id, ['summary_total' => 0]);

            return;
        }

        $wpdb = \Escalated\Escalated::db();
        $contacts_table = Contact::table();
        $placeholders = implode(',', array_fill(0, count($contact_ids), '%d'));
        $contacts = $wpdb->get_results($wpdb->prepare(
            "SELECT id, email FROM {$contacts_table} WHERE id IN ({$placeholders})",
            ...$contact_ids
        )) ?: [];
        $this->check();

        $emails = array_map(fn ($c) => (string) $c->email, $contacts);
        $sendable = array_flip(array_map('strtolower', $this->bounces->filter_sendable($emails)));
        $this->check();

        $rows = [];
        $now = current_time('mysql');
        foreach ($contacts as $contact) {
            if (! isset($sendable[strtolower((string) $contact->email)])) {
                continue;
            }
            $rows[] = [
                'newsletter_id' => (int) $newsletter->id,
                'contact_id' => (int) $contact->id,
                'email_at_send' => (string) $contact->email,
                'status' => 'pending',
                'tracking_token' => $this->generate_token(),
                'attempt_count' => 0,
                'is_test' => 0,
                'created_at' => $now,
            ];
        }

        $table = NewsletterDelivery::table();
        foreach (array_chunk($rows, 500) as $chunk) {
            foreach ($chunk as $row) {
                if ($wpdb->insert($table, $row) === false) {
                    throw new \RuntimeException('The newsletter could not be planned.');
                }
            }
        }

        Newsletter::update((int) $newsletter->id, ['summary_total' => count($rows)]);
        $this->check();
    }

    /** A failed read looks like an empty one, so look at the last error. */
    private function check(): void
    {
        if (\Escalated\Escalated::db()->last_error !== '') {
            throw new \RuntimeException('The newsletter could not be planned.');
        }
    }

    private function generate_token(): string
    {
        return wp_generate_password(40, false, false);
    }
}
