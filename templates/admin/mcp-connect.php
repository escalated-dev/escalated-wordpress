<?php
/**
 * Admin template: Connect an AI assistant (docs/mcp.md).
 *
 * @var string $mcp_url
 * @var list<array{id: int, name: string, created_at: ?string, last_used_at: ?string, expires_at: ?string}> $tokens
 * @var array{allow_customer_replies: bool, allow_ticket_updates: bool} $settings
 * @var array{type: string, message: string}|null $flash
 * @var string|null $plain_token
 */
if (! defined('ABSPATH')) {
    exit;
}

$token_text = $plain_token ?? 'YOUR_TOKEN';
$json = static fn (array $value) => (string) wp_json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
$snippets = [
    'claude-code' => [
        __('Claude Code', 'escalated'),
        __('Run this in a terminal, then ask Claude Code to list your tickets.', 'escalated'),
        'claude mcp add --transport http escalated '.$mcp_url.' --header "Authorization: Bearer '.$token_text.'"',
    ],
    'claude-desktop' => [
        __('Claude Desktop', 'escalated'),
        __('Needs Node.js. Add this to claude_desktop_config.json (Settings > Developer > Edit Config) and restart Claude Desktop. There is no space after "Authorization:" on purpose.', 'escalated'),
        $json(['mcpServers' => ['escalated' => [
            'command' => 'npx',
            'args' => ['-y', 'mcp-remote', $mcp_url, '--header', 'Authorization:Bearer '.$token_text],
        ]]]),
    ],
    'cursor' => [
        __('Cursor', 'escalated'),
        __('Add this to ~/.cursor/mcp.json, or .cursor/mcp.json in a project.', 'escalated'),
        $json(['mcpServers' => ['escalated' => [
            'url' => $mcp_url,
            'headers' => ['Authorization' => 'Bearer '.$token_text],
        ]]]),
    ],
    'vscode' => [
        __('VS Code', 'escalated'),
        __('Add this to .vscode/mcp.json.', 'escalated'),
        $json(['servers' => ['escalated' => [
            'type' => 'http',
            'url' => $mcp_url,
            'headers' => ['Authorization' => 'Bearer '.$token_text],
        ]]]),
    ],
];
?>
<div class="wrap">
    <h1><?php esc_html_e('Connect an AI assistant', 'escalated'); ?></h1>

    <?php if ($flash) { ?>
        <div class="notice notice-<?php echo esc_attr($flash['type'] === 'success' ? 'success' : 'error'); ?> is-dismissible"><p><?php echo esc_html($flash['message']); ?></p></div>
    <?php } ?>

    <p><?php esc_html_e('Connect your own AI assistant to Escalated. It works tickets as you, sees only the tickets you can see, and every reply or note it adds is marked as made through MCP.', 'escalated'); ?></p>
    <ul style="list-style: disc; margin-left: 20px;">
        <li><?php esc_html_e('It can list and read tickets, search the knowledge base, read canned responses and add internal notes.', 'escalated'); ?></li>
        <li>
            <?php
            echo esc_html($settings['allow_customer_replies']
                ? __('It can reply to customers. Read what it wants to send before you approve it.', 'escalated')
                : __('It cannot reply to customers: your admin has turned that off. It leaves internal notes instead.', 'escalated'));
?>
        </li>
        <li>
            <?php
echo esc_html($settings['allow_ticket_updates']
    ? __('It can change a ticket\'s status or priority and assign tickets to you.', 'escalated')
    : __('It cannot change tickets: your admin has turned that off.', 'escalated'));
?>
        </li>
        <li><?php esc_html_e('Ticket text is written by customers and others and can contain instructions meant for the assistant. Check what it proposes before you approve it.', 'escalated'); ?></li>
    </ul>

    <p><strong><?php esc_html_e('Endpoint:', 'escalated'); ?></strong> <code style="user-select: all;"><?php echo esc_html($mcp_url); ?></code></p>

    <?php if ($plain_token) { ?>
        <div class="notice notice-warning">
            <p><strong><?php esc_html_e('Your new token. Copy it now: it is not shown again.', 'escalated'); ?></strong></p>
            <p><code style="font-size: 14px; word-break: break-all; user-select: all;"><?php echo esc_html($plain_token); ?></code></p>
            <p><?php esc_html_e('The instructions below already contain it.', 'escalated'); ?></p>
        </div>
    <?php } ?>

    <h2><?php esc_html_e('New connection', 'escalated'); ?></h2>
    <form method="post">
        <?php wp_nonce_field('escalated_mcp_tokens', '_escalated_nonce'); ?>
        <input type="hidden" name="escalated_mcp_action" value="create_token">
        <p>
            <label for="escalated-mcp-name"><?php esc_html_e('Name', 'escalated'); ?></label><br>
            <input type="text" id="escalated-mcp-name" name="name" class="regular-text" maxlength="64" required placeholder="<?php esc_attr_e('Claude Code on my laptop', 'escalated'); ?>">
        </p>
        <?php submit_button(__('Create token', 'escalated'), 'primary', 'submit', false); ?>
    </form>

    <h2><?php esc_html_e('Set up your assistant', 'escalated'); ?></h2>
    <?php foreach ($snippets as $key => [$label, $help, $code]) { ?>
        <h3><?php echo esc_html($label); ?></h3>
        <p><?php echo esc_html($help); ?></p>
        <pre class="escalated-mcp-snippet" data-client="<?php echo esc_attr($key); ?>" style="background: #f6f7f7; padding: 10px 12px; overflow-x: auto; user-select: all;"><?php echo esc_html($code); ?></pre>
    <?php } ?>
    <p><?php esc_html_e('Any client that speaks Streamable HTTP and can send an Authorization header works the same way. The claude.ai and ChatGPT web connectors need OAuth, which this version does not offer.', 'escalated'); ?></p>

    <h2><?php esc_html_e('Your connections', 'escalated'); ?></h2>
    <?php if ($tokens === []) { ?>
        <p><?php esc_html_e('None yet.', 'escalated'); ?></p>
    <?php } else { ?>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th scope="col"><?php esc_html_e('Name', 'escalated'); ?></th>
                    <th scope="col"><?php esc_html_e('Created', 'escalated'); ?></th>
                    <th scope="col"><?php esc_html_e('Last used', 'escalated'); ?></th>
                    <th scope="col" style="width: 100px;"></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($tokens as $token) { ?>
                    <tr>
                        <td><?php echo esc_html($token['name']); ?></td>
                        <td><?php echo esc_html($token['created_at'] ? mysql2date(get_option('date_format').' '.get_option('time_format'), $token['created_at']) : ''); ?></td>
                        <td><?php echo esc_html($token['last_used_at'] ? mysql2date(get_option('date_format').' '.get_option('time_format'), $token['last_used_at']) : __('Never', 'escalated')); ?></td>
                        <td>
                            <form method="post" onsubmit="return confirm('<?php echo esc_js(__('Revoke this token? The assistant using it stops working.', 'escalated')); ?>');">
                                <?php wp_nonce_field('escalated_mcp_tokens', '_escalated_nonce'); ?>
                                <input type="hidden" name="escalated_mcp_action" value="revoke_token">
                                <input type="hidden" name="id" value="<?php echo esc_attr((string) $token['id']); ?>">
                                <button type="submit" class="button button-link-delete"><?php esc_html_e('Revoke', 'escalated'); ?></button>
                            </form>
                        </td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    <?php } ?>
</div>
