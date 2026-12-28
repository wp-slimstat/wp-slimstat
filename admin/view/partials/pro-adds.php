<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Local template variables.
/** Shared, capability-aware upgrade action. @license GPL-2.0-or-later */
if (!defined('ABSPATH')) { exit; }
$text = $text ?? '';
$campaign = $campaign ?? 'pro-adds';
$content = $content ?? 'report';
$internal = $internal ?? false;
$activation = \SlimStat\Utils\ProLinks::activation();
$license_action = \SlimStat\Services\ProLicense::action();
?>
<div class="slimstat-pro-adds">
    <p><?php echo esc_html($text); ?></p>
    <?php if (current_user_can('manage_options')) : ?>
        <?php if ($license_action) : ?>
            <a class="button button-primary slimstat-upgrade-action" href="<?php echo esc_url($license_action[1]); ?>"><?php echo esc_html($license_action[0]); ?></a>
            <a href="<?php echo esc_url(\SlimStat\Utils\ProLinks::url($campaign, $content, true)); ?>"><?php esc_html_e('View plans', 'wp-slimstat'); ?></a>
        <?php else : ?>
            <a class="button button-primary slimstat-upgrade-action" <?php if (!$internal) { echo 'target="_blank" rel="noopener" '; } ?>href="<?php echo esc_url(\SlimStat\Utils\ProLinks::url($campaign, $content, $internal)); ?>"><?php echo esc_html($action ?? __('Upgrade to Pro', 'wp-slimstat')); ?></a>
            <?php if ($activation) : ?><a href="<?php echo esc_url($activation); ?>"><?php esc_html_e('Already have Pro? Activate the plugin', 'wp-slimstat'); ?></a><?php else : ?><a href="<?php echo esc_url(\SlimStat\Utils\ProLinks::url($campaign, $content, true)); ?>"><?php esc_html_e('Compare Free and Pro', 'wp-slimstat'); ?></a><?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>
