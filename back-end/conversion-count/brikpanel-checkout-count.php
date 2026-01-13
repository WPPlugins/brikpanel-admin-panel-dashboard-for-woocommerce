<?php
if( ! defined( 'ABSPATH' ) ) exit;

/**
 * Ödeme sayfası ziyaretlerini sayar ve veritabanına kaydeder.
 */
function brikpanel_checkout_counter() {
    // Sadece sitenin ön yüzünde ve ana ödeme sayfasında çalışır.
    if ( is_admin() || wp_doing_ajax() || ! is_checkout() || is_wc_endpoint_url() ) {
        return;
    }
    
    // Cookie varsa, bu kullanıcı bugün zaten sayılmış demektir.
    if ( isset( $_COOKIE['brikpanel_checkout_count_cookie'] ) ) {
        return;
    }
    
    global $wpdb;
    $table_name = $wpdb->prefix . "brikpanel_visitors";
    
    // --- DÜZELTME: gmdate() yerine wp_date() kullanıyoruz ---
    // Bu, sitenin saat dilimine göre doğru günü kaydeder.
    $current_date = wp_date('Y-m-d');

    $checkout_count = $wpdb->get_var(
        $wpdb->prepare("SELECT checkout_count FROM {$table_name} WHERE date_column = %s", $current_date)
    );

    if ($checkout_count !== NULL) {
        $wpdb->update($table_name, ['checkout_count' => $checkout_count + 1], ['date_column' => $current_date], ['%d'], ['%s']);
    } else {
        $wpdb->insert($table_name, ['date_column' => $current_date, 'checkout_count' => 1], ['%s', '%d']);
    }

    // --- DÜZELTME: Cookie'yi gün sonuna kadar geçerli yapıyoruz ---
    // Bu, saat dilimi ne olursa olsun, cookie'nin tam olarak gece yarısı dolmasını sağlar.
    $seconds_until_midnight = strtotime('tomorrow', current_time('timestamp')) - current_time('timestamp');
    setcookie('brikpanel_checkout_count_cookie', '1', time() + $seconds_until_midnight, COOKIEPATH, COOKIE_DOMAIN);
}
add_action('template_redirect', 'brikpanel_checkout_counter');


/**
 * ANA YARDIMCI FONKSİYON
 * Belirtilen tarih aralığındaki toplam ödeme sayfası ziyaretini hesaplar.
 *
 * @param string|null $start_date Başlangıç tarihi (Y-m-d formatında).
 * @param string|null $end_date Bitiş tarihi (Y-m-d formatında).
 * @return int Toplam ziyaretçi sayısı.
 */
function brikpanel_get_checkout_count($start_date = null, $end_date = null) {
    global $wpdb;
    $table_name = $wpdb->prefix . "brikpanel_visitors";
    
    $query = "SELECT SUM(checkout_count) FROM {$table_name} WHERE 1=1";
    $query_args = array();

    if ($start_date && $end_date) {
        $query .= " AND date_column BETWEEN %s AND %s";
        $query_args[] = $start_date;
        $query_args[] = $end_date;
    } elseif ($start_date) {
        $query .= " AND date_column = %s";
        $query_args[] = $start_date;
    }

    if (!empty($query_args)) {
        $total_visitors = $wpdb->get_var($wpdb->prepare($query, $query_args));
    } else {
        $total_visitors = $wpdb->get_var($query);
    }

    return is_null($total_visitors) ? 0 : (int) $total_visitors;
}


/**
 * AJAX SARMALAYICI (WRAPPER) FONKSİYONLARI
 * JS'in beklediği aksiyonları korur ve ana yardımcı fonksiyonu çağırır.
 */

