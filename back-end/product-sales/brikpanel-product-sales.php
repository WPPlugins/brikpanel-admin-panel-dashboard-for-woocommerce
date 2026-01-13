<?php

if( !defined('ABSPATH') ) {
    exit; // Exit if accessed directly.
}

/**
 * Dashboard'a metabox ekler.
 */
function brikpanel_custom_product_sales_dashboard_metabox() {
    wp_add_dashboard_widget(
        'brikpanel_product_sales_metabox', 
        __('Product Sales', 'brikpanel'), 
        'brikpanel_product_sales_metabox_content'
    );
}
add_action('wp_dashboard_setup', 'brikpanel_custom_product_sales_dashboard_metabox');

function brikpanel_product_sales_metabox_content() {
    ?>
    <div id="brikpanelRadioFilterProductSales" class="brikpanelRadioFilterProductSales">
        <label class="filterProductSales"><input type="radio" name="filterProductSales" value="today" checked> <span class="name"><?php esc_html_e('Today', 'brikpanel'); ?></span></label>
        <label class="filterProductSales"><input type="radio" name="filterProductSales" value="yesterday"> <span class="name"><?php esc_html_e('Yesterday', 'brikpanel'); ?></span></label>
        <label class="filterProductSales"><input type="radio" name="filterProductSales" value="7days"> <span class="name"><?php esc_html_e('Last 7 Days', 'brikpanel'); ?></span></label>
        <label class="filterProductSales"><input type="radio" name="filterProductSales" value="30days"> <span class="name"><?php esc_html_e('Last 30 Days', 'brikpanel'); ?></span></label>
        <label class="filterProductSales"><input type="radio" name="filterProductSales" value="90days"> <span class="name"><?php esc_html_e('Last 90 Days', 'brikpanel'); ?></span></label>
        <label class="filterProductSales"><input type="radio" name="filterProductSales" value="365days"> <span class="name"><?php esc_html_e('Last 365 Days', 'brikpanel'); ?></span></label>
        <label class="filterProductSales"><input type="radio" name="filterProductSales" value="custom"> <span class="name"><?php esc_html_e('Custom', 'brikpanel'); ?></span></label>
    </div>
    <p id="brikpanelAjaxProductSales" style="display: inline-block; "></p>
    <div class="container">
        <input type="text" id="brikpanelDateSelectProductSales" placeholder="<?php esc_html_e('Select Date', 'brikpanel'); ?>" style="display: none;">
        <button id="brikpanelSendButtonProductSales" style="display: none;"><?php esc_html_e('Send', 'brikpanel'); ?></button>
    </div>
    <?php
}

 /**
 * ANA YARDIMCI FONKSİYON
 * GÜNCELLENDİ: Sadece 'wc-processing' ve 'wc-completed' durumlarını sayar.
 */
function brikpanel_get_product_sales_count( $start_date_gmt = null, $end_date_gmt = null ) {
    global $wpdb;

    // 1. DEĞİŞİKLİK: Sadece dahil edilecek durumlar
    $include_statuses = array('wc-processing', 'wc-completed');
    $status_placeholders = implode( ', ', array_fill( 0, count( $include_statuses ), '%s' ) );
    
    $query_args = $include_statuses;
    $date_column_name = '';

    if ( get_option( 'woocommerce_custom_orders_table_enabled' ) === 'yes' ) {
        // HPOS AKTİF
        $table_orders = $wpdb->prefix . 'wc_orders';
        $table_lookup = $wpdb->prefix . 'wc_order_product_lookup';
        $date_column_name = 'o.date_created_gmt';
        
        // 'IN' operatörü ile sorgu
        $query_sql = "SELECT SUM(p.product_qty) 
                      FROM {$table_lookup} p
                      INNER JOIN {$table_orders} o ON p.order_id = o.id
                      WHERE o.status IN ({$status_placeholders})";
    } else {
        // HPOS AKTİF DEĞİL
        $date_column_name = 'p.post_date_gmt';
        
        // 'IN' operatörü ile sorgu
        $query_sql = "SELECT SUM(m1.meta_value) 
                      FROM {$wpdb->posts} AS p
                      INNER JOIN {$wpdb->prefix}woocommerce_order_items AS oi ON p.ID = oi.order_id
                      INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS m1 ON oi.order_item_id = m1.order_item_id AND m1.meta_key = '_qty'
                      WHERE p.post_type = 'shop_order' AND p.post_status IN ({$status_placeholders})";
    }

    if ( $start_date_gmt ) {
        $query_sql .= " AND {$date_column_name} >= %s";
        $query_args[] = $start_date_gmt;
    }
    if ( $end_date_gmt ) {
        $query_sql .= " AND {$date_column_name} <= %s";
        $query_args[] = $end_date_gmt;
    }

    $product_count = $wpdb->get_var($wpdb->prepare($query_sql, $query_args));
    
    return is_null($product_count) ? 0 : (int) $product_count;
}


