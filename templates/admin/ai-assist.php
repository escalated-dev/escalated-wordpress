<?php
/**
 * Admin template: AI assist (docs/ai-assist.md).
 *
 * @var array $settings    Every ai_* setting, typed.
 * @var array $connections Connections as AiConnection::to_admin_array(); never the key.
 * @var array $usage       The last 100 requests, without their text.
 * @var array $presets     Provider presets: key => [label, driver, base URL].
 * @var bool $can_manage   Whether the user may change anything here.
 * @var array $flash       ['message' => string, 'errors' => array<string, string>]
 */
if (! defined('ABSPATH')) {
    exit;
}

$nonce_field = static function () {
    wp_nonce_field('escalated_ai_assist', '_escalated_nonce');
};
$disabled = $can_manage ? '' : ' disabled';
$driver_labels = [
    'openai_compatible' => __('OpenAI compatible', 'escalated'),
    'anthropic' => __('Anthropic', 'escalated'),
];
$feature_labels = [
    'suggest_reply' => __('Suggest reply', 'escalated'),
    'summarize' => __('Summarize', 'escalated'),
    'rewrite' => __('Rewrite', 'escalated'),
];
?>
<div class="wrap escalated-ai-assist">
    <h1><?php esc_html_e('AI assist', 'escalated'); ?></h1>
    <p class="description" style="max-width: 760px;">
        <?php esc_html_e('Agents can draft a reply, summarize a ticket and rewrite their own text with an AI provider you connect. Agents always see the text first: nothing is sent to a customer on its own. While AI assist is off, agents see nothing new and no request leaves your site.', 'escalated'); ?>
    </p>

    <?php if (! empty($flash['message'])) { ?>
        <div class="notice notice-success is-dismissible"><p><?php echo esc_html($flash['message']); ?></p></div>
    <?php } ?>
    <?php if (! empty($flash['errors'])) { ?>
        <div class="notice notice-error is-dismissible">
            <?php foreach ($flash['errors'] as $error) { ?>
                <p><?php echo esc_html($error); ?></p>
            <?php } ?>
        </div>
    <?php } ?>

    <h2 class="title"><?php esc_html_e('Settings', 'escalated'); ?></h2>
    <form method="post">
        <input type="hidden" name="escalated_ai_action" value="save_settings">
        <?php $nonce_field(); ?>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Turn on AI assist', 'escalated'); ?></th>
                <td><label>
                    <input type="hidden" name="ai_enabled" value="0">
                    <input type="checkbox" name="ai_enabled" value="1" <?php checked($settings['ai_enabled']); ?><?php echo esc_attr($disabled); ?>>
                    <?php esc_html_e('Enabled', 'escalated'); ?>
                </label>
                <p class="description"><?php esc_html_e('Needs an active connection.', 'escalated'); ?></p></td>
            </tr>
            <tr>
                <th scope="row"><label for="ai_default_connection_id"><?php esc_html_e('Connection to use', 'escalated'); ?></label></th>
                <td>
                    <select id="ai_default_connection_id" name="ai_default_connection_id"<?php echo esc_attr($disabled); ?>>
                        <option value=""><?php esc_html_e('The oldest active connection', 'escalated'); ?></option>
                        <?php foreach ($connections as $connection) { ?>
                            <option value="<?php echo esc_attr((string) $connection['id']); ?>" <?php selected($settings['ai_default_connection_id'], $connection['id']); ?>>
                                <?php echo esc_html($connection['name'].($connection['is_active'] ? '' : ' ('.__('inactive', 'escalated').')')); ?>
                            </option>
                        <?php } ?>
                    </select>
                    <p class="description"><?php esc_html_e('An inactive connection chosen here is not replaced by another one: AI assist stops until you fix it.', 'escalated'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Features', 'escalated'); ?></th>
                <td><fieldset>
                    <?php foreach ($feature_labels as $feature => $label) { ?>
                        <label style="display: block; margin-bottom: 4px;">
                            <input type="hidden" name="ai_feature_<?php echo esc_attr($feature); ?>" value="0">
                            <input type="checkbox" name="ai_feature_<?php echo esc_attr($feature); ?>" value="1" <?php checked($settings['ai_feature_'.$feature]); ?><?php echo esc_attr($disabled); ?>>
                            <?php echo esc_html($label); ?>
                        </label>
                    <?php } ?>
                </fieldset></td>
            </tr>
            <tr>
                <th scope="row"><label for="ai_instructions"><?php esc_html_e('Instructions', 'escalated'); ?></label></th>
                <td>
                    <textarea id="ai_instructions" name="ai_instructions" class="large-text" rows="5" maxlength="5000"<?php echo esc_attr($disabled); ?>><?php echo esc_textarea($settings['ai_instructions']); ?></textarea>
                    <p class="description"><?php esc_html_e('Added to every request: tone, company facts, sign-off rules. Up to 5,000 characters.', 'escalated'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('What is sent', 'escalated'); ?></th>
                <td><fieldset>
                    <?php foreach ([
                        'ai_include_internal_notes' => __('Include internal notes (labelled as notes)', 'escalated'),
                        'ai_include_customer_email' => __("Include the requester's email address (the name is always sent)", 'escalated'),
                        'ai_knowledge_base' => __('Add up to 3 matching published knowledge base articles to Suggest reply', 'escalated'),
                    ] as $key => $label) { ?>
                        <label style="display: block; margin-bottom: 4px;">
                            <input type="hidden" name="<?php echo esc_attr($key); ?>" value="0">
                            <input type="checkbox" name="<?php echo esc_attr($key); ?>" value="1" <?php checked($settings[$key]); ?><?php echo esc_attr($disabled); ?>>
                            <?php echo esc_html($label); ?>
                        </label>
                    <?php } ?>
                </fieldset></td>
            </tr>
            <tr>
                <th scope="row"><label for="ai_max_output_tokens"><?php esc_html_e('Max output tokens', 'escalated'); ?></label></th>
                <td>
                    <input type="number" id="ai_max_output_tokens" name="ai_max_output_tokens" class="small-text" min="50" max="32000" value="<?php echo esc_attr((string) $settings['ai_max_output_tokens']); ?>"<?php echo esc_attr($disabled); ?>>
                    <p class="description"><?php esc_html_e('50 to 32,000. Models that think before answering count that against this limit; raise it if answers come back cut off.', 'escalated'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="ai_temperature"><?php esc_html_e('Temperature', 'escalated'); ?></label></th>
                <td>
                    <input type="number" id="ai_temperature" name="ai_temperature" class="small-text" min="0" max="2" step="0.1" value="<?php echo esc_attr((string) $settings['ai_temperature']); ?>"<?php echo esc_attr($disabled); ?>>
                    <p class="description"><?php esc_html_e('0 to 2. Ignored by models that refuse it.', 'escalated'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="ai_requests_per_minute"><?php esc_html_e('Requests per minute', 'escalated'); ?></label></th>
                <td>
                    <input type="number" id="ai_requests_per_minute" name="ai_requests_per_minute" class="small-text" min="1" max="600" value="<?php echo esc_attr((string) $settings['ai_requests_per_minute']); ?>"<?php echo esc_attr($disabled); ?>>
                    <p class="description"><?php esc_html_e('Per agent. 1 to 600.', 'escalated'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Usage log', 'escalated'); ?></th>
                <td><label>
                    <input type="hidden" name="ai_log_content" value="0">
                    <input type="checkbox" name="ai_log_content" value="1" <?php checked($settings['ai_log_content']); ?><?php echo esc_attr($disabled); ?>>
                    <?php esc_html_e('Keep the prompt and answer of each request, encrypted', 'escalated'); ?>
                </label>
                <p class="description"><?php esc_html_e('Off keeps who, when, which feature, tokens and duration only.', 'escalated'); ?></p></td>
            </tr>
        </table>
        <?php if ($can_manage) {
            submit_button(__('Save settings', 'escalated'));
        } ?>
    </form>

    <h2 class="title"><?php esc_html_e('Connections', 'escalated'); ?></h2>
    <p class="description" style="max-width: 760px;">
        <?php esc_html_e('A connection is a provider account and a model. API keys are encrypted and never shown again. A saved key is only sent to the server it was saved for: change the scheme, host or port and you need to type the key again.', 'escalated'); ?>
    </p>

    <?php foreach ($connections as $connection) { ?>
        <details class="escalated-card escalated-ai-connection" style="padding: 10px 15px; margin-bottom: 10px; max-width: 760px;">
            <summary style="cursor: pointer;">
                <strong><?php echo esc_html($connection['name']); ?></strong>
                <span class="escalated-text-secondary">
                    &middot; <?php echo esc_html($driver_labels[$connection['driver']] ?? $connection['driver']); ?>
                    &middot; <?php echo esc_html($connection['model']); ?>
                    &middot; <?php echo $connection['is_active'] ? esc_html__('active', 'escalated') : esc_html__('inactive', 'escalated'); ?>
                    &middot; <?php echo $connection['api_key_set'] ? esc_html__('key set', 'escalated') : esc_html__('no key', 'escalated'); ?>
                </span>
            </summary>
            <form method="post" class="escalated-ai-connection-form" data-connection-id="<?php echo esc_attr((string) $connection['id']); ?>">
                <input type="hidden" name="escalated_ai_action" value="update_connection">
                <input type="hidden" name="connection_id" value="<?php echo esc_attr((string) $connection['id']); ?>">
                <?php $nonce_field(); ?>
                <?php $form = $connection;
        include __DIR__.'/partials/ai-connection-fields.php'; ?>
                <?php if ($can_manage) { ?>
                    <p>
                        <?php submit_button(__('Save connection', 'escalated'), 'primary', 'submit', false); ?>
                    </p>
                <?php } ?>
            </form>
            <?php if ($can_manage) { ?>
                <form method="post" onsubmit="return confirm('<?php echo esc_js(__('Delete this connection?', 'escalated')); ?>');">
                    <input type="hidden" name="escalated_ai_action" value="delete_connection">
                    <input type="hidden" name="connection_id" value="<?php echo esc_attr((string) $connection['id']); ?>">
                    <?php $nonce_field(); ?>
                    <?php submit_button(__('Delete connection', 'escalated'), 'delete small', 'submit', false); ?>
                </form>
            <?php } ?>
        </details>
    <?php } ?>

    <?php if ($can_manage) { ?>
        <div class="escalated-card" style="padding: 10px 15px; max-width: 760px;">
            <h3><?php esc_html_e('Add a connection', 'escalated'); ?></h3>
            <form method="post" class="escalated-ai-connection-form" data-connection-id="">
                <input type="hidden" name="escalated_ai_action" value="store_connection">
                <?php $nonce_field(); ?>
                <?php $form = null;
        include __DIR__.'/partials/ai-connection-fields.php'; ?>
                <p><?php submit_button(__('Add connection', 'escalated'), 'primary', 'submit', false); ?></p>
            </form>
        </div>
    <?php } ?>

    <h2 class="title"><?php esc_html_e('Usage', 'escalated'); ?></h2>
    <p class="description"><?php esc_html_e('The last 100 requests. Nothing prunes this log yet.', 'escalated'); ?></p>
    <table class="widefat striped" style="max-width: 1100px;">
        <thead>
            <tr>
                <th><?php esc_html_e('When', 'escalated'); ?></th>
                <th><?php esc_html_e('Agent', 'escalated'); ?></th>
                <th><?php esc_html_e('Feature', 'escalated'); ?></th>
                <th><?php esc_html_e('Connection', 'escalated'); ?></th>
                <th><?php esc_html_e('Model', 'escalated'); ?></th>
                <th><?php esc_html_e('Tokens in / out', 'escalated'); ?></th>
                <th><?php esc_html_e('Duration', 'escalated'); ?></th>
                <th><?php esc_html_e('Status', 'escalated'); ?></th>
            </tr>
        </thead>
        <tbody>
            <?php if ($usage === []) { ?>
                <tr><td colspan="8"><?php esc_html_e('No requests yet.', 'escalated'); ?></td></tr>
            <?php } ?>
            <?php foreach ($usage as $row) { ?>
                <tr>
                    <td><?php echo esc_html($row['created_at'] ? mysql2date('Y-m-d H:i', $row['created_at']) : ''); ?></td>
                    <td><?php echo esc_html((string) ($row['agent'] ?? '')); ?></td>
                    <td><?php echo esc_html($feature_labels[$row['feature']] ?? $row['feature']); ?></td>
                    <td><?php echo esc_html((string) ($row['connection'] ?? '')); ?></td>
                    <td><?php echo esc_html((string) ($row['model'] ?? '')); ?></td>
                    <td><?php echo esc_html(($row['input_tokens'] ?? '-').' / '.($row['output_tokens'] ?? '-')); ?></td>
                    <td><?php echo esc_html($row['duration_ms'] !== null ? $row['duration_ms'].' ms' : ''); ?></td>
                    <td>
                        <?php echo esc_html($row['status'] === 'success' ? __('OK', 'escalated') : __('Error', 'escalated')); ?>
                        <?php if (! empty($row['error'])) { ?>
                            <br><span class="escalated-text-secondary"><?php echo esc_html($row['error']); ?></span>
                        <?php } ?>
                    </td>
                </tr>
            <?php } ?>
        </tbody>
    </table>
</div>
