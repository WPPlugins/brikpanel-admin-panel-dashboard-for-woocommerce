<?php

if(!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

// Translation-friendly tab title
add_filter('woocommerce_settings_tabs_array', function ($settings) {
    $settings['brikpanel'] = __('BrikPanel', 'brikpanel');
    return $settings;
}, 50);

/**
 * Enumerate registered WordPress dashboard widgets.
 *
 * Triggers wp_dashboard_setup outside of load-index.php so we can list widget
 * IDs in the settings UI and re-render them inside the BrikPanel dashboard.
 * Returns [ widget_id => [ title, context, priority, callback, args ] ].
 *
 * @return array
 */
function brikpanel_collect_dashboard_widgets() {
    static $cache = null;
    if ( $cache !== null ) {
        return $cache;
    }

    // This function may run in two contexts:
    //   1. Settings page RENDER (woocommerce_settings_tabs_brikpanel) — inside
    //      wp-admin, after admin_init. `wp-admin/includes/admin.php` has been
    //      loaded, which provides template.php / misc.php / screen.php but
    //      NOT dashboard.php (it is normally only loaded by wp-admin/index.php).
    //   2. Settings page SAVE (woocommerce_update_options_brikpanel) — fires
    //      during `wp_loaded`, BEFORE wp-admin/admin.php has loaded any of its
    //      includes. None of the dashboard/screen/template helpers are
    //      defined. We bail out because WC's multiselect save handler does
    //      not validate posted values against the options list, so returning
    //      an empty list is safe. Do NOT static-cache this empty result — the
    //      render path must still be able to enumerate on the next call.
    if ( ! function_exists( 'add_meta_box' )
        || ! function_exists( 'wp_check_php_version' )
        || ! function_exists( 'set_current_screen' )
        || ! class_exists( 'WP_Screen' ) ) {
        return [];
    }

    // dashboard.php holds wp_dashboard_setup() and wp_add_dashboard_widget(),
    // and is normally only required by wp-admin/index.php. Require it on
    // demand so the render path can enumerate widgets on any admin page.
    if ( ! function_exists( 'wp_add_dashboard_widget' ) ) {
        require_once ABSPATH . 'wp-admin/includes/dashboard.php';
    }

    $original_screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    set_current_screen( 'dashboard' );

    global $wp_meta_boxes;
    $snapshot = isset( $wp_meta_boxes['dashboard'] ) ? $wp_meta_boxes['dashboard'] : null;
    $wp_meta_boxes['dashboard'] = [];

    wp_dashboard_setup();

    $widgets = [];
    if ( ! empty( $wp_meta_boxes['dashboard'] ) ) {
        foreach ( $wp_meta_boxes['dashboard'] as $context => $priorities ) {
            foreach ( (array) $priorities as $priority => $boxes ) {
                foreach ( (array) $boxes as $id => $box ) {
                    if ( empty( $box ) || empty( $box['title'] ) || empty( $box['callback'] ) ) {
                        continue;
                    }
                    $widgets[ $id ] = [
                        'title'    => wp_strip_all_tags( $box['title'] ),
                        'context'  => $context,
                        'priority' => $priority,
                        'callback' => $box['callback'],
                        'args'     => isset( $box['args'] ) ? $box['args'] : null,
                    ];
                }
            }
        }
    }

    // Restore previous state so we don't pollute the normal dashboard render.
    if ( $snapshot !== null ) {
        $wp_meta_boxes['dashboard'] = $snapshot;
    } else {
        unset( $wp_meta_boxes['dashboard'] );
    }
    if ( $original_screen instanceof WP_Screen ) {
        set_current_screen( $original_screen );
    }

    $cache = $widgets;
    return $widgets;
}

/**
 * Enumerate metaboxes registered on the product edit screen by 3rd-party
 * plugins (Yoast SEO, Rank Math, AIOSEO, SEOPress, ACF, etc.). Returns a map
 * of [metabox_id => readable_title] suitable for a multiselect option.
 *
 * The function spoofs `$current_screen` to `product`, runs the normal
 * `add_meta_boxes` action chain, collects the resulting $wp_meta_boxes tree,
 * and filters out well-known WP/WooCommerce core boxes so the user only sees
 * opt-in 3rd-party additions.
 *
 * @return array<string,string>
 */
/**
 * Register taxonomy metaboxes for the `product` post type, mirroring the
 * logic WordPress core runs inside wp-admin/edit-form-advanced.php.
 *
 * Core registers one metabox per object-taxonomy directly (not via the
 * `add_meta_boxes` action), so a screen that only fires `add_meta_boxes`
 * — like our spoofed metabox enumeration and our custom product editor —
 * never sees these registrations. Call this after the `add_meta_boxes`
 * action has fired and before reading $wp_meta_boxes.
 *
 * Built-in `product_cat` and `product_tag` are skipped because BrikPanel
 * renders them in dedicated cards.
 *
 * @param WP_Post|object $post Probe or real product post.
 */
function brikpanel_register_product_taxonomy_metaboxes($post) {
    if (!$post) {
        return;
    }
    $taxonomies = get_object_taxonomies('product', 'objects');
    foreach ($taxonomies as $tax_name => $taxonomy) {
        if (empty($taxonomy->show_ui) || false === $taxonomy->meta_box_cb) {
            continue;
        }
        if (in_array($tax_name, ['product_cat', 'product_tag'], true)) {
            continue;
        }
        $label = isset($taxonomy->labels->name) ? $taxonomy->labels->name : $tax_name;
        $box_id = is_taxonomy_hierarchical($tax_name)
            ? $tax_name . 'div'
            : 'tagsdiv-' . $tax_name;
        add_meta_box(
            $box_id,
            $label,
            $taxonomy->meta_box_cb,
            null,
            'side',
            'core',
            [
                'taxonomy'               => $tax_name,
                '__back_compat_meta_box' => true,
            ]
        );
    }
}

function brikpanel_collect_product_metaboxes() {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    // Bail gracefully during wp_loaded saves — wp-admin includes are not yet
    // available at that hook, and WC's multiselect save path does not need
    // the options list to validate posted values.
    if (!function_exists('add_meta_box')
        || !function_exists('wp_check_php_version')
        || !function_exists('set_current_screen')
        || !class_exists('WP_Screen')) {
        return [];
    }

    // Yoast + similar gatekeepers check pagenow, so the filters from the
    // product editor class only fire if we hijack the request early. Since
    // this runs during settings page render (not save), we temporarily
    // spoof screen + fake a product post to get an accurate list.
    $saved_screen    = function_exists('get_current_screen') ? get_current_screen() : null;
    $saved_post      = isset($GLOBALS['post']) ? $GLOBALS['post'] : null;
    $saved_post_type = isset($GLOBALS['post_type']) ? $GLOBALS['post_type'] : null;

    set_current_screen('product');

    // Pick any real product so 3rd-party plugins get a post they can inspect.
    $probe = get_posts([
        'post_type'        => 'product',
        'posts_per_page'   => 1,
        'post_status'      => 'any',
        'no_found_rows'    => true,
        'suppress_filters' => true,
    ]);
    $probe_post = !empty($probe) ? $probe[0] : null;
    if (!$probe_post) {
        // Fallback: stub post object so add_meta_boxes has something to chew on.
        $probe_post = (object) ['ID' => 0, 'post_type' => 'product', 'post_status' => 'publish'];
    }
    $GLOBALS['post']      = $probe_post;
    $GLOBALS['post_type'] = 'product';

    // Snapshot existing metabox registrations so our enumeration does not
    // bleed into the real product edit screen later in this request.
    global $wp_meta_boxes;
    $snapshot = isset($wp_meta_boxes['product']) ? $wp_meta_boxes['product'] : null;
    $wp_meta_boxes['product'] = [];

    // Temporarily lie about pagenow so SEO plugin Metabox classes that check
    // `$pagenow === 'post.php'` during bootstrap register their hooks. This
    // is scoped to this function call only.
    $saved_pagenow         = isset($GLOBALS['pagenow']) ? $GLOBALS['pagenow'] : null;
    $GLOBALS['pagenow']    = 'post.php';

    // Force Yoast to register its metabox even though our pagenow is admin.php
    $yoast_filter_added = false;
    if (!has_filter('wpseo_always_register_metaboxes_on_admin', '__return_true')) {
        add_filter('wpseo_always_register_metaboxes_on_admin', '__return_true');
        $yoast_filter_added = true;
    }

    // Ensure Yoast's metabox class is instantiated if it was skipped earlier.
    if (class_exists('WPSEO_Metabox') && empty($GLOBALS['wpseo_metabox'])) {
        $GLOBALS['wpseo_metabox'] = new WPSEO_Metabox();
    }

    // Rank Math — instantiate its metabox class directly and call hooks().
    // Its Screen::load_screen() checks $pagenow, which we've just spoofed.
    if (class_exists('\\RankMath\\Admin\\Metabox\\Metabox')) {
        try {
            $rm_metabox = new \RankMath\Admin\Metabox\Metabox();
            if (method_exists($rm_metabox, 'hooks')) {
                $rm_metabox->hooks();
            }
        } catch (\Throwable $e) { /* skip */ }
    }

    // All in One SEO — its metabox is registered via add_meta_boxes hook,
    // typically without a pagenow gate, so the default do_action call below
    // picks it up without extra bootstrapping.

    // SEOPress — similar, registers via add_meta_boxes with screen check
    // inside callback. Nothing extra needed here.

    // ACF only hooks add_meta_boxes during load-post.php / load-post-new.php,
    // which never fires on the BrikPanel settings page. Bridge it explicitly
    // so ACF field groups targeting `product` become pickable here.
    if (function_exists('brikpanel_bootstrap_acf_post_metaboxes')) {
        brikpanel_bootstrap_acf_post_metaboxes($probe_post, 'product');
    }

    do_action('add_meta_boxes', 'product', $probe_post);
    do_action('add_meta_boxes_product', $probe_post);

    // WP core registers taxonomy metaboxes inside edit-form-advanced.php (which
    // we never include), *not* via the add_meta_boxes action. That means any
    // custom taxonomy attached to `product` (e.g. Orderable's Product Labels)
    // is invisible to our enumeration unless we replicate that registration
    // here with the same id/context/priority pattern as core. The default
    // callbacks (post_categories_meta_box / post_tags_meta_box) live in
    // wp-admin/includes/meta-boxes.php — include it so is_callable checks and
    // later rendering succeed.
    if (!function_exists('post_categories_meta_box')) {
        require_once ABSPATH . 'wp-admin/includes/meta-boxes.php';
    }
    brikpanel_register_product_taxonomy_metaboxes($probe_post);

    $known_core = [
        'woocommerce-product-data', 'woocommerce-product-images',
        'postcustom', 'postexcerpt', 'submitdiv', 'postimagediv',
        'slugdiv', 'commentsdiv', 'commentstatusdiv',
        'tagsdiv-product_tag', 'product_catdiv', 'authordiv',
        'revisionsdiv', 'pageparentdiv', 'trackbacksdiv', 'formatdiv',
    ];

    $out = [];
    if (!empty($wp_meta_boxes['product'])) {
        foreach ($wp_meta_boxes['product'] as $context => $priorities) {
            foreach ((array) $priorities as $priority => $boxes) {
                foreach ((array) $boxes as $id => $box) {
                    if (empty($box) || empty($box['title']) || in_array($id, $known_core, true)) {
                        continue;
                    }
                    $out[$id] = wp_strip_all_tags($box['title']);
                }
            }
        }
    }

    // Restore state.
    if ($snapshot !== null) {
        $wp_meta_boxes['product'] = $snapshot;
    } else {
        unset($wp_meta_boxes['product']);
    }
    if ($yoast_filter_added) {
        remove_filter('wpseo_always_register_metaboxes_on_admin', '__return_true');
    }
    if ($saved_screen instanceof WP_Screen) {
        set_current_screen($saved_screen);
    }
    $GLOBALS['post']      = $saved_post;
    $GLOBALS['post_type'] = $saved_post_type;
    if ($saved_pagenow !== null) {
        $GLOBALS['pagenow'] = $saved_pagenow;
    }

    $cache = $out;
    return $out;
}

// Settings page fields
function brikpanel_settings_fields() {
    $dashboard_widget_options = [];
    foreach ( brikpanel_collect_dashboard_widgets() as $widget_id => $widget ) {
        $dashboard_widget_options[ $widget_id ] = $widget['title'];
    }

    $product_metabox_options = brikpanel_collect_product_metaboxes();
    $wc_product_data_sections = class_exists('Brikpanel_Product_Editor')
        ? Brikpanel_Product_Editor::collect_wc_product_data_sections()
        : [];
    $wc_variation_sections = class_exists('Brikpanel_Product_Editor')
        ? Brikpanel_Product_Editor::collect_wc_variation_sections()
        : [];

    $fields = [
        [
            'name' => __('Navigation', 'brikpanel'),
            'type' => 'title',
            'id'   => 'brk_navigation_title',
        ],
        [
            'name'    => __('Modern navigation', 'brikpanel'),
            'id'      => 'brikpanel_modern_navigation',
            'type'    => 'checkbox',
            'desc'    => __('Replace the default WordPress admin menu with a modern, clean sidebar navigation', 'brikpanel'),
            'default' => 'yes',
        ],
        [
            'type' => 'sectionend',
            'id'   => 'brk_navigation_title',
        ],
        [
            'name' => __('Orders List', 'brikpanel'),
            'type' => 'title',
            'id'   => 'brk_orders_title',
        ],
        [
            'name'    => __('Enhanced orders page', 'brikpanel'),
            'id'      => 'brikpanel_orders_enhancements',
            'type'    => 'checkbox',
            'desc'    => __('Enhance the orders list page with modern search, filters, overview section, and styling', 'brikpanel'),
            'default' => 'yes',
        ],
        [
            'type' => 'sectionend',
            'id'   => 'brk_orders_title',
        ],
        [
            'name' => __('Order Edit Page', 'brikpanel'),
            'type' => 'title',
            'id'   => 'brk_order_edit_title',
        ],
        [
            'name'    => __('Modern order edit', 'brikpanel'),
            'id'      => 'brikpanel_modern_order_edit',
            'type'    => 'checkbox',
            'desc'    => __('Clean up the order edit page — hide unnecessary metaboxes and apply modern styling', 'brikpanel'),
            'default' => 'yes',
        ],
        [
            'type' => 'sectionend',
            'id'   => 'brk_order_edit_title',
        ],
        [
            'name' => __('Products', 'brikpanel'),
            'type' => 'title',
            'id'   => 'brk_products_title',
        ],
        [
            'name'    => __('Simplified product editor', 'brikpanel'),
            'id'      => 'brikpanel_simple_product_editor',
            'type'    => 'checkbox',
            'desc'    => __('Replace the default WooCommerce product editor with a simplified, easy-to-use interface', 'brikpanel'),
            'default' => 'yes',
        ],
        [
            'name'    => __('Product type selector', 'brikpanel'),
            'id'      => 'brikpanel_enable_product_types',
            'type'    => 'checkbox',
            'desc'    => __('Show a product type dropdown in the simplified editor so you can create subscription, variable subscription, bundle and other types registered by third-party plugins. When off, only simple and variable products can be created. Auto-enabled if a subscription/bookings/bundles plugin is active.', 'brikpanel'),
            'default' => function_exists('brikpanel_has_custom_product_types') && brikpanel_has_custom_product_types() ? 'yes' : 'no',
        ],
        [
            'name'     => __('Visible editor sections', 'brikpanel'),
            'id'       => 'brikpanel_pe_visible_sections',
            'type'     => 'multiselect',
            'class'    => 'wc-enhanced-select',
            'desc'     => __('Choose which BrikPanel sections appear in the simplified product editor.', 'brikpanel'),
            'desc_tip' => true,
            'options'  => [
                'images'      => __('Product images', 'brikpanel'),
                'pricing'     => __('Pricing', 'brikpanel'),
                'cogs'        => __('Cost of goods (COGS)', 'brikpanel'),
                'inventory'   => __('Inventory (stock & SKU)', 'brikpanel'),
                'category'    => __('Category', 'brikpanel'),
                'tags'        => __('Tags', 'brikpanel'),
                'short_desc'  => __('Short description', 'brikpanel'),
                'description' => __('Product description', 'brikpanel'),
                'digital'     => __('Digital product (downloadable)', 'brikpanel'),
                'weight'      => __('Shipping weight', 'brikpanel'),
                'dimensions'  => __('Shipping dimensions', 'brikpanel'),
                'seo'         => __('SEO settings', 'brikpanel'),
                'variations'  => __('Variations (sizes/colors)', 'brikpanel'),
            ],
            'default'  => ['images', 'pricing', 'inventory', 'category', 'tags', 'short_desc', 'description', 'digital', 'weight', 'dimensions', 'seo', 'variations'],
        ],
        [
            'name'     => __('Third-party plugin metaboxes', 'brikpanel'),
            'id'       => 'brikpanel_pe_selected_metaboxes',
            'type'     => 'multiselect',
            'class'    => 'wc-enhanced-select',
            'desc'     => __('Pick individual metaboxes registered by other plugins (Yoast SEO, Rank Math, All in One SEO, SEOPress, ACF, custom post types, etc.) to bring into the BrikPanel product editor. Only the ones selected here will render. Leave empty to hide all third-party metaboxes.', 'brikpanel'),
            'desc_tip' => true,
            'options'  => $product_metabox_options,
            'default'  => [],
        ],
        [
            'name'     => __('Additional product data sections', 'brikpanel'),
            'id'       => 'brikpanel_pe_wc_tabs_selected',
            'type'     => 'multiselect',
            'class'    => 'wc-enhanced-select',
            'desc'     => __('Pick which sections from WooCommerce\'s native "Product data" tabs (General, Inventory, Shipping, and custom tabs added by Subscriptions, Memberships, Bookings, swatches, SEO plugins…) should appear as "Additional product data" inside the BrikPanel editor. Leave empty to hide all — hidden by default.', 'brikpanel'),
            'desc_tip' => true,
            'options'  => $wc_product_data_sections,
            'default'  => [],
        ],
        [
            'name'     => __('Additional product data position', 'brikpanel'),
            'id'       => 'brikpanel_pe_wc_tabs_position',
            'type'     => 'select',
            'desc'     => __('Where the "Additional product data" card appears inside the BrikPanel product editor.', 'brikpanel'),
            'desc_tip' => true,
            'options'  => [
                'top'    => __('Top — right under the product name', 'brikpanel'),
                'middle' => __('Middle — between pricing and inventory', 'brikpanel'),
                'bottom' => __('Bottom — end of the editor', 'brikpanel'),
            ],
            'default'  => 'middle',
        ],
        [
            'name'     => __('Additional variation data sections', 'brikpanel'),
            'id'       => 'brikpanel_pe_wc_variation_sections',
            'type'     => 'multiselect',
            'class'    => 'wc-enhanced-select',
            'desc'     => __('Pick which per-variation fields added by third-party plugins (pricing extensions, subscriptions, inventory add-ons…) should appear inside each variation row. Leave empty to hide all — hidden by default.', 'brikpanel'),
            'desc_tip' => true,
            'options'  => $wc_variation_sections,
            'default'  => [],
        ],
        [
            'name'    => __('Modern products list', 'brikpanel'),
            'id'      => 'brikpanel_modern_products_list',
            'type'    => 'checkbox',
            'desc'    => __('Replace the default products list with a modern, AJAX-powered interface with inline editing', 'brikpanel'),
            'default' => 'yes',
        ],
        [
            'name'    => __('Open product in new tab', 'brikpanel'),
            'id'      => 'brikpanel_open_edit_in_new_tab',
            'type'    => 'checkbox',
            'desc'    => __('When enabled, clicking a product name in the products list opens the edit page in a new browser tab.', 'brikpanel'),
            'default' => 'yes',
        ],
        [
            'name'              => __('Products per page', 'brikpanel'),
            'id'                => 'brikpanel_products_per_page',
            'type'              => 'number',
            'desc'              => __('Number of products to display per page in the products list', 'brikpanel'),
            'default'           => '20',
            'css'               => 'width: 80px;',
            'custom_attributes' => [
                'min'  => '5',
                'max'  => '100',
                'step' => '1',
            ],
        ],
        [
            'name'              => __('Categories per page', 'brikpanel'),
            'id'                => 'brikpanel_categories_per_page',
            'type'              => 'number',
            'desc'              => __('Number of categories to display per page', 'brikpanel'),
            'default'           => '20',
            'css'               => 'width: 80px;',
            'custom_attributes' => [
                'min'  => '5',
                'max'  => '200',
                'step' => '1',
            ],
        ],
        [
            'type' => 'sectionend',
            'id'   => 'brk_products_title',
        ],
        [
            'name' => __('Dashboard', 'brikpanel'),
            'type' => 'title',
            'id'   => 'brk_dashboard_title',
        ],
        [
            'name'    => __('Modern dashboard', 'brikpanel'),
            'id'      => 'brikpanel_modern_dashboard',
            'type'    => 'checkbox',
            'desc'    => __('Replace the default WordPress dashboard with a modern, Shopify-inspired analytics dashboard', 'brikpanel'),
            'default' => 'yes',
        ],
        [
            'name'    => __('Dashboard top bar', 'brikpanel'),
            'id'      => 'brikpanel_dashboard_topbar',
            'type'    => 'checkbox',
            'desc'    => __('Hide the WordPress admin bar on the BrikPanel dashboard and replace it with a BrikPanel-styled e-commerce top bar featuring live revenue, live visitors, global search, quick-create actions, and order notifications.', 'brikpanel'),
            'default' => 'yes',
        ],
        [
            'name'     => __('Include WordPress dashboard widgets', 'brikpanel'),
            'id'       => 'brikpanel_dashboard_wp_widgets',
            'type'     => 'multiselect',
            'class'    => 'wc-enhanced-select',
            'desc'     => __('Pick which WordPress dashboard widgets (e.g. At a Glance, Activity, Fail2Ban log) should also appear inside the BrikPanel dashboard, styled to match. Widgets are arranged in a responsive 3-column grid.', 'brikpanel'),
            'desc_tip' => true,
            'options'  => $dashboard_widget_options,
            'default'  => [],
        ],
        [
            'name'     => __('WordPress widgets position', 'brikpanel'),
            'id'       => 'brikpanel_dashboard_wp_widgets_position',
            'type'     => 'select',
            'desc'     => __('Where the WordPress widgets block appears relative to BrikPanel analytics. Choose "Top" if the selected widgets include frequently-used shortcuts that should be visible without scrolling.', 'brikpanel'),
            'desc_tip' => true,
            'options'  => [
                'bottom' => __('Bottom (below analytics)', 'brikpanel'),
                'top'    => __('Top (above analytics)', 'brikpanel'),
            ],
            'default'  => 'bottom',
        ],
        [
            'type' => 'sectionend',
            'id'   => 'brk_dashboard_title',
        ],
        [
            'name' => __('Coupons', 'brikpanel'),
            'type' => 'title',
            'id'   => 'brk_coupons_title',
        ],
        [
            'name'    => __('Modern coupons page', 'brikpanel'),
            'id'      => 'brikpanel_modern_coupons',
            'type'    => 'checkbox',
            'desc'    => __('Replace the default coupons list with a modern, AJAX-powered interface', 'brikpanel'),
            'default' => 'yes',
        ],
        [
            'type' => 'sectionend',
            'id'   => 'brk_coupons_title',
        ],
        [
            'name' => __('Login Page', 'brikpanel'),
            'type' => 'title',
            'id'   => 'brk_login_title',
        ],
        [
            'name'    => __('Modern login page', 'brikpanel'),
            'id'      => 'brikpanel_modern_login',
            'type'    => 'checkbox',
            'desc'    => __('Replace the default WordPress login page with a clean, modern design and AJAX-powered authentication', 'brikpanel'),
            'default' => 'yes',
        ],
        [
            'name'    => __('Hide "Powered by WordPress" credit', 'brikpanel'),
            'id'      => 'brikpanel_login_hide_footer_credit',
            'type'    => 'checkbox',
            'desc'    => __('Remove the "— Powered by WordPress" text below the login card', 'brikpanel'),
            'default' => 'yes',
        ],
        [
            'name'    => __('Force native login submission', 'brikpanel'),
            'id'      => 'brikpanel_login_force_native',
            'type'    => 'checkbox',
            'desc'    => __('Recommended. Submits the login form to wp-login.php natively while keeping the modern design, so any 2FA, SSO, or custom authentication plugin (Wordfence Login Security, Two Factor, WP 2FA, miniOrange, Solid Security, Duo, Rublon, etc.) works as expected. Disable only if you rely on the AJAX login endpoint and are certain no authentication plugin alters the login flow.', 'brikpanel'),
            'default' => 'yes',
        ],
        [
            'type' => 'sectionend',
            'id'   => 'brk_login_title',
        ],
        [
            'name' => __('Admin notices', 'brikpanel'),
            'type' => 'title',
            'id'   => 'brk_notices_title',
        ],
        [
            'name'    => __('Hide third-party admin notices', 'brikpanel'),
            'id'      => 'brikpanel_hide_foreign_notices',
            'type'    => 'checkbox',
            'desc'    => __('Suppress admin notices from other plugins and themes. BrikPanel\'s own notices always remain visible. Turn this off to restore the default WordPress behaviour.', 'brikpanel'),
            'default' => 'yes',
        ],
        [
            'type' => 'sectionend',
            'id'   => 'brk_notices_title',
        ],
        [
            'name' => __('Order notifications', 'brikpanel'),
            'type' => 'title',
            'id'   => 'brk_order_notify_title',
            'desc' => __('Real-time alerts when a new paid order arrives while you have the WordPress admin open.', 'brikpanel'),
        ],
        [
            'name'    => __('Show new order popup', 'brikpanel'),
            'id'      => 'brikpanel_order_notify_popup',
            'type'    => 'checkbox',
            'desc'    => __('Display a slide-in card in the corner of the admin whenever a new paid order arrives.', 'brikpanel'),
            'default' => 'yes',
        ],
        [
            'name'    => __('Play notification sound', 'brikpanel'),
            'id'      => 'brikpanel_order_notify_sound',
            'type'    => 'checkbox',
            'desc'    => __('Play a short chime to alert you of new paid orders. Some browsers require an interaction with the page before audio can play automatically.', 'brikpanel'),
            'default' => 'yes',
        ],
        [
            'name'    => __('Confetti celebration', 'brikpanel'),
            'id'      => 'brikpanel_order_notify_confetti',
            'type'    => 'checkbox',
            'desc'    => __('Briefly burst confetti across the screen to celebrate each new order.', 'brikpanel'),
            'default' => 'yes',
        ],
        [
            'name'              => __('Sound volume', 'brikpanel'),
            'id'                => 'brikpanel_order_notify_volume',
            'type'              => 'number',
            'desc'              => __('Volume of the new-order chime, from 0 (silent) to 100 (loud).', 'brikpanel'),
            'default'           => '70',
            'css'               => 'width: 80px;',
            'custom_attributes' => [
                'min'  => '0',
                'max'  => '100',
                'step' => '1',
            ],
        ],
        [
            'name'              => __('Polling interval (seconds)', 'brikpanel'),
            'id'                => 'brikpanel_order_notify_interval',
            'type'              => 'number',
            'desc'              => __('How often the admin checks for new orders. Lower values feel more instant; higher values reduce server load. Min 10, max 300.', 'brikpanel'),
            'default'           => '30',
            'css'               => 'width: 80px;',
            'custom_attributes' => [
                'min'  => '10',
                'max'  => '300',
                'step' => '1',
            ],
        ],
        [
            'type' => 'sectionend',
            'id'   => 'brk_order_notify_title',
        ],
        [
            'name' => __('Developers', 'brikpanel'),
            'type' => 'title',
            'id'   => 'brk_developers_title',
            'desc' => __('Build on top of BrikPanel with public hooks and filters. The docs below are generated from the plugin source.', 'brikpanel'),
        ],
        [
            'type' => 'brikpanel_dev_docs',
            'id'   => 'brikpanel_dev_docs_field',
        ],
        [
            'type' => 'sectionend',
            'id'   => 'brk_developers_title',
        ],
    ];

    /**
     * Filter the settings fields shown on the BrikPanel WC settings tab.
     *
     * @param array $fields WC settings field definitions.
     */
    return apply_filters('brikpanel_settings_fields', $fields);
}

// Tab content
add_action('woocommerce_settings_tabs_brikpanel', function () {
    woocommerce_admin_fields(brikpanel_settings_fields());
});

// Update tab settings
add_action('woocommerce_update_options_brikpanel', function () {
    woocommerce_update_options(brikpanel_settings_fields());
    // Flag a branded "settings saved" toast for the next page load.
    set_transient('brikpanel_settings_saved_' . get_current_user_id(), 1, 30);
});

// Suppress WooCommerce's native "Your settings have been saved." banner on
// our settings tab. The `.updated.inline` notice is printed by
// WC_Admin_Settings::show_messages() from a private static array, not via
// the admin_notices hook — the foreign-notice suppressor therefore can't
// intercept it. Reflection is the least invasive way to clear it while
// leaving notices on other tabs untouched.
add_action('woocommerce_settings_saved', function () {
    if (!isset($_GET['tab']) || sanitize_key($_GET['tab']) !== 'brikpanel') return;
    if (!class_exists('WC_Admin_Settings')) return;
    try {
        $ref = new ReflectionProperty('WC_Admin_Settings', 'messages');
        $ref->setAccessible(true);
        $ref->setValue(null, []);
    } catch (ReflectionException $e) {
        // Leave WC's message visible if reflection is disabled.
    }
});

// Render the branded save confirmation inside the BrikPanel settings tab.
// The `brikpanel-notice` class whitelists the element in the foreign-notice
// suppressor so this is the only admin notice that survives on this screen.
add_action('admin_notices', function () {
    if (!is_admin()) return;
    if (!isset($_GET['page'], $_GET['tab'])) return;
    if (sanitize_key($_GET['page']) !== 'wc-settings') return;
    if (sanitize_key($_GET['tab']) !== 'brikpanel') return;

    $key = 'brikpanel_settings_saved_' . get_current_user_id();
    if (!get_transient($key)) return;
    delete_transient($key);

    echo '<div class="notice notice-success brikpanel-notice is-dismissible"><p>'
        . esc_html__('BrikPanel settings saved.', 'brikpanel')
        . '</p></div>';
});

// Custom order statuses are registered in the main brikpanel.php file
// so they are available everywhere (not just admin context).

// ── Additional Columns ────────────────────────────────────────────────
$is_hpos = get_option('woocommerce_custom_orders_table_enabled') === 'yes';

if ($is_hpos) {
    add_filter('manage_woocommerce_page_wc-orders_columns', 'brikpanel_set_order_columns', 20);
    add_action('manage_woocommerce_page_wc-orders_custom_column', 'brikpanel_fill_order_column', 20, 2);
} else {
    add_filter('manage_edit-shop_order_columns', 'brikpanel_set_order_columns', 20);
    add_action('manage_shop_order_posts_custom_column', 'brikpanel_fill_order_column_legacy', 20, 2);
}

function brikpanel_set_order_columns($columns) {
    $columns['payment_method'] = __('Payment Method', 'brikpanel');
    $columns['order_items']    = __('Items', 'brikpanel');
    $columns['tax_total']      = __('Tax Total', 'brikpanel');
    return $columns;
}

function brikpanel_fill_order_column($column, $order) {
    brikpanel_fill_order_column_content($column, $order);
}

function brikpanel_fill_order_column_legacy($column, $post_id) {
    $order = wc_get_order($post_id);
    if (!$order) return;
    brikpanel_fill_order_column_content($column, $order);
}

function brikpanel_fill_order_column_content($column, $order) {
    switch ($column) {
        case 'payment_method':
            echo esc_html($order->get_payment_method_title() ?? '—');
            break;

        case 'order_items':
            foreach ($order->get_items() as $item) {
                echo esc_html($item->get_name() ?? '') . ' x ' . esc_html($item->get_quantity()) . '<br>';
            }
            break;

        case 'tax_total':
            echo wp_kses_post( wc_price( $order->get_total_tax() ) );
            break;
    }
}

// ── AJAX: Inline Order Status Change ──────────────────────────────────
add_action('wp_ajax_brikpanel_change_order_status', function () {
    check_ajax_referer('brikpanel_order_status_nonce', '_ajax_nonce');

    if (!current_user_can('edit_shop_orders')) {
        wp_send_json_error(['message' => __('Permission denied.', 'brikpanel')], 403);
    }

    $order_id   = absint($_POST['order_id'] ?? 0);
    $new_status = sanitize_key($_POST['new_status'] ?? '');

    if (!$order_id || !$new_status) {
        wp_send_json_error(['message' => __('Invalid request.', 'brikpanel')]);
    }

    $order = wc_get_order($order_id);
    if (!$order) {
        wp_send_json_error(['message' => __('Order not found.', 'brikpanel')]);
    }

    $valid_statuses = array_keys(wc_get_order_statuses());
    $new_status_key = (strpos($new_status, 'wc-') === 0) ? $new_status : 'wc-' . $new_status;
    if (!in_array($new_status_key, $valid_statuses)) {
        wp_send_json_error(['message' => __('Invalid status.', 'brikpanel')]);
    }

    $slug = str_replace('wc-', '', $new_status_key);
    $order->update_status($slug);

    $statuses = wc_get_order_statuses();
    $label    = $statuses[$new_status_key] ?? $slug;

    wp_send_json_success([
        'status' => $slug,
        'label'  => $label,
    ]);
});

