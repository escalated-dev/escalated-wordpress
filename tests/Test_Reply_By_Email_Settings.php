<?php

/**
 * The replies-by-email options on Escalated > Settings: stored in the
 * Escalated settings table, configuration as the fallback. Ported from
 * escalated-laravel's AgentReplySettingsTest.
 */

use Escalated\Admin\Admin_Settings;
use Escalated\Models\AuditLog;
use Escalated\Models\Setting;
use Escalated\Support\InboundEmailSettings;

require_once __DIR__.'/Support/Agent_Reply_Test_Helpers.php';

class Test_Reply_By_Email_Settings extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        \Escalated\Activator::activate();
        Agent_Reply_Test_Helpers::clean();
        update_option('escalated_email_inbound_secret', 'test-secret');
    }

    public function tear_down(): void
    {
        delete_option('escalated_email_inbound_secret');
        remove_all_filters('escalated_inbound_email_config');
        parent::tear_down();
    }

    public function test_defaults_leave_existing_installs_unchanged(): void
    {
        $this->assertSame([
            'agent_replies_enabled' => false,
            'agent_replies_require_authentication' => true,
            'agent_replies_notify_on_rejection' => true,
            'strip_quoted_requester_replies' => false,
            'agent_replies_allowed_domains' => '',
            'agent_replies_trusted_authserv_ids' => '',
            'reopen_on_requester_reply' => 'always',
            'reopen_on_agent_reply' => 'never',
        ], InboundEmailSettings::all());
        $this->assertFalse(InboundEmailSettings::reply_marker_enabled());
        $this->assertFalse(InboundEmailSettings::agent_replies_active());
    }

    public function test_shows_configured_values_until_an_admin_saves_them(): void
    {
        $configured = [
            'agent_replies_enabled' => true,
            'agent_replies_allowed_domains' => ['Example.com', 'corp.example.net'],
            'agent_replies_trusted_authserv_ids' => 'mx.example.com',
            'reopen_on_requester_reply' => 'resolved_only',
        ];
        add_filter('escalated_inbound_email_config', static fn ($value, $key) => $configured[$key] ?? $value, 10, 2);

        $values = InboundEmailSettings::all();

        $this->assertTrue($values['agent_replies_enabled']);
        $this->assertTrue($values['agent_replies_require_authentication']);
        $this->assertSame('example.com, corp.example.net', $values['agent_replies_allowed_domains']);
        $this->assertSame('mx.example.com', $values['agent_replies_trusted_authserv_ids']);
        $this->assertSame('resolved_only', $values['reopen_on_requester_reply']);
        $this->assertSame('never', $values['reopen_on_agent_reply']);
        $this->assertTrue(InboundEmailSettings::agent_replies_active());
    }

    public function test_saves_the_options_and_the_saved_values_win_over_configuration(): void
    {
        add_filter('escalated_inbound_email_config', static fn ($value, $key) => $key === 'agent_replies_enabled' ? false : $value, 10, 2);

        $errors = (new Admin_Settings)->persist([
            'agent_replies_enabled' => '1',
            'agent_replies_require_authentication' => '0',
            'agent_replies_allowed_domains' => " Example.com;\ncorp.example.net ",
            'agent_replies_notify_on_rejection' => '0',
            'agent_replies_trusted_authserv_ids' => 'MX.Example.com,  mx2.example.com',
            'reopen_on_requester_reply' => 'never',
            'reopen_on_agent_reply' => 'resolved_only',
            'strip_quoted_requester_replies' => '1',
        ]);

        $this->assertSame([], $errors);
        $this->assertSame('example.com, corp.example.net', Setting::get('agent_replies_allowed_domains'));
        $this->assertTrue(InboundEmailSettings::agent_replies_enabled());
        $this->assertFalse(InboundEmailSettings::agent_replies_require_authentication());
        $this->assertFalse(InboundEmailSettings::agent_replies_notify_on_rejection());
        $this->assertSame(['example.com', 'corp.example.net'], InboundEmailSettings::agent_replies_allowed_domains());
        $this->assertSame('mx.example.com, mx2.example.com', Setting::get('agent_replies_trusted_authserv_ids'));
        $this->assertSame(['mx.example.com', 'mx2.example.com'], InboundEmailSettings::trusted_authserv_ids());
        $this->assertSame('never', InboundEmailSettings::reopen_on_reply('requester'));
        $this->assertSame('resolved_only', InboundEmailSettings::reopen_on_reply('agent'));
        $this->assertTrue(InboundEmailSettings::strip_quoted_requester_replies());
    }

    public function test_refuses_an_unknown_reopen_value_or_a_malformed_domain(): void
    {
        $errors = (new Admin_Settings)->persist([
            'reopen_on_agent_reply' => 'sometimes',
            'agent_replies_allowed_domains' => 'example.com, not a domain',
            'agent_replies_trusted_authserv_ids' => 'mx.example.com, mx/evil',
        ]);

        $this->assertSame(['agent_replies_allowed_domains', 'agent_replies_trusted_authserv_ids', 'reopen_on_agent_reply'], array_keys($errors));
        $this->assertNull(Setting::get('reopen_on_agent_reply'));
        $this->assertNull(Setting::get('agent_replies_allowed_domains'));
        $this->assertNull(Setting::get('agent_replies_trusted_authserv_ids'));
    }

    public function test_a_payload_without_the_section_changes_none_of_its_settings(): void
    {
        (new Admin_Settings)->persist(['ticket_reference_prefix' => 'ESC']);

        foreach (array_merge(array_keys(InboundEmailSettings::BOOLEANS), InboundEmailSettings::LISTS, array_keys(InboundEmailSettings::REOPEN)) as $key) {
            $this->assertNull(Setting::get($key), $key);
        }
        $this->assertTrue(InboundEmailSettings::agent_replies_require_authentication());
    }

    public function test_unticking_a_box_posts_the_hidden_zero_and_turns_it_off(): void
    {
        // The browser sends the hidden 0 and, when ticked, the checkbox's 1
        // after it; PHP keeps the last, so an unticked box arrives as 0.
        (new Admin_Settings)->persist(['agent_replies_notify_on_rejection' => '0']);

        $this->assertFalse(InboundEmailSettings::agent_replies_notify_on_rejection());
    }

    public function test_changes_are_written_to_the_audit_log(): void
    {
        (new Admin_Settings)->persist(['agent_replies_enabled' => '1', 'reopen_on_agent_reply' => 'always']);

        $entry = \Escalated\Escalated::db()->get_row(
            'SELECT * FROM '.AuditLog::table()." WHERE action = 'settings.updated' ORDER BY id DESC LIMIT 1"
        );
        $this->assertNotNull($entry);
        $new = json_decode((string) $entry->new_values, true);
        $this->assertSame('1', $new['agent_replies_enabled'] ?? null);
        $this->assertSame('always', $new['reopen_on_agent_reply'] ?? null);
    }

    public function test_the_settings_page_shows_the_section_and_explains_a_missing_secret(): void
    {
        wp_set_current_user($this->factory->user->create(['role' => 'administrator']));
        delete_option('escalated_email_inbound_secret');

        ob_start();
        (new Admin_Settings)->render();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('id="replies-by-email"', $html);
        $this->assertStringContainsString('ESCALATED_EMAIL_INBOUND_SECRET', $html);
        foreach (['agent_replies_enabled', 'agent_replies_require_authentication', 'agent_replies_notify_on_rejection', 'agent_replies_allowed_domains', 'agent_replies_trusted_authserv_ids', 'reopen_on_requester_reply', 'reopen_on_agent_reply', 'strip_quoted_requester_replies'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $html, $field);
        }
        $this->assertMatchesRegularExpression('/name="agent_replies_require_authentication" value="1"\s+checked/', $html, 'On by default.');

        update_option('escalated_email_inbound_secret', 'test-secret');
        ob_start();
        (new Admin_Settings)->render();
        $this->assertStringNotContainsString('ESCALATED_EMAIL_INBOUND_SECRET', (string) ob_get_clean());
    }
}
