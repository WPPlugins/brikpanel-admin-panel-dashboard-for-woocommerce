<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Dashboard'a metabox ekler.
 */
function brikpanel_custom_dashboard_metabox_order_value() {
    wp_add_dashboard_widget(
        'brikpanel_order_value_metabox',
        __('Average Order Value', 'brikpanel'),
        'brikpanel_order_value_metabox_content'
    );
}
add_action('wp_dashboard_setup', 'brikpanel_custom_dashboard_metabox_order_value');

/**
 * Metabox içeriğini oluşturur.
 */
function brikpanel_order_value_metabox_content() {
    ?>
    <div id="brikpanelRadioFilterOrderValue" class="brikpanelRadioFilterOrderValue">
        <label class="filterOrderValue"><input type="radio" name="filterOrderValue" value="today" checked> <span class="name"><?php esc_html_e('Today', 'brikpanel'); ?></span></label>
        <label class="filterOrderValue"><input type="radio" name="filterOrderValue" value="yesterday"> <span class="name"><?php esc_html_e('Yesterday', 'brikpanel'); ?></span></label>
        <label class="filterOrderValue"><input type="radio" name="filterOrderValue" value="7days"> <span class="name"><?php esc_html_e('Last 7 Days', 'brikpanel'); ?></span></label>
        <label class="filterOrderValue"><input type="radio" name="filterOrderValue" value="30days"> <span class="name"><?php esc_html_e('Last 30 Days', 'brikpanel'); ?></span></label>
        <label class="filterOrderValue"><input type="radio" name="filterOrderValue" value="90days"> <span class="name"><?php esc_html_e('Last 90 Days', 'brikpanel'); ?></span></label>
        <label class="filterOrderValue"><input type="radio" name="filterOrderValue" value="365days"> <span class="name"><?php esc_html_e('Last 365 Days', 'brikpanel'); ?></span></label>
        <label class="filterOrderValue"><input type="radio" name="filterOrderValue" value="custom"> <span class="name"><?php esc_html_e('Custom', 'brikpanel'); ?></span></label>
    </div>
    <p id="brikpanelAjaxOrderValue" style="display: inline-block; "></p>
    <div class="container">
        <input type="text" id="brikpanelDateSelectOrderValue" placeholder="<?php esc_html_e('Select Date', 'brikpanel'); ?>" style="display: none;">
        <button id="brikpanelSendButtonOrderValue" style="display: none;"><?php esc_html_e('Send', 'brikpanel'); ?></button>
    </div>
    <?php
}

/**
 * ANA YARDIMCI FONKSİYON
 * GÜNCELLENDİ: Sadece 'wc-processing' ve 'wc-completed' durumlarını hesaplar.
 */
function brikpanel_get_average_order_value( $start_date_gmt = null, $end_date_gmt = null ) {
    global $wpdb;

    // 1. DEĞİŞİKLİK: Sadece dahil edilecek durumlar
    $include_statuses = array('wc-processing', 'wc-completed');
    $status_placeholders = implode( ', ', array_fill( 0, count( $include_statuses ), '%s' ) );
    
    $query_args = $include_statuses;
    $date_column_name = '';

    if ( get_option( 'woocommerce_custom_orders_table_enabled' ) === 'yes' ) {
        // HPOS AKTİF
        $table_name = $wpdb->prefix . 'wc_orders';
        $date_column_name = 'date_created_gmt';
        
        // 'IN' operatörü kullanılıyor
        $query_sql = "SELECT COUNT(id) as order_count, SUM(total_amount) as total_revenue 
                      FROM {$table_name} 
                      WHERE type = 'shop_order' AND status IN ({$status_placeholders})";
    } else {
        // HPOS AKTİF DEĞİL
        $table_name = $wpdb->posts;
        $date_column_name = 'p.post_date_gmt';
        
        // 'IN' operatörü kullanılıyor
        $query_sql = "SELECT COUNT(p.ID) as order_count, SUM(pm.meta_value) as total_revenue 
                      FROM {$table_name} AS p 
                      LEFT JOIN {$wpdb->postmeta} AS pm ON p.ID = pm.post_id 
                      WHERE p.post_type = 'shop_order' 
                      AND pm.meta_key = '_order_total' 
                      AND p.post_status IN ({$status_placeholders})";
    }

    if ( $start_date_gmt ) {
        $query_sql .= " AND {$date_column_name} >= %s";
        $query_args[] = $start_date_gmt;
    }
    if ( $end_date_gmt ) {
        $query_sql .= " AND {$date_column_name} <= %s";
        $query_args[] = $end_date_gmt;
    }

    $result = $wpdb->get_row($wpdb->prepare($query_sql, $query_args));

    if ( $result && $result->order_count > 0 ) {
        return (float) $result->total_revenue / (int) $result->order_count;
    }

    return 0.0;
}


