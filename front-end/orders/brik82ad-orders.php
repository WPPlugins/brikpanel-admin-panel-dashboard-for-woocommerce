<?php

if(!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}
// Add multiple custom columns
add_filter('manage_woocommerce_page_wc-orders_columns', function ($columns) {
    $columns['delivery_type']      = 'Delivery Type';
    $columns['payment_method']     = 'Payment Method';
    $columns['order_items']        = 'Items';
    $columns['tax_total']          = 'Tax Total';
    return $columns;
}, 20);

// Populate each custom column
add_action('manage_woocommerce_page_wc-orders_custom_column', function ($column, $order) {
    switch ($column) {
        case 'delivery_type':
            $shipping_method = $order->get_shipping_method();
            echo stripos($shipping_method, 'pickup') !== false ? 'Store Pickup' : 'Shipping';
            break;

        case 'payment_method':
            echo esc_html($order->get_payment_method_title());
            break;

        case 'order_items':
            foreach ($order->get_items() as $item) {
                echo esc_html($item->get_name()) . ' x ' . esc_html($item->get_quantity()) . '<br>';
            }
            break;

        case 'tax_total':
            echo wc_price($order->get_total_tax());
            break;
    }
}, 20, 2);
