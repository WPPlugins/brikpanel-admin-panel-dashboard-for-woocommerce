<?php
/**
 * BrikPanel - Asset Enqueue
 * 
 * Handles all script and style enqueueing
 * 
 * @package BrikPanel
 * @since 1.4.6
 */

if (!defined('ABSPATH')) {
    exit;
}

// =============================================================================
// DASHBOARD SCRIPTS (PREMIUM)
// =============================================================================
function brikpanel_enqueue_dashboard_scripts($hook) {
    // Only on dashboard
    if ('index.php' !== $hook) {
        return;
    }

    // Localize data (used by multiple scripts)
    $ajax_data = [
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce'    => wp_create_nonce('brikpanel_nonce_action')
    ];

    $live_ajax_data = [
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce'    => wp_create_nonce('brikpanel_live_action')
    ];

    // -----------------------------------------
    // Dashboard-only styles
    // -----------------------------------------
    wp_enqueue_style(
        'brikpanel_flatpickr_styles',
        BRIKPANEL_URL . 'assets/css/flatpickr.min.css',
        [],
        BRIKPANEL_VERSION
    );

    wp_enqueue_style(
        'brikpanel_back_end_styles',
        BRIKPANEL_URL . 'back-end/brikpanel-back-end.css',
        [],
        BRIKPANEL_VERSION
    );

    // -----------------------------------------
    // Third-party libraries
    // -----------------------------------------
    wp_enqueue_script(
        'flatpickr-js',
        BRIKPANEL_URL . 'assets/js/flatpickr.js',
        [],
        BRIKPANEL_VERSION,
        true
    );

    wp_enqueue_script(
        'chart-js',
        BRIKPANEL_URL . 'assets/js/chart.js',
        [],
        BRIKPANEL_VERSION,
        true
    );

    // -----------------------------------------
    // BrikPanel scripts
    // -----------------------------------------
    
    // Total Sales
    wp_enqueue_script(
        'brikpanel_total_sales_scripts',
        BRIKPANEL_URL . 'back-end/total-sales/brikpanel-total-sales.js',
        [],
        BRIKPANEL_VERSION,
        true
    );
    wp_localize_script('brikpanel_total_sales_scripts', 'brikpanelAjax', $ajax_data);

    // Order Value
    wp_enqueue_script(
        'brikpanel_order_value_scripts',
        BRIKPANEL_URL . 'back-end/order-value/brikpanel-order-value.js',
        [],
        BRIKPANEL_VERSION,
        true
    );
    wp_localize_script('brikpanel_order_value_scripts', 'brikpanelAjax', $ajax_data);

    // Product Sales
    wp_enqueue_script(
        'brikpanel_product_sales_scripts',
        BRIKPANEL_URL . 'back-end/product-sales/brikpanel-product-sales.js',
        [],
        BRIKPANEL_VERSION,
        true
    );
    wp_localize_script('brikpanel_product_sales_scripts', 'brikpanelAjax', $ajax_data);

    // Conversion Count
    wp_enqueue_script(
        'brikpanel_conversion_count_scripts',
        BRIKPANEL_URL . 'back-end/conversion-count/brikpanel-conversion-count.js',
        [],
        BRIKPANEL_VERSION,
        true
    );
    wp_localize_script('brikpanel_conversion_count_scripts', 'brikpanelAjax', $ajax_data);
    wp_localize_script('brikpanel_conversion_count_scripts', 'brikpanelLiveAjax', $live_ajax_data);

    // Most Sale
    wp_enqueue_script(
        'brikpanel_most_sale_scripts',
        BRIKPANEL_URL . 'back-end/most-count/most-sale/brikpanel-most-sale.js',
        [],
        BRIKPANEL_VERSION,
        true
    );
    wp_localize_script('brikpanel_most_sale_scripts', 'brikpanelAjax', $ajax_data);

    // Most View
    wp_enqueue_script(
        'brikpanel_most_view_scripts',
        BRIKPANEL_URL . 'back-end/most-count/most-view/brikpanel-most-view.js',
        [],
        BRIKPANEL_VERSION,
        true
    );
    wp_localize_script('brikpanel_most_view_scripts', 'brikpanelAjax', $ajax_data);

    // Most Add to Cart
    wp_enqueue_script(
        'brikpanel_most_add_to_cart_scripts',
        BRIKPANEL_URL . 'back-end/most-count/most-add-to-cart/brikpanel-most-add-to-cart.js',
        [],
        BRIKPANEL_VERSION,
        true
    );
    wp_localize_script('brikpanel_most_add_to_cart_scripts', 'brikpanelAjax', $ajax_data);

    // Order Rates
    wp_enqueue_script(
        'brikpanel_order_rates_scripts',
        BRIKPANEL_URL . 'back-end/order-rates/brikpanel-order-rates.js',
        [],
        BRIKPANEL_VERSION,
        true
    );
    wp_localize_script('brikpanel_order_rates_scripts', 'brikpanelAjax', $ajax_data);
}
add_action('admin_enqueue_scripts', 'brikpanel_enqueue_dashboard_scripts');

