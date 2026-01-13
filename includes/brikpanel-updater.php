<?php
/**
 * BrikPanel - Update Checker
 * 
 * Checks for new versions and displays admin notice
 * 
 * @package BrikPanel
 * @since 1.4.3
 */

if (!defined('ABSPATH')) {
    exit;
}

// =============================================================================
// CHECK FOR UPDATES (Runs once daily via transient)
// =============================================================================
function brikpanel_check_for_updates() {

    // Check transient - only run once per 12 hours
    if (get_transient('brikpanel_update_check')) {
        return;
    }
    
    // Set transient to prevent frequent checks
    set_transient('brikpanel_update_check', true, 12 * HOUR_IN_SECONDS);
    
    // Make API request
    $response = wp_remote_get('https://brksoft.com/wp-json/brikpanel/v1/version', [
        'timeout' => 10,
        'sslverify' => true
    ]);
    
    if (is_wp_error($response)) {
        return;
    }
    
    $body = json_decode(wp_remote_retrieve_body($response), true);
    
    if (!isset($body['version'])) {
        return;
    }
    
    $latest_version = sanitize_text_field($body['version']);
    $current_version = defined('BRIKPANEL_VERSION') ? BRIKPANEL_VERSION : '1.0.0';
    
    // Compare versions
    if (version_compare($current_version, $latest_version, '<')) {
        // New version available - save info
        update_option('brikpanel_update_available', [
            'version'      => $latest_version,
            'changelog'    => isset($body['changelog']) ? sanitize_text_field($body['changelog']) : '',
            'download_url' => isset($body['download_url']) ? esc_url($body['download_url']) : 'https://brksoft.com/my-account/downloads/',
            'checked_at'   => current_time('mysql')
        ]);
    } else {
        // No update or already up to date
        delete_option('brikpanel_update_available');
    }
}
add_action('admin_init', 'brikpanel_check_for_updates');

// =============================================================================
// UPDATE AVAILABLE NOTICE
// =============================================================================
function brikpanel_update_notice() {
    // Only show to administrators
    if (!current_user_can('manage_options')) {
        return;
    }
    
    // Check if update is available
    $update = get_option('brikpanel_update_available');
    
    if (empty($update) || !isset($update['version'])) {
        return;
    }
    
    // Check if user dismissed this version
    $dismissed = get_option('brikpanel_update_dismissed', '');
    if ($dismissed === $update['version']) {
        return;
    }
    
    $current_version = defined('BRIKPANEL_VERSION') ? BRIKPANEL_VERSION : '1.0.0';
    
    // Double-check version comparison
    if (version_compare($current_version, $update['version'], '>=')) {
        delete_option('brikpanel_update_available');
        return;
    }
    
    ?>
    <div class="notice notice-warning is-dismissible brikpanel-update-notice">
        <p>
            <strong>🚀 BrikPanel <?php echo esc_html($update['version']); ?> <?php _e('is available!', 'brikpanel'); ?></strong>
            <?php printf(__('You are using version %s.', 'brikpanel'), $current_version); ?>
        </p>
        <?php if (!empty($update['changelog'])): ?>
            <p><em><?php _e('What\'s new:', 'brikpanel'); ?></em> <?php echo esc_html($update['changelog']); ?></p>
        <?php endif; ?>
        <p>
            <a href="<?php echo esc_url($update['download_url']); ?>" class="button button-primary" target="_blank">
                <?php _e('Download Update', 'brikpanel'); ?>
            </a>
            <a href="<?php echo esc_url(wp_nonce_url(admin_url('index.php?brikpanel_dismiss_update=' . $update['version']), 'brikpanel_dismiss')); ?>" class="button button-secondary" style="margin-left: 10px;">
                <?php _e('Remind Me Later', 'brikpanel'); ?>
            </a>
        </p>
    </div>
    <?php
}
add_action('admin_notices', 'brikpanel_update_notice');

// =============================================================================
// DISMISS UPDATE NOTICE
// =============================================================================
function brikpanel_dismiss_update_notice() {
    if (isset($_GET['brikpanel_dismiss_update']) && wp_verify_nonce($_GET['_wpnonce'], 'brikpanel_dismiss')) {
        $version = sanitize_text_field($_GET['brikpanel_dismiss_update']);
        update_option('brikpanel_update_dismissed', $version);
        
        // Clear the dismissed version after 7 days (will show again)
        set_transient('brikpanel_remind_update', $version, 7 * DAY_IN_SECONDS);
        
        wp_redirect(remove_query_arg(['brikpanel_dismiss_update', '_wpnonce']));
        exit;
    }
}
add_action('admin_init', 'brikpanel_dismiss_update_notice');

// =============================================================================
// RESET DISMISSED AFTER 7 DAYS
// =============================================================================
function brikpanel_reset_dismissed_update() {
    if (!get_transient('brikpanel_remind_update')) {
        delete_option('brikpanel_update_dismissed');
    }
}
add_action('admin_init', 'brikpanel_reset_dismissed_update');

// =============================================================================
// FORCE UPDATE CHECK (for testing - add ?brikpanel_force_update_check=1)
// =============================================================================
function brikpanel_force_update_check() {
    if (isset($_GET['brikpanel_force_update_check']) && current_user_can('manage_options')) {
        delete_transient('brikpanel_update_check');
        delete_option('brikpanel_update_dismissed');
        wp_redirect(remove_query_arg('brikpanel_force_update_check'));
        exit;
    }
}
add_action('admin_init', 'brikpanel_force_update_check');

// =============================================================================
// PLUGINS PAGE - UPDATE LINK
// =============================================================================
function brikpanel_plugin_update_link($links, $file) {
    // Only for our plugin
    $plugin_basename = defined('BRIKPANEL_BASENAME') ? BRIKPANEL_BASENAME : 'brikpanel/brikpanel.php';
    
    if ($file !== $plugin_basename) {
        return $links;
    }
    
    $update = get_option('brikpanel_update_available');
    
    if (!empty($update) && isset($update['version'])) {
        $current_version = defined('BRIKPANEL_VERSION') ? BRIKPANEL_VERSION : '1.0.0';
        
        if (version_compare($current_version, $update['version'], '<')) {
            $update_link = sprintf(
                '<a href="%s" target="_blank" style="color: #d63638; font-weight: bold;">%s %s</a>',
                esc_url($update['download_url']),
                __('Update to', 'brikpanel'),
                esc_html($update['version'])
            );
            array_unshift($links, $update_link);
        }
    }
    
    return $links;
}
add_filter('plugin_action_links', 'brikpanel_plugin_update_link', 10, 2);