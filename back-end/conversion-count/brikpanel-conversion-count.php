<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Veritabanındaki ilk kayıt tarihini alır.
 */
function brikpanel_first_date() {
    global $wpdb;
    $first_date = $wpdb->get_var("SELECT MIN(date_column) FROM {$wpdb->prefix}brikpanel_visitors");
    return $first_date;
}

/**
 * Dashboard'a metabox ekler. (Bu kısım aynı kalıyor)
 */
function brikpanel_custom_dashboard_metabox_visitor_count() {
    $first_date = brikpanel_first_date();
    wp_add_dashboard_widget(
        'brikpanel_metabox_visitor_count',
        __('Conversion Journey | Started: ', 'brikpanel') . $first_date,
        'brikpanel_conversion_count_callback'
    );
}
add_action('wp_dashboard_setup', 'brikpanel_custom_dashboard_metabox_visitor_count');

/**
 * Metabox içeriğini oluşturur. (Bu kısım aynı kalıyor)
 */
function brikpanel_conversion_count_callback() {
    ?>
    <div id="brikpanelConversionCountFilter" class="brikpanelConversionCountFilter">
        <label class="filterConversionCount"><input type="radio" name="filterConversionCount" value="today" checked> <span class="name"><?php esc_html_e('Today', 'brikpanel'); ?></span></label>
        <label class="filterConversionCount"><input type="radio" name="filterConversionCount" value="yesterday"> <span class="name"><?php esc_html_e('Yesterday', 'brikpanel'); ?></span></label>
        <label class="filterConversionCount"><input type="radio" name="filterConversionCount" value="7days"> <span class="name"><?php esc_html_e('Last 7 Days', 'brikpanel'); ?></span></label>
        <label class="filterConversionCount"><input type="radio" name="filterConversionCount" value="30days"> <span class="name"><?php esc_html_e('Last 30 Days', 'brikpanel'); ?></span></label>
        <label class="filterConversionCount"><input type="radio" name="filterConversionCount" value="90days"> <span class="name"><?php esc_html_e('Last 90 Days', 'brikpanel'); ?></span></label>
        <label class="filterConversionCount"><input type="radio" name="filterConversionCount" value="365days"> <span class="name"><?php esc_html_e('Last 365 Days', 'brikpanel'); ?></span></label>
        <label class="filterConversionCount"><input type="radio" name="filterConversionCount" value="custom"> <span class="name"><?php esc_html_e('Custom', 'brikpanel'); ?></span></label>
    </div>
    <canvas id="brikpanelConversionChart" style="margin-top: 20px;"></canvas>
    <p id="brikpanelAjaxValueConversionRate" style="display: inline-block;"></p>
    <div class="container">
        <input type="text" id="brikpanelDateSelectConversionCount" placeholder="<?php esc_html_e('Select Date', 'brikpanel'); ?>" style="display: none;">
        <button id="brikpanelSendButtonVisitorCount" style="display: none;"><?php esc_html_e('Send', 'brikpanel'); ?></button>
    </div>
    <?php
}

/**
 * Ziyaretçi sayısını veritabanına kaydeden AJAX fonksiyonu.
 */
function brikpanel_visitor_view() {
    global $wpdb;
    $table = $wpdb->prefix . 'brikpanel_visitors';
    
    // --- DÜZELTME: gmdate() yerine wp_date() kullanıyoruz ---
    // Bu, sitenin saat dilimine göre doğru günü kaydeder.
    $today = wp_date('Y-m-d');

    $count = $wpdb->get_var($wpdb->prepare(
        "SELECT visitor_count FROM {$table} WHERE date_column = %s",
        $today
    ));

    if ($count !== null) {
        $wpdb->update($table, ['visitor_count' => $count + 1], ['date_column' => $today], ['%d'], ['%s']);
    } else {
        $wpdb->insert($table, ['date_column' => $today, 'visitor_count' => 1], ['%s', '%d']);
    }

    wp_send_json_success();
}
add_action('wp_ajax_nopriv_brikpanel_visitor_view', 'brikpanel_visitor_view');
add_action('wp_ajax_brikpanel_visitor_view', 'brikpanel_visitor_view');

/**
 * Ziyaretçiyi saymak için JS kodunu siteye ekler.
 */
function brikpanel_visitor_view_script() {
    if (is_admin() || wp_doing_ajax()) return;

    // --- DÜZELTME: gmdate() yerine wp_date() kullanıyoruz ---
    // Bu, localStorage anahtarının sitenin saat dilimine göre doğru gün için üretilmesini sağlar.
    $key = 'brikpanel_visitor_viewed_' . wp_date('Y-m-d');
    $ajax = esc_url(admin_url('admin-ajax.php'));
    ?>
    <script>
    (function() {
        const KEY = '<?php echo esc_js($key); ?>';
        if (localStorage.getItem(KEY)) return;
        const fd = new FormData();
        fd.append('action', 'brikpanel_visitor_view');
        fetch('<?php echo esc_url_raw($ajax); ?>', {
            method: 'POST',
            credentials: 'same-origin',
            body: fd
        }).then(function(res) {
            if (res.ok) {
                localStorage.setItem(KEY, '1');
            }
        });
    })();
    </script>
    <?php
}
add_action('wp_footer', 'brikpanel_visitor_view_script', 20);

/**
 * ANA YARDIMCI FONKSİYON
 * Belirtilen tarih aralığındaki toplam ziyaretçi sayısını hesaplar.
 *
 * @param string|null $start_date Başlangıç tarihi (Y-m-d formatında).
 * @param string|null $end_date Bitiş tarihi (Y-m-d formatında).
 * @return int Toplam ziyaretçi sayısı.
 */
