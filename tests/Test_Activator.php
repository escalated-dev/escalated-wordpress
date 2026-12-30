<?php

/**
 * Tests for the Activator class.
 *
 * Verifies that plugin activation creates all database tables, custom roles,
 * default settings, and cron events.
 */

use Escalated\Activator;
use Escalated\Escalated;
use Escalated\Models\Setting;
use Escalated\Models\TwoFactor;
use Escalated\Models\Webhook;
use Escalated\Services\TicketSnoozeService;
use Escalated\Services\WebhookDispatcher;
use Escalated\Support\TwoFactorUnavailable;

class Test_Activator extends WP_UnitTestCase
{
    /**
     * Run activation before each test.
     */
    public function set_up(): void
    {
        parent::set_up();
        Activator::activate();
    }

    /**
     * Core Escalated tables exist after activation (including skills management).
     */
    public function test_tables_created(): void
    {
        global $wpdb;

        $tables = [
            'escalated_departments',
            'escalated_department_agent',
            'escalated_sla_policies',
            'escalated_tickets',
            'escalated_replies',
            'escalated_attachments',
            'escalated_tags',
            'escalated_ticket_tag',
            'escalated_ticket_activities',
            'escalated_escalation_rules',
            'escalated_canned_responses',
            'escalated_macros',
            'escalated_inbound_emails',
            'escalated_ticket_followers',
            'escalated_satisfaction_ratings',
            'escalated_settings',
            'escalated_api_tokens',
            'escalated_permissions',
            'escalated_roles',
            'escalated_role_permissions',
            'escalated_role_users',
            'escalated_skills',
            'escalated_skill_routing_tags',
            'escalated_skill_routing_departments',
            'escalated_agent_skills',
            'escalated_ticket_subjects',
            'escalated_audit_logs',
        ];

        $existing_tables = $wpdb->get_col('SHOW TABLES');

        foreach ($tables as $table) {
            $full_table = $wpdb->prefix.$table;
            $this->assertContains($full_table, $existing_tables, "Table {$full_table} should exist.");
        }
    }

    /**
     * Custom roles escalated_admin, escalated_agent, and escalated_light_agent should exist.
     */
    public function test_roles_created(): void
    {
        $this->assertNotNull(get_role('escalated_admin'), 'Role escalated_admin should exist.');
        $this->assertNotNull(get_role('escalated_agent'), 'Role escalated_agent should exist.');
        $this->assertNotNull(get_role('escalated_light_agent'), 'Role escalated_light_agent should exist.');
    }

    /**
     * All granular capability names derived from permission slugs.
     *
     * Each slug like "ticket.view" maps to the WordPress capability
     * "escalated_ticket_view" (prefix "escalated_", dots become underscores).
     *
     * @return string[]
     */
    private function get_all_caps(): array
    {
        return [
            // Tickets
            'escalated_ticket_view',
            'escalated_ticket_create',
            'escalated_ticket_edit',
            'escalated_ticket_delete',
            'escalated_ticket_assign',
            'escalated_ticket_merge',
            'escalated_ticket_close',
            'escalated_ticket_export',
            // Replies
            'escalated_reply_create',
            'escalated_reply_create_internal',
            'escalated_reply_edit',
            'escalated_reply_delete',
            // Knowledge Base
            'escalated_kb_view',
            'escalated_kb_create',
            'escalated_kb_edit',
            'escalated_kb_delete',
            'escalated_kb_publish',
            // Departments
            'escalated_department_view',
            'escalated_department_create',
            'escalated_department_edit',
            'escalated_department_delete',
            // Reports
            'escalated_report_view',
            'escalated_report_export',
            // SLA
            'escalated_sla_view',
            'escalated_sla_manage',
            // Automations
            'escalated_automation_view',
            'escalated_automation_manage',
            // Escalation Rules
            'escalated_escalation_view',
            'escalated_escalation_manage',
            // Macros
            'escalated_macro_view',
            'escalated_macro_create',
            'escalated_macro_manage',
            // Tags
            'escalated_tag_view',
            'escalated_tag_manage',
            'escalated_skill_view',
            'escalated_skill_manage',
            // Custom Fields
            'escalated_custom_field_view',
            'escalated_custom_field_manage',
            // Roles
            'escalated_role_view',
            'escalated_role_manage',
            // Users
            'escalated_user_view',
            'escalated_user_manage',
            // Settings
            'escalated_settings_view',
            'escalated_settings_manage',
            // Webhooks
            'escalated_webhook_view',
            'escalated_webhook_manage',
            // API Tokens
            'escalated_api_token_view',
            'escalated_api_token_manage',
            // Audit Log
            'escalated_audit_view',
            // Plugins
            'escalated_plugin_view',
            'escalated_plugin_manage',
            // Custom Objects
            'escalated_custom_object_view',
            'escalated_custom_object_manage',
            'escalated_custom_object_data',
        ];
    }

