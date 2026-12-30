<?php

namespace Escalated\Cron;

use Escalated\Models\Newsletter\Newsletter;
use Escalated\Services\Newsletter\BounceSuppressionStore;
use Escalated\Services\Newsletter\ContactSegmentResolver;
use Escalated\Services\Newsletter\NewsletterConfig;
use Escalated\Services\Newsletter\NewsletterDispatcher;
use Escalated\Services\Newsletter\NewsletterPlanner;
use Escalated\Services\Newsletter\NewsletterRenderer;

class Newsletter_Dispatch
{
    private const LOCK_KEY = 'escalated_newsletter_dispatch_running';

    public function register(): void
    {
        add_action('escalated_dispatch_newsletters', [$this, 'run']);
    }

    public function run(): void
    {
        if (! NewsletterConfig::is_enabled()) {
            return;
        }
        if (get_transient(self::LOCK_KEY)) {
            return;
        }
        set_transient(self::LOCK_KEY, 1, 5 * MINUTE_IN_SECONDS);

        try {
            $this->plan_due();
            (new NewsletterDispatcher(new NewsletterRenderer))->dispatch_batch();
        } finally {
            delete_transient(self::LOCK_KEY);
        }
    }

    private function plan_due(): void
    {
        $wpdb = \Escalated\Escalated::db();
        $table = Newsletter::table();
        $now = current_time('mysql');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE status = 'scheduled' AND scheduled_at <= %s",
            $now
        )) ?: [];

        $planner = new NewsletterPlanner(new ContactSegmentResolver, new BounceSuppressionStore);
        foreach ($rows as $row) {
            // It may have been edited since it was selected. Planning uses only
            // its list, so claim it with that one instead of reading it again:
            // a claimed newsletter without deliveries would count as sent.
            try {
                $planner->save_and_plan(static fn () => $wpdb->query($wpdb->prepare(
                    "UPDATE {$table} SET status = 'sending' WHERE id = %d AND status = 'scheduled' AND scheduled_at <= %s AND COALESCE(target_list_id, 0) = %d",
                    (int) $row->id,
                    $now,
                    (int) $row->target_list_id
                )) === 1 ? $row : null);
            } catch (\Throwable $e) {
                // Still scheduled, so the next run tries again.
                error_log(sprintf('Escalated: newsletter %d could not be planned: %s', (int) $row->id, $e->getMessage()));
            }
        }
    }
}