function brikpanel_get_visitor_count($start_date = null, $end_date = null) {
    $cache_key = 'brikpanel_vc_' . md5( $start_date . $end_date );
    $cached    = get_transient( $cache_key );
    if ( false !== $cached ) {
        return (int) $cached;
    }

    global $wpdb;
    $table_name = $wpdb->prefix . "brikpanel_visitors";

    if ($start_date && $end_date) {
        $total_visitors = $wpdb->get_var($wpdb->prepare(
            "SELECT SUM(visitor_count) FROM {$table_name} WHERE date_column BETWEEN %s AND %s",
            $start_date,
            $end_date
        ));
    } elseif ($start_date) {
        $total_visitors = $wpdb->get_var($wpdb->prepare(
            "SELECT SUM(visitor_count) FROM {$table_name} WHERE date_column = %s",
            $start_date
        ));
    } else {
        $total_visitors = $wpdb->get_var("SELECT SUM(visitor_count) FROM {$table_name}");
    }

    $result = is_null($total_visitors) ? 0 : (int) $total_visitors;
    set_transient( $cache_key, $result, 60 );
    return $result;
}

/**
 * AJAX SARMALAYICI (WRAPPER) FONKSİYONLARI
 * JS'in beklediği aksiyonları korur ve ana yardımcı fonksiyonu çağırır.
 */

function brikpanel_date_ajax_visitor_count() {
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

    $total = brikpanel_get_visitor_count($start_date, $end_date);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_today_ajax_visitor_count() {
    // Bugünün başlangıç ve bitişini yerel saat diliminde al
    $today = wp_date('Y-m-d');
    $total = brikpanel_get_visitor_count($today, null);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_yesterday_visitor_count() {

    $yesterday = wp_date('Y-m-d', strtotime('-1 day', wp_date('U'))); // wp_date('U') Unix zaman damgası döndürür.
    $total = brikpanel_get_visitor_count($yesterday, null);
    wp_send_json_success(['total' => $total]);

}

function brikpanel_ajax_last_7_days_visitor_count() {
    // Son 7 günün başlangıcını (bugünden 7 gün önce) ve bitişini (bugün) yerel saat diliminde al
    $start_date_local = wp_date('Y-m-d 00:00:00', strtotime('today - 7 days', wp_date('U')));
    $end_date_local = wp_date('Y-m-d 23:59:59', wp_date('U')); // Bugünün sonu

    // GMT'ye dönüştür
    $start_date = get_gmt_from_date($start_date_local);
    $end_date = get_gmt_from_date($end_date_local);

    $total = brikpanel_get_visitor_count($start_date, $end_date);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_last_30_days_visitor_count() {
    // Son 30 günün başlangıcını (bugünden 30 gün önce) ve bitişini (bugün) yerel saat diliminde al
    $start_date_local = wp_date('Y-m-d 00:00:00', strtotime('today - 30 days', wp_date('U')));
    $end_date_local = wp_date('Y-m-d 23:59:59', wp_date('U')); // Bugünün sonu

    // GMT'ye dönüştür
    $start_date = get_gmt_from_date($start_date_local);
    $end_date = get_gmt_from_date($end_date_local);

    $total = brikpanel_get_visitor_count($start_date, $end_date);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_last_90_days_visitor_count() {
    // Son 90 günün başlangıcını (bugünden 90 gün önce) ve bitişini (bugün) yerel saat diliminde al
    $start_date_local = wp_date('Y-m-d 00:00:00', strtotime('today - 90 days', wp_date('U')));
    $end_date_local = wp_date('Y-m-d 23:59:59', wp_date('U')); // Bugünün sonu

    // GMT'ye dönüştür
    $start_date = get_gmt_from_date($start_date_local);
    $end_date = get_gmt_from_date($end_date_local);

    $total = brikpanel_get_visitor_count($start_date, $end_date);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_last_365_days_visitor_count() {
    // Son 365 günün başlangıcını (bugünden 365 gün önce) ve bitişini (bugün) yerel saat diliminde al
    $start_date_local = wp_date('Y-m-d 00:00:00', strtotime('today - 365 days', wp_date('U')));
    $end_date_local = wp_date('Y-m-d 23:59:59', wp_date('U')); // Bugünün sonu

    // GMT'ye dönüştür
    $start_date = get_gmt_from_date($start_date_local);
    $end_date = get_gmt_from_date($end_date_local);

    $total = brikpanel_get_visitor_count($start_date, $end_date);
    wp_send_json_success(['total' => $total]);
}

// Orijinal action hook'ları korunuyor
add_action('wp_ajax_brikpanel_date_ajax_visitor_count', 'brikpanel_date_ajax_visitor_count');
add_action('wp_ajax_brikpanel_today_ajax_visitor_count', 'brikpanel_today_ajax_visitor_count');
add_action('wp_ajax_brikpanel_ajax_yesterday_visitor_count', 'brikpanel_ajax_yesterday_visitor_count');
add_action('wp_ajax_brikpanel_ajax_last_7_days_visitor_count', 'brikpanel_ajax_last_7_days_visitor_count');
add_action('wp_ajax_brikpanel_ajax_last_30_days_visitor_count', 'brikpanel_ajax_last_30_days_visitor_count');
add_action('wp_ajax_brikpanel_ajax_last_90_days_visitor_count', 'brikpanel_ajax_last_90_days_visitor_count');
add_action('wp_ajax_brikpanel_ajax_last_365_days_visitor_count', 'brikpanel_ajax_last_365_days_visitor_count');