    /**
     * The escalated_admin role should have all granular escalated capabilities.
     */
    public function test_admin_role_has_all_caps(): void
    {
        $role = get_role('escalated_admin');

        $all_caps = $this->get_all_caps();
        $this->assertCount(54, $all_caps, 'There should be exactly 54 granular capabilities.');

        foreach ($all_caps as $cap) {
            $this->assertTrue($role->has_cap($cap), "escalated_admin should have capability: {$cap}");
        }
    }

    /**
     * The escalated_agent role should have agent-level capabilities only.
     */
    public function test_agent_role_has_agent_caps(): void
    {
        $role = get_role('escalated_agent');

        $agent_caps = [
            'escalated_ticket_view',
            'escalated_ticket_create',
            'escalated_ticket_edit',
            'escalated_ticket_delete',
            'escalated_ticket_assign',
            'escalated_ticket_merge',
            'escalated_ticket_close',
            'escalated_ticket_export',
            'escalated_reply_create',
            'escalated_reply_create_internal',
            'escalated_reply_edit',
            'escalated_reply_delete',
            'escalated_kb_view',
            'escalated_report_view',
            'escalated_macro_view',
            'escalated_macro_create',
            'escalated_tag_view',
            'escalated_custom_field_view',
            'escalated_audit_view',
        ];

        foreach ($agent_caps as $cap) {
            $this->assertTrue($role->has_cap($cap), "escalated_agent should have capability: {$cap}");
        }

        // Agent should NOT have admin-only caps.
        $admin_only_caps = [
            'escalated_settings_view',
            'escalated_settings_manage',
            'escalated_department_create',
            'escalated_department_edit',
            'escalated_department_delete',
            'escalated_sla_manage',
            'escalated_escalation_manage',
            'escalated_api_token_view',
            'escalated_api_token_manage',
            'escalated_role_view',
            'escalated_role_manage',
            'escalated_user_manage',
            'escalated_webhook_view',
            'escalated_webhook_manage',
            'escalated_plugin_manage',
            'escalated_automation_manage',
            'escalated_custom_field_manage',
            'escalated_tag_manage',
            'escalated_macro_manage',
        ];

        foreach ($admin_only_caps as $cap) {
            $this->assertFalse($role->has_cap($cap), "escalated_agent should NOT have capability: {$cap}");
        }
    }

    /**
     * The escalated_light_agent role should have limited capabilities.
     */
    public function test_light_agent_role_has_limited_caps(): void
    {
        $role = get_role('escalated_light_agent');

        $light_caps = [
            'escalated_ticket_view',
            'escalated_reply_create',
            'escalated_reply_create_internal',
            'escalated_kb_view',
            'escalated_macro_view',
            'escalated_tag_view',
        ];

        foreach ($light_caps as $cap) {
            $this->assertTrue($role->has_cap($cap), "escalated_light_agent should have capability: {$cap}");
        }

        // Light agent should NOT have these caps.
        $excluded_caps = [
            'escalated_ticket_create',
            'escalated_ticket_edit',
            'escalated_ticket_delete',
            'escalated_ticket_assign',
            'escalated_ticket_merge',
            'escalated_ticket_close',
            'escalated_ticket_export',
            'escalated_reply_edit',
            'escalated_reply_delete',
            'escalated_settings_manage',
            'escalated_department_create',
            'escalated_sla_manage',
            'escalated_api_token_manage',
        ];

        foreach ($excluded_caps as $cap) {
            $this->assertFalse($role->has_cap($cap), "escalated_light_agent should NOT have capability: {$cap}");
        }
    }

