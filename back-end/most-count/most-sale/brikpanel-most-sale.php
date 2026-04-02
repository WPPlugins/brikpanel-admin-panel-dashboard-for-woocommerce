<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Dashboard'a metabox ekler.
 */
function brikpanel_custom_dashboard_metabox_most_sale() {
    wp_add_dashboard_widget(
        'brikpanel_metabox_most_sale',
        __('Most Sale Products', 'brikpanel'),
        'brikpanel_most_sale_callback'
    );
}
add_action('wp_dashboard_setup', 'brikpanel_custom_dashboard_metabox_most_sale');

/**
 * Metabox içeriğini oluşturur.
 */
function brikpanel_most_sale_callback() { ?>
    <div id="brikpanelMostSaleFilter" class="brikpanelMostSaleFilter">
        <label class="filterMostSale"><input type="radio" name="filterMostSale" value="today" checked> <span class="name"><?php esc_html_e('Today', 'brikpanel'); ?></span></label>
        <label class="filterMostSale"><input type="radio" name="filterMostSale" value="yesterday"> <span class="name"><?php esc_html_e('Yesterday', 'brikpanel'); ?></span></label>
        <label class="filterMostSale"><input type="radio" name="filterMostSale" value="7days"> <span class="name"><?php esc_html_e('Last 7 Days', 'brikpanel'); ?></span></label>
        <label class="filterMostSale"><input type="radio" name="filterMostSale" value="30days"> <span class="name"><?php esc_html_e('Last 30 Days', 'brikpanel'); ?></span></label>
        <label class="filterMostSale"><input type="radio" name="filterMostSale" value="90days"> <span class="name"><?php esc_html_e('Last 90 Days', 'brikpanel'); ?></span></label>
        <label class="filterMostSale"><input type="radio" name="filterMostSale" value="365days"> <span class="name"><?php esc_html_e('Last 365 Days', 'brikpanel'); ?></span></label>
        <label class="filterMostSale"><input type="radio" name="filterMostSale" value="custom"> <span class="name"><?php esc_html_e('Custom', 'brikpanel'); ?></span></label>
    </div>
    <div style="position: relative; height: 250px; width: 100%;">
        <canvas id="brikpanelMostSaleChart"></canvas>
    </div>
    <div class="container">
        <input type="text" id="brikpanelDateSelectMostSale" placeholder="<?php esc_html_e('Select Date', 'brikpanel'); ?>" style="display: none;">
        <button id="brikpanelSendButtonMostSale" style="display: none;"><?php esc_html_e('Send', 'brikpanel'); ?></button>
    </div>
    <br><br>
<?php }

/**
 * En çok satan ürünleri getiren AJAX fonksiyonu.
 */
