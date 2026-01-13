<?php
if( ! defined( 'ABSPATH' ) ) exit;

/**
 * ANA YARDIMCI FONKSİYON
 * GÜNCELLENDİ: Sadece 'wc-processing' ve 'wc-completed' siparişlerini sayar.
 */
function brikpanel_get_order_count( $start_date_gmt = null, $end_date_gmt = null ) {
    global $wpdb;

    // 1. DEĞİŞİKLİK: Sadece dahil edilecek durumlar (Hariç tutma yerine)
    $include_statuses = array('wc-processing', 'wc-completed');
    
    $status_placeholders = implode( ', ', array_fill( 0, count( $include_statuses ), '%s' ) );
    $query_args = $include_statuses;

    $date_column_name = ''; 

    if ( get_option( 'woocommerce_custom_orders_table_enabled' ) === 'yes' ) {
        // HPOS AKTİF
        $table_name = $wpdb->prefix . 'wc_orders';
        $date_column_name = 'date_created_gmt';
        
        // 'IN' operatörü kullanılıyor
        $query_sql = "SELECT COUNT(id) FROM {$table_name} WHERE type = 'shop_order' AND status IN ({$status_placeholders})";
    } else {
        // HPOS AKTİF DEĞİL
        $table_name = $wpdb->posts;
        $date_column_name = 'post_date_gmt';
        
        // 'IN' operatörü kullanılıyor
        $query_sql = "SELECT COUNT(ID) FROM {$table_name} WHERE post_type = 'shop_order' AND post_status IN ({$status_placeholders})";
    }

    // Başlangıç Tarihi Kontrolü
    if ( $start_date_gmt ) {
        $query_sql .= " AND {$date_column_name} >= %s";
        $query_args[] = $start_date_gmt;
    }
    // Bitiş Tarihi Kontrolü
    if ( $end_date_gmt ) {
        $query_sql .= " AND {$date_column_name} <= %s";
        $query_args[] = $end_date_gmt;
    }
    
    $query = $wpdb->prepare($query_sql, $query_args);
    return (int) $wpdb->get_var($query);
}

/**
 * AJAX FONKSİYONLARI
 */

function brikpanel_date_ajax_total_orders() {
    if ( ! isset($_POST['security']) || ! wp_verify_nonce( sanitize_key( $_POST['security'] ), 'brikpanel_nonce_action' ) ) { wp_send_json_error(['message' => 'Invalid nonce.']); }
    if ( ! isset($_POST['start_date']) || ! isset($_POST['end_date']) ) { wp_send_json_error(['message' => 'Date information is missing.']); }

    $start_date_local = sanitize_text_field( wp_unslash( $_POST['start_date'] ) ) . ' 00:00:00';
    $end_date_local = sanitize_text_field( wp_unslash( $_POST['end_date'] ) ) . ' 23:59:59';
    
    $start_date_gmt = get_gmt_from_date($start_date_local);
    $end_date_gmt = get_gmt_from_date($end_date_local);

    $order_count = brikpanel_get_order_count($start_date_gmt, $end_date_gmt);
    wp_send_json_success(['total' => $order_count]);
}

function brikpanel_ajax_today_orders() {
    $start_date_local = wp_date('Y-m-d 00:00:00');
    $end_date_local   = wp_date('Y-m-d 23:59:59');

    $start_date_gmt = get_gmt_from_date($start_date_local);
    $end_date_gmt   = get_gmt_from_date($end_date_local);

    $order_count = brikpanel_get_order_count($start_date_gmt, $end_date_gmt);
    wp_send_json_success(['total' => $order_count]);
}

function brikpanel_ajax_yesterday_orders() {
    // DÜZELTME: Dün 00:00 ile 23:59 arası (Bugünü dahil etmemesi için)
    $yesterday_start = wp_date('Y-m-d 00:00:00', strtotime('-1 day', wp_date('U')));
    $yesterday_end   = wp_date('Y-m-d 23:59:59', strtotime('-1 day', wp_date('U')));

    $start_date_gmt = get_gmt_from_date($yesterday_start);
    $end_date_gmt   = get_gmt_from_date($yesterday_end);

    $total = brikpanel_get_order_count($start_date_gmt, $end_date_gmt);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_last_7_days_orders() {
    $start_date_local = wp_date('Y-m-d 00:00:00', strtotime('today - 7 days', wp_date('U')));
    $start_date_gmt = get_gmt_from_date($start_date_local);
    // Bitiş tarihi null = Şu ana kadar
    $order_count = brikpanel_get_order_count($start_date_gmt, null);
    wp_send_json_success(['total' => $order_count]);
}

function brikpanel_ajax_last_30_days_orders() {
    $start_date_local = wp_date('Y-m-d 00:00:00', strtotime('today - 30 days', wp_date('U')));
    $start_date_gmt = get_gmt_from_date($start_date_local);
    $order_count = brikpanel_get_order_count($start_date_gmt, null);
    wp_send_json_success(['total' => $order_count]);
}

function brikpanel_ajax_last_90_days_orders() {
    $start_date_local = wp_date('Y-m-d 00:00:00', strtotime('today - 90 days', wp_date('U')));
    $start_date_gmt = get_gmt_from_date($start_date_local);
    $order_count = brikpanel_get_order_count($start_date_gmt, null);
    wp_send_json_success(['total' => $order_count]);
}

function brikpanel_ajax_last_365_days_orders() {
    $start_date_local = wp_date('Y-m-d 00:00:00', strtotime('today - 365 days', wp_date('U')));
    $start_date_gmt = get_gmt_from_date($start_date_local);
    $order_count = brikpanel_get_order_count($start_date_gmt, null);
    wp_send_json_success(['total' => $order_count]);
}

// Action hook'ları
add_action('wp_ajax_brikpanel_date_ajax_total_orders', 'brikpanel_date_ajax_total_orders');
add_action('wp_ajax_brikpanel_ajax_today_orders', 'brikpanel_ajax_today_orders');
add_action('wp_ajax_brikpanel_ajax_yesterday_orders', 'brikpanel_ajax_yesterday_orders');
add_action('wp_ajax_brikpanel_ajax_last_7_days_orders', 'brikpanel_ajax_last_7_days_orders');
add_action('wp_ajax_brikpanel_ajax_last_30_days_orders', 'brikpanel_ajax_last_30_days_orders');
add_action('wp_ajax_brikpanel_ajax_last_90_days_orders', 'brikpanel_ajax_last_90_days_orders');
add_action('wp_ajax_brikpanel_ajax_last_365_days_orders', 'brikpanel_ajax_last_365_days_orders');