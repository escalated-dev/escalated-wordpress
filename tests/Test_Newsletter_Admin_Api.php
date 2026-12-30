<?php

/**
 * REST smoke tests for newsletter admin routes.
 */

use Escalated\Activator;
use Escalated\Services\Newsletter\NewsletterConfig;

class Test_Newsletter_Admin_Api extends WP_UnitTestCase
{
    private int $admin_id;

    private WP_REST_Server $server;

    public function set_up(): void
    {
        parent::set_up();
        Activator::activate();
        update_option(NewsletterConfig::OPTION_ENABLED, '1');
        $this->admin_id = $this->factory->user->create(['role' => 'escalated_admin']);
        global $wp_rest_server;
        $this->server = $wp_rest_server = new WP_REST_Server;
        do_action('rest_api_init');
    }

    public function tear_down(): void
    {
        global $wp_rest_server;
        $wp_rest_server = null;
        parent::tear_down();
    }

    public function test_routes_hidden_when_disabled(): void
    {
        update_option(NewsletterConfig::OPTION_ENABLED, '0');
        global $wp_rest_server;
        $wp_rest_server = new WP_REST_Server;
        do_action('rest_api_init');
        $routes = $wp_rest_server->get_routes();
        $this->assertArrayNotHasKey('/escalated/v1/admin/newsletters', $routes);
    }

    public function test_index_requires_manage_permission(): void
    {
        wp_set_current_user(0);
        $request = new WP_REST_Request('GET', '/escalated/v1/admin/newsletters');
        $response = $this->server->dispatch($request);
        $this->assertEquals(401, $response->get_status());
    }

    public function test_index_returns_inertia_shape(): void
    {
        wp_set_current_user($this->admin_id);
        $request = new WP_REST_Request('GET', '/escalated/v1/admin/newsletters');
        $response = $this->server->dispatch($request);
        $this->assertEquals(200, $response->get_status());
        $data = $response->get_data();
        $this->assertSame('Escalated/Admin/Newsletters/Index', $data['component']);
        $this->assertArrayHasKey('newsletters', $data['props']);
        $this->assertArrayHasKey('tab', $data['props']);
    }

    public function test_webhook_postmark_ok(): void
    {
        $request = new WP_REST_Request('POST', '/escalated/v1/webhooks/newsletter/postmark');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode(['RecordType' => 'Open', 'MessageID' => 'n-1-abc123@example.com']));
        $response = $this->server->dispatch($request);
        $this->assertEquals(200, $response->get_status());
        $this->assertSame(['ok' => true], $response->get_data());
    }

    public function test_preview_returns_html(): void
    {
        wp_set_current_user($this->admin_id);
        $request = new WP_REST_Request('POST', '/escalated/v1/admin/newsletters/preview');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode([
            'subject' => 'Hi',
            'body_markdown' => 'Hello **world**',
            'theme' => 'default',
        ]));
        $response = $this->server->dispatch($request);
        $this->assertEquals(200, $response->get_status());
        $this->assertArrayHasKey('html', $response->get_data());
    }

    private int $list_id = 0;

    private function newsletter(string $status): int
    {
        $this->list_id = $this->list_id ?: (int) \Escalated\Models\Newsletter\NewsletterList::create(['name' => 'All', 'kind' => 'static', 'filter_json' => null, 'created_by' => 1]);

        return (int) \Escalated\Models\Newsletter\Newsletter::create([
            'subject' => 'Before',
            'from_email' => 'news@example.com',
            'target_list_id' => $this->list_id,
            'body_markdown' => 'Hello',
            'status' => $status,
        ]);
    }

    private function change(int $id, string $subject, string $status = 'draft'): int
    {
        $request = new WP_REST_Request('PUT', '/escalated/v1/admin/newsletters/'.$id);
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode(['subject' => $subject, 'from_email' => 'news@example.com', 'target_list_id' => $this->list_id, 'body_markdown' => 'Hello', 'status' => $status]));

        return $this->server->dispatch($request)->get_status();
    }

    private function subject(int $id): string
    {
        return \Escalated\Models\Newsletter\Newsletter::find($id)->subject;
    }

    public function test_a_newsletter_that_is_going_out_or_has_gone_out_cannot_be_changed(): void
    {
        wp_set_current_user($this->admin_id);
        foreach (['sending', 'sent'] as $status) {
            $id = $this->newsletter($status);
            $this->assertSame(422, $this->change($id, 'After'), $status);
            $this->assertSame('Before', $this->subject($id), $status);
        }
        $draft = $this->newsletter('draft');
        $this->assertSame(200, $this->change($draft, 'After'));
        $this->assertSame('After', $this->subject($draft));
    }

    public function test_sending_now_plans_the_deliveries_without_reading_the_newsletter_again(): void
    {
        wp_set_current_user($this->admin_id);
        $draft = $this->newsletter('draft');
        $contact = \Escalated\Models\Contact::find_or_create_by_email('now@example.com', 'Now');
        global $wpdb;
        $wpdb->insert(\Escalated\Models\Newsletter\NewsletterListMember::table(), [
            'list_id' => $this->list_id, 'contact_id' => (int) $contact->id, 'added_at' => current_time('mysql'), 'added_by' => 1,
        ]);
        $table = \Escalated\Models\Newsletter\Newsletter::table();
        $saved = false;
        $fail = static function ($sql) use (&$saved, $table) {
            $saved = $saved || (preg_match('/^\s*UPDATE/i', $sql) && str_contains($sql, "`{$table}`"));

            return $saved && preg_match('/^\s*SELECT/i', $sql) && str_contains($sql, $table.' WHERE id') ? '' : $sql;
        };
        add_filter('query', $fail);
        try {
            $this->change($draft, 'Now', 'sending');
        } finally {
            remove_filter('query', $fail);
        }

        $this->assertTrue($saved);
        $this->assertSame('1', $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.\Escalated\Models\Newsletter\NewsletterDelivery::table().' WHERE newsletter_id = %d', $draft)));
    }

    public function test_a_draft_that_cannot_be_saved_is_a_server_error(): void
    {
        wp_set_current_user($this->admin_id);
        $draft = $this->newsletter('draft');
        $table = \Escalated\Models\Newsletter\Newsletter::table();
        $fail = static fn ($sql) => preg_match('/^\s*UPDATE/i', $sql) && str_contains($sql, "`{$table}`") ? '' : $sql;
        add_filter('query', $fail);
        try {
            $this->assertSame(500, $this->change($draft, 'After'));
        } finally {
            remove_filter('query', $fail);
        }
        $this->assertSame('Before', $this->subject($draft));
    }

    public function test_changing_a_scheduled_newsletter_needs_the_send_permission(): void
    {
        $scheduled = $this->newsletter('scheduled');
        $draft = $this->newsletter('draft');
        $editor = $this->factory->user->create(['role' => 'escalated_admin']);
        get_userdata($editor)->add_cap('escalated_newsletters_send', false);
        clean_user_cache($editor);
        wp_set_current_user($editor);

        $this->assertSame(403, $this->change($scheduled, 'After'));
        $this->assertSame('Before', $this->subject($scheduled));
        $this->assertSame(200, $this->change($draft, 'After'));

        wp_set_current_user($this->admin_id);
        $this->assertSame(200, $this->change($scheduled, 'After'));
        $this->assertSame('After', $this->subject($scheduled));
    }
}
