<?php

namespace Escalated\Admin;

use Escalated\Cron\ImapPoll;
use Escalated\Mail\Email_Threading;
use Escalated\Mail\ImapMailbox;
use Escalated\Models\AuditLog;
use Escalated\Models\Setting;
use Escalated\Services\SecretMask;
use Escalated\Services\WidgetOrigins;
use Escalated\Support\InboundEmailSettings;

class Admin_Settings
{
    /** Stored secrets the screen sees only as a mask. */
    private const SECRET_KEYS = ['inbound_email_password'];

    public function __construct()
    {
        add_action('admin_init', [$this, 'handle_save']);
    }

    /**
     * Render the settings admin page.
     */
    public function render(): void
    {
        $settings = Setting::all();
        foreach (self::SECRET_KEYS as $key) {
            $settings[$key] = SecretMask::mask(isset($settings[$key]) ? (string) $settings[$key] : null);
        }
        $message = isset($_GET['message']) ? sanitize_text_field(wp_unslash($_GET['message'])) : '';
        $reply_by_email = InboundEmailSettings::all();
        $reply_secret_set = Email_Threading::get_inbound_secret() !== '';

        include ESCALATED_PLUGIN_DIR.'templates/admin/settings.php';
    }

    /**
     * Handle settings save via POST.
     */
    public function handle_save(): void
    {
        if (! isset($_POST['escalated_settings_action'])) {
            return;
        }

        if (! current_user_can('escalated_settings_manage')) {
            wp_die(esc_html__('Permission denied.', 'escalated'));
        }

        if (! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_escalated_nonce'] ?? '')), 'escalated_settings_save')) {
            wp_die(esc_html__('Security check failed.', 'escalated'));
        }

        $errors = $this->persist(wp_unslash($_POST));

        $reply_errors = array_intersect_key($errors, array_flip(array_merge(InboundEmailSettings::LISTS, array_keys(InboundEmailSettings::REOPEN))));
        if (isset($errors['inbound_email_imap_enabled'])) {
            $message = 'invalid_imap';
        } elseif (isset($errors['widget_allowed_origins'])) {
            $message = 'invalid_widget_origins';
        } elseif ($reply_errors !== []) {
            $message = 'invalid_reply_by_email';
        } else {
            $message = 'saved';
        }
        $redirect = admin_url('admin.php?page=escalated-settings&message='.$message);
        wp_safe_redirect($redirect);
        exit;
    }

    /**
     * The editable settings keys and their sanitizers.
     *
     * @return array<string, string>
     */
    private function fields(): array
    {
        return [
            // Ticket access and routing (all opt-in).
            'visibility' => 'sanitize_text_field',
            'accounts_enabled' => 'absint',
            'accounts_scope_agents' => 'absint',
            'targeted_slas' => 'absint',

            // General
            'ticket_reference_prefix' => 'sanitize_text_field',
            'default_priority' => 'sanitize_text_field',
            'guest_tickets_enabled' => 'absint',
            'guest_access_ttl_minutes' => 'absint',
            'guest_legacy_tokens_enabled' => 'absint',
            'show_powered_by' => 'absint',
            'panel_theme' => 'sanitize_text_field',

            // SLA
            'auto_close_enabled' => 'absint',
            'auto_close_days' => 'absint',
            'sla_warning_minutes' => 'absint',

            // Inbound Email
            'inbound_email_enabled' => 'absint',
            'inbound_email_imap_enabled' => 'absint',
            'inbound_email_address' => 'sanitize_email',
            'inbound_email_server' => 'sanitize_text_field',
            'inbound_email_port' => 'absint',
            'inbound_email_username' => 'sanitize_text_field',
            'inbound_email_password' => 'strval',
            'inbound_email_encryption' => 'sanitize_text_field',

            // Notifications
            'notification_new_ticket' => 'absint',
            'notification_ticket_reply' => 'absint',
            'notification_ticket_assigned' => 'absint',
            'notification_sla_warning' => 'absint',
            'notification_sla_breach' => 'absint',
            'notification_from_name' => 'sanitize_text_field',
            'notification_from_email' => 'sanitize_email',

            // Attachments
            'max_attachment_size_kb' => 'absint',
            'max_attachments_per_reply' => 'absint',

            // Public-ticket guest policy
            'guest_policy_mode' => 'sanitize_text_field',
            'guest_policy_user_id' => 'absint',
            'guest_policy_signup_url_template' => 'esc_url_raw',

            // Maintenance
            'activity_purge_days' => 'absint',

            // Widget
            'widget_enabled' => 'absint',
            'widget_color' => 'sanitize_hex_color',
            'widget_position' => 'sanitize_text_field',
            'widget_greeting' => 'sanitize_text_field',
            'widget_allowed_origins' => 'sanitize_textarea_field',
        ];
    }