    /**
     * The WP administrator role should receive all granular escalated capabilities.
     */
    public function test_administrator_has_escalated_caps(): void
    {
        $role = get_role('administrator');

        foreach ($this->get_all_caps() as $cap) {
            $this->assertTrue($role->has_cap($cap), "administrator should have capability: {$cap}");
        }
    }

    /**
     * Default settings should be inserted on activation.
     */
    public function test_default_settings_inserted(): void
    {
        $this->assertEquals('ESC', \Escalated\Models\Setting::get('ticket_reference_prefix'));
        $this->assertEquals('medium', \Escalated\Models\Setting::get('default_priority'));
        $this->assertEquals('1', \Escalated\Models\Setting::get('guest_tickets_enabled'));
        $this->assertEquals('7', \Escalated\Models\Setting::get('auto_close_days'));
        $this->assertEquals('30', \Escalated\Models\Setting::get('sla_warning_minutes'));
        $this->assertEquals('10240', \Escalated\Models\Setting::get('max_attachment_size_kb'));
    }

    /**
     * Cron events should be scheduled on activation.
     */
    public function test_cron_events_scheduled(): void
    {
        $this->assertNotFalse(wp_next_scheduled('escalated_check_sla'), 'SLA check cron should be scheduled.');
        $this->assertNotFalse(wp_next_scheduled('escalated_auto_close'), 'Auto close cron should be scheduled.');
        $this->assertNotFalse(wp_next_scheduled('escalated_evaluate_escalations'), 'Escalation check cron should be scheduled.');
        $this->assertNotFalse(wp_next_scheduled('escalated_purge_activities'), 'Activity purge cron should be scheduled.');
    }

    /**
     * The plugin version option should be set on activation.
     */
    public function test_version_option_set(): void
    {
        $this->assertEquals(ESCALATED_VERSION, get_option('escalated_version'));
    }

    /**
     * maybe_upgrade() is a no-op when the stored version matches current.
     *
     * Proof: if activate() re-ran, insert_default_settings() would re-insert
     * the 'ticket_reference_prefix' row. Deleting it and then calling
     * maybe_upgrade() with a matching version must leave it deleted.
     */
    public function test_maybe_upgrade_noop_when_version_matches(): void
    {
        global $wpdb;
        $settings_table = $wpdb->prefix.'escalated_settings';

        $wpdb->delete($settings_table, ['option_key' => 'ticket_reference_prefix']);
        $this->assertNull(\Escalated\Models\Setting::get('ticket_reference_prefix'));

        Activator::maybe_upgrade();

        $this->assertNull(
            \Escalated\Models\Setting::get('ticket_reference_prefix'),
            'activate() must not have re-run'
        );
    }

    /**
     * maybe_upgrade() re-runs activate() when the stored version is stale.
     */
    public function test_maybe_upgrade_reactivates_when_version_differs(): void
    {
        global $wpdb;
        $settings_table = $wpdb->prefix.'escalated_settings';

        update_option('escalated_version', '0.0.0-stale');
        $wpdb->delete($settings_table, ['option_key' => 'ticket_reference_prefix']);
        $this->assertNull(\Escalated\Models\Setting::get('ticket_reference_prefix'));

        Activator::maybe_upgrade();

        $this->assertEquals('ESC', \Escalated\Models\Setting::get('ticket_reference_prefix'));
        $this->assertEquals(ESCALATED_VERSION, get_option('escalated_version'));
    }

    /**
     * maybe_upgrade() reactivates on a fresh install where the option is missing.
     */
    public function test_maybe_upgrade_reactivates_when_version_missing(): void
    {
        global $wpdb;
        $settings_table = $wpdb->prefix.'escalated_settings';

        delete_option('escalated_version');
        $wpdb->delete($settings_table, ['option_key' => 'ticket_reference_prefix']);
        $this->assertNull(\Escalated\Models\Setting::get('ticket_reference_prefix'));

        Activator::maybe_upgrade();

        $this->assertEquals('ESC', \Escalated\Models\Setting::get('ticket_reference_prefix'));
        $this->assertEquals(ESCALATED_VERSION, get_option('escalated_version'));
    }

