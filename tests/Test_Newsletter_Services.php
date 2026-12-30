<?php

use Escalated\Activator;
use Escalated\Models\Contact;
use Escalated\Models\Newsletter\Newsletter;
use Escalated\Models\Newsletter\NewsletterDelivery;
use Escalated\Models\Newsletter\NewsletterList;
use Escalated\Models\Newsletter\NewsletterListMember;
use Escalated\Services\Newsletter\BounceSuppressionStore;
use Escalated\Services\Newsletter\ContactSegmentResolver;
use Escalated\Services\Newsletter\NewsletterConfig;
use Escalated\Services\Newsletter\NewsletterDispatcher;
use Escalated\Services\Newsletter\NewsletterPlanner;
use Escalated\Services\Newsletter\NewsletterRenderer;
use Escalated\Services\Newsletter\NewsletterTracker;

require_once __DIR__.'/Support/NewsletterSavepoints.php';

class Test_Newsletter_Services extends WP_UnitTestCase
{
    use Escalated_Test_Newsletter_Savepoints;

    public function set_up(): void
    {
        parent::set_up();
        Activator::activate();
        update_option(NewsletterConfig::OPTION_ENABLED, '1');
        add_filter('query', [self::class, 'as_savepoint']);
    }

    public function tear_down(): void
    {
        remove_filter('query', [self::class, 'as_savepoint']);
        parent::tear_down();
    }

    public function test_bounce_suppression_store(): void
    {
        $store = new BounceSuppressionStore;
        $this->assertSame(['a@example.com', 'b@example.com'], $store->filter_sendable(['a@example.com', 'b@example.com']));
        $store->mark_bounced('B@example.com');
        $this->assertTrue($store->is_bounced('b@example.com'));
        $this->assertSame(['a@example.com'], $store->filter_sendable(['a@example.com', 'b@example.com']));
    }

    public function test_segment_resolver_static_list(): void
    {
        $contact = Contact::find_or_create_by_email('seg@example.com', 'Seg');
        $list_id = NewsletterList::create([
            'name' => 'Static',
            'kind' => 'static',
            'filter_json' => null,
            'created_by' => 1,
        ]);
        global $wpdb;
        $wpdb->insert(NewsletterListMember::table(), [
            'list_id' => $list_id,
            'contact_id' => (int) $contact->id,
            'added_at' => current_time('mysql'),
            'added_by' => 1,
        ]);
        $list = NewsletterList::find($list_id);
        $resolver = new ContactSegmentResolver;
        $ids = $resolver->resolve_sendable($list);
        $this->assertContains((int) $contact->id, $ids);
    }

