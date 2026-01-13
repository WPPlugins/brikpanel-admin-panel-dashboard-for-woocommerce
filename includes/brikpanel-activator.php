<?php
/**
 * BrikPanel - Activator
 * 
 * Handles plugin activation and deactivation
 * 
 * @package BrikPanel
 * @since 1.4.3
 */

if (!defined('ABSPATH')) {
    exit;
}

// =============================================================================
// ACTIVATION
// =============================================================================
function brikpanel_activate() {
    // Deactivate free version if active
    brikpanel_deactivate_free_version();
    
    // Create database tables
    brikpanel_create_tables();
    
    // Setup default metabox visibility
    brikpanel_setup_dashboard_widgets();
    
    // Clear any cached data
    wp_cache_flush();
}

// =============================================================================
// DEACTIVATE FREE VERSION
// =============================================================================
function brikpanel_deactivate_free_version() {
    $free_plugin = 'brikpanel-admin-panel-dashboard-for-woocommerce/brikpanel-admin-panel-dashboard-for-woocommerce.php';
    
    if (!function_exists('is_plugin_active')) {
        include_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    
    if (is_plugin_active($free_plugin)) {
        deactivate_plugins($free_plugin);
        
        // Set flag to show notice
        set_transient('brikpanel_free_deactivated', true, 30);
    }
}

// =============================================================================
// DEACTIVATION
// =============================================================================
function brikpanel_deactivate() {
    // Clear scheduled events (will be recreated when reactivated)
    wp_clear_scheduled_hook('brikpanel_daily_license_check_event');
}

// =============================================================================
// DATABASE TABLES
// =============================================================================
function brikpanel_create_tables() {
    global $wpdb;

    $charset_collate = $wpdb->get_charset_collate();

    // Table names
    $visitors_table      = $wpdb->prefix . "brikpanel_visitors";
    $cart_tracking_table = $wpdb->prefix . "brikpanel_cart_tracking";
    $visited_pages_table = $wpdb->prefix . "brikpanel_visited_pages";

    // Visitors table
    $sql_visitors = "CREATE TABLE $visitors_table (
        id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        date_column DATE NOT NULL,
        visitor_count INT DEFAULT 0,
        product_count INT DEFAULT 0,
        add_to_cart_count INT DEFAULT 0,
        checkout_count INT DEFAULT 0
    ) $charset_collate;";

    // Cart tracking table
    $sql_cart_tracking = "CREATE TABLE $cart_tracking_table (
        id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        product_id BIGINT(20) UNSIGNED NOT NULL,
        cart_count INT DEFAULT 0,
        date_column DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY product_id (product_id)
    ) $charset_collate;";

    // Visited pages table
    $sql_visited_pages = "CREATE TABLE $visited_pages_table (
        id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        page_id BIGINT(20) UNSIGNED NOT NULL,
        visit_count INT DEFAULT 0,
        date_column DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY page_id (page_id)
    ) $charset_collate;";

    // Execute
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql_visitors);
    dbDelta($sql_cart_tracking);
    dbDelta($sql_visited_pages);
}

// =============================================================================
// DASHBOARD WIDGET VISIBILITY
// =============================================================================
function brikpanel_setup_dashboard_widgets() {
    
    // BrikPanel widgets to show
    $brikpanel_widgets = [
        'brik82ad_metabox_visitor_count',
        'brik82ad_metabox_live_visitors',
        'brik82ad_metabox_most_add_to_cart',
        'brik82ad_metabox_most_sale',
        'brik82ad_metabox_most_view',
        'brik82ad_order_value_metabox',
        'brik82ad_total_sales_metabox',
    ];

    // Widgets to hide (WordPress core + popular plugins)
    $widgets_to_hide = [
        // WordPress Core
        'dashboard_right_now',
        'dashboard_activity',
        'dashboard_quick_press',
        'dashboard_recent_drafts',
        'dashboard_primary',
        'dashboard_site_health',
        'dashboard_recent_comments',

        // WooCommerce
        'wc_admin_dashboard_setup',
        'woocommerce_dashboard_status',
        'woocommerce_dashboard_recent_reviews',

        // SEO Plugins
        'yith_dashboard_products_news',
        'yith_dashboard_blog_news',
        'wpseo-dashboard-overview',
        'wpseo-wincher-dashboard-overview',
        'rank_math_dashboard_widget',
        'aioseo-rss-feed',
        'aioseo-overview',
        'aioseo-seo-setup',
        'vg_sheet_editor_usage_stats',

        // Security Plugins
        'itsec_dashboard_widget',
        'wordfence_activity_report_widget',
        'wordfence_dashboard_widget',

        // Performance & Cache
        'w3tc_dashboard_widget',
        'sg_cachepress_dashboard_widget',
        'wp_rocket_dashboard_widget',
        'litespeed_dashboard_widget',

        // Page Builders
        'e-dashboard-overview',
        'siteorigin_panels_overview_widget',

        // Backup & Migration
        'updraft_dashboard_widget',
        'duplicator_news_widget',
        'wpvivid_backup_widget',

        // Analytics
        'monsterinsights_reports_widget',
        'exactmetrics_reports_widget',
        'jetpack_dashboard_widget',

        // Email / Marketing
        'mc4wp_news_widget',
        'newsletter_widget',

        // Forms
        'wpforms_reports_widget_lite',
        'gravityforms_dashboard_widget',
        'ninja_forms_dashboard_widget',
        'forminator_dashboard_widget',
        'wp_mail_smtp_reports_widget_lite',

        // Translation
        'wpml_dashboard_widget',
        'polylang_dashboard_widget',

        // Other
        'mainwp_child_dashboard_widget',
        'shortpixel_dashboard_widget',
        'aioseo_news_widget',
        'bbpress_dashboard_widget',
        'buddyboss_dashboard_widget',
        'give_dashboard_widget',
    ];

    // Calculate hidden widgets (exclude BrikPanel widgets)
    $hidden = array_diff($widgets_to_hide, $brikpanel_widgets);

    // Apply to all users
    $users = get_users(['fields' => 'ID']);
    foreach ($users as $user_id) {
        update_user_option($user_id, 'metaboxhidden_dashboard', array_values($hidden), true);
    }
}

// =============================================================================
// NOTE: Database tables and license information are PRESERVED
// Data will not be lost when plugin is deleted and reinstalled
// =============================================================================