    /**
     * Run a callback with Escalated's tables on their own connection, so that
     * changing them does not commit this test's transaction.
     */
    private function on_own_tables(callable $run, string $prefix = 'schema_'): void
    {
        $connection = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $connection->set_prefix($prefix.bin2hex(random_bytes(4)).'_');
        $connection->suppress_errors(true);
        $property = new ReflectionProperty(Escalated::class, 'db');
        $property->setAccessible(true);
        $original = Escalated::db();
        $property->setValue(null, $connection);
        try {
            Activator::activate();
            $run($connection);
        } finally {
            $property->setValue(null, $original);
            $connection->close();
        }
    }

    /**
     * The schema version is only recorded when every table and column exists.
     *
     * @dataProvider schema_changes
     */
    public function test_a_failed_schema_change_is_not_recorded_and_is_tried_again(string $table, string $undo, string $change): void
    {
        $this->on_own_tables(function (wpdb $connection) use ($table, $undo, $change): void {
            $retry = 'escalated_two_factor_table_retry_at';
            $this->assertSame(Activator::SCHEMA_VERSION, get_option('escalated_schema_version'));
            $name = Escalated::table($table);
            $connection->query(sprintf($undo, $name));
            update_option('escalated_version', '1.0.0');
            update_option('escalated_schema_version', 'earlier');

            $tried = 0;
            $broken = static function ($query) use ($name, $change, &$tried) {
                if (! preg_match('/^'.sprintf($change, $name).'/', $query)) {
                    return $query;
                }
                $tried++;

                return 'NOT A QUERY';
            };
            add_filter('query', $broken);
            Activator::maybe_upgrade();
            Activator::maybe_upgrade();
            $this->assertSame(1, $tried, 'once a minute');
            $this->assertSame(Activator::SCHEMA_VERSION.Activator::INCOMPLETE, get_option('escalated_schema_version'));
            $this->assertEqualsWithDelta(time() + MINUTE_IN_SECONDS, (int) get_option($retry), 5);

            remove_filter('query', $broken);
            update_option($retry, time());
            Activator::maybe_upgrade();
            $this->assertSame(Activator::SCHEMA_VERSION, get_option('escalated_schema_version'));
            $this->assertFalse(get_option($retry));
        });
    }

    public static function schema_changes(): array
    {
        return [
            'column' => ['macros', 'ALTER TABLE %s DROP COLUMN description', 'ALTER TABLE %s ADD COLUMN `?description'],
            'opt-out column' => ['contacts', 'ALTER TABLE %s DROP COLUMN marketing_opt_out_at', 'ALTER TABLE `?%s`? ADD COLUMN `?marketing_opt_out_at'],
            'table' => ['macros', 'DROP TABLE %s', 'CREATE (TEMPORARY )?TABLE %s '],
            // The next try is claimed in this table.
            'settings table' => ['settings', 'DROP TABLE %s', 'CREATE (TEMPORARY )?TABLE %s '],
        ];
    }

    /**
     * An earlier update recorded both versions while the retry was waiting.
     */
    public function test_a_waiting_retry_runs_although_both_versions_are_current(): void
    {
        $this->on_own_tables(function (wpdb $connection): void {
            $retry = 'escalated_two_factor_table_retry_at';
            $connection->query('ALTER TABLE '.TwoFactor::table().' DROP COLUMN attempts');
            update_option($retry, time());

            Activator::maybe_upgrade();
            $this->assertTrue(TwoFactor::has_all_columns());
            $this->assertFalse(get_option($retry));
            $this->assertSame(Activator::SCHEMA_VERSION, get_option('escalated_schema_version'));
        });
    }

    /**
     * Reading the row works without the column, so only its use notices it.
     */
    public function test_a_missing_step_column_is_added_after_a_code_was_refused(): void
    {
        $this->on_own_tables(function (wpdb $connection): void {
            TwoFactor::set_up(1, 'JBSWY3DPEHPK3PXP', []);
            $connection->query('ALTER TABLE '.TwoFactor::table().' DROP COLUMN last_used_step');
            try {
                TwoFactor::count_attempt(TwoFactor::for_user(1), 5, 60);
                $this->fail('counted on an incomplete table');
            } catch (TwoFactorUnavailable) {
                Activator::maybe_upgrade();
            }
            $this->assertTrue(TwoFactor::has_all_columns());
        });
    }

