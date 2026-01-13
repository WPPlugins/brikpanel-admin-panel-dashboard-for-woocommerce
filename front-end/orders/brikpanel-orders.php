<?php

if(!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

// Translation-friendly tab title
add_filter('woocommerce_settings_tabs_array', function ($settings) {
    $settings['brikpanel'] = __('Brikpanel', 'brikpanel');
    return $settings;
}, 50);

// Settings page fields
function brikpanel_settings_fields() {
    return [
        [
            'name' => __('Shopify Style Order Table', 'brikpanel'),
            'type' => 'title',
            'id'   => 'brk_orders_title',
        ],
        [
            'name'    => __('Activate', 'brikpanel'),
            'id'      => 'brikpanel_shopify_orders',
            'type'    => 'checkbox',
            'desc'    => __('Change the Orders screen to Shopify view', 'brikpanel'),
            'default' => 'yes',
        ],
        [
            'type' => 'sectionend',
            'id'   => 'brk_orders_title',
        ],
    ];
}

// Tab content
add_action('woocommerce_settings_tabs_brikpanel', function () {
    woocommerce_admin_fields(brikpanel_settings_fields());
});

// Update tab settings
add_action('woocommerce_update_options_brikpanel', function () {
    woocommerce_update_options(brikpanel_settings_fields());
});

// Is HPOS active?
$is_hpos = get_option('woocommerce_custom_orders_table_enabled') === 'yes';

if ($is_hpos) {
    // HPOS ORDERS SCREEN (wc-orders)
    add_filter('manage_woocommerce_page_wc-orders_columns', 'brikpanel_set_order_columns', 20);
    add_action('manage_woocommerce_page_wc-orders_custom_column', 'brikpanel_fill_order_column', 20, 2);
} else {
    // CLASSIC ORDERS SCREEN (edit.php?post_type=shop_order)
    add_filter('manage_edit-shop_order_columns', 'brikpanel_set_order_columns', 20);
    add_action('manage_shop_order_posts_custom_column', 'brikpanel_fill_order_column_legacy', 20, 2);
}

// Set column headers translation-friendly
function brikpanel_set_order_columns($columns) {
    if (get_option('brikpanel_shopify_orders') === 'no') {
        $columns['payment_method'] = __('Payment Method', 'brikpanel');
        $columns['order_items']    = __('Items', 'brikpanel');
        $columns['tax_total']      = __('Tax Total', 'brikpanel');
        return $columns;
    } else {
        $columns = []; // Simplify like Shopify
        $columns['cb']                  = '<input type="checkbox" />';
        $columns['order_number']        = __('Order', 'brikpanel');
        $columns['order_date_and_time'] = __('Date', 'brikpanel');
        $columns['customer']            = __('Customer', 'brikpanel');
        $columns['order_total']         = __('Total', 'brikpanel');
        $columns['order_items_count']   = __('Items Count', 'brikpanel');
        $columns['fullfilment']         = __('Fulfillment Status', 'brikpanel');
        $columns['payment_status']      = __('Payment Status', 'brikpanel');
        $columns['payment_method']      = __('Payment Method', 'brikpanel');
        $columns['province']            = __('Province', 'brikpanel');
        $columns['order_items']    = __('Items', 'brikpanel');
        return $columns;
    }
}

// Shared column content functions for HPOS and classic screens
function brikpanel_fill_order_column($column, $order) {
    brikpanel_fill_order_column_content($column, $order);
}
function brikpanel_fill_order_column_legacy($column, $post_id) {
    $order = wc_get_order($post_id);
    if (!$order) return;
    brikpanel_fill_order_column_content($column, $order);
}

// Shared content generation
function brikpanel_fill_order_column_content($column, $order) {
    switch ($column) {
        case 'payment_method':
            echo esc_html($order->get_payment_method_title() ?: '—');
            break;

        case 'order_items':
            foreach ($order->get_items() as $item) {
                echo esc_html($item->get_name()) . ' x ' . esc_html($item->get_quantity()) . '<br>';
            }
            break;

        case 'tax_total':
            echo wp_kses_post( wc_price( $order->get_total_tax() ) );
            break;

        case 'fullfilment':
            $status    = $order->get_status() === 'completed' ? 'fulfilled' : 'unfulfilled';
            $dot_class = $order->get_status() === 'completed' ? 'brikpanel-dot-filled' : 'brikpanel-dot-outline';
            $label     = $order->get_status() === 'completed'
                ? __('Fulfilled', 'brikpanel')
                : __('Unfulfilled', 'brikpanel');
            echo '<div class="brikpanel-badge brikpanel-' . esc_attr($status) . '">
                <span class="brikpanel-dot ' . esc_attr($dot_class) . '"></span>' . esc_html($label) . '
            </div>';
            break;

        case 'payment_status':
            $order_status = $order->get_status(); // Siparişin mevcut durumunu al
            $unpaid_statuses = ['pending', 'on-hold', 'cancelled', 'refunded', 'failed', 'draft']; // 'unpaid' olarak kabul edilecek durumlar

            // Eğer sipariş durumu 'unpaid_statuses' dizisinde varsa unpaid, yoksa paid
            $paid = ! in_array($order_status, $unpaid_statuses);

            $status    = $paid ? 'paid' : 'unpaid';
            $label     = $paid ? __('Paid', 'brikpanel') : __('Unpaid', 'brikpanel');
            $dot_class = $paid ? 'brikpanel-dot-filled' : 'brikpanel-dot-outline';
            echo '<div class="brikpanel-badge brikpanel-' . esc_attr($status) . '">
                <span class="brikpanel-dot ' . esc_attr($dot_class) . '"></span>' . esc_html($label) . '
            </div>';
            break;

        case 'customer':
            $name = $order->get_formatted_billing_full_name();
            echo esc_html($name);
            break;

        case 'order_date_and_time':
            $timestamp = strtotime($order->get_date_created());
            $formatted = date_i18n('M j, H:i', $timestamp); // Apr 13, 15:42
            $link = admin_url('post.php?post=' . $order->get_id() . '&action=edit');
            echo '<a href="' . esc_url($link) . '"><time datetime="' . esc_attr(gmdate('Y-m-d H:i:s', $timestamp)) . '">' . esc_html($formatted) . '</time></a>';
            break;

        case 'province':
            $state_code = $order->get_shipping_state() ?: $order->get_billing_state();
            $country    = $order->get_shipping_country() ?: $order->get_billing_country();
            $states     = WC()->countries->get_states($country);
            $city       = isset($states[$state_code]) ? $states[$state_code] : $state_code;
            echo esc_html($city ?: '—');
            break;
    }
}

// Completely remove first and last name from Orders page
add_filter('woocommerce_admin_order_buyer_name', '__return_empty_string', 10, 2);

// Change order number format on Orders page
add_filter('woocommerce_admin_order_number', function($order_number, $order) {
    return '#' . $order->get_id();
}, 10, 2);

// Styles
add_action('admin_head', function () {
    echo '<style>
    .brikpanel-badge {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-size: 12px;
        font-weight: normal;
        color: #333;
        border-radius: 12px;
        padding: 0px 8px;
        white-space: nowrap;
        font-family: "Inter", sans-serif;
    }
    .brikpanel-dot {
        width: 8px;
        height: 8px;
        border-radius: 50%;
        display: inline-block;
    }
    .brikpanel-dot-filled {
        background-color: #444;
    }
    .brikpanel-dot-outline {
        border: 2px solid #444;
        background-color: transparent;
    }
    .brikpanel-paid        { background-color: #e8e8e8; }
    .brikpanel-fulfilled   { background-color: #e8e8e8; }
    .brikpanel-unfulfilled { background-color: #ffeb78; }
    .brikpanel-unpaid      { background-color: #ffeb78; }
    </style>';
});