/**
 * AJAX SARMALAYICI (WRAPPER) FONKSİYONLARI
 */
function brikpanel_date_ajax_order_value() {
    if (!isset($_POST['security']) || !wp_verify_nonce(sanitize_key($_POST['security']), 'brikpanel_nonce_action')) { wp_send_json_error(['message' => 'Invalid nonce.']); }
    
    $start_local = sanitize_text_field(wp_unslash($_POST['start_date'])) . ' 00:00:00';
    $end_local = sanitize_text_field(wp_unslash($_POST['end_date'])) . ' 23:59:59';
    
    $start_gmt = get_gmt_from_date($start_local);
    $end_gmt = get_gmt_from_date($end_local);
    
    $aov = brikpanel_get_average_order_value($start_gmt, $end_gmt);
    wp_send_json_success(['total' => wc_price($aov)]);
}

function brikpanel_ajax_today_order_value() {
    $start_local = wp_date('Y-m-d 00:00:00');
    $end_local = wp_date('Y-m-d 23:59:59');
    
    $start_gmt = get_gmt_from_date($start_local);
    $end_gmt = get_gmt_from_date($end_local);
    
    $aov = brikpanel_get_average_order_value($start_gmt, $end_gmt);
    wp_send_json_success(['total' => wc_price($aov)]);
}

function brikpanel_ajax_yesterday_order_value() {
    // DÜZELTME: Dün başlangıç ve bitiş saati netleştirildi.
    $yesterday_start = wp_date('Y-m-d 00:00:00', strtotime('-1 day', wp_date('U')));
    $yesterday_end   = wp_date('Y-m-d 23:59:59', strtotime('-1 day', wp_date('U')));

    $start_gmt = get_gmt_from_date($yesterday_start);
    $end_gmt   = get_gmt_from_date($yesterday_end);

    $aov = brikpanel_get_average_order_value($start_gmt, $end_gmt);
    wp_send_json_success(['total' => wc_price($aov)]);
}

function brikpanel_ajax_7days_order_value() {
    $start_local = wp_date('Y-m-d 00:00:00', strtotime('today - 7 days', wp_date('U')));
    $start_gmt = get_gmt_from_date($start_local);
    $aov = brikpanel_get_average_order_value($start_gmt, null);
    wp_send_json_success(['total' => wc_price($aov)]);
}

function brikpanel_ajax_30days_order_value() {
    $start_local = wp_date('Y-m-d 00:00:00', strtotime('today - 30 days', wp_date('U')));
    $start_gmt = get_gmt_from_date($start_local);
    $aov = brikpanel_get_average_order_value($start_gmt, null);
    wp_send_json_success(['total' => wc_price($aov)]);
}

function brikpanel_ajax_90days_order_value() {
    $start_local = wp_date('Y-m-d 00:00:00', strtotime('today - 90 days', wp_date('U')));
    $start_gmt = get_gmt_from_date($start_local);
    $aov = brikpanel_get_average_order_value($start_gmt, null);
    wp_send_json_success(['total' => wc_price($aov)]);
}

function brikpanel_ajax_365days_order_value() {
    $start_local = wp_date('Y-m-d 00:00:00', strtotime('today - 365 days', wp_date('U')));
    $start_gmt = get_gmt_from_date($start_local);
    $aov = brikpanel_get_average_order_value($start_gmt, null);
    wp_send_json_success(['total' => wc_price($aov)]);
}

// Hook'lar
add_action('wp_ajax_brikpanel_date_ajax_order_value', 'brikpanel_date_ajax_order_value');
add_action('wp_ajax_brikpanel_ajax_today_order_value', 'brikpanel_ajax_today_order_value');
add_action('wp_ajax_brikpanel_ajax_yesterday_order_value', 'brikpanel_ajax_yesterday_order_value');
add_action('wp_ajax_brikpanel_ajax_7days_order_value', 'brikpanel_ajax_7days_order_value');
add_action('wp_ajax_brikpanel_ajax_30days_order_value', 'brikpanel_ajax_30days_order_value');
add_action('wp_ajax_brikpanel_ajax_90days_order_value', 'brikpanel_ajax_90days_order_value');
add_action('wp_ajax_brikpanel_ajax_365days_order_value', 'brikpanel_ajax_365days_order_value');