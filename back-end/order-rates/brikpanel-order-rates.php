<?php

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Dashboard'a metabox ekler.
 */
function brikpanel_custom_order_rates_dashboard_metabox() {
    wp_add_dashboard_widget(
        'brikpanel_order_rates_metabox',
        __('Order Rates', 'brikpanel'),
        'brikpanel_order_rates_metabox_content'
    );
}
add_action('wp_dashboard_setup', 'brikpanel_custom_order_rates_dashboard_metabox');

function brikpanel_order_rates_metabox_content() {
    ?>
    <div id="brikpanelRadioFilterOrderRates" class="brikpanelRadioFilterOrderRates">
        <label class="filterOrderRates"><input type="radio" name="filterOrderRates" value="today" checked> <span class="name"><?php esc_html_e('Today', 'brikpanel'); ?></span></label>
        <label class="filterOrderRates"><input type="radio" name="filterOrderRates" value="yesterday"> <span class="name"><?php esc_html_e('Yesterday', 'brikpanel'); ?></span></label>
        <label class="filterOrderRates"><input type="radio" name="filterOrderRates" value="7days"> <span class="name"><?php esc_html_e('Last 7 Days', 'brikpanel'); ?></span></label>
        <label class="filterOrderRates"><input type="radio" name="filterOrderRates" value="30days"> <span class="name"><?php esc_html_e('Last 30 Days', 'brikpanel'); ?></span></label>
        <label class="filterOrderRates"><input type="radio" name="filterOrderRates" value="90days"> <span class="name"><?php esc_html_e('Last 90 Days', 'brikpanel'); ?></span></label>
        <label class="filterOrderRates"><input type="radio" name="filterOrderRates" value="365days"> <span class="name"><?php esc_html_e('Last 365 Days', 'brikpanel'); ?></span></label>
        <label class="filterOrderRates"><input type="radio" name="filterOrderRates" value="custom"> <span class="name"><?php esc_html_e('Custom', 'brikpanel'); ?></span></label>
    </div>
    <div style="position: relative; height: 250px; width: 100%;">
        <canvas id="brikpanelOrderRatesChart"></canvas>
    </div>
    <div class="container">
        <input type="text" id="brikpanelDateSelectOrderRates" placeholder="<?php esc_html_e('Select Date', 'brikpanel'); ?>" style="display: none;">
        <button id="brikpanelSendButtonOrderRates" style="display: none;"><?php esc_html_e('Send', 'brikpanel'); ?></button>
    </div>
    <?php
}

/**
 * BAŞARILI SİPARİŞLERİ SAYAR
 * GÜNCELLENDİ: Sadece 'wc-processing' ve 'wc-completed' durumlarını sayar.
 */
function brikpanel_get_successful_order_count($start_date_gmt = null, $end_date_gmt = null) {
    global $wpdb;

    // Sadece başarılı sayılan durumlar
    $include_statuses = ['wc-processing', 'wc-completed'];
    
    $status_placeholders = implode(', ', array_fill(0, count($include_statuses), '%s'));
    $query_args = $include_statuses;

    $date_column_name = '';

    if (get_option('woocommerce_custom_orders_table_enabled') === 'yes') {
        // HPOS AKTİF
        $table_name = $wpdb->prefix . 'wc_orders';
        $date_column_name = 'date_created_gmt';
        // IN operatörü
        $query_sql = "SELECT COUNT(id) FROM {$table_name} WHERE type = 'shop_order' AND status IN ({$status_placeholders})";
    } else {
        // HPOS AKTİF DEĞİL
        $table_name = $wpdb->posts;
        $date_column_name = 'post_date_gmt';
        // IN operatörü
        $query_sql = "SELECT COUNT(ID) FROM {$table_name} WHERE post_type = 'shop_order' AND post_status IN ({$status_placeholders})";
    }

    if ($start_date_gmt) {
        $query_sql .= " AND {$date_column_name} >= %s";
        $query_args[] = $start_date_gmt;
    }
    if ($end_date_gmt) {
        $query_sql .= " AND {$date_column_name} <= %s";
        $query_args[] = $end_date_gmt;
    }
    
    $result = $wpdb->get_var($wpdb->prepare($query_sql, $query_args));
    return is_null($result) ? 0 : (int) $result;
}

/**
 * BELİRLİ DURUMLARDAKİ SİPARİŞLERİ SAYAR
 * (İptal, İade, Hata vb. için kullanılır)
 */