    /**
     * Persist a submitted (already unslashed) settings payload and write a
     * single `settings.updated` audit entry capturing the keys that changed.
     *
     * Extracted from handle_save() so it is unit-testable without the
     * redirect/exit at the HTTP boundary. Webhooks are managed on their own
     * screen (Admin_Webhooks), which audits its own changes.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string> Validation errors keyed by field; those fields are not saved.
     */
    public function persist(array $input): array
    {
        $errors = [];
        $fields = $this->fields();

        $audit_keys = array_merge(
            array_keys($fields),
            ['guest_policy_mode', 'guest_policy_user_id', 'guest_policy_signup_url_template'],
            array_keys(InboundEmailSettings::BOOLEANS),
            InboundEmailSettings::LISTS,
            array_keys(InboundEmailSettings::REOPEN)
        );

        // Snapshot the prior values so we can diff after saving.
        $before = [];
        foreach ($audit_keys as $key) {
            $before[$key] = Setting::get($key);
        }

        // A stored password must never be forwarded to a new host.
        $password = $input['inbound_email_password'] ?? null;
        if ((string) $before['inbound_email_password'] !== ''
            && (! is_string($password) || SecretMask::is_masked($password))
            && isset($input['inbound_email_server'])
            && sanitize_text_field($input['inbound_email_server']) !== (string) $before['inbound_email_server']) {
            unset($input['inbound_email_server']);
            $input['inbound_email_imap_enabled'] = '0';
            $errors['inbound_email_imap_enabled'] = __('Enter the password again when changing the IMAP host.', 'escalated');
        }

        foreach ($fields as $key => $sanitizer) {
            if (isset($input[$key])) {
                // The screen posts the mask back for a secret the admin did
                // not change: keep the stored value.
                if (in_array($key, self::SECRET_KEYS, true) && SecretMask::is_masked($input[$key])) {
                    continue;
                }

                if ($key === 'inbound_email_password' && ! is_string($input[$key])) {
                    continue;
                }
                $value = call_user_func($sanitizer, $input[$key]);

                if ($key === 'ticket_reference_prefix' && ! $this->is_valid_ticket_reference_prefix((string) $value)) {
                    continue;
                }

                if ($key === 'visibility' && ! in_array($value, ['all', 'department'], true)) {
                    continue;
                }

                if ($key === 'widget_color' && ($value === null || $value === '')) {
                    continue;
                }

                if ($key === 'widget_position' && ! in_array($value, ['bottom-right', 'bottom-left'], true)) {
                    continue;
                }

                if ($key === 'widget_allowed_origins') {
                    $value = trim(str_replace(["\r\n", "\r"], "\n", (string) $value));
                    $invalid = WidgetOrigins::invalid_entries($value);
                    if ($invalid !== []) {
                        $errors[$key] = sprintf(
                            /* translators: %s: the rejected entries. */
                            __('Embedding sites must be origins such as https://shop.example.com or https://*.example.com. Not saved: %s', 'escalated'),
                            implode(', ', $invalid)
                        );

                        continue;
                    }
                }
                Setting::set($key, (string) $value);
            } else {
                // Checkbox fields: if not present, store 0.
                if (in_array($sanitizer, ['absint'], true) && in_array($key, [
                    'guest_tickets_enabled',
                    'guest_legacy_tokens_enabled',
                    'show_powered_by',
                    'auto_close_enabled',
                    'inbound_email_enabled',
                    'notification_new_ticket',
                    'notification_ticket_reply',
                    'notification_ticket_assigned',
                    'notification_sla_warning',
                    'notification_sla_breach',
                    'widget_enabled',
                ], true)) {
                    Setting::set($key, '0');
                }
            }
        }

        if (Setting::get_bool('inbound_email_imap_enabled') && ! ImapMailbox::configured()) {
            Setting::set('inbound_email_imap_enabled', '0');
            $errors['inbound_email_imap_enabled'] = __('Check the mailbox settings and enter the password again.', 'escalated');
        }
        ImapPoll::schedule();

        // Replies by email. Only the keys the form posts are saved (its
        // checkboxes post a hidden 0 when unticked), so a partial payload
        // never turns sender authentication or notices off by omission.
        $errors = array_merge($errors, InboundEmailSettings::save($input));

        // Guest policy mode: reject unknown values, clear fields that don't apply.
        $mode = Setting::get('guest_policy_mode', 'unassigned');
        if (! in_array($mode, ['unassigned', 'guest_user', 'prompt_signup'], true)) {
            Setting::set('guest_policy_mode', 'unassigned');
            $mode = 'unassigned';
        }
        if ($mode !== 'guest_user') {
            Setting::set('guest_policy_user_id', '');
        }
        if ($mode !== 'prompt_signup') {
            Setting::set('guest_policy_signup_url_template', '');
        }

        // Diff and record a single audit entry for the changed keys. Secret
        // values are recorded as a redacted marker rather than plaintext.
        $secret_keys = ['webhook_secret', 'inbound_email_password'];
        $old_values = [];
        $new_values = [];
        foreach ($audit_keys as $key) {
            $after = Setting::get($key);
            if ((string) $after === (string) $before[$key]) {
                continue;
            }
            if (in_array($key, $secret_keys, true)) {
                $old_values[$key] = $before[$key] !== null && $before[$key] !== '' ? '********' : null;
                $new_values[$key] = $after !== null && $after !== '' ? '********' : null;
            } else {
                $old_values[$key] = $before[$key];
                $new_values[$key] = $after;
            }
        }

        if ($new_values !== []) {
            AuditLog::record('settings.updated', 'Settings', null, $old_values, $new_values);
        }

        return $errors;
    }

    /**
     * Ticket references are generated as PREFIX-00001, so the prefix itself
     * must not contain a hyphen.
     */
    private function is_valid_ticket_reference_prefix(string $value): bool
    {
        return $value !== '' && strlen($value) <= 10 && strpos($value, '-') === false;
    }
}
