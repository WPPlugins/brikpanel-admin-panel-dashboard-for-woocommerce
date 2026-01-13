<?php
/**
 * BrikPanel - Admin Notices
 * 
 * Handles all admin notifications and warnings
 * 
 * @package BrikPanel
 * @since 1.4.2
 */

if (!defined('ABSPATH')) {
    exit;
}

// =============================================================================
// FREE VERSION AUTO-DEACTIVATED NOTICE
// =============================================================================
function brikpanel_free_deactivated_notice() {
    if (get_transient('brikpanel_free_deactivated')) {
        ?>
        <div class="notice notice-success is-dismissible">
            <p>
                <strong><?php _e('BrikPanel Premium:', 'brikpanel'); ?></strong>
                <?php _e('Free version has been automatically deactivated. You are now using the Premium version with all features unlocked.', 'brikpanel'); ?>
            </p>
        </div>
        <?php
        delete_transient('brikpanel_free_deactivated');
    }
}
add_action('admin_notices', 'brikpanel_free_deactivated_notice');

// =============================================================================
// FREE/PREMIUM CONFLICT WARNING
// =============================================================================
function brikpanel_conflict_notice() {
    $free_plugin = 'brikpanel-admin-panel-dashboard-for-woocommerce/brikpanel-admin-panel-dashboard-for-woocommerce.php';

    if (!function_exists('is_plugin_active')) {
        include_once ABSPATH . 'wp-admin/includes/plugin.php';
    }

    if (is_plugin_active($free_plugin)) {
        ?>
        <div class="notice notice-error" style="border-left-color: #dc3232 !important;">
            <p>
                <strong><?php _e('BrikPanel Warning:', 'brikpanel'); ?></strong>
                <?php _e('Both <code>BrikPanel Free</code> and <code>BrikPanel Premium</code> are active. Please keep only one active to avoid conflicts.', 'brikpanel'); ?>
            </p>
        </div>
        <?php
    }
}
add_action('admin_notices', 'brikpanel_conflict_notice');

// =============================================================================
// WOOCOMMERCE REQUIRED NOTICE
// =============================================================================
function brikpanel_woocommerce_notice() {
    if (class_exists('WooCommerce')) {
        return;
    }

    ?>
    <div class="notice notice-error">
        <p>
            <strong><?php _e('BrikPanel:', 'brikpanel'); ?></strong>
            <?php _e('This plugin requires WooCommerce. Please install and activate WooCommerce.', 'brikpanel'); ?>
        </p>
    </div>
    <?php
}
add_action('admin_notices', 'brikpanel_woocommerce_notice');

// =============================================================================
// PHP VERSION NOTICE
// =============================================================================
function brikpanel_php_version_notice() {
    if (version_compare(PHP_VERSION, '7.4', '>=')) {
        return;
    }

    ?>
    <div class="notice notice-error">
        <p>
            <strong><?php _e('BrikPanel:', 'brikpanel'); ?></strong>
            <?php 
            printf(
                __('PHP 7.4 or higher is required. Current version: %s', 'brikpanel'),
                PHP_VERSION
            ); 
            ?>
        </p>
    </div>
    <?php
}
add_action('admin_notices', 'brikpanel_php_version_notice');

// =============================================================================
// UPGRADE NOTICE (Show on dashboard when license is not active)
// =============================================================================
function brikpanel_upgrade_notice() {
    // Only show on dashboard
    $screen = get_current_screen();
    if (!$screen || $screen->id !== 'dashboard') {
        return;
    }

    // Only show to administrators
    if (!current_user_can('manage_options')) {
        return;
    }

    ?>
    <div class="notice notice-info is-dismissible" style="border-left-color: #667eea;">
        <p>
            <strong>🚀 BrikPanel Premium</strong> - 
            <?php _e('To unlock all premium features', 'brikpanel'); ?>
            <a href="<?php echo admin_url('index.php?page=brikpanel_license'); ?>">
                <?php _e('activate your license', 'brikpanel'); ?>
            </a>.
        </p>
    </div>
    <?php
}
add_action('admin_notices', 'brikpanel_upgrade_notice');