function brikpanel_get_order_count_by_status($statuses = [], $start_date_gmt = null, $end_date_gmt = null) {
    global $wpdb;

    if (empty($statuses)) {
        return 0;
    }

    $status_placeholders = implode(', ', array_fill(0, count($statuses), '%s'));
    $query_args = $statuses;
    $date_column_name = '';

    if (get_option('woocommerce_custom_orders_table_enabled') === 'yes') {
        // HPOS AKTİF
        $date_column_name = 'date_created_gmt';
        $query_sql = "SELECT COUNT(id) FROM {$wpdb->prefix}wc_orders WHERE status IN ({$status_placeholders})";
    } else {
        // HPOS AKTİF DEĞİL
        $date_column_name = 'post_date_gmt';
        $query_sql = "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = 'shop_order' AND post_status IN ({$status_placeholders})";
    }

    if ($start_date_gmt) {
        $query_sql .= " AND {$date_column_name} >= %s";
        $query_args[] = $start_date_gmt;
    }
    if ($end_date_gmt) {
        $query_sql .= " AND {$date_column_name} <= %s";
        $query_args[] = $end_date_gmt;
    }

    $order_count = $wpdb->get_var($wpdb->prepare($query_sql, $query_args));

    return is_null($order_count) ? 0 : (int)$order_count;
}

/**
 * TOPLAM SİPARİŞ SAYISINI GETİRİR
 * Çöp kutusu (trash) ve taslak (auto-draft) hariç tüm siparişleri sayar.
 */
function brikpanel_get_total_orders_count($start_date_gmt = null, $end_date_gmt = null) {
    global $wpdb;

    // Toplama dahil edilmeyecekler
    $exclude_statuses = ['trash', 'auto-draft'];
    $status_placeholders = implode(', ', array_fill(0, count($exclude_statuses), '%s'));
    $query_args = $exclude_statuses;

    $date_column_name = '';

    if (get_option('woocommerce_custom_orders_table_enabled') === 'yes') {
        // HPOS AKTİF
        $date_column_name = 'date_created_gmt';
        $query_sql = "SELECT COUNT(id) FROM {$wpdb->prefix}wc_orders WHERE type = 'shop_order' AND status NOT IN ({$status_placeholders})";
    } else {
        // HPOS AKTİF DEĞİL
        $date_column_name = 'post_date_gmt';
        $query_sql = "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = 'shop_order' AND post_status NOT IN ({$status_placeholders})";
    }

    if ($start_date_gmt) {
        $query_sql .= " AND {$date_column_name} >= %s";
        $query_args[] = $start_date_gmt;
    }
    if ($end_date_gmt) {
        $query_sql .= " AND {$date_column_name} <= %s";
        $query_args[] = $end_date_gmt;
    }

    $total_count = $wpdb->get_var($wpdb->prepare($query_sql, $query_args));

    return is_null($total_count) ? 0 : (int)$total_count;
}


/**
 * HESAPLAMA VE GÖNDERME FONKSİYONU
 */
function brikpanel_calculate_and_send_order_rates($start_gmt, $end_gmt) {
    // Payda (Toplam Sipariş)
    $total_orders = brikpanel_get_total_orders_count($start_gmt, $end_gmt);

    if ($total_orders === 0) {
        wp_send_json_success([
            'successful' => '0%',
            'failed' => '0%',
            'refunded' => '0%',
            'cancelled' => '0%',
            'message' => __('No orders found for this period.', 'brikpanel')
        ]);
        return;
    }

    // 1. Başarılı (Processing + Completed)
    $successful_orders_count = brikpanel_get_successful_order_count($start_gmt, $end_gmt);

    // 2. Diğerleri (Failed, Refunded, Cancelled)
    $failed_orders = brikpanel_get_order_count_by_status(['wc-failed'], $start_gmt, $end_gmt);
    $refunded_orders = brikpanel_get_order_count_by_status(['wc-refunded'], $start_gmt, $end_gmt);
    $cancelled_orders = brikpanel_get_order_count_by_status(['wc-cancelled'], $start_gmt, $end_gmt);

    // 3. Oranlar
    $successful_rate = ($total_orders > 0) ? round(($successful_orders_count / $total_orders) * 100, 2) : 0;
    $failed_rate     = ($total_orders > 0) ? round(($failed_orders / $total_orders) * 100, 2) : 0;
    $refunded_rate   = ($total_orders > 0) ? round(($refunded_orders / $total_orders) * 100, 2) : 0;
    $cancelled_rate  = ($total_orders > 0) ? round(($cancelled_orders / $total_orders) * 100, 2) : 0;

    $response_data = [
        'successful' => sprintf(__('%s%% successful orders', 'brikpanel'), $successful_rate),
        'failed'     => sprintf(__('%s%% failed orders', 'brikpanel'), $failed_rate),
        'refunded'   => sprintf(__('%s%% refunded orders', 'brikpanel'), $refunded_rate),
        'cancelled'  => sprintf(__('%s%% cancelled orders', 'brikpanel'), $cancelled_rate),
    ];

    wp_send_json_success($response_data);
}


