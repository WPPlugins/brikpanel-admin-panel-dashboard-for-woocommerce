<?php
if( ! defined( 'ABSPATH' ) ) exit;

// Ürün sayfası ziyaretini veritabanına kaydeden AJAX fonksiyonu
function brikpanel_product_view() {
    // Nonce kontrolü
    if ( ! isset($_POST['security']) || ! wp_verify_nonce( sanitize_key( $_POST['security'] ), 'brikpanel_nonce_action' ) ) {
        wp_send_json_error(['message' => 'Invalid nonce.']);
    }

    if ( empty( $_POST['is_product'] ) || $_POST['is_product'] !== '1' ) {
        wp_send_json_error();
    }

    global $wpdb;
    $table = $wpdb->prefix . 'brikpanel_visitors';
    
    // --- DÜZELTME: gmdate() yerine wp_date() kullanıyoruz ---
    // Bu, sitenin saat dilimine göre doğru günü kaydeder.
    $today = wp_date( 'Y-m-d' );

    // Mevcut sayıyı al
    $count = $wpdb->get_var(
        $wpdb->prepare( "SELECT product_count FROM {$table} WHERE date_column = %s", $today )
    );

    if ( $count !== null ) {
        // Gün için kayıt varsa, sayacı 1 artır
        $wpdb->update(
            $table,
            [ 'product_count' => $count + 1 ],
            [ 'date_column'   => $today ],
            [ '%d' ],
            [ '%s' ]
        );
    } else {
        // Gün için kayıt yoksa, yeni bir satır ekle
        $wpdb->insert(
            $table,
            [ 'date_column' => $today, 'product_count' => 1 ],
            [ '%s', '%d' ]
        );
    }

    wp_send_json_success();
}
add_action( 'wp_ajax_nopriv_brikpanel_product_view', 'brikpanel_product_view' );
add_action( 'wp_ajax_brikpanel_product_view', 'brikpanel_product_view' );


// Ürün sayfasına JS kodunu ekleyen fonksiyon
function brikpanel_product_view_script() {
    if ( ! is_singular( 'product' ) ) {
        return;
    }

    // --- DÜZELTME: gmdate() yerine wp_date() kullanıyoruz ---
    // Bu, localStorage anahtarının sitenin saat dilimine göre doğru gün için üretilmesini sağlar.
    $key   = 'brikpanel_product_viewed_' . wp_date( 'Y-m-d' );
    $ajax  = esc_url( admin_url( 'admin-ajax.php' ) );
    $nonce = wp_create_nonce('brikpanel_nonce_action');

    ?>
    <script>
    (function() {
        const KEY = '<?php echo esc_js($key); ?>';
        if (localStorage.getItem(KEY)) return;

        const fd = new FormData();
        fd.append('action', 'brikpanel_product_view');
        fd.append('is_product', '1');
        fd.append('security', '<?php echo esc_js($nonce); ?>');

        fetch('<?php echo esc_url_raw($ajax); ?>', {
            method: 'POST',
            credentials: 'same-origin',
            body: fd
        }).then(() => {
            localStorage.setItem(KEY, '1');
        });
    })();
    </script>
    <?php
}
add_action( 'wp_footer', 'brikpanel_product_view_script', 20 );


/**
 * ANA YARDIMCI FONKSİYON
 * Belirtilen tarih aralığındaki toplam ürün görüntülenme sayısını hesaplar.
 *
 * @param string|null $start_date Başlangıç tarihi (Y-m-d formatında).
 * @param string|null $end_date Bitiş tarihi (Y-m-d formatında).
 * @return int Toplam ürün görüntülenme sayısı.
 */
function brikpanel_get_product_view_count( $start_date = null, $end_date = null ) {
    global $wpdb;
    $table_name = $wpdb->prefix . "brikpanel_visitors";
    
    // SQL sorgusunu ve argümanları dinamik olarak oluşturalım
    $query = "SELECT SUM(product_count) FROM {$table_name} WHERE 1=1";
    $query_args = array();

    if ( $start_date && $end_date ) {
        $query .= " AND date_column BETWEEN %s AND %s";
        $query_args[] = $start_date;
        $query_args[] = $end_date;
    } elseif ( $start_date ) {
        $query .= " AND date_column = %s";
        $query_args[] = $start_date;
    }

    // Eğer argüman varsa, sorguyu hazırla
    if ( ! empty( $query_args ) ) {
        $total_views = $wpdb->get_var( $wpdb->prepare( $query, $query_args ) );
    } else {
        // Eğer tarih aralığı yoksa (tüm zamanlar), basit sorgu çalıştır
        $total_views = $wpdb->get_var( $query );
    }

    return is_null($total_views) ? 0 : (int) $total_views;
}


