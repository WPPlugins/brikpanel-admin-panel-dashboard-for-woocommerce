<?php
/**
 * BrikPanel - File Loader
 * 
 * Handles loading of front-end and back-end files
 * 
 * @package BrikPanel
 * @since 1.4.3
 */

if (!defined('ABSPATH')) {
    exit;
}

// =============================================================================
// ADMIN SIDE FILES
// =============================================================================
function brikpanel_load_admin_files() {
    if (!is_admin()) {
        return;
    }

    // -----------------------------------------
    // FREE features - always load
    // -----------------------------------------
    require_once BRIKPANEL_PATH . 'front-end/navigation/brikpanel-navigation.php';
    require_once BRIKPANEL_PATH . 'front-end/search/brikpanel-search.php';

    // -----------------------------------------
    // PREMIUM features - license required
    // -----------------------------------------
    require_once BRIKPANEL_PATH . 'front-end/orders/brikpanel-orders.php';
    require_once BRIKPANEL_PATH . 'back-end/total-sales/brikpanel-total-sales.php';
    require_once BRIKPANEL_PATH . 'back-end/conversion-count/brikpanel-total-orders.php';
    require_once BRIKPANEL_PATH . 'back-end/order-value/brikpanel-order-value.php';
    require_once BRIKPANEL_PATH . 'back-end/product-sales/brikpanel-product-sales.php';
    require_once BRIKPANEL_PATH . 'back-end/order-rates/brikpanel-order-rates.php';

}
add_action('init', 'brikpanel_load_admin_files');

// =============================================================================
// FRONT-END & GENERAL FILES
// =============================================================================
function brikpanel_load_general_files() {
    
    // -----------------------------------------
    // FREE features - always load
    // -----------------------------------------
    require_once BRIKPANEL_PATH . 'front-end/brikpanel-site-submenu.php';
    require_once BRIKPANEL_PATH . 'front-end/sound/brikpanel-sound.php';
    require_once BRIKPANEL_PATH . 'back-end/conversion-count/brikpanel-conversion-count.php';
    require_once BRIKPANEL_PATH . 'back-end/conversion-count/brikpanel-product-count.php';
    require_once BRIKPANEL_PATH . 'back-end/conversion-count/brikpanel-checkout-count.php';
    require_once BRIKPANEL_PATH . 'back-end/conversion-count/brikpanel-add-to-cart-count.php';

    // -----------------------------------------
    // PREMIUM features - license required
    // -----------------------------------------
    require_once BRIKPANEL_PATH . 'back-end/most-count/most-add-to-cart/brikpanel-most-add-to-cart.php';
    require_once BRIKPANEL_PATH . 'back-end/most-count/most-sale/brikpanel-most-sale.php';
    require_once BRIKPANEL_PATH . 'back-end/most-count/most-view/brikpanel-most-view.php';
    require_once BRIKPANEL_PATH . 'back-end/live/brikpanel-live.php';

}
add_action('init', 'brikpanel_load_general_files');