function brikpanel_ajax_most_sale() {
    if (!isset($_POST['security']) || !wp_verify_nonce(sanitize_key($_POST['security']), 'brikpanel_nonce_action')) {
        wp_send_json_error(['message' => 'Invalid nonce.']);
    }

    $filter = isset($_POST['filter']) ? sanitize_key($_POST['filter']) : 'today';
    $start_date_local = '';
    $end_date_local = '';

    // Tarih hesaplamaları (Yerel Zaman)
    switch ($filter) {
        case 'today':
            $start_date_local = wp_date('Y-m-d 00:00:00');
            $end_date_local = wp_date('Y-m-d 23:59:59');
            break;

        case 'yesterday':
            // DÜZELTME: Dün 00:00 - 23:59
            $start_date_local = wp_date('Y-m-d 00:00:00', strtotime('-1 day', wp_date('U')));
            $end_date_local = wp_date('Y-m-d 23:59:59', strtotime('-1 day', wp_date('U')));
            break;

        case '7days':
        case '30days':
        case '90days':
        case '365days':
            $days = (int) filter_var($filter, FILTER_SANITIZE_NUMBER_INT);
            $start_date_local = wp_date('Y-m-d 00:00:00', strtotime("today -{$days} days", wp_date('U')));
            $end_date_local = wp_date('Y-m-d 23:59:59'); // Şimdi yerine gün sonuna kadar
            break;

        case 'custom':
            if (!isset($_POST['start_date']) || !isset($_POST['end_date'])) {
                wp_send_json_error(['message' => 'Custom date range is missing.']);
            }
            $start_date_local = sanitize_text_field(wp_unslash($_POST['start_date'])) . ' 00:00:00';
            $end_date_local = sanitize_text_field(wp_unslash($_POST['end_date'])) . ' 23:59:59';
            break;

        default:
            wp_send_json_error(['message' => 'Invalid filter type.']);
    }

    // Sorgu için GMT'ye çevir (Çünkü WooCommerce tabloları GMT kullanır)
    $start_date_gmt = get_gmt_from_date($start_date_local);
    $end_date_gmt = get_gmt_from_date($end_date_local);

    global $wpdb;
    
    // 1. DEĞİŞİKLİK: Sadece dahil edilecek durumlar
    $include_statuses = array('wc-processing', 'wc-completed');
    $status_placeholders = implode(', ', array_fill(0, count($include_statuses), '%s'));
    
    // Sorgu argümanlarını birleştir (Durumlar + Başlangıç Tarihi + Bitiş Tarihi)
    $query_args = array_merge($include_statuses, [$start_date_gmt, $end_date_gmt]);

    if (get_option('woocommerce_custom_orders_table_enabled') === 'yes') {
        // HPOS AKTİF
        // 'IN' operatörü kullanıldı
        $query = $wpdb->prepare(
            "SELECT p.product_id, SUM(p.product_qty) AS total_sold 
             FROM {$wpdb->prefix}wc_order_product_lookup p
             INNER JOIN {$wpdb->prefix}wc_orders o ON p.order_id = o.id
             WHERE o.status IN ({$status_placeholders})
             AND o.date_created_gmt >= %s AND o.date_created_gmt <= %s
             GROUP BY p.product_id ORDER BY total_sold DESC LIMIT 5",
            $query_args
        );
    } else {
        // Standart (Eski) WooCommerce yapısı
        // 'IN' operatörü kullanıldı
        $query = $wpdb->prepare(
            "SELECT m2.meta_value AS product_id, SUM(m1.meta_value) AS total_sold
             FROM {$wpdb->posts} AS p
             INNER JOIN {$wpdb->prefix}woocommerce_order_items AS oi ON p.ID = oi.order_id
             INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS m1 ON oi.order_item_id = m1.order_item_id AND m1.meta_key = '_qty'
             INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS m2 ON oi.order_item_id = m2.order_item_id AND m2.meta_key IN ('_product_id', '_variation_id')
             WHERE p.post_type = 'shop_order'
             AND p.post_status IN ({$status_placeholders})
             AND p.post_date_gmt >= %s AND p.post_date_gmt <= %s
             GROUP BY m2.meta_value ORDER BY total_sold DESC LIMIT 5",
            $query_args
        );
    }

    $results = $wpdb->get_results($query);

    if (empty($results)) {
        wp_send_json_success(['total' => []]);
        return;
    }

    $product_ids = wp_list_pluck( $results, 'product_id' );
    $products = wc_get_products( array( 'include' => $product_ids, 'limit' => -1 ) );
    $products_map = array();
    foreach ( $products as $p ) {
        $products_map[ $p->get_id() ] = $p;
    }

    $response_data = [];
    foreach ($results as $row) {
        $product = isset( $products_map[ $row->product_id ] ) ? $products_map[ $row->product_id ] : null;
        if ($product) {
            $response_data[] = [
                'product_name' => $product->get_name(),
                'total_sold'   => (int) $row->total_sold
            ];
        }
    }

    wp_send_json_success(['total' => $response_data]);
}
add_action('wp_ajax_brikpanel_ajax_most_sale', 'brikpanel_ajax_most_sale');