    /**
     * Tables that are only created by a retry get their rows, and roles that
     * an admin changed stay as they are.
     */
    public function test_tables_created_by_a_retry_are_filled(): void
    {
        $this->on_own_tables(function (wpdb $connection): void {
            $rows = static fn (): array => [
                $connection->get_col('SELECT option_key FROM '.Escalated::table('settings')." WHERE option_key <> 'two_factor_table_retry_at' ORDER BY option_key"),
                $connection->get_col('SELECT slug FROM '.Escalated::table('permissions').' ORDER BY slug'),
                $connection->get_results('SELECT r.slug AS role, p.slug AS permission FROM '.Escalated::table('role_permissions').' rp JOIN '
                    .Escalated::table('roles').' r ON r.id = rp.role_id JOIN '.Escalated::table('permissions').' p ON p.id = rp.permission_id ORDER BY 1, 2', ARRAY_N),
            ];
            $filled = $rows();
            $this->assertNotEmpty($filled[2]);
            get_role('escalated_agent')->remove_cap('escalated_ticket_view');

            foreach (['settings', 'permissions', 'roles', 'role_permissions'] as $table) {
                $name = Escalated::table($table);
                $connection->query("DROP TABLE {$name}");
                $broken = static fn ($query) => preg_match("/^CREATE (TEMPORARY )?TABLE {$name} /", $query) ? 'NOT A QUERY' : $query;
                add_filter('query', $broken);
                update_option('escalated_version', '1.0.0');
                Activator::maybe_upgrade();
                remove_filter('query', $broken);
                $this->assertSame(Activator::SCHEMA_VERSION.Activator::INCOMPLETE, get_option('escalated_schema_version'), $table);

                update_option('escalated_two_factor_table_retry_at', time());
                $connection->delete(Escalated::table('settings'), ['option_key' => 'two_factor_table_retry_at']);
                Activator::maybe_upgrade();
                $this->assertSame(Activator::SCHEMA_VERSION, get_option('escalated_schema_version'), $table);
                $this->assertSame($filled, $rows(), $table);
            }
            $this->assertFalse(get_role('escalated_agent')->has_cap('escalated_ticket_view'));
        });
    }

    public function test_a_recreated_table_is_filled_while_another_change_still_fails(): void
    {
        $this->on_own_tables(function (wpdb $connection): void {
            $settings = Escalated::table('settings');
            $count = "SELECT COUNT(*) FROM {$settings} WHERE option_key <> 'two_factor_table_retry_at'";
            $filled = $connection->get_var($count);
            $connection->query("DROP TABLE {$settings}");
            $connection->query('ALTER TABLE '.Escalated::table('macros').' DROP COLUMN description');
            $broken = static fn ($query) => str_contains($query, 'ADD COLUMN') ? 'NOT A QUERY' : $query;
            add_filter('query', $broken);
            update_option('escalated_two_factor_table_retry_at', time());
            Activator::maybe_upgrade();
            remove_filter('query', $broken);
            $this->assertNotFalse(get_option('escalated_two_factor_table_retry_at'));
            $this->assertSame(Activator::SCHEMA_VERSION.Activator::INCOMPLETE, get_option('escalated_schema_version'));
            $this->assertSame($filled, $connection->get_var($count));
        });
    }

    public function test_a_table_is_filled_after_a_request_that_ended_before_filling_it(): void
    {
        $this->on_own_tables(function (wpdb $connection): void {
            $settings = Escalated::table('settings');
            $count = "SELECT COUNT(*) FROM {$settings} WHERE option_key <> 'two_factor_table_retry_at'";
            $filled = $connection->get_var($count);
            $connection->query("DROP TABLE {$settings}");
            $created = false;
            $ends = static function ($query) use ($settings, &$created) {
                if ($created && preg_match("/^\s*INSERT .*{$settings}/s", $query)) {
                    throw new DomainException('The request ended.');
                }
                $created = $created || preg_match("/^CREATE (TEMPORARY )?TABLE {$settings} /", $query);

                return $query;
            };
            add_filter('query', $ends);
            update_option('escalated_two_factor_table_retry_at', time());
            try {
                Activator::maybe_upgrade();
                $this->fail('The request did not end.');
            } catch (DomainException) {
            } finally {
                remove_filter('query', $ends);
            }
            $this->assertSame('0', $connection->get_var($count));

            update_option('escalated_two_factor_table_retry_at', time());
            Activator::maybe_upgrade();
            $this->assertSame($filled, $connection->get_var($count));
            $this->assertSame(Activator::SCHEMA_VERSION, get_option('escalated_schema_version'));
            $this->assertFalse(get_option('escalated_incomplete_tables'));
        });
    }