/**
 * AJAX FONKSİYONLARI (Standardize Edildi)
 */

function brikpanel_ajax_send_order_rates() {
    if ( ! isset($_POST['security']) || ! wp_verify_nonce( sanitize_key( $_POST['security'] ), 'brikpanel_nonce_action' ) ) {
        wp_send_json_error(['message' => 'Invalid nonce.']);
    }
    
    $start_local = sanitize_text_field(wp_unslash($_POST['start_date'])) . ' 00:00:00';
    $end_local = sanitize_text_field(wp_unslash($_POST['end_date'])) . ' 23:59:59';
    
    $start_gmt = get_gmt_from_date($start_local);
    $end_gmt = get_gmt_from_date($end_local);

    brikpanel_calculate_and_send_order_rates($start_gmt, $end_gmt);
}

function brikpanel_ajax_today_order_rates() {
    $start_local = wp_date('Y-m-d 00:00:00');
    $end_local = wp_date('Y-m-d 23:59:59');
    
    $start_gmt = get_gmt_from_date($start_local);
    $end_gmt = get_gmt_from_date($end_local);
    
    brikpanel_calculate_and_send_order_rates($start_gmt, $end_gmt);
}

function brikpanel_ajax_yesterday_order_rates() {
    // DÜZELTME: Dün 00:00 - 23:59
    $yesterday_start = wp_date('Y-m-d 00:00:00', strtotime('-1 day', wp_date('U')));
    $yesterday_end   = wp_date('Y-m-d 23:59:59', strtotime('-1 day', wp_date('U')));

    $start_gmt = get_gmt_from_date($yesterday_start);
    $end_gmt   = get_gmt_from_date($yesterday_end);

    brikpanel_calculate_and_send_order_rates($start_gmt, $end_gmt);
}

function brikpanel_ajax_7days_order_rates() {
    $start_local = wp_date('Y-m-d 00:00:00', strtotime('today - 7 days', wp_date('U')));
    $start_gmt = get_gmt_from_date($start_local);
    
    // Bitiş tarihi null = şimdiye kadar
    brikpanel_calculate_and_send_order_rates($start_gmt, null);
}

function brikpanel_ajax_30days_order_rates() {
    $start_local = wp_date('Y-m-d 00:00:00', strtotime('today - 30 days', wp_date('U')));
    $start_gmt = get_gmt_from_date($start_local);
    
    brikpanel_calculate_and_send_order_rates($start_gmt, null);
}

function brikpanel_ajax_90days_order_rates() {
    $start_local = wp_date('Y-m-d 00:00:00', strtotime('today - 90 days', wp_date('U')));
    $start_gmt = get_gmt_from_date($start_local);
    
    brikpanel_calculate_and_send_order_rates($start_gmt, null);
}

function brikpanel_ajax_365days_order_rates() {
    $start_local = wp_date('Y-m-d 00:00:00', strtotime('today - 365 days', wp_date('U')));
    $start_gmt = get_gmt_from_date($start_local);
    
    brikpanel_calculate_and_send_order_rates($start_gmt, null);
}

// Action Hook'ları
add_action('wp_ajax_brikpanel_ajax_send_order_rates', 'brikpanel_ajax_send_order_rates');
add_action('wp_ajax_brikpanel_ajax_today_order_rates', 'brikpanel_ajax_today_order_rates');
add_action('wp_ajax_brikpanel_ajax_yesterday_order_rates', 'brikpanel_ajax_yesterday_order_rates');
add_action('wp_ajax_brikpanel_ajax_7days_order_rates', 'brikpanel_ajax_7days_order_rates');
add_action('wp_ajax_brikpanel_ajax_30days_order_rates', 'brikpanel_ajax_30days_order_rates');
add_action('wp_ajax_brikpanel_ajax_90days_order_rates', 'brikpanel_ajax_90days_order_rates');
add_action('wp_ajax_brikpanel_ajax_365days_order_rates', 'brikpanel_ajax_365days_order_rates');