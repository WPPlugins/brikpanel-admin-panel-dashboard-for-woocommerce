<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Bir ürün sepete eklendiğinde sayacı günceller.
 * Not: Veriler Yerel Zaman (Local Time) olarak kaydediliyor.
 */
function brikpanel_track_cart_addition($cart_item_key, $product_id) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'brikpanel_cart_tracking';

    // Bugünün tarihi (Yerel Zaman)
    $current_date = wp_date('Y-m-d');
    
    // O gün için bu ürün daha önce eklenmiş mi?
    // Performans için DATE() fonksiyonu yerine LIKE veya aralık kullanılabilir ama 
    // günlük kontrol için bu yapı kabul edilebilir.
    $existing_entry_id = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$table_name} WHERE product_id = %d AND date_column LIKE %s",
        $product_id,
        $current_date . '%' // '2023-10-25%' şeklinde arama yapar
    ));

    if ($existing_entry_id) {
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table_name} SET cart_count = cart_count + 1 WHERE id = %d",
            $existing_entry_id
        ));
    } else {
        $wpdb->insert(
            $table_name,
            [
                'product_id'  => $product_id,
                'cart_count'  => 1,
                'date_column' => current_time('mysql') // Yerel zaman kaydı
            ],
            ['%d', '%d', '%s']
        );
    }
}
add_action('woocommerce_add_to_cart', 'brikpanel_track_cart_addition', 10, 2);


/**
 * Dashboard'a metabox ekler.
 */
function brikpanel_custom_dashboard_metabox_most_add_to_cart() {
    wp_add_dashboard_widget(
        'brikpanel_metabox_most_add_to_cart',
        __('Most Add To Cart Products', 'brikpanel'),
        'brikpanel_most_add_to_cart_callback'
    );
}
add_action('wp_dashboard_setup', 'brikpanel_custom_dashboard_metabox_most_add_to_cart');


/**
 * Metabox içeriğini oluşturur.
 */
function brikpanel_most_add_to_cart_callback() {
    ?>
    <div id="brikpanelMostAddtocartFilter" class="brikpanelMostAddtocartFilter">
        <label class="filterMostAddtocart"><input type="radio" name="filterMostAddtocart" value="today" checked> <span class="name"><?php esc_html_e('Today', 'brikpanel'); ?></span></label>
        <label class="filterMostAddtocart"><input type="radio" name="filterMostAddtocart" value="yesterday"> <span class="name"><?php esc_html_e('Yesterday', 'brikpanel'); ?></span></label>
        <label class="filterMostAddtocart"><input type="radio" name="filterMostAddtocart" value="7days"> <span class="name"><?php esc_html_e('Last 7 Days', 'brikpanel'); ?></span></label>
        <label class="filterMostAddtocart"><input type="radio" name="filterMostAddtocart" value="30days"> <span class="name"><?php esc_html_e('Last 30 Days', 'brikpanel'); ?></span></label>
        <label class="filterMostAddtocart"><input type="radio" name="filterMostAddtocart" value="90days"> <span class="name"><?php esc_html_e('Last 90 Days', 'brikpanel'); ?></span></label>
        <label class="filterMostAddtocart"><input type="radio" name="filterMostAddtocart" value="365days"> <span class="name"><?php esc_html_e('Last 365 Days', 'brikpanel'); ?></span></label>
        <label class="filterMostAddtocart"><input type="radio" name="filterMostAddtocart" value="custom"> <span class="name"><?php esc_html_e('Custom', 'brikpanel'); ?></span></label>
    </div>
    <div style="position: relative; height: 250px; width: 100%;">
        <canvas id="brikpanelMostAddtocartChart"></canvas>
    </div>
    <div class="container">
        <input type="text" id="brikpanelDateSelectMostAddtocart" placeholder="<?php esc_html_e('Select Date', 'brikpanel'); ?>" style="display: none;">
        <button id="brikpanelSendButtonMostAddtocart" style="display: none;"><?php esc_html_e('Send', 'brikpanel'); ?></button>
    </div>
    <br><br>
    <?php
}


/**
 * En çok sepete eklenen ürünleri getiren AJAX fonksiyonu.
 */
function brikpanel_ajax_most_add_to_cart() {
    if (!isset($_POST['security']) || !wp_verify_nonce(sanitize_key($_POST['security']), 'brikpanel_nonce_action')) {
        wp_send_json_error(['message' => 'Invalid nonce.']);
    }

    $filter = isset($_POST['filter']) ? sanitize_key($_POST['filter']) : 'today';
    $start_date_sql = '';
    $end_date_sql = '';

    // DÜZELTME: Yerel zaman dilimine (wp_date) göre hesaplamalar
    switch ($filter) {
        case 'today':
            $start_date_sql = wp_date('Y-m-d 00:00:00');
            $end_date_sql   = wp_date('Y-m-d 23:59:59');
            break;

        case 'yesterday':
            // DÜZELTME: Dün 00:00 - 23:59 aralığı
            $start_date_sql = wp_date('Y-m-d 00:00:00', strtotime('-1 day', wp_date('U')));
            $end_date_sql   = wp_date('Y-m-d 23:59:59', strtotime('-1 day', wp_date('U')));
            break;

        case '7days':
        case '30days':
        case '90days':
        case '365days':
            $days = (int) filter_var($filter, FILTER_SANITIZE_NUMBER_INT);
            // N gün öncesinin başından şu ana kadar
            $start_date_sql = wp_date('Y-m-d 00:00:00', strtotime("today -{$days} days", wp_date('U')));
            $end_date_sql   = wp_date('Y-m-d H:i:s'); 
            break;

        case 'custom':
            if (!isset($_POST['start_date']) || !isset($_POST['end_date'])) {
                wp_send_json_error(['message' => 'Custom date range is missing.']);
            }
            $start_date_sql = sanitize_text_field(wp_unslash($_POST['start_date'])) . ' 00:00:00';
            $end_date_sql   = sanitize_text_field(wp_unslash($_POST['end_date'])) . ' 23:59:59';
            break;

        default:
            wp_send_json_error(['message' => 'Invalid filter type.']);
    }

    global $wpdb;
    $table_name = $wpdb->prefix . "brikpanel_cart_tracking";

    // İYİLEŞTİRME: Doğrudan tarih aralığı sorgusu (Index friendly)
    $results = $wpdb->get_results($wpdb->prepare(
        "SELECT product_id, SUM(cart_count) AS total_cart_count 
         FROM {$table_name} 
         WHERE date_column >= %s AND date_column <= %s
         GROUP BY product_id 
         ORDER BY total_cart_count DESC 
         LIMIT 5",
        $start_date_sql,
        $end_date_sql
    ));

    $response_data = [];

    if (!empty($results)) {
        $product_ids = wp_list_pluck( $results, 'product_id' );
        $products = wc_get_products( array( 'include' => $product_ids, 'limit' => -1 ) );
        $products_map = array();
        foreach ( $products as $p ) {
            $products_map[ $p->get_id() ] = $p;
        }

        foreach ($results as $row) {
            $product = isset( $products_map[ $row->product_id ] ) ? $products_map[ $row->product_id ] : null;
            if ($product) {
                $response_data[] = [
                    'product_name' => $product->get_name(),
                    'cart_count'   => (int) $row->total_cart_count
                ];
            }
        }
    }

    // GrafikJS boş diziyi kabul eder, hata döndürmeye gerek yok.
    wp_send_json_success(['total' => $response_data]);
}
add_action('wp_ajax_brikpanel_ajax_most_add_to_cart', 'brikpanel_ajax_most_add_to_cart');