<?php
/**
 * Admin template: MCP server settings (docs/mcp.md).
 *
 * @var array<string, bool> $settings
 * @var bool $can_manage
 * @var string $mcp_url
 * @var string $connect_url
 * @var array{type: string, message: string}|null $flash
 */
if (! defined('ABSPATH')) {
    exit;
}

$fields = [
    'mcp_enabled' => [
        __('Turn on the MCP server', 'escalated'),
        __('Agents can connect their own AI assistant (Claude Code, Claude Desktop, Cursor, VS Code and other MCP clients). The assistant works as that agent and sees only the tickets the agent can see. Off, the endpoint answers 404.', 'escalated'),
    ],
    'mcp_allow_customer_replies' => [
        __('Let assistants reply to customers', 'escalated'),
        __('Off, assistants can only leave internal notes, which a person then sends.', 'escalated'),
    ],
    'mcp_allow_ticket_updates' => [
        __('Let assistants update tickets', 'escalated'),
        __('Change status or priority, or assign the ticket to the agent.', 'escalated'),
    ],
];
?>
<div class="wrap">
    <h1><?php esc_html_e('MCP server', 'escalated'); ?></h1>

    <?php if ($flash) { ?>
        <div class="notice notice-<?php echo esc_attr($flash['type'] === 'success' ? 'success' : 'error'); ?> is-dismissible"><p><?php echo esc_html($flash['message']); ?></p></div>
    <?php } ?>

    <p><?php esc_html_e('Ticket text is written by customers and others and can contain text meant to steer an AI. Assistants are told to treat it as information, but agents should read what their assistant proposes before approving it.', 'escalated'); ?></p>

    <form method="post">
        <?php wp_nonce_field('escalated_mcp_settings', '_escalated_nonce'); ?>
        <input type="hidden" name="escalated_mcp_action" value="save_settings">
        <table class="form-table" role="presentation">
            <?php foreach ($fields as $key => [$label, $help]) { ?>
                <tr>
                    <th scope="row"><?php echo esc_html($label); ?></th>
                    <td>
                        <input type="hidden" name="<?php echo esc_attr($key); ?>" value="0">
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr($key); ?>" value="1" <?php checked($settings[$key]); ?> <?php disabled(! $can_manage); ?>>
                            <?php echo esc_html($label); ?>
                        </label>
                        <p class="description"><?php echo esc_html($help); ?></p>
                    </td>
                </tr>
            <?php } ?>
            <tr>
                <th scope="row"><?php esc_html_e('Endpoint', 'escalated'); ?></th>
                <td>
                    <code><?php echo esc_html($mcp_url); ?></code>
                    <p class="description">
                        <?php if ($settings['mcp_enabled']) { ?>
                            <?php
                            /* translators: %s: link to the Connect an AI assistant page */
                            printf(esc_html__('Agents make their tokens on the %s page.', 'escalated'), '<a href="'.esc_url($connect_url).'">'.esc_html__('AI assistants', 'escalated').'</a>');
                            ?>
                        <?php } else { ?>
                            <?php esc_html_e('Agents get an AI assistants page to make their tokens once the MCP server is on.', 'escalated'); ?>
                        <?php } ?>
                    </p>
                </td>
            </tr>
        </table>
        <?php if ($can_manage) { ?>
            <?php submit_button(__('Save settings', 'escalated')); ?>
        <?php } ?>
    </form>
</div>