    public function test_planner_creates_deliveries(): void
    {
        $contact = Contact::find_or_create_by_email('plan@example.com', 'Plan');
        $list_id = NewsletterList::create([
            'name' => 'Plan List',
            'kind' => 'static',
            'filter_json' => null,
            'created_by' => 1,
        ]);
        global $wpdb;
        $wpdb->insert(NewsletterListMember::table(), [
            'list_id' => $list_id,
            'contact_id' => (int) $contact->id,
            'added_at' => current_time('mysql'),
            'added_by' => 1,
        ]);
        $nid = Newsletter::create([
            'subject' => 'Hello',
            'from_email' => 'sender@example.com',
            'target_list_id' => $list_id,
            'status' => 'draft',
        ]);
        $newsletter = Newsletter::find($nid);
        (new NewsletterPlanner(new ContactSegmentResolver, new BounceSuppressionStore))->plan($newsletter);
        $updated = Newsletter::find($nid);
        $this->assertSame('sending', $updated->status);
        $this->assertSame(1, (int) $updated->summary_total);
        $delivery = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM '.NewsletterDelivery::table().' WHERE newsletter_id = %d',
            $nid
        ));
        $this->assertNotNull($delivery);
        $this->assertSame('pending', $delivery->status);
    }

    public function test_tracker_record_open(): void
    {
        global $wpdb;
        $nid = Newsletter::create([
            'subject' => 'T',
            'from_email' => 's@example.com',
            'target_list_id' => 1,
            'status' => 'sending',
        ]);
        $token = 'tok'.wp_generate_password(32, false, false);
        $wpdb->insert(NewsletterDelivery::table(), [
            'newsletter_id' => $nid,
            'contact_id' => 1,
            'email_at_send' => 'r@example.com',
            'status' => 'sent',
            'tracking_token' => $token,
            'attempt_count' => 0,
            'is_test' => 0,
            'created_at' => current_time('mysql'),
        ]);
        (new NewsletterTracker(new BounceSuppressionStore))->record_open($token);
        $d = NewsletterDelivery::find_by_token($token);
        $this->assertNotNull($d->opened_at);
    }

    public function test_dispatcher_respects_rate_limit(): void
    {
        add_filter('escalated_newsletter_mail_configured', '__return_true');
        $calls = 0;
        add_filter('pre_wp_mail', function () use (&$calls) {
            $calls++;

            return true;
        });

        global $wpdb;
        $list_id = NewsletterList::create([
            'name' => 'Rate',
            'kind' => 'static',
            'filter_json' => null,
            'created_by' => 1,
        ]);
        $nid = Newsletter::create([
            'subject' => 'Rate',
            'from_email' => 's@example.com',
            'target_list_id' => $list_id,
            'status' => 'sending',
        ]);
        $now = current_time('mysql');
        for ($i = 0; $i < 3; $i++) {
            $wpdb->insert(NewsletterDelivery::table(), [
                'newsletter_id' => $nid,
                'contact_id' => 1,
                'email_at_send' => "u{$i}@example.com",
                'status' => 'pending',
                'tracking_token' => wp_generate_password(40, false, false),
                'attempt_count' => 0,
                'is_test' => 0,
                'created_at' => $now,
            ]);
        }

        \Escalated\Models\Setting::set('newsletter.rate_limit_per_minute', '1');
        \Escalated\Models\Setting::set('newsletter.batch_size', '10');

        $dispatcher = new NewsletterDispatcher(new NewsletterRenderer);
        $dispatcher->dispatch_batch();
        $this->assertLessThanOrEqual(1, $calls);
    }

    public function test_only_newsletters_that_are_sending_are_mailed(): void
    {
        // The dispatcher commits, so limits and rows of an earlier test may still be there.
        \Escalated\Models\Setting::set('newsletter.rate_limit_per_minute', '1000');
        \Escalated\Models\Setting::set('newsletter.batch_size', '100');
        $mailed = [];
        add_filter('pre_wp_mail', static function ($sent, $mail) use (&$mailed) {
            $mailed[] = $mail['to'];

            return true;
        }, 10, 2);
        global $wpdb;
        $contact = Contact::find_or_create_by_email('pause@example.com', 'Pause');
        foreach (['paused', 'sending'] as $status) {
            $wpdb->insert(NewsletterDelivery::table(), [
                'newsletter_id' => Newsletter::create(['subject' => 'Hi', 'from_email' => 's@example.com', 'target_list_id' => 1, 'body_markdown' => 'Hi', 'status' => $status]),
                'contact_id' => (int) $contact->id,
                'email_at_send' => $status.'@example.com',
                'status' => 'pending',
                'tracking_token' => 'token-'.$status,
                'created_at' => current_time('mysql'),
            ]);
        }

        (new NewsletterDispatcher(new NewsletterRenderer))->dispatch_batch();

        $this->assertContains('sending@example.com', $mailed);
        $this->assertNotContains('paused@example.com', $mailed);
        $this->assertSame('pending', NewsletterDelivery::find_by_token('token-paused')->status);
    }

    public function test_each_delivery_is_claimed_right_before_it_is_mailed(): void
    {
        global $wpdb;
        \Escalated\Models\Setting::set('newsletter.rate_limit_per_minute', '100');
        $contact = Contact::find_or_create_by_email('claim@example.com', 'Claim');
        // What happens elsewhere while the first of two is being mailed.
        $meanwhile = [
            'paused' => static fn (int $id) => Newsletter::update($id, ['status' => 'paused']),
            'taken' => static fn () => $wpdb->update(NewsletterDelivery::table(), ['status' => 'queued', 'claimed_at' => gmdate('Y-m-d H:i:s')], ['tracking_token' => 'taken-2']),
        ];
        foreach ($meanwhile as $case => $happens) {
            $id = Newsletter::create(['subject' => 'Hi', 'from_email' => 's@example.com', 'target_list_id' => 1, 'body_markdown' => 'Hi', 'status' => 'sending']);
            foreach ([1, 2] as $n) {
                $wpdb->insert(NewsletterDelivery::table(), [
                    'newsletter_id' => $id, 'contact_id' => (int) $contact->id, 'email_at_send' => "{$case}{$n}@example.com",
                    'status' => 'pending', 'tracking_token' => "{$case}-{$n}", 'created_at' => current_time('mysql'),
                ]);
            }
            $mailed = [];
            $mail = static function ($sent, $mail) use (&$mailed, $happens, $id) {
                $mailed[] = $mail['to'];
                $happens($id);

                return true;
            };
            add_filter('pre_wp_mail', $mail, 10, 2);
            (new NewsletterDispatcher(new NewsletterRenderer))->dispatch_batch();
            remove_filter('pre_wp_mail', $mail, 10);

            $this->assertSame(["{$case}1@example.com"], $mailed);
            $this->assertSame('sent', NewsletterDelivery::find_by_token("{$case}-1")->status);
        }
        $this->assertSame('pending', NewsletterDelivery::find_by_token('paused-2')->status);
    }

    public function test_the_limit_holds_when_the_counter_cannot_be_saved(): void
    {
        \Escalated\Models\Setting::set('newsletter.rate_limit_per_minute', '1');
        \Escalated\Models\Setting::set('newsletter.batch_size', '10');
        $contact = Contact::find_or_create_by_email('limit@example.com', 'Limit');
        $id = Newsletter::create(['subject' => 'Hi', 'from_email' => 's@example.com', 'target_list_id' => 1, 'body_markdown' => 'Hi', 'status' => 'sending']);
        global $wpdb;
        foreach ([1, 2, 3] as $n) {
            $wpdb->insert(NewsletterDelivery::table(), [
                'newsletter_id' => $id, 'contact_id' => (int) $contact->id, 'email_at_send' => "limit{$n}@example.com",
                'status' => 'pending', 'tracking_token' => "limit-{$n}", 'created_at' => current_time('mysql'),
            ]);
        }
        // The counter always reads as nothing sent.
        foreach ([time(), time() + MINUTE_IN_SECONDS] as $time) {
            add_filter('pre_transient_escalated_newsletters_sent_'.gmdate('YmdHi', $time), '__return_zero');
        }
        $mailed = 0;
        add_filter('pre_wp_mail', static function () use (&$mailed) {
            $mailed++;

            return true;
        });

        (new NewsletterDispatcher(new NewsletterRenderer))->dispatch_batch();

        $this->assertSame(1, $mailed);
    }

    public function test_a_newsletter_is_not_planned_when_the_suppression_list_cannot_be_read(): void
    {
        $contact = Contact::find_or_create_by_email('bounced@example.com', 'Bounced');
        (new BounceSuppressionStore)->mark_bounced('bounced@example.com');
        $list_id = NewsletterList::create(['name' => 'Bounced', 'kind' => 'static', 'filter_json' => null, 'created_by' => 1]);
        global $wpdb;
        $wpdb->insert(NewsletterListMember::table(), [
            'list_id' => $list_id, 'contact_id' => (int) $contact->id, 'added_at' => current_time('mysql'), 'added_by' => 1,
        ]);
        $id = Newsletter::create(['subject' => 'Hi', 'from_email' => 's@example.com', 'target_list_id' => $list_id, 'status' => 'draft']);
        $newsletter = Newsletter::find($id);
        $failed = false;
        $fail = static function ($sql) use (&$failed) {
            if (! str_contains($sql, 'newsletter.suppressed_emails')) {
                return $sql;
            }
            $failed = true;

            return 'SELECT broken FROM';
        };
        $error = null;
        $suppress = $wpdb->suppress_errors(true);
        add_filter('query', $fail);
        try {
            (new NewsletterPlanner(new ContactSegmentResolver, new BounceSuppressionStore))->save_and_plan(static fn () => $newsletter);
        } catch (\RuntimeException $e) {
            $error = $e;
        } finally {
            remove_filter('query', $fail);
            $wpdb->suppress_errors($suppress);
        }

        $this->assertTrue($failed);
        $this->assertNotNull($error);
        $this->assertSame('draft', Newsletter::find($id)->status);
        $this->assertSame('0', $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.NewsletterDelivery::table().' WHERE newsletter_id = %d', $id)));
    }

    public function test_a_newsletter_is_not_planned_without_a_transaction(): void
    {
        $planner = new NewsletterPlanner(new ContactSegmentResolver, new BounceSuppressionStore);
        $called = false;
        $fail = static fn ($sql) => in_array($sql, ['START TRANSACTION', 'SAVEPOINT escalated_test'], true) ? '' : $sql;
        add_filter('query', $fail, 20);
        try {
            $planner->save_and_plan(static function () use (&$called) {
                $called = true;

                return null;
            });
            $this->fail('It should not be planned.');
        } catch (\RuntimeException $e) {
            $this->assertFalse($called);
        } finally {
            remove_filter('query', $fail, 20);
        }
    }

    public function test_a_newsletter_with_mail_left_is_not_counted_as_sent_when_a_count_fails(): void
    {
        $contact = Contact::find_or_create_by_email('left@example.com', 'Left');
        $attrs = ['subject' => 'Hi', 'from_email' => 's@example.com', 'target_list_id' => 1, 'status' => 'sending'];
        $left = Newsletter::create($attrs);
        $done = Newsletter::create($attrs);
        global $wpdb;
        $wpdb->insert(NewsletterDelivery::table(), [
            'newsletter_id' => $left, 'contact_id' => (int) $contact->id, 'email_at_send' => 'left@example.com',
            'status' => 'pending', 'next_attempt_at' => '2099-01-01 00:00:00', 'tracking_token' => 'left', 'created_at' => current_time('mysql'),
        ]);
        $fail = static fn ($sql) => str_contains($sql, 'COUNT(*)') ? '' : $sql;
        add_filter('query', $fail);
        try {
            (new NewsletterDispatcher(new NewsletterRenderer))->dispatch_batch();
        } finally {
            remove_filter('query', $fail);
        }

        $this->assertSame('sending', Newsletter::find($left)->status);
        $this->assertSame('sent', Newsletter::find($done)->status);
        $this->assertNotEmpty(Newsletter::find($done)->sent_at);
    }

    public function test_a_due_newsletter_is_planned_without_reading_it_again(): void
    {
        $contact = Contact::find_or_create_by_email('due@example.com', 'Due');
        $list_id = NewsletterList::create(['name' => 'Due', 'kind' => 'static', 'filter_json' => null, 'created_by' => 1]);
        global $wpdb;
        $wpdb->insert(NewsletterListMember::table(), [
            'list_id' => $list_id, 'contact_id' => (int) $contact->id, 'added_at' => current_time('mysql'), 'added_by' => 1,
        ]);
        $id = (int) Newsletter::create([
            'subject' => 'Due', 'from_email' => 'sender@example.com', 'target_list_id' => $list_id,
            'status' => 'scheduled', 'scheduled_at' => '2020-01-01 00:00:00',
        ]);

        // Reads of the single newsletter fail from the moment it is claimed.
        $table = Newsletter::table();
        $fail = static fn ($sql) => preg_match('/^\s*SELECT/i', $sql) && str_contains($sql, $table.' WHERE id') ? '' : $sql;
        add_filter('query', $fail);
        try {
            $plan = new ReflectionMethod(\Escalated\Cron\Newsletter_Dispatch::class, 'plan_due');
            $plan->setAccessible(true);
            $plan->invoke(new \Escalated\Cron\Newsletter_Dispatch);
        } finally {
            remove_filter('query', $fail);
        }

        $this->assertSame('sending', Newsletter::find($id)->status);
        $this->assertSame('1', $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.NewsletterDelivery::table().' WHERE newsletter_id = %d', $id)));
    }

    public function test_a_click_goes_only_to_a_link_of_the_newsletter_it_was_mailed_in(): void
    {
        $contact = Contact::find_or_create_by_email('click@example.com', 'Click');
        $newsletter = Newsletter::find((int) Newsletter::create([
            'subject' => 'Hello',
            'from_email' => 'sender@example.com',
            'target_list_id' => 1,
            'body_markdown' => '<a href="https://shop.example/a?x=1&amp;y=2">one</a> <a href="https://shop.example/b">two</a>',
            'status' => 'sent',
        ]));
        global $wpdb;
        $wpdb->insert(NewsletterDelivery::table(), [
            'newsletter_id' => (int) $newsletter->id,
            'contact_id' => (int) $contact->id,
            'email_at_send' => 'click@example.com',
            'status' => 'sent',
            'tracking_token' => 'click-token',
            'created_at' => current_time('mysql'),
        ]);
        // The plugin's own renderer makes no links; sites plug in one that does.
        add_filter('escalated_newsletter_markdown_renderer', static fn ($html, $markdown) => $markdown, 10, 2);
        $delivery = NewsletterDelivery::find_by_token('click-token');
        $renderer = new NewsletterRenderer;

        preg_match_all('#href="([^"]*/n/c/click-token[^"]*)"#', $renderer->render($delivery, $newsletter, $contact), $links);
        $this->assertCount(2, $links[1]);
        $query = [];
        foreach ($links[1] as $i => $link) {
            parse_str((string) wp_parse_url(html_entity_decode($link), PHP_URL_QUERY), $query[$i]);
        }
        $click = [\Escalated\Frontend\Newsletter_Public_Routes::class, 'click_target'];
        $encode = static fn (string $url) => rtrim(strtr(base64_encode($url), '+/', '-_'), '=');

        $this->assertSame(['u', 'escalated_sig'], array_keys($query[0]), 'a parameter WordPress reads itself');
        $this->assertSame('https://shop.example/a?x=1&y=2', $click('click-token', $query[0]['u'], $query[0]['escalated_sig']));
        $this->assertSame('https://shop.example/b', $click('click-token', $query[1]['u'], $query[1]['escalated_sig']));

        foreach (['', $query[1]['escalated_sig'], 'x'] as $signature) {
            $this->assertNull($click('click-token', $encode('https://elsewhere.example/'), $signature));
        }
        $this->assertNull($click('no-such-token', $query[1]['u'], ''));
        $this->assertNull($click('click-token', ['a'], ''));

        // Mailed before links were signed.
        $this->assertSame('https://shop.example/a?x=1&y=2', $click('click-token', $encode('https://shop.example/a?x=1&amp;y=2'), ''));

        // A signed link outlives a change of the text.
        Newsletter::update((int) $newsletter->id, ['body_markdown' => 'Nothing here']);
        $this->assertSame('https://shop.example/b', $click('click-token', $query[1]['u'], $query[1]['escalated_sig']));
        $this->assertNull($click('click-token', $query[1]['u'], ''));

        $page = $renderer->render($delivery, $newsletter, $contact, null, false);
        $this->assertStringNotContainsString('/n/c/', $page);
        $this->assertStringContainsString('href="https://shop.example/b"', $page);
    }
}
