<?php
/**
 * Admin template: Settings
 *
 * @var array $settings Key => value array of all settings.
 * @var string $message  Flash message key.
 */
if (! defined('ABSPATH')) {
    exit;
}

// Helper to get a setting value with default.
$s = function ($key, $default = '') use ($settings) {
    return $settings[$key] ?? $default;
};
?>
<div class="wrap">
    <h1><?php esc_html_e('Escalated Settings', 'escalated'); ?></h1>

    <?php if ($message === 'saved') { ?>
        <div class="notice notice-success is-dismissible">
            <p><?php esc_html_e('Settings saved successfully.', 'escalated'); ?></p>
        </div>
    <?php } elseif ($message === 'invalid_imap') { ?>
        <div class="notice notice-error is-dismissible">
            <p><?php esc_html_e('Polling is off. Check the IMAP host, port, encryption and username, then enter the password again.', 'escalated'); ?></p>
        </div>
    <?php } elseif ($message === 'invalid_widget_origins') { ?>
        <div class="notice notice-error is-dismissible">
            <p><?php esc_html_e('Embedding sites were not saved: every entry must be an origin such as https://shop.example.com or https://*.example.com, with no path. Other settings were saved.', 'escalated'); ?></p>
        </div>
    <?php } elseif ($message === 'invalid_reply_by_email') { ?>
        <div class="notice notice-error is-dismissible">
            <p><?php esc_html_e('Some replies-by-email settings were not saved: allowed sender domains must be domain names such as example.com, and trusted mail servers names such as mx.example.com. Other settings were saved.', 'escalated'); ?></p>
        </div>
    <?php } ?>

    <form method="post">
        <input type="hidden" name="escalated_settings_action" value="save">
        <?php wp_nonce_field('escalated_settings_save', '_escalated_nonce'); ?>

        <h2 class="title"><?php esc_html_e('Ticket access and routing', 'escalated'); ?></h2>
        <table class="form-table" role="presentation">
            <tr><th><label for="visibility"><?php esc_html_e('Agent visibility', 'escalated'); ?></label></th><td>
                <select id="visibility" name="visibility">
                    <option value="all" <?php selected($s('visibility', 'all'), 'all'); ?>><?php esc_html_e('All tickets', 'escalated'); ?></option>
                    <option value="department" <?php selected($s('visibility', 'all'), 'department'); ?>><?php esc_html_e('Agent departments', 'escalated'); ?></option>
                </select>
                <p class="description"><?php esc_html_e('Department visibility hides unassigned departments from agents. Administrators retain full access.', 'escalated'); ?></p>
            </td></tr>
            <?php foreach (['accounts_enabled' => __('Enable ticket accounts', 'escalated'), 'accounts_scope_agents' => __('Restrict agents to their account', 'escalated'), 'targeted_slas' => __('Select SLAs by department and ticket type', 'escalated')] as $key => $label) { ?>
                <tr><th><?php echo esc_html($label); ?></th><td><label>
                    <input type="hidden" name="<?php echo esc_attr($key); ?>" value="0">
                    <input type="checkbox" name="<?php echo esc_attr($key); ?>" value="1" <?php checked($s($key, '0'), '1'); ?>>
                    <?php esc_html_e('Enabled', 'escalated'); ?>
                </label></td></tr>
            <?php } ?>
        </table>
        <p class="description"><?php esc_html_e('Account resolution must be configured by your site integration before restricting agents by account.', 'escalated'); ?></p>

        <!-- General Settings -->
        <h2 class="title"><?php esc_html_e('General', 'escalated'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row">
                    <label for="ticket_reference_prefix"><?php esc_html_e('Ticket Reference Prefix', 'escalated'); ?></label>
                </th>
                <td>
                    <input type="text" id="ticket_reference_prefix" name="ticket_reference_prefix" class="regular-text"
                           maxlength="10" pattern="[^-]*"
                           value="<?php echo esc_attr($s('ticket_reference_prefix', 'ESC')); ?>">
                    <p class="description"><?php esc_html_e('Prefix for ticket references (e.g., ESC-00001).', 'escalated'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="default_priority"><?php esc_html_e('Default Priority', 'escalated'); ?></label>
                </th>
                <td>
                    <select id="default_priority" name="default_priority">
                        <?php
                        $priorities = \Escalated\Helpers\Enums::ticket_priorities();
foreach ($priorities as $key => $data) {
    ?>
                            <option value="<?php echo esc_attr($key); ?>" <?php selected($s('default_priority', 'medium'), $key); ?>>
                                <?php echo esc_html($data['label']); ?>
                            </option>
                        <?php } ?>
                    </select>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Guest Tickets', 'escalated'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="guest_tickets_enabled" value="1"
                            <?php checked($s('guest_tickets_enabled', '1'), '1'); ?>>
                        <?php esc_html_e('Allow guests (non-logged-in users) to submit tickets', 'escalated'); ?>
                    </label>
                    <p class="description"><?php esc_html_e('Guests confirm their email address with an emailed code before they open a ticket or chat, or look a ticket up.', 'escalated'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="guest_access_ttl_minutes"><?php esc_html_e('Guest link lifetime', 'escalated'); ?></label>
                </th>
                <td>
                    <input type="number" id="guest_access_ttl_minutes" name="guest_access_ttl_minutes" class="small-text" min="5" max="10080"
                           value="<?php echo esc_attr($s('guest_access_ttl_minutes', '1440')); ?>">
                    <?php esc_html_e('minutes', 'escalated'); ?>
                    <p class="description"><?php esc_html_e('How long a guest ticket link works (5 minutes to 7 days). Guests get a new one by looking the ticket up again.', 'escalated'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Legacy guest links', 'escalated'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="guest_legacy_tokens_enabled" value="1"
                            <?php checked($s('guest_legacy_tokens_enabled', '1'), '1'); ?>>
                        <?php esc_html_e('Keep accepting the permanent guest links sent before verified guest access', 'escalated'); ?>
                    </label>
                    <p class="description"><?php esc_html_e('Turn this off once guests have moved to expiring links. Live chat sessions are not affected.', 'escalated'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="guest_policy_mode"><?php esc_html_e('Guest policy', 'escalated'); ?></label>
                </th>
                <td>
                    <?php $guestPolicyMode = $s('guest_policy_mode', 'unassigned'); ?>
                    <select id="guest_policy_mode" name="guest_policy_mode">
                        <option value="unassigned" <?php selected($guestPolicyMode, 'unassigned'); ?>>
                            <?php esc_html_e('Unassigned (Contact carries the email; ticket has no owner)', 'escalated'); ?>
                        </option>
                        <option value="guest_user" <?php selected($guestPolicyMode, 'guest_user'); ?>>
                            <?php esc_html_e('Single shared guest user', 'escalated'); ?>
                        </option>
                        <option value="prompt_signup" <?php selected($guestPolicyMode, 'prompt_signup'); ?>>
                            <?php esc_html_e('Prompt signup (confirmation email embeds invite link)', 'escalated'); ?>
                        </option>
                    </select>
                    <p class="description">
                        <?php esc_html_e('Who owns a ticket submitted via the public widget or inbound email. Applies at request time, so changes take effect on the next submission.', 'escalated'); ?>
                    </p>

                    <p style="margin-top: 12px;">
                        <label>
                            <?php esc_html_e('Shared guest user ID:', 'escalated'); ?>
                            <input type="number" min="1" name="guest_policy_user_id"
                                value="<?php echo esc_attr($s('guest_policy_user_id', '')); ?>"
                                class="small-text">
                        </label>
                        <span class="description">
                            <?php esc_html_e('Required when mode is "Single shared guest user".', 'escalated'); ?>
                        </span>
                    </p>

                    <p style="margin-top: 12px;">
                        <label style="display: block;">
                            <?php esc_html_e('Signup URL template (prompt_signup mode only):', 'escalated'); ?>
                            <input type="url" name="guest_policy_signup_url_template"
                                value="<?php echo esc_attr($s('guest_policy_signup_url_template', '')); ?>"
                                class="regular-text"
                                placeholder="https://app.example.com/register?email={{email}}">
                        </label>
                        <span class="description">
                            <?php esc_html_e('Optional. Use {{email}} as a placeholder for the guest email.', 'escalated'); ?>
                        </span>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Powered by Escalated', 'escalated'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="show_powered_by" value="1"
                            <?php checked($s('show_powered_by', '1'), '1'); ?>>
                        <?php esc_html_e('Show "Powered by Escalated" footer on customer portal pages', 'escalated'); ?>
                    </label>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="panel_theme"><?php esc_html_e('Panel Theme', 'escalated'); ?></label>
                </th>
                <td>
                    <select id="panel_theme" name="panel_theme">
                        <option value="auto" <?php selected($s('panel_theme', 'auto'), 'auto'); ?>><?php esc_html_e('Auto (follows system preference)', 'escalated'); ?></option>
                        <option value="light" <?php selected($s('panel_theme'), 'light'); ?>><?php esc_html_e('Light', 'escalated'); ?></option>
                        <option value="dark" <?php selected($s('panel_theme'), 'dark'); ?>><?php esc_html_e('Dark', 'escalated'); ?></option>
                    </select>
                    <p class="description"><?php esc_html_e('Choose the color theme for the Escalated admin panel.', 'escalated'); ?></p>
                </td>
            </tr>
        </table>

        <!-- SLA Settings -->
        <h2 class="title"><?php esc_html_e('SLA & Automation', 'escalated'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row">
                    <label for="sla_warning_minutes"><?php esc_html_e('SLA Warning (minutes)', 'escalated'); ?></label>
                </th>
                <td>
                    <input type="number" id="sla_warning_minutes" name="sla_warning_minutes" class="small-text" min="0"
                           value="<?php echo esc_attr($s('sla_warning_minutes', '30')); ?>">
                    <p class="description"><?php esc_html_e('Send a warning notification this many minutes before SLA breach.', 'escalated'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Auto-Close', 'escalated'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="auto_close_enabled" value="1"
                            <?php checked($s('auto_close_enabled', '0'), '1'); ?>>
                        <?php esc_html_e('Automatically close resolved tickets after a period of inactivity', 'escalated'); ?>
                    </label>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="auto_close_days"><?php esc_html_e('Auto-Close After (days)', 'escalated'); ?></label>
                </th>
                <td>
                    <input type="number" id="auto_close_days" name="auto_close_days" class="small-text" min="1"
                           value="<?php echo esc_attr($s('auto_close_days', '7')); ?>">
                    <p class="description"><?php esc_html_e('Number of days after which resolved tickets are automatically closed.', 'escalated'); ?></p>
                </td>
            </tr>
        </table>

        <!-- Inbound Email Settings -->
        <h2 class="title"><?php esc_html_e('Inbound Email', 'escalated'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Enable Inbound Email', 'escalated'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="inbound_email_enabled" value="1"
                            <?php checked($s('inbound_email_enabled', '0'), '1'); ?>>
                        <?php esc_html_e('Allow ticket creation and replies via email', 'escalated'); ?>
                    </label>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="inbound_email_address"><?php esc_html_e('Email Address', 'escalated'); ?></label>
                </th>
                <td>
                    <input type="email" id="inbound_email_address" name="inbound_email_address" class="regular-text"
                           value="<?php echo esc_attr($s('inbound_email_address')); ?>"
                           placeholder="support@example.com">
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <?php esc_html_e('IMAP polling', 'escalated'); ?>
                </th>
                <td>
                    <input type="hidden" name="inbound_email_imap_enabled" value="0">
                    <label><input type="checkbox" name="inbound_email_imap_enabled" value="1" <?php checked($s('inbound_email_imap_enabled', '0'), '1'); ?>>
                        <?php esc_html_e('Check INBOX every minute while inbound email is enabled. This imports existing unread mail and marks handled messages as read. Use a dedicated mailbox with SSL or TLS.', 'escalated'); ?></label>
                    <?php if (! function_exists('imap_open')) { ?>
                        <p class="description"><?php esc_html_e('The PHP IMAP extension is missing. Polling cannot run until it is installed.', 'escalated'); ?></p>
                    <?php } ?>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="inbound_email_server"><?php esc_html_e('IMAP Server', 'escalated'); ?></label>
                </th>
                <td>
                    <input type="text" id="inbound_email_server" name="inbound_email_server" class="regular-text"
                           value="<?php echo esc_attr($s('inbound_email_server')); ?>"
                           placeholder="imap.example.com">
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="inbound_email_port"><?php esc_html_e('IMAP Port', 'escalated'); ?></label>
                </th>
                <td>
                    <input type="number" id="inbound_email_port" name="inbound_email_port" class="small-text"
                           value="<?php echo esc_attr($s('inbound_email_port', '993')); ?>">
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="inbound_email_username"><?php esc_html_e('Username', 'escalated'); ?></label>
                </th>
                <td>
                    <input type="text" id="inbound_email_username" name="inbound_email_username" class="regular-text"
                           value="<?php echo esc_attr($s('inbound_email_username')); ?>">
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="inbound_email_password"><?php esc_html_e('Password', 'escalated'); ?></label>
                </th>
                <td>
                    <input type="password" id="inbound_email_password" name="inbound_email_password" class="regular-text"
                           value="<?php echo esc_attr($s('inbound_email_password')); ?>">
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="inbound_email_encryption"><?php esc_html_e('Encryption', 'escalated'); ?></label>
                </th>
                <td>
                    <select id="inbound_email_encryption" name="inbound_email_encryption">
                        <option value="ssl" <?php selected($s('inbound_email_encryption', 'ssl'), 'ssl'); ?>><?php esc_html_e('SSL', 'escalated'); ?></option>
                        <option value="tls" <?php selected($s('inbound_email_encryption'), 'tls'); ?>><?php esc_html_e('TLS', 'escalated'); ?></option>
                        <option value="none" <?php selected($s('inbound_email_encryption'), 'none'); ?>><?php esc_html_e('None', 'escalated'); ?></option>
                    </select>
                </td>
            </tr>
        </table>

        <!-- Replies by email (docs/agent-email-replies.md) -->
        <?php
        $reopen_options = [
            'always' => __('Reopen resolved and closed tickets', 'escalated'),
            'resolved_only' => __('Reopen resolved tickets only', 'escalated'),
            'never' => __('Never change the status', 'escalated'),
        ];
?>
        <h2 class="title" id="replies-by-email"><?php esc_html_e('Replies by email', 'escalated'); ?></h2>
        <?php if (! $reply_secret_set) { ?>
            <p class="description" data-testid="agent-replies-notice">
                <?php esc_html_e('Agent replies by email need an inbound secret to sign each agent\'s reply address. Set the escalated_email_inbound_secret option or the ESCALATED_EMAIL_INBOUND_SECRET constant; until then agents keep the ticket\'s Reply-To and this option has no effect.', 'escalated'); ?>
            </p>
        <?php } ?>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Agent replies by email', 'escalated'); ?></th>
                <td>
                    <input type="hidden" name="agent_replies_enabled" value="0">
                    <label>
                        <input type="checkbox" name="agent_replies_enabled" value="1"
                            <?php checked($reply_by_email['agent_replies_enabled']); ?>>
                        <?php esc_html_e('Staff can answer a ticket notification from their own mailbox. The reply posts on the ticket and is emailed to the customer.', 'escalated'); ?>
                    </label>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Require sender authentication', 'escalated'); ?></th>
                <td>
                    <input type="hidden" name="agent_replies_require_authentication" value="0">
                    <label>
                        <input type="checkbox" name="agent_replies_require_authentication" value="1"
                            <?php checked($reply_by_email['agent_replies_require_authentication']); ?>>
                        <?php esc_html_e('Accept a reply only when DMARC passes, or SPF and DKIM both pass, for the sender\'s domain.', 'escalated'); ?>
                    </label>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Tell staff when a reply is rejected', 'escalated'); ?></th>
                <td>
                    <input type="hidden" name="agent_replies_notify_on_rejection" value="0">
                    <label>
                        <input type="checkbox" name="agent_replies_notify_on_rejection" value="1"
                            <?php checked($reply_by_email['agent_replies_notify_on_rejection']); ?>>
                        <?php esc_html_e('Email the staff member at their account address, at most three times an hour.', 'escalated'); ?>
                    </label>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="agent_replies_allowed_domains"><?php esc_html_e('Allowed sender domains', 'escalated'); ?></label>
                </th>
                <td>
                    <textarea id="agent_replies_allowed_domains" name="agent_replies_allowed_domains" rows="2" class="regular-text" placeholder="example.com"><?php echo esc_textarea((string) $reply_by_email['agent_replies_allowed_domains']); ?></textarea>
                    <p class="description"><?php esc_html_e('One per line or separated by commas. Leave empty to accept staff replies from any domain.', 'escalated'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="agent_replies_trusted_authserv_ids"><?php esc_html_e('Trusted mail servers', 'escalated'); ?></label>
                </th>
                <td>
                    <textarea id="agent_replies_trusted_authserv_ids" name="agent_replies_trusted_authserv_ids" rows="2" class="regular-text" placeholder="mx.example.com"><?php echo esc_textarea((string) $reply_by_email['agent_replies_trusted_authserv_ids']); ?></textarea>
                    <p class="description"><?php esc_html_e('The name at the start of your own mail server\'s Authentication-Results header, for example mx.google.com. Mailgun and Postmark need this for the sender check; until it is set, staff replies through them are rejected. Amazon SES needs nothing here.', 'escalated'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="reopen_on_requester_reply"><?php esc_html_e('When a customer replies by email', 'escalated'); ?></label>
                </th>
                <td>
                    <select id="reopen_on_requester_reply" name="reopen_on_requester_reply">
                        <?php foreach ($reopen_options as $value => $label) { ?>
                            <option value="<?php echo esc_attr($value); ?>" <?php selected($reply_by_email['reopen_on_requester_reply'], $value); ?>><?php echo esc_html($label); ?></option>
                        <?php } ?>
                    </select>
                    <p class="description"><?php esc_html_e('What the reply does to a resolved or closed ticket.', 'escalated'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="reopen_on_agent_reply"><?php esc_html_e('When staff reply by email', 'escalated'); ?></label>
                </th>
                <td>
                    <select id="reopen_on_agent_reply" name="reopen_on_agent_reply">
                        <?php foreach ($reopen_options as $value => $label) { ?>
                            <option value="<?php echo esc_attr($value); ?>" <?php selected($reply_by_email['reopen_on_agent_reply'], $value); ?>><?php echo esc_html($label); ?></option>
                        <?php } ?>
                    </select>
                    <p class="description"><?php esc_html_e('What the reply does to a resolved or closed ticket. Internal notes never change it.', 'escalated'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Remove quoted text from customer replies', 'escalated'); ?></th>
                <td>
                    <input type="hidden" name="strip_quoted_requester_replies" value="0">
                    <label>
                        <input type="checkbox" name="strip_quoted_requester_replies" value="1"
                            <?php checked($reply_by_email['strip_quoted_requester_replies']); ?>>
                        <?php esc_html_e('Save only the new text above the quoted message. Staff replies by email are always trimmed.', 'escalated'); ?>
                    </label>
                </td>
            </tr>
        </table>

        <!-- Webhooks -->
        <h2 class="title"><?php esc_html_e('Webhooks', 'escalated'); ?></h2>
        <p><?php
        printf(
            /* translators: %s: link to the Webhooks screen */
            esc_html__('Webhooks are managed under %s: several endpoints, each with its own secret and events, and a delivery log.', 'escalated'),
            '<a href="'.esc_url(admin_url('admin.php?page=escalated-webhooks')).'">'.esc_html__('Escalated > Webhooks', 'escalated').'</a>'
        );
?></p>

        <!-- Notification Settings -->
        <h2 class="title"><?php esc_html_e('Notifications', 'escalated'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row">
                    <label for="notification_from_name"><?php esc_html_e('From Name', 'escalated'); ?></label>
                </th>
                <td>
                    <input type="text" id="notification_from_name" name="notification_from_name" class="regular-text"
                           value="<?php echo esc_attr($s('notification_from_name', get_bloginfo('name'))); ?>">
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="notification_from_email"><?php esc_html_e('From Email', 'escalated'); ?></label>
                </th>
                <td>
                    <input type="email" id="notification_from_email" name="notification_from_email" class="regular-text"
                           value="<?php echo esc_attr($s('notification_from_email', get_option('admin_email'))); ?>">
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Email Notifications', 'escalated'); ?></th>
                <td>
                    <fieldset>
                        <label style="display: block; margin-bottom: 6px;">
                            <input type="checkbox" name="notification_new_ticket" value="1"
                                <?php checked($s('notification_new_ticket', '1'), '1'); ?>>
                            <?php esc_html_e('New ticket created', 'escalated'); ?>
                        </label>
                        <label style="display: block; margin-bottom: 6px;">
                            <input type="checkbox" name="notification_ticket_reply" value="1"
                                <?php checked($s('notification_ticket_reply', '1'), '1'); ?>>
                            <?php esc_html_e('New reply on ticket', 'escalated'); ?>
                        </label>
                        <label style="display: block; margin-bottom: 6px;">
                            <input type="checkbox" name="notification_ticket_assigned" value="1"
                                <?php checked($s('notification_ticket_assigned', '1'), '1'); ?>>
                            <?php esc_html_e('Ticket assigned to agent', 'escalated'); ?>
                        </label>
                        <label style="display: block; margin-bottom: 6px;">
                            <input type="checkbox" name="notification_sla_warning" value="1"
                                <?php checked($s('notification_sla_warning', '1'), '1'); ?>>
                            <?php esc_html_e('SLA warning (approaching deadline)', 'escalated'); ?>
                        </label>
                        <label style="display: block;">
                            <input type="checkbox" name="notification_sla_breach" value="1"
                                <?php checked($s('notification_sla_breach', '1'), '1'); ?>>
                            <?php esc_html_e('SLA breach', 'escalated'); ?>
                        </label>
                    </fieldset>
                </td>
            </tr>
        </table>

        <!-- Attachment Settings -->
        <h2 class="title"><?php esc_html_e('Attachments', 'escalated'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row">
                    <label for="max_attachment_size_kb"><?php esc_html_e('Max File Size (KB)', 'escalated'); ?></label>
                </th>
                <td>
                    <input type="number" id="max_attachment_size_kb" name="max_attachment_size_kb" class="small-text" min="0"
                           value="<?php echo esc_attr($s('max_attachment_size_kb', '10240')); ?>">
                    <p class="description"><?php esc_html_e('Maximum file size for attachments in kilobytes (10240 = 10 MB).', 'escalated'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="max_attachments_per_reply"><?php esc_html_e('Max Attachments Per Reply', 'escalated'); ?></label>
                </th>
                <td>
                    <input type="number" id="max_attachments_per_reply" name="max_attachments_per_reply" class="small-text" min="1"
                           value="<?php echo esc_attr($s('max_attachments_per_reply', '5')); ?>">
                </td>
            </tr>
        </table>

        <!-- Maintenance Settings -->
        <h2 class="title"><?php esc_html_e('Maintenance', 'escalated'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row">
                    <label for="activity_purge_days"><?php esc_html_e('Activity Log Retention (days)', 'escalated'); ?></label>
                </th>
                <td>
                    <input type="number" id="activity_purge_days" name="activity_purge_days" class="small-text" min="0"
                           value="<?php echo esc_attr($s('activity_purge_days', '90')); ?>">
                    <p class="description"><?php esc_html_e('Activity log entries older than this will be automatically deleted. Set to 0 to keep forever.', 'escalated'); ?></p>
                </td>
            </tr>
        </table>

        <!-- Widget Settings -->
        <h2 class="title"><?php esc_html_e('Widget', 'escalated'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Support Widget', 'escalated'); ?></th>
                <td>
                    <label for="widget_enabled">
                        <input type="checkbox" id="widget_enabled" name="widget_enabled" value="1"
                            <?php checked($s('widget_enabled', '0'), '1'); ?>>
                        <?php esc_html_e('Enable the support widget', 'escalated'); ?>
                    </label>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="widget_color"><?php esc_html_e('Widget Color', 'escalated'); ?></label>
                </th>
                <td>
                    <input type="text" id="widget_color" name="widget_color" class="small-text"
                           value="<?php echo esc_attr($s('widget_color', '#3B82F6')); ?>" placeholder="#3B82F6">
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="widget_position"><?php esc_html_e('Widget Position', 'escalated'); ?></label>
                </th>
                <td>
                    <select id="widget_position" name="widget_position">
                        <option value="bottom-right" <?php selected($s('widget_position', 'bottom-right'), 'bottom-right'); ?>><?php esc_html_e('Bottom right', 'escalated'); ?></option>
                        <option value="bottom-left" <?php selected($s('widget_position', 'bottom-right'), 'bottom-left'); ?>><?php esc_html_e('Bottom left', 'escalated'); ?></option>
                    </select>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="widget_greeting"><?php esc_html_e('Widget Greeting', 'escalated'); ?></label>
                </th>
                <td>
                    <input type="text" id="widget_greeting" name="widget_greeting" class="regular-text"
                           value="<?php echo esc_attr($s('widget_greeting', __('Hi there! How can we help?', 'escalated'))); ?>">
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="widget_allowed_origins"><?php esc_html_e('Embedding Sites', 'escalated'); ?></label>
                </th>
                <td>
                    <textarea id="widget_allowed_origins" name="widget_allowed_origins" class="large-text code" rows="4"
                              placeholder="https://shop.example.com"><?php echo esc_textarea($s('widget_allowed_origins')); ?></textarea>
                    <p class="description"><?php esc_html_e('Other sites that may embed the widget, one per line, e.g. https://shop.example.com or https://*.example.com. Leave empty to allow none.', 'escalated'); ?></p>
                    <p class="description"><?php
                        /* translators: %s: the widget script URL. */
                        printf(esc_html__('Embed code: %s', 'escalated'), '<code>'.esc_html('<script src="'.rest_url('escalated/v1/widget/embed.js').'" async></script>').'</code>');
?></p>
                </td>
            </tr>
        </table>

        <?php submit_button(__('Save Settings', 'escalated')); ?>
    </form>
</div>