function brikpanel_date_ajax_checkout_count() {
    if (!isset($_POST['security']) || !wp_verify_nonce(sanitize_key($_POST['security']), 'brikpanel_nonce_action')) {
        wp_send_json_error(['message' => 'Invalid nonce.']);
    }

    // Gelen tarihleri yerel saat diliminde al
    $start_date_local_str = sanitize_text_field(wp_unslash($_POST['start_date']));
    $end_date_local_str = sanitize_text_field(wp_unslash($_POST['end_date']));

    // Başlangıç tarihini yerel saat dilimine göre günün başlangıcı yap
    $start_date_local = $start_date_local_str . ' 00:00:00';
    // Bitiş tarihini yerel saat dilimine göre günün sonu yap
    $end_date_local = $end_date_local_str . ' 23:59:59';

    // GMT'ye dönüştür
    $start_date = get_gmt_from_date($start_date_local);
    $end_date = get_gmt_from_date($end_date_local);

    $total = brikpanel_get_checkout_count($start_date, $end_date);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_today_ajax_checkout_count() {
    // Bugünün başlangıç ve bitişini yerel saat diliminde al
    $today = wp_date('Y-m-d');
    $total = brikpanel_get_checkout_count($today, null);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_yesterday_checkout_count() {

    $yesterday = wp_date('Y-m-d', strtotime('-1 day', wp_date('U'))); // wp_date('U') Unix zaman damgası döndürür.
    $total = brikpanel_get_checkout_count($yesterday, null);
    wp_send_json_success(['total' => $total]);

}

function brikpanel_ajax_last_7_days_checkout_count() {
    // Son 7 günün başlangıcını (bugünden 7 gün önce) ve bitişini (bugün) yerel saat diliminde al
    $start_date_local = wp_date('Y-m-d 00:00:00', strtotime('today - 7 days', wp_date('U')));
    $end_date_local = wp_date('Y-m-d 23:59:59', wp_date('U')); // Bugünün sonu

    // GMT'ye dönüştür
    $start_date = get_gmt_from_date($start_date_local);
    $end_date = get_gmt_from_date($end_date_local);

    $total = brikpanel_get_checkout_count($start_date, $end_date);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_last_30_days_checkout_count() {
    // Son 30 günün başlangıcını (bugünden 30 gün önce) ve bitişini (bugün) yerel saat diliminde al
    $start_date_local = wp_date('Y-m-d 00:00:00', strtotime('today - 30 days', wp_date('U')));
    $end_date_local = wp_date('Y-m-d 23:59:59', wp_date('U')); // Bugünün sonu

    // GMT'ye dönüştür
    $start_date = get_gmt_from_date($start_date_local);
    $end_date = get_gmt_from_date($end_date_local);

    $total = brikpanel_get_checkout_count($start_date, $end_date);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_last_90_days_checkout_count() {
    // Son 90 günün başlangıcını (bugünden 90 gün önce) ve bitişini (bugün) yerel saat diliminde al
    $start_date_local = wp_date('Y-m-d 00:00:00', strtotime('today - 90 days', wp_date('U')));
    $end_date_local = wp_date('Y-m-d 23:59:59', wp_date('U')); // Bugünün sonu

    // GMT'ye dönüştür
    $start_date = get_gmt_from_date($start_date_local);
    $end_date = get_gmt_from_date($end_date_local);

    $total = brikpanel_get_checkout_count($start_date, $end_date);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_last_365_days_checkout_count() {
    // Son 365 günün başlangıcını (bugünden 365 gün önce) ve bitişini (bugün) yerel saat diliminde al
    $start_date_local = wp_date('Y-m-d 00:00:00', strtotime('today - 365 days', wp_date('U')));
    $end_date_local = wp_date('Y-m-d 23:59:59', wp_date('U')); // Bugünün sonu

    // GMT'ye dönüştür
    $start_date = get_gmt_from_date($start_date_local);
    $end_date = get_gmt_from_date($end_date_local);

    $total = brikpanel_get_checkout_count($start_date, $end_date);
    wp_send_json_success(['total' => $total]);
}

// Orijinal action hook'ları korunuyor
add_action('wp_ajax_brikpanel_date_ajax_checkout_count', 'brikpanel_date_ajax_checkout_count');
add_action('wp_ajax_brikpanel_today_ajax_checkout_count', 'brikpanel_today_ajax_checkout_count');
add_action('wp_ajax_brikpanel_ajax_yesterday_checkout_count', 'brikpanel_ajax_yesterday_checkout_count');
add_action('wp_ajax_brikpanel_ajax_last_7_days_checkout_count', 'brikpanel_ajax_last_7_days_checkout_count');
add_action('wp_ajax_brikpanel_ajax_last_30_days_checkout_count', 'brikpanel_ajax_last_30_days_checkout_count');
add_action('wp_ajax_brikpanel_ajax_last_90_days_checkout_count', 'brikpanel_ajax_last_90_days_checkout_count');
add_action('wp_ajax_brikpanel_ajax_last_365_days_checkout_count', 'brikpanel_ajax_last_365_days_checkout_count');