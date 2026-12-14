<?php
defined('ABSPATH') || exit;
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php esc_html_e('Connect a browser extension', 'escalated'); ?></title>
    <?php wp_admin_css('login'); ?>
</head>
<body class="login">
    <main id="login">
        <h1><?php esc_html_e('Connect a browser extension', 'escalated'); ?></h1>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="escalated_connect_extension">
            <?php wp_nonce_field('escalated_extension', '_wpnonce', false); ?>
            <?php foreach ($result['params'] as $key => $value) { ?>
                <input type="hidden" name="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($value); ?>">
            <?php } ?>
            <p><strong><?php echo esc_html($result['params']['client_name']); ?></strong></p>
            <p><?php esc_html_e('This extension wants to read and update tickets as you. Verify its ID against the extension you installed before approving.', 'escalated'); ?></p>
            <p><code><?php echo esc_html($result['extension_id']); ?></code></p>
            <p><?php echo esc_html(wp_get_current_user()->user_email); ?></p>
            <button class="button" type="submit" name="decision" value="deny"><?php esc_html_e('Deny', 'escalated'); ?></button>
            <button class="button button-primary" type="submit" name="decision" value="approve"><?php esc_html_e('Approve', 'escalated'); ?></button>
        </form>
    </main>
</body>
</html>