/**
 * AJAX SARMALAYICI (WRAPPER) FONKSİYONLARI
 */
function brikpanel_ajax_send_product_sales() { 
    if (!isset($_POST['security']) || !wp_verify_nonce(sanitize_key($_POST['security']), 'brikpanel_nonce_action')) { wp_send_json_error(['message' => 'Invalid nonce.']); }
    
    $start_local = sanitize_text_field(wp_unslash($_POST['start_date'])) . ' 00:00:00';
    $end_local = sanitize_text_field(wp_unslash($_POST['end_date'])) . ' 23:59:59';
    
    $start_gmt = get_gmt_from_date($start_local);
    $end_gmt = get_gmt_from_date($end_local);
    
    $total = brikpanel_get_product_sales_count($start_gmt, $end_gmt);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_today_product_sales() { 
    $start_local = wp_date('Y-m-d 00:00:00');
    $end_local = wp_date('Y-m-d 23:59:59');
    
    $start_gmt = get_gmt_from_date($start_local);
    $end_gmt = get_gmt_from_date($end_local);
    
    $total = brikpanel_get_product_sales_count($start_gmt, $end_gmt);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_yesterday_product_sales() { 
    // DÜZELTME: Dün başlangıç ve bitiş saati netleştirildi.
    $yesterday_start = wp_date('Y-m-d 00:00:00', strtotime('-1 day', wp_date('U')));
    $yesterday_end   = wp_date('Y-m-d 23:59:59', strtotime('-1 day', wp_date('U')));

    $start_gmt = get_gmt_from_date($yesterday_start);
    $end_gmt   = get_gmt_from_date($yesterday_end);

    $total = brikpanel_get_product_sales_count($start_gmt, $end_gmt);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_7days_product_sales() { 
    $start_local = wp_date('Y-m-d 00:00:00', strtotime('today - 7 days', wp_date('U')));
    $start_gmt = get_gmt_from_date($start_local);
    // Bitiş null = şimdiki ana kadar
    $total = brikpanel_get_product_sales_count($start_gmt, null);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_30days_product_sales() { 
    $start_local = wp_date('Y-m-d 00:00:00', strtotime('today - 30 days', wp_date('U')));
    $start_gmt = get_gmt_from_date($start_local);
    $total = brikpanel_get_product_sales_count($start_gmt, null);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_90days_product_sales() { 
    $start_local = wp_date('Y-m-d 00:00:00', strtotime('today - 90 days', wp_date('U')));
    $start_gmt = get_gmt_from_date($start_local);
    $total = brikpanel_get_product_sales_count($start_gmt, null);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_365days_product_sales() { 
    $start_local = wp_date('Y-m-d 00:00:00', strtotime('today - 365 days', wp_date('U')));
    $start_gmt = get_gmt_from_date($start_local);
    $total = brikpanel_get_product_sales_count($start_gmt, null);
    wp_send_json_success(['total' => $total]);
}

// Hooklar
add_action('wp_ajax_brikpanel_ajax_send_product_sales', 'brikpanel_ajax_send_product_sales');
add_action('wp_ajax_brikpanel_ajax_today_product_sales', 'brikpanel_ajax_today_product_sales');
add_action('wp_ajax_brikpanel_ajax_yesterday_product_sales', 'brikpanel_ajax_yesterday_product_sales');
add_action('wp_ajax_brikpanel_ajax_7days_product_sales', 'brikpanel_ajax_7days_product_sales');
add_action('wp_ajax_brikpanel_ajax_30days_product_sales', 'brikpanel_ajax_30days_product_sales');
add_action('wp_ajax_brikpanel_ajax_90days_product_sales', 'brikpanel_ajax_90days_product_sales');
add_action('wp_ajax_brikpanel_ajax_365days_product_sales', 'brikpanel_ajax_365days_product_sales');