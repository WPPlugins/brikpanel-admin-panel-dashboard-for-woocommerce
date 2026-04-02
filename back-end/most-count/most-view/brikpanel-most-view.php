<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Sayfa görüntülenmesini AJAX ile takip eder ve veritabanına kaydeder.
 * Not: Veriler Yerel Zaman (Local Time) olarak kaydediliyor.
 */
function brikpanel_track_page_view() {
    if (!isset($_POST['security']) || !wp_verify_nonce(sanitize_key($_POST['security']), 'brikpanel_nonce_action')) {
        wp_send_json_error(['message' => 'Invalid nonce.']);
    }
    
    if (!isset($_POST['page_id'])) {
        wp_send_json_error('Page ID missing');
    }

    global $wpdb;

    $page_id = intval($_POST['page_id']);
    $table_name = $wpdb->prefix . 'brikpanel_visited_pages';
    
    // Bugünün tarihi (Yerel Zaman)
    $current_date_str = wp_date('Y-m-d');

    // PERFORMANS İYİLEŞTİRMESİ:
    // DATE(date_column) kullanmak yerine LIKE kullanıyoruz.
    // Bu sayede MySQL indeksleri daha verimli kullanabilir.
    $existing = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$table_name} WHERE page_id = %d AND date_column LIKE %s",
        $page_id,
        $current_date_str . '%' // '2023-10-25%'
    ));

    $visit_count = 0;

    if ($existing) {
        $wpdb->update(
            $table_name,
            [
                'visit_count' => $existing->visit_count + 1, 
                // Güncelleme saati (Yerel)
                'date_column' => current_time('mysql') 
            ],
            ['id' => $existing->id],
            ['%d', '%s'],
            ['%d']
        );
        $visit_count = $existing->visit_count + 1;
    } else {
        $wpdb->insert(
            $table_name,
            [
                'page_id'     => $page_id, 
                'visit_count' => 1, 
                // Oluşturma saati (Yerel)
                'date_column' => current_time('mysql')
            ],
            ['%d', '%d', '%s']
        );
        $visit_count = 1;
    }

    wp_send_json_success(['count' => $visit_count]);
}
add_action('wp_ajax_brikpanel_track_page_view', 'brikpanel_track_page_view');
add_action('wp_ajax_nopriv_brikpanel_track_page_view', 'brikpanel_track_page_view');

/**
 * Sayfa görüntülenmesini takip eden JS'i siteye ekler.
 */
function brikpanel_track_page_view_js() {
    if (is_admin()) return;
    ?>
    <script>
    document.addEventListener("DOMContentLoaded", function () {
        let pageId = <?php echo intval(get_the_ID()); ?>;
        if (!pageId) return;
        let data = new FormData();
        data.append("action", "brikpanel_track_page_view");
        data.append("page_id", pageId);
        data.append("security", "<?php echo esc_js(wp_create_nonce('brikpanel_nonce_action')); ?>");
        fetch("<?php echo esc_url_raw(admin_url('admin-ajax.php')); ?>", {
            method: "POST",
            body: data,
            credentials: "same-origin"
        }).catch(() => {});
    });
    </script>
    <?php
}
add_action('wp_footer', 'brikpanel_track_page_view_js');


/**
 * Dashboard'a metabox ekler.
 */
function brikpanel_custom_dashboard_metabox_most_view() {
    wp_add_dashboard_widget(
        'brikpanel_metabox_most_view',
        __('Most Viewed Pages', 'brikpanel'),
        'brikpanel_most_view_callback'
    );
}
add_action('wp_dashboard_setup', 'brikpanel_custom_dashboard_metabox_most_view');


/**
 * Metabox içeriğini oluşturur.
 */
function brikpanel_most_view_callback() {
    ?>
    <div id="brikpanelMostViewFilter" class="brikpanelMostViewFilter">
        <label class="filterMostView"><input type="radio" name="filterMostView" value="today" checked> <span class="name"><?php esc_html_e('Today', 'brikpanel'); ?></span></label>
        <label class="filterMostView"><input type="radio" name="filterMostView" value="yesterday"> <span class="name"><?php esc_html_e('Yesterday', 'brikpanel'); ?></span></label>
        <label class="filterMostView"><input type="radio" name="filterMostView" value="7days"> <span class="name"><?php esc_html_e('Last 7 Days', 'brikpanel'); ?></span></label>
        <label class="filterMostView"><input type="radio" name="filterMostView" value="30days"> <span class="name"><?php esc_html_e('Last 30 Days', 'brikpanel'); ?></span></label>
        <label class="filterMostView"><input type="radio" name="filterMostView" value="90days"> <span class="name"><?php esc_html_e('Last 90 Days', 'brikpanel'); ?></span></label>
        <label class="filterMostView"><input type="radio" name="filterMostView" value="365days"> <span class="name"><?php esc_html_e('Last 365 Days', 'brikpanel'); ?></span></label>
        <label class="filterMostView"><input type="radio" name="filterMostView" value="custom"> <span class="name"><?php esc_html_e('Custom', 'brikpanel'); ?></span></label>
    </div>
    <div style="position: relative; height: 250px; width: 100%;">
        <canvas id="brikpanelMostViewChart"></canvas>
    </div>
    <div class="container">
        <input type="text" id="brikpanelDateSelectMostView" placeholder="<?php esc_html_e('Select Date', 'brikpanel'); ?>" style="display: none;">
        <button id="brikpanelSendButtonMostView" style="display: none;"><?php esc_html_e('Send', 'brikpanel'); ?></button>
    </div>
    <?php
}

/**
 * En çok görüntülenen sayfaları getiren AJAX fonksiyonu.
 */
function brikpanel_ajax_most_view() {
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
    $table_name = $wpdb->prefix . "brikpanel_visited_pages";

    // PERFORMANS: Doğrudan tarih aralığı sorgusu
    $results = $wpdb->get_results($wpdb->prepare(
        "SELECT page_id, SUM(visit_count) AS total_visit_count 
         FROM {$table_name}
         WHERE date_column >= %s AND date_column <= %s
         GROUP BY page_id 
         ORDER BY total_visit_count DESC 
         LIMIT 5",
        $start_date_sql,
        $end_date_sql
    ));

    $response_data = [];

    if (!empty($results)) {
        // Prime the post cache in a single query instead of N separate queries.
        $page_ids = wp_list_pluck( $results, 'page_id' );
        _prime_post_caches( $page_ids, false, false );

        foreach ($results as $row) {
            $title = get_the_title($row->page_id);
            if ($title) {
                $response_data[] = [
                    'page_name'   => $title,
                    'visit_count' => (int) $row->total_visit_count
                ];
            }
        }
    }

    wp_send_json_success(['total' => $response_data]);
}
add_action('wp_ajax_brikpanel_ajax_most_view', 'brikpanel_ajax_most_view');