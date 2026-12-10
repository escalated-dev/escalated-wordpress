<?php
/**
 * The fields of one AI assist connection form (new when $form is null).
 *
 * @var array|null $form       AiConnection::to_admin_array(), or null for a new connection.
 * @var array $presets         Admin_Ai_Assist::PRESETS.
 * @var array $driver_labels   driver => label.
 * @var bool $can_manage
 */
if (! defined('ABSPATH')) {
    exit;
}

$uid = $form ? 'c'.$form['id'] : 'new';
$value = static fn (string $key, $default = '') => $form[$key] ?? $default;
$readonly = $can_manage ? '' : ' disabled';
?>
<table class="form-table" role="presentation">
    <?php if (! $form) { ?>
        <tr>
            <th scope="row"><label for="ai-preset-<?php echo esc_attr($uid); ?>"><?php esc_html_e('Provider', 'escalated'); ?></label></th>
            <td>
                <select id="ai-preset-<?php echo esc_attr($uid); ?>" class="escalated-ai-preset">
                    <?php foreach ($presets as $key => $preset) { ?>
                        <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($preset[0]); ?></option>
                    <?php } ?>
                </select>
                <p class="description"><?php esc_html_e('Fills the driver and base URL. Azure OpenAI and proxies are Custom.', 'escalated'); ?></p>
            </td>
        </tr>
    <?php } ?>
    <tr>
        <th scope="row"><label for="ai-name-<?php echo esc_attr($uid); ?>"><?php esc_html_e('Name', 'escalated'); ?></label></th>
        <td><input type="text" id="ai-name-<?php echo esc_attr($uid); ?>" name="name" class="regular-text" maxlength="100" required value="<?php echo esc_attr($value('name')); ?>"<?php echo esc_attr($readonly); ?>></td>
    </tr>
    <tr>
        <th scope="row"><label for="ai-driver-<?php echo esc_attr($uid); ?>"><?php esc_html_e('Driver', 'escalated'); ?></label></th>
        <td>
            <select id="ai-driver-<?php echo esc_attr($uid); ?>" name="driver" class="escalated-ai-driver"<?php echo esc_attr($readonly); ?>>
                <?php foreach ($driver_labels as $driver => $label) { ?>
                    <option value="<?php echo esc_attr($driver); ?>" <?php selected($value('driver', 'openai_compatible'), $driver); ?>><?php echo esc_html($label); ?></option>
                <?php } ?>
            </select>
        </td>
    </tr>
    <tr>
        <th scope="row"><label for="ai-base-<?php echo esc_attr($uid); ?>"><?php esc_html_e('Base URL', 'escalated'); ?></label></th>
        <td><input type="url" id="ai-base-<?php echo esc_attr($uid); ?>" name="base_url" class="regular-text code escalated-ai-base-url" maxlength="500" required value="<?php echo esc_attr($value('base_url', $form ? '' : 'https://api.openai.com/v1')); ?>"<?php echo esc_attr($readonly); ?>></td>
    </tr>
    <tr>
        <th scope="row"><label for="ai-key-<?php echo esc_attr($uid); ?>"><?php esc_html_e('API key', 'escalated'); ?></label></th>
        <td>
            <input type="password" id="ai-key-<?php echo esc_attr($uid); ?>" name="api_key" class="regular-text escalated-ai-api-key" autocomplete="off" maxlength="2000" value=""
                placeholder="<?php echo esc_attr($form && $form['api_key_set'] ? __('Saved. Leave blank to keep it.', 'escalated') : __('Optional for local servers', 'escalated')); ?>"<?php echo esc_attr($readonly); ?>>
            <?php if ($form && $form['api_key_set']) { ?>
                <label style="margin-left: 8px;"><input type="checkbox" name="clear_api_key" value="1"<?php echo esc_attr($readonly); ?>> <?php esc_html_e('Remove the saved key', 'escalated'); ?></label>
            <?php } ?>
        </td>
    </tr>
    <tr>
        <th scope="row"><label for="ai-model-<?php echo esc_attr($uid); ?>"><?php esc_html_e('Model', 'escalated'); ?></label></th>
        <td>
            <input type="text" id="ai-model-<?php echo esc_attr($uid); ?>" name="model" class="regular-text code escalated-ai-model" maxlength="200" required list="ai-models-<?php echo esc_attr($uid); ?>" value="<?php echo esc_attr($value('model')); ?>"<?php echo esc_attr($readonly); ?>>
            <datalist id="ai-models-<?php echo esc_attr($uid); ?>"></datalist>
            <?php if ($can_manage) { ?>
                <button type="button" class="button escalated-ai-fetch-models"><?php esc_html_e('Fetch models', 'escalated'); ?></button>
            <?php } ?>
        </td>
    </tr>
    <tr>
        <th scope="row"><?php esc_html_e('Active', 'escalated'); ?></th>
        <td><label>
            <input type="hidden" name="is_active" value="0">
            <input type="checkbox" name="is_active" value="1" <?php checked((bool) $value('is_active', true)); ?><?php echo esc_attr($readonly); ?>>
            <?php esc_html_e('Inactive connections are never used', 'escalated'); ?>
        </label></td>
    </tr>
    <?php if ($can_manage) { ?>
        <tr>
            <th scope="row"></th>
            <td>
                <button type="button" class="button escalated-ai-test"><?php esc_html_e('Test connection', 'escalated'); ?></button>
                <span class="escalated-ai-result" role="status" aria-live="polite" style="margin-left: 8px;"></span>
            </td>
        </tr>
    <?php } ?>
</table>
