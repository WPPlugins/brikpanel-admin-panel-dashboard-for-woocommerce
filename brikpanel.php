<?php
/**
 * Plugin Name: Brikpanel: WooCommerce Admin Dashboard Theme
 * Description: Beautiful and modern admin panel dashboard for WooCommerce plugin premium version.
 * Version: 1.4.2
 * Author: Brksoft
 * Author URI: https://brksoft.com/
 * Text Domain: brikpanel
 * Domain Path: /languages
 * Requires Plugins: woocommerce
 * WC requires at least: 4.0
 * WC tested up to: 9.4
 * Requires PHP: 7.4
 * License: GPL-2.0+
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
**/

if (!defined('ABSPATH')) {
    exit;
}

// =============================================================================
// CONSTANTS
// =============================================================================
define('BRIKPANEL_VERSION', '1.4.2');
define('BRIKPANEL_PATH', plugin_dir_path(__FILE__));
define('BRIKPANEL_URL', plugin_dir_url(__FILE__));
define('BRIKPANEL_BASENAME', plugin_basename(__FILE__));

// =============================================================================
// WOOCOMMERCE HPOS COMPATIBILITY
// =============================================================================
add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

// =============================================================================
// LOAD TEXT DOMAIN & CORE FILES
// =============================================================================
function brikpanel_init() {
    // Load text domain
    load_plugin_textdomain('brikpanel', false, dirname(BRIKPANEL_BASENAME) . '/languages');
        
    // Load other core files
    require_once BRIKPANEL_PATH . 'includes/brikpanel-loader.php';
    require_once BRIKPANEL_PATH . 'includes/brikpanel-enqueue.php';
    require_once BRIKPANEL_PATH . 'includes/brikpanel-notices.php';
    require_once BRIKPANEL_PATH . 'includes/brikpanel-updater.php';
}
add_action('plugins_loaded', 'brikpanel_init');

// =============================================================================
// ACTIVATION HOOKS (must be in main file)
// =============================================================================
require_once BRIKPANEL_PATH . 'includes/brikpanel-activator.php';
register_activation_hook(__FILE__, 'brikpanel_activate');
register_deactivation_hook(__FILE__, 'brikpanel_deactivate');