/**
 * AJAX SARMALAYICI (WRAPPER) FONKSİYONLARI
 * JS'in beklediği aksiyonları korur ve ana yardımcı fonksiyonu çağırır.
 */

function brikpanel_date_ajax_product_count() {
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

    $total = brikpanel_get_product_view_count($start_date, $end_date);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_today_ajax_product_count() {
    $today = wp_date('Y-m-d');
    $total = brikpanel_get_product_view_count($today, null);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_yesterday_product_count() {

    $yesterday = wp_date('Y-m-d', strtotime('-1 day', wp_date('U'))); // wp_date('U') Unix zaman damgası döndürür.
    $total = brikpanel_get_product_view_count($yesterday, null);
    wp_send_json_success(['total' => $total]);

}

function brikpanel_ajax_last_7_days_product_count() {
    // Son 7 günün başlangıcını (bugünden 7 gün önce) ve bitişini (bugün) yerel saat diliminde al
    $start_date_local = wp_date('Y-m-d 00:00:00', strtotime('today - 7 days', wp_date('U')));
    $end_date_local = wp_date('Y-m-d 23:59:59', wp_date('U')); // Bugünün sonu

    // GMT'ye dönüştür
    $start_date = get_gmt_from_date($start_date_local);
    $end_date = get_gmt_from_date($end_date_local);

    $total = brikpanel_get_product_view_count($start_date, $end_date);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_last_30_days_product_count() {
    // Son 30 günün başlangıcını (bugünden 30 gün önce) ve bitişini (bugün) yerel saat diliminde al
    $start_date_local = wp_date('Y-m-d 00:00:00', strtotime('today - 30 days', wp_date('U')));
    $end_date_local = wp_date('Y-m-d 23:59:59', wp_date('U')); // Bugünün sonu

    // GMT'ye dönüştür
    $start_date = get_gmt_from_date($start_date_local);
    $end_date = get_gmt_from_date($end_date_local);

    $total = brikpanel_get_product_view_count($start_date, $end_date);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_last_90_days_product_count() {
    // Son 90 günün başlangıcını (bugünden 90 gün önce) ve bitişini (bugün) yerel saat diliminde al
    $start_date_local = wp_date('Y-m-d 00:00:00', strtotime('today - 90 days', wp_date('U')));
    $end_date_local = wp_date('Y-m-d 23:59:59', wp_date('U')); // Bugünün sonu

    // GMT'ye dönüştür
    $start_date = get_gmt_from_date($start_date_local);
    $end_date = get_gmt_from_date($end_date_local);

    $total = brikpanel_get_product_view_count($start_date, $end_date);
    wp_send_json_success(['total' => $total]);
}

function brikpanel_ajax_last_365_days_product_count() {
    // Son 365 günün başlangıcını (bugünden 365 gün önce) ve bitişini (bugün) yerel saat diliminde al
    $start_date_local = wp_date('Y-m-d 00:00:00', strtotime('today - 365 days', wp_date('U')));
    $end_date_local = wp_date('Y-m-d 23:59:59', wp_date('U')); // Bugünün sonu

    // GMT'ye dönüştür
    $start_date = get_gmt_from_date($start_date_local);
    $end_date = get_gmt_from_date($end_date_local);

    $total = brikpanel_get_product_view_count($start_date, $end_date);
    wp_send_json_success(['total' => $total]);
}

// Orijinal action hook'ları korunuyor
add_action('wp_ajax_brikpanel_date_ajax_product_count', 'brikpanel_date_ajax_product_count');
add_action('wp_ajax_brikpanel_today_ajax_product_count', 'brikpanel_today_ajax_product_count');
add_action('wp_ajax_brikpanel_ajax_yesterday_product_count', 'brikpanel_ajax_yesterday_product_count');
add_action('wp_ajax_brikpanel_ajax_last_7_days_product_count', 'brikpanel_ajax_last_7_days_product_count');
add_action('wp_ajax_brikpanel_ajax_last_30_days_product_count', 'brikpanel_ajax_last_30_days_product_count');
add_action('wp_ajax_brikpanel_ajax_last_90_days_product_count', 'brikpanel_ajax_last_90_days_product_count');
add_action('wp_ajax_brikpanel_ajax_last_365_days_product_count', 'brikpanel_ajax_last_365_days_product_count');