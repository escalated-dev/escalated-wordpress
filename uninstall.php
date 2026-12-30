<?php

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// The plugin is not loaded here. Its tables can be in a database of their own.
if (! class_exists(\Escalated\Escalated::class)) {
    require_once __DIR__.'/includes/class-escalated.php';
}
$db = \Escalated\Escalated::db();

$tables = [
    'escalated_ai_requests',
    'escalated_ai_connections',
    'escalated_holidays',
    'escalated_business_schedules',
    'escalated_webhook_deliveries',
    'escalated_webhooks',
    'escalated_api_tokens',
    'escalated_two_factors',
    'escalated_extension_codes',
    'escalated_settings',
    // Rows that belong to the tickets, tags and departments below, or name
    // them: their ids start again after a reinstall.
    'escalated_deferred_workflow_jobs',
    'escalated_workflow_logs',
    'escalated_workflows',
    'escalated_automations',
    'escalated_side_conversation_replies',
    'escalated_side_conversations',
    'escalated_chat_sessions',
    'escalated_chat_routing_rules',
    'escalated_ticket_meta',
    'escalated_audit_logs',
    'escalated_ticket_links',
    'escalated_ticket_subjects',
    'escalated_skill_routing_tags',
    'escalated_skill_routing_departments',
    'escalated_satisfaction_ratings',
    'escalated_ticket_followers',
    'escalated_inbound_emails',
    'escalated_macros',
    'escalated_canned_responses',
    'escalated_escalation_rules',
    'escalated_ticket_activities',
    'escalated_ticket_tag',
    'escalated_tags',
    'escalated_attachments',
    'escalated_replies',
    'escalated_tickets',
    'escalated_sla_policies',
    'escalated_department_agent',
    'escalated_departments',
];

// Contacts and newsletters stay. The addresses that bounced or complained are
// only listed in the settings, so mark those contacts as opted out. Keep that
// list, and no other setting, when it cannot be read or that fails.
$list = $db->get_var("SELECT option_value FROM {$db->prefix}escalated_settings WHERE option_key = 'newsletter.suppressed_emails'");
$suppressed = json_decode((string) ($list ?? '[]'), true);
$done = $db->last_error === '' && is_array($suppressed);
foreach ($done ? $suppressed : [] as $email) {
    if ($db->query($db->prepare("UPDATE {$db->prefix}escalated_contacts SET marketing_opt_out_at = NOW() WHERE email = %s AND marketing_opt_out_at IS NULL", $email)) === false) {
        $done = false;
    }
}
if (! $done) {
    $tables = array_diff($tables, ['escalated_settings']);
    $db->query("DELETE FROM {$db->prefix}escalated_settings WHERE option_key <> 'newsletter.suppressed_emails'");
}

foreach ($tables as $table) {
    $db->query("DROP TABLE IF EXISTS {$db->prefix}{$table}");
}

remove_role('escalated_admin');
remove_role('escalated_agent');

$admin_role = get_role('administrator');
if ($admin_role) {
    $caps = [
        'escalated_ticket_view', 'escalated_ticket_create', 'escalated_ticket_edit', 'escalated_ticket_delete',
        'escalated_ticket_assign', 'escalated_ticket_merge', 'escalated_ticket_close', 'escalated_ticket_export',
        'escalated_reply_create', 'escalated_reply_create_internal', 'escalated_reply_edit', 'escalated_reply_delete',
        'escalated_kb_view', 'escalated_kb_create', 'escalated_kb_edit', 'escalated_kb_delete', 'escalated_kb_publish',
        'escalated_department_view', 'escalated_department_create', 'escalated_department_edit', 'escalated_department_delete',
        'escalated_report_view', 'escalated_report_export',
        'escalated_sla_view', 'escalated_sla_manage',
        'escalated_automation_view', 'escalated_automation_manage',
        'escalated_escalation_view', 'escalated_escalation_manage',
        'escalated_macro_view', 'escalated_macro_create', 'escalated_macro_manage',
        'escalated_tag_view', 'escalated_tag_manage',
        'escalated_custom_field_view', 'escalated_custom_field_manage',
        'escalated_role_view', 'escalated_role_manage',
        'escalated_user_view', 'escalated_user_manage',
        'escalated_settings_view', 'escalated_settings_manage',
        'escalated_webhook_view', 'escalated_webhook_manage',
        'escalated_api_token_view', 'escalated_api_token_manage',
        'escalated_audit_view',
        'escalated_plugin_view', 'escalated_plugin_manage',
        'escalated_custom_object_view', 'escalated_custom_object_manage', 'escalated_custom_object_data',
    ];
    foreach ($caps as $cap) {
        $admin_role->remove_cap($cap);
    }
}

remove_role('escalated_light_agent');

delete_option('escalated_scheduler_heartbeat');
delete_option('escalated_version');
delete_option('escalated_schema_version');
delete_option('escalated_two_factor_table_retry_at');
delete_option('escalated_incomplete_tables');
delete_option('escalated_email_inbound_secret');
delete_option('escalated_imap_offset');