    public function test_a_retry_fills_tables_with_the_plugins_name_in_the_prefix(): void
    {
        $this->on_own_tables(function (wpdb $connection): void {
            $settings = Escalated::table('settings');
            $connection->query("DROP TABLE {$settings}");
            update_option('escalated_two_factor_table_retry_at', time());
            Activator::maybe_upgrade();
            $this->assertSame('ESC', $connection->get_var("SELECT option_value FROM {$settings} WHERE option_key = 'ticket_reference_prefix'"));
        }, 'escalated_');
    }

    public function test_an_upgrade_that_cannot_fill_a_table_has_it_tried_again(): void
    {
        $this->on_own_tables(function (wpdb $connection): void {
            $settings = Escalated::table('settings');
            $connection->query("DROP TABLE {$settings}");
            $break = static fn ($query) => str_contains($query, "INSERT INTO `{$settings}`") || str_contains($query, "INSERT INTO {$settings}") ? 'INSERT INTO missing_table VALUES (1)' : $query;
            add_filter('query', $break);
            Activator::activate();
            remove_filter('query', $break);
            $this->assertContains('settings', get_option('escalated_incomplete_tables'));

            update_option('escalated_two_factor_table_retry_at', time());
            Activator::maybe_upgrade();
            $this->assertSame('ESC', $connection->get_var("SELECT option_value FROM {$settings} WHERE option_key = 'ticket_reference_prefix'"));
            $this->assertSame(Activator::SCHEMA_VERSION, get_option('escalated_schema_version'));
        });
    }

    /** WordPress's upgrade file sets globals where it is first loaded, which this process did long ago. */
    public function test_creating_tables_leaves_the_global_connection_alone(): void
    {
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/fixtures/separate-schema.php').' 2>&1', $output, $status);
        $this->assertSame([0, 'ok'], [$status, implode("\n", $output)]);
    }

    public function test_a_new_schema_is_installed_whole_while_a_retry_waits(): void
    {
        $this->on_own_tables(function (wpdb $connection): void {
            $holidays = Escalated::table('holidays');
            $connection->query("DROP TABLE {$holidays}");
            update_option('escalated_two_factor_table_retry_at', time());
            update_option('escalated_incomplete_tables', ['two_factors'], false);
            update_option('escalated_schema_version', 'earlier'.Activator::INCOMPLETE);
            Activator::maybe_upgrade();
            $this->assertNotEmpty($connection->get_col("SHOW COLUMNS FROM {$holidays}"));
            $this->assertSame(Activator::SCHEMA_VERSION, get_option('escalated_schema_version'));
        });
    }

    public function test_a_retry_that_another_request_moved_on_is_left_to_it(): void
    {
        $this->on_own_tables(function (): void {
            $retry = 'escalated_two_factor_table_retry_at';
            $next = time() + 50;
            $described = 0;
            $other = static function ($query) use ($retry, $next, &$described) {
                if (str_contains($query, "'two_factor_table_retry_at'") && str_contains($query, Escalated::table('settings'))) {
                    update_option($retry, $next);
                }
                $described += (int) str_starts_with($query, 'DESCRIBE ');

                return $query;
            };
            update_option($retry, time());
            add_filter('query', $other);
            Activator::maybe_upgrade();
            remove_filter('query', $other);
            $this->assertSame(0, $described);
            $this->assertSame($next, (int) get_option($retry));
        });
    }

