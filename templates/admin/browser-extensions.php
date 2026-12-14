<?php
defined('ABSPATH') || exit;
?>
<div class="wrap">
    <h1><?php esc_html_e('Browser extensions', 'escalated'); ?></h1>
    <?php if (! $tokens) { ?>
        <p><?php esc_html_e('No browser extensions are connected to your account.', 'escalated'); ?></p>
    <?php } ?>
    <?php foreach ($tokens as $token) { ?>
        <form class="card" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <h2><?php echo esc_html($token->name); ?></h2>
            <p><code><?php echo esc_html($token->extension_id); ?></code></p>
            <p><?php esc_html_e('Connected', 'escalated'); ?> <?php echo esc_html($token->created_at); ?></p>
            <input type="hidden" name="action" value="escalated_disconnect_extension">
            <input type="hidden" name="id" value="<?php echo esc_attr($token->id); ?>">
            <?php wp_nonce_field('escalated_disconnect_extension_'.$token->id); ?>
            <button type="submit" class="button"><?php esc_html_e('Disconnect', 'escalated'); ?></button>
        </form>
    <?php } ?>
</div>