// =============================================================================
// GLOBAL ADMIN STYLES & SCRIPTS
// =============================================================================
function brikpanel_enqueue_global_assets() {
    
    // -----------------------------------------
    // FREE - always load
    // -----------------------------------------
    wp_enqueue_script(
        'brikpanel_search_scripts',
        BRIKPANEL_URL . 'front-end/search/brikpanel-search.js',
        [],
        BRIKPANEL_VERSION,
        true
    );
    wp_localize_script('brikpanel_search_scripts', 'brikpanelSearchAjax', [
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce'    => wp_create_nonce('brikpanel_search_action'),
    ]);

    wp_enqueue_style(
        'brikpanel_navigation_styles',
        BRIKPANEL_URL . 'front-end/navigation/brikpanel-navigation.css',
        [],
        BRIKPANEL_VERSION
    );

    wp_enqueue_style(
        'brikpanel_search_styles',
        BRIKPANEL_URL . 'front-end/search/brikpanel-search.css',
        [],
        BRIKPANEL_VERSION
    );

}
add_action('admin_enqueue_scripts', 'brikpanel_enqueue_global_assets');

// =============================================================================
// WOOCOMMERCE PAGE SPECIFIC ASSETS (PREMIUM)
// =============================================================================
function brikpanel_enqueue_woo_assets($hook) {
    
    // Detect WooCommerce orders pages
    $is_hpos_orders = ($hook === 'woocommerce_page_wc-orders');
    $is_legacy_orders = (isset($_GET['post_type']) && sanitize_key($_GET['post_type']) === 'shop_order' && $hook === 'edit.php');

    // Detect order edit page
    $is_order_edit = ($is_hpos_orders && isset($_GET['action']) && sanitize_key($_GET['action']) === 'edit');

    // Orders page assets (PREMIUM)
    if (($is_hpos_orders || $is_legacy_orders)) {
        wp_enqueue_script(
            'brikpanel_orders_scripts',
            BRIKPANEL_URL . 'front-end/orders/brikpanel-orders.js',
            ['jquery', 'wc-enhanced-select'],
            BRIKPANEL_VERSION,
            true
        );

        wp_enqueue_style(
            'brikpanel_order_styles',
            BRIKPANEL_URL . 'front-end/order/brikpanel-order.css',
            ['woocommerce_admin_styles'],
            BRIKPANEL_VERSION
        );


        wp_enqueue_style(
            'brikpanel_orders_styles',
            BRIKPANEL_URL . 'front-end/orders/brikpanel-orders.css',
            ['woocommerce_admin_styles'],
            BRIKPANEL_VERSION
        );

        wp_localize_script( 'brikpanel_orders_scripts', 'brikpanelOrdersOverview', [
            'ajax_url' => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( 'brikpanel_nonce_action' ),
            'i18n'     => [
                'last_30_days' => __( 'Last 30 days', 'brikpanel' ),
                'orders'       => __( 'Orders', 'brikpanel' ),
                'completed'    => __( 'Completed', 'brikpanel' ),
                'refunded'     => __( 'Refunded', 'brikpanel' ),
                'cancelled'    => __( 'Cancelled', 'brikpanel' ),
                'revenue'      => __( 'Revenue', 'brikpanel' ),
                'marketplaces' => __( 'Marketplaces', 'brikpanel' ),
                'products'     => __( 'products', 'brikpanel' ),
                'orders_low'   => __( 'orders', 'brikpanel' ),
                'show_all'     => __( 'Show all', 'brikpanel' ),
                'show_less'    => __( 'Show less', 'brikpanel' ),
            ],
        ] );
    }

    // Products page assets (FREE)
    if ('edit.php' === $hook && isset($_GET['post_type']) && 'product' === sanitize_key($_GET['post_type'])) {
        wp_enqueue_style(
            'brikpanel_products_styles',
            BRIKPANEL_URL . 'front-end/products/brikpanel-products.css',
            [],
            BRIKPANEL_VERSION
        );
    }
}
add_action('admin_enqueue_scripts', 'brikpanel_enqueue_woo_assets', 99);

// =============================================================================
// BODY CLASS FOR MODERN ORDER EDIT
// =============================================================================
function brikpanel_admin_body_class( $classes ) {
    $screen = get_current_screen();
    if ( ! $screen ) return $classes;

    $is_order_edit = (
        $screen->id === 'woocommerce_page_wc-orders'
        && isset( $_GET['action'] ) && sanitize_key( $_GET['action'] ) === 'edit'
    );

    if ( $is_order_edit && get_option( 'brikpanel_modern_order_edit', 'yes' ) !== 'no' ) {
        $classes .= ' brikpanel-modern-edit';
    }

    return $classes;
}
add_filter( 'admin_body_class', 'brikpanel_admin_body_class' );