    public function test_the_legacy_webhook_is_created_once_and_snoozing_uses_the_plugins_connection(): void
    {
        $this->on_own_tables(function (wpdb $connection): void {
            Setting::set('webhook_url', 'https://hooks.example.test/a');
            $first = WebhookDispatcher::migrate_legacy_setting();
            Setting::set('webhook_url', 'https://hooks.example.test/a');
            $this->assertSame($first, WebhookDispatcher::migrate_legacy_setting());
            $this->assertCount(1, Webhook::all());

            // Nothing is created when the lookup fails.
            Setting::set('webhook_url', 'https://hooks.example.test/a');
            $table = Webhook::table();
            $break = static fn ($query) => str_starts_with($query, "SELECT * FROM {$table} WHERE active") ? 'SELECT * FROM missing_table' : $query;
            add_filter('query', $break);
            $this->assertNull(WebhookDispatcher::migrate_legacy_setting());
            remove_filter('query', $break);
            $this->assertCount(1, Webhook::all());
            $this->assertSame('https://hooks.example.test/a', Setting::get('webhook_url'));

            // Nor when the secret cannot be read. The order of the events does not matter.
            $break = static fn ($query) => str_contains($query, "'webhook_secret'") ? 'SELECT * FROM missing_table' : $query;
            add_filter('query', $break);
            $this->assertNull(WebhookDispatcher::migrate_legacy_setting());
            remove_filter('query', $break);
            Webhook::update($first, ['events' => array_reverse(Webhook::subscribed_events(Webhook::find($first)))]);
            $this->assertSame($first, WebhookDispatcher::migrate_legacy_setting());
            $this->assertCount(1, Webhook::all());

            // One that an admin switched off is not the same.
            Webhook::update($first, ['active' => 0]);
            Setting::set('webhook_url', 'https://hooks.example.test/a');
            $this->assertNotSame($first, WebhookDispatcher::migrate_legacy_setting());
            $this->assertCount(2, Webhook::all());
            $this->assertEmpty(Setting::get('webhook_url'));

            (new TicketSnoozeService)->wake_snoozed_tickets();
            $this->assertNotEmpty($connection->get_col('SHOW COLUMNS FROM '.Escalated::table('ticket_meta')));
        });
    }

    public function test_a_retry_only_works_on_incomplete_tables_and_repeats_a_failed_fill(): void
    {
        $this->on_own_tables(function (wpdb $connection): void {
            $settings = Escalated::table('settings');
            $count = "SELECT COUNT(*) FROM {$settings} WHERE option_key <> 'two_factor_table_retry_at'";
            $filled = $connection->get_var($count);
            $connection->query("DROP TABLE {$settings}");
            $described = [];
            $broken = static function ($query) use ($settings, &$described) {
                if (preg_match('/^DESCRIBE \S*escalated_(\w+)/', $query, $match)) {
                    $described[] = $match[1];
                }

                return preg_match("/^\s*INSERT .*{$settings}.*ticket_reference_prefix/s", $query) ? 'NOT A QUERY' : $query;
            };
            add_filter('query', $broken);
            update_option('escalated_two_factor_table_retry_at', time());
            Activator::maybe_upgrade();
            $this->assertSame(['settings'], get_option('escalated_incomplete_tables'));
            $this->assertSame(Activator::SCHEMA_VERSION.Activator::INCOMPLETE, get_option('escalated_schema_version'));

            $described = [];
            update_option('escalated_two_factor_table_retry_at', time());
            $connection->query("DELETE FROM {$settings} WHERE option_key = 'two_factor_table_retry_at'");
            Activator::maybe_upgrade();
            $this->assertSame(['settings'], array_values(array_unique($described)));
            remove_filter('query', $broken);

            update_option('escalated_two_factor_table_retry_at', time());
            $connection->query("DELETE FROM {$settings} WHERE option_key = 'two_factor_table_retry_at'");
            Activator::maybe_upgrade();
            $this->assertSame($filled, $connection->get_var($count));
            $this->assertSame(Activator::SCHEMA_VERSION, get_option('escalated_schema_version'));
        });
    }

    /**
     * A lost two-factor table is noticed when it is used, and created by the
     * next request.
     */
    public function test_a_missing_two_factor_table_is_created_although_the_version_is_current(): void
    {
        $this->on_own_tables(function (wpdb $connection): void {
            $connection->query('DROP TABLE '.TwoFactor::table());
            Activator::maybe_upgrade();
            $this->assertFalse(TwoFactor::has_all_columns(), 'no check without a reason');

            try {
                TwoFactor::for_user(1);
                $this->fail('read from a missing table');
            } catch (TwoFactorUnavailable) {
                Activator::maybe_upgrade();
            }
            $this->assertNull(TwoFactor::for_user(1));
            $this->assertSame(Activator::SCHEMA_VERSION, get_option('escalated_schema_version'));
        });
    }
}
