<?php
if( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Dashboard'a metabox ekler.
 */
function brikpanel_custom_dashboard_metabox() {
    wp_add_dashboard_widget(
        'brikpanel_total_sales_metabox', 
        __('Total Sales', 'brikpanel'), 
        'brikpanel_total_sales_metabox_content'
    );
}
add_action('wp_dashboard_setup', 'brikpanel_custom_dashboard_metabox');

/**
 * Metabox içeriğini oluşturur.
 */
function brikpanel_total_sales_metabox_content() {
    ?>
    <div id="brikpanelRadioFilter" class="brikpanelRadioFilter">
        <label class="filter"><input type="radio" name="filter" value="today" checked> <span class="name"><?php esc_html_e('Today', 'brikpanel'); ?></span></label>
        <label class="filter"><input type="radio" name="filter" value="yesterday"> <span class="name"><?php esc_html_e('Yesterday', 'brikpanel'); ?></span></label>
        <label class="filter"><input type="radio" name="filter" value="7days"> <span class="name"><?php esc_html_e('Last 7 Days', 'brikpanel'); ?></span></label>
        <label class="filter"><input type="radio" name="filter" value="30days"> <span class="name"><?php esc_html_e('Last 30 Days', 'brikpanel'); ?></span></label>
        <label class="filter"><input type="radio" name="filter" value="90days"> <span class="name"><?php esc_html_e('Last 90 Days', 'brikpanel'); ?></span></label>
        <label class="filter"><input type="radio" name="filter" value="365days"> <span class="name"><?php esc_html_e('Last 365 Days', 'brikpanel'); ?></span></label>
        <label class="filter"><input type="radio" name="filter" value="custom"> <span class="name"><?php esc_html_e('Custom', 'brikpanel'); ?></span></label>
    </div>
    <p id="brikpanelAjaxValue" style="display: inline-block; font-size: "></p>
    <div class="container">
        <input type="text" id="brikpanelDateSelect" placeholder="<?php esc_html_e('Select Date', 'brikpanel'); ?>" style="display: none;">
        <button id="brikpanelSendButton" style="display: none;"><?php esc_html_e('Send', 'brikpanel'); ?></button>
    </div>
    <?php
}

/**
 * ANA YARDIMCI FONKSİYON
 * GÜNCELLENDİ: Sadece 'wc-processing' ve 'wc-completed' durumlarını toplar.
 */
function brikpanel_get_total_revenue( $start_date_gmt = null, $end_date_gmt = null ) {
    $cache_key = 'brikpanel_rev_' . md5( $start_date_gmt . $end_date_gmt );
    $cached    = get_transient( $cache_key );
    if ( false !== $cached ) {
        return (float) $cached;
    }

    global $wpdb;

    // Sadece bu durumları dahil et
    $include_statuses = array( 'wc-processing', 'wc-completed' );
    
    // SQL için yer tutucuları hazırla (%s, %s)
    $status_placeholders = implode( ', ', array_fill( 0, count( $include_statuses ), '%s' ) );
    
    // Sorgu argümanlarını başlat
    $query_args = $include_statuses;

    $date_column_name = '';

    if ( get_option( 'woocommerce_custom_orders_table_enabled' ) === 'yes' ) {
        // HPOS AKTİF (High Performance Order Storage)
        $table_name = $wpdb->prefix . 'wc_orders';
        $date_column_name = 'date_created_gmt';
        
        // 'IN' operatörü kullanılıyor
        $query_sql = "SELECT SUM(total_amount) FROM {$table_name} WHERE type = 'shop_order' AND status IN ({$status_placeholders})";
    } else {
        // HPOS AKTİF DEĞİL (Eski post tablosu)
        $table_name = $wpdb->posts;
        $date_column_name = 'p.post_date_gmt';
        
        // 'IN' operatörü kullanılıyor
        $query_sql = "SELECT SUM(pm.meta_value) FROM {$table_name} AS p 
                      LEFT JOIN {$wpdb->postmeta} AS pm ON p.ID = pm.post_id 
                      WHERE p.post_type = 'shop_order' 
                      AND pm.meta_key = '_order_total' 
                      AND p.post_status IN ({$status_placeholders})";
    }

    // Başlangıç tarihi filtresi
    if ( $start_date_gmt ) {
        $query_sql .= " AND {$date_column_name} >= %s";
        $query_args[] = $start_date_gmt;
    }
    // Bitiş tarihi filtresi
    if ( $end_date_gmt ) {
        $query_sql .= " AND {$date_column_name} <= %s";
        $query_args[] = $end_date_gmt;
    }

    $total_revenue = $wpdb->get_var($wpdb->prepare($query_sql, $query_args));
    $result = is_null($total_revenue) ? 0.0 : (float) $total_revenue;
    set_transient( $cache_key, $result, 60 );
    return $result;
}


/**
 * AJAX FONKSİYONLARI
 */
function brikpanel_ajax_send() {
    if (!isset($_POST['security']) || !wp_verify_nonce(sanitize_key($_POST['security']), 'brikpanel_nonce_action')) { wp_send_json_error(['message' => 'Invalid nonce.']); }
    
    $start_local = sanitize_text_field(wp_unslash($_POST['start_date'])) . ' 00:00:00';
    $end_local = sanitize_text_field(wp_unslash($_POST['end_date'])) . ' 23:59:59';
    
    $start_gmt = get_gmt_from_date($start_local);
    $end_gmt = get_gmt_from_date($end_local);
    
    $total = brikpanel_get_total_revenue($start_gmt, $end_gmt);
    wp_send_json_success(['total' => wc_price($total)]);
}

function brikpanel_ajax_today() {
    $start_local = wp_date('Y-m-d 00:00:00');
    $end_local = wp_date('Y-m-d 23:59:59');
    
    $start_gmt = get_gmt_from_date($start_local);
    $end_gmt = get_gmt_from_date($end_local);
    
    $total = brikpanel_get_total_revenue($start_gmt, $end_gmt);
    wp_send_json_success(['total' => wc_price($total)]);
}

function brikpanel_ajax_yesterday() {
    // DÜZELTME: Dünün başlangıç ve bitiş saati netleştirildi.
    $yesterday_start = wp_date('Y-m-d 00:00:00', strtotime('-1 day', wp_date('U')));
    $yesterday_end   = wp_date('Y-m-d 23:59:59', strtotime('-1 day', wp_date('U')));
    
    $start_gmt = get_gmt_from_date($yesterday_start);
    $end_gmt   = get_gmt_from_date($yesterday_end);
    
    $total = brikpanel_get_total_revenue($start_gmt, $end_gmt);
    wp_send_json_success(['total' => wc_price($total)]);
}

function brikpanel_ajax_7days() {
    $start_local = wp_date('Y-m-d 00:00:00', strtotime('today - 7 days', wp_date('U')));
    $start_gmt = get_gmt_from_date($start_local);
    // Bitiş tarihi null, yani şu ana kadar olanları kapsar.
    $total = brikpanel_get_total_revenue($start_gmt, null);
    wp_send_json_success(['total' => wc_price($total)]);
}

function brikpanel_ajax_30days() {
    $start_local = wp_date('Y-m-d 00:00:00', strtotime('today - 30 days', wp_date('U')));
    $start_gmt = get_gmt_from_date($start_local);
    $total = brikpanel_get_total_revenue($start_gmt, null);
    wp_send_json_success(['total' => wc_price($total)]);
}

function brikpanel_ajax_90days() {
    $start_local = wp_date('Y-m-d 00:00:00', strtotime('today - 90 days', wp_date('U')));
    $start_gmt = get_gmt_from_date($start_local);
    $total = brikpanel_get_total_revenue($start_gmt, null);
    wp_send_json_success(['total' => wc_price($total)]);
}

function brikpanel_ajax_365days() {
    $start_local = wp_date('Y-m-d 00:00:00', strtotime('today - 365 days', wp_date('U')));
    $start_gmt = get_gmt_from_date($start_local);
    $total = brikpanel_get_total_revenue($start_gmt, null);
    wp_send_json_success(['total' => wc_price($total)]);
}

// Hook'lar
add_action('wp_ajax_brikpanel_ajax_send', 'brikpanel_ajax_send');
add_action('wp_ajax_brikpanel_ajax_today', 'brikpanel_ajax_today');
add_action('wp_ajax_brikpanel_ajax_yesterday', 'brikpanel_ajax_yesterday');
add_action('wp_ajax_brikpanel_ajax_7days', 'brikpanel_ajax_7days');
add_action('wp_ajax_brikpanel_ajax_30days', 'brikpanel_ajax_30days');
add_action('wp_ajax_brikpanel_ajax_90days', 'brikpanel_ajax_90days');
add_action('wp_ajax_brikpanel_ajax_365days', 'brikpanel_ajax_365days');