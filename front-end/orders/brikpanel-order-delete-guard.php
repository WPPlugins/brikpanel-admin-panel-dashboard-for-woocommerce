<?php
/**
 * Order delete guard: WooCommerce's own "delete orders" permission, kept on
 * every order screen.
 *
 * A store takes the delete permission away from a staff role (with a role
 * editor, or in code) so the staff can work on orders without deleting them.
 * WooCommerce keeps to that only in part:
 *  - the HPOS orders list offers "Move to Trash", "Delete permanently" and
 *    "Empty Trash" to anyone who may edit other people's orders, and its bulk
 *    handler deletes without asking again (ListTable::get_bulk_actions(),
 *    ListTable::do_delete()). The order screen's own "Move to trash" link is
 *    hidden, but its address runs through that same handler;
 *  - deleting an order note or a refund asks only for "edit orders"
 *    (WC_AJAX::delete_order_note(), WC_AJAX::delete_refund()), so anyone who
 *    works on orders can remove a "Payment received" note or a refund record.
 *    WooCommerce turned down a separate note permission (issue #64438).
 *
 * The rule here: whoever may not delete an order may not delete it from the
 * list either, nor delete its notes or its refunds. Administrators and every
 * role that keeps the permission work exactly as before. No setting: the
 * permission itself is the switch (owner's call, 29 Nov 2026, on a wp.org
 * request from a store with warehouse and sales staff).
 *
 * Only the admin screens' requests are guarded: the list's bulk handler and
 * the note and refund requests. Code that deletes orders by itself (a till, a
 * scheduled cleanup, the REST API with its own permission check) is left as
 * it is.
 *
 * This is a permission, not a look, so it holds with BrikPanel's interface on
 * or off for the user and is not tied to brikpanel_access_should_neutralize()
 * (which is true inside admin-ajax as well). For the same reason the CSS that
 * hides the links rides on WooCommerce's own admin stylesheet: BrikPanel's
 * asset sweep removes BrikPanel's handles for a user it is switched off for.
 *
 * @package BrikPanel
 * @since   3.3.59
 */

defined( 'ABSPATH' ) || exit;

add_filter( 'bulk_actions-woocommerce_page_wc-orders', 'brikpanel_order_delete_guard_bulk_actions', 99 );
add_filter( 'bulk_actions-admin_page_wc-orders', 'brikpanel_order_delete_guard_bulk_actions', 99 );
add_filter( 'bulk_actions-edit-shop_order', 'brikpanel_order_delete_guard_bulk_actions', 99 );
if ( function_exists( 'wc_get_page_screen_id' ) ) {
	$brikpanel_order_delete_guard_screen_id = wc_get_page_screen_id( 'shop-order' );
	if ( is_string( $brikpanel_order_delete_guard_screen_id ) && '' !== $brikpanel_order_delete_guard_screen_id
		&& ! in_array( $brikpanel_order_delete_guard_screen_id, array( 'woocommerce_page_wc-orders', 'admin_page_wc-orders', 'shop_order' ), true ) ) {
		add_filter( 'bulk_actions-' . $brikpanel_order_delete_guard_screen_id, 'brikpanel_order_delete_guard_bulk_actions', 99 );
	}
	unset( $brikpanel_order_delete_guard_screen_id );
}
// Late, so ids another plugin adds to the list are checked too.
add_filter( 'woocommerce_bulk_action_ids', 'brikpanel_order_delete_guard_bulk_ids', 999, 3 );
// Ahead of WooCommerce's own handlers (priority 10), which delete without this check.
add_action( 'wp_ajax_woocommerce_delete_order_note', 'brikpanel_order_delete_guard_note', 1 );
add_action( 'wp_ajax_woocommerce_delete_refund', 'brikpanel_order_delete_guard_refund', 1 );
add_filter( 'admin_body_class', 'brikpanel_order_delete_guard_body_class' );
add_action( 'admin_enqueue_scripts', 'brikpanel_order_delete_guard_styles', 20 );

/**
 * Whether the current user may delete (trash, or delete for good) an order.
 *
 * Two layers. The order type's own delete permissions first: a role without
 * them never deletes an order of that type. Then the single order's
 * permission, but only where WordPress can work it out for an order: the posts
 * store, or HPOS on WooCommerce 10.7 and later. Before 10.7 an HPOS order's
 * placeholder post fell back to plain post permissions, which say nothing
 * about orders (a shop manager holds them, an administrator too), so there the
 * type's permissions decide alone.
 *
 * @param int $order_id Order ID; 0 asks about orders in general (the lists).
 * @return bool
 */
function brikpanel_order_user_can_delete( $order_id = 0 ) {
	$order_id  = absint( $order_id );
	$type_name = 'shop_order';
	if ( $order_id ) {
		$found = brikpanel_order_delete_guard_type( $order_id );
		if ( '' !== $found ) {
			$type_name = $found;
		}
	}

	$type = get_post_type_object( $type_name );
	if ( ! $type || empty( $type->cap ) || empty( $type->cap->delete_posts ) || empty( $type->cap->delete_others_posts ) ) {
		// Not an order type WooCommerce registered: nothing to keep to here.
		return true;
	}
	if ( ! current_user_can( $type->cap->delete_posts ) || ! current_user_can( $type->cap->delete_others_posts ) ) {
		return false;
	}
	if ( ! $order_id || ! brikpanel_order_delete_guard_object_caps_known( $order_id ) ) {
		return true;
	}
	return current_user_can( 'delete_post', $order_id );
}

/**
 * The order type of an order ID, '' when it is not an order.
 *
 * @param int $order_id Order ID.
 * @return string
 */
function brikpanel_order_delete_guard_type( $order_id ) {
	return brikpanel_wc_order_type( $order_id );
}

/**
 * Whether current_user_can( 'delete_post', $order_id ) means something for
 * this order (see brikpanel_order_user_can_delete()).
 *
 * @param int $order_id Order ID.
 * @return bool
 */
function brikpanel_order_delete_guard_object_caps_known( $order_id ) {
	if ( class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\HposOrderCapabilityHelper' ) ) {
		return true;
	}
	$post_type = get_post_type( $order_id );
	if ( ! is_string( $post_type ) || 'shop_order_placehold' === $post_type ) {
		return false;
	}
	return function_exists( 'wc_get_order_types' ) && in_array( $post_type, wc_get_order_types(), true );
}

/**
 * Orders lists: no "Move to Trash" or "Delete permanently" for a user who may
 * not delete orders. BrikPanel's bulk bar copies these options from the native
 * menu, so it loses them as well.
 *
 * @param array $actions Bulk actions, key => label.
 * @return array
 */
function brikpanel_order_delete_guard_bulk_actions( $actions ) {
	if ( ! is_array( $actions ) || brikpanel_order_user_can_delete( 0 ) ) {
		return $actions;
	}
	unset( $actions['trash'], $actions['delete'] );
	return $actions;
}

/**
 * The HPOS list's bulk handler: drop the orders this user may not delete from
 * a trash or delete request. It runs after "Empty Trash" has become a delete
 * of every trashed order, and the order screen's "Move to trash" link arrives
 * here too. When nothing is left, WooCommerce goes back to the list unchanged.
 *
 * @param mixed  $ids    Order IDs.
 * @param string $action Bulk action.
 * @param string $type   Object type, 'order' for both orders lists.
 * @return mixed
 */
function brikpanel_order_delete_guard_bulk_ids( $ids, $action = '', $type = 'order' ) {
	if ( 'order' !== $type || ! is_array( $ids ) || ! in_array( $action, array( 'trash', 'delete' ), true ) ) {
		return $ids;
	}
	$allowed = array();
	foreach ( $ids as $id ) {
		if ( brikpanel_order_user_can_delete( absint( $id ) ) ) {
			$allowed[] = $id;
		}
	}
	return $allowed;
}

/**
 * Deleting an order note: refused for a user who may not delete the note's
 * order. Answered with 403, not WooCommerce's usual "-1" with 200: on a 200
 * WooCommerce's script removes the note from the screen as if it were gone.
 *
 * @return void
 */
function brikpanel_order_delete_guard_note() {
	if ( ! check_ajax_referer( 'delete-order-note', 'security', false ) || ! isset( $_POST['note_id'] ) ) {
		return; // WooCommerce answers a bad or incomplete request itself.
	}
	// The note's order comes from the comment itself: on older WooCommerce
	// (4.0 was measured) wc_get_order_note() returns a note without its order.
	$note_id = absint( wp_unslash( $_POST['note_id'] ) );
	$comment = $note_id ? get_comment( $note_id ) : null;
	if ( ! $comment instanceof WP_Comment || 'order_note' !== $comment->comment_type || ! $comment->comment_post_ID ) {
		return;
	}
	if ( brikpanel_order_user_can_delete( (int) $comment->comment_post_ID ) ) {
		return;
	}
	wp_die( -1, 403 );
}

/**
 * Deleting a refund: refused when the user may not delete the refund's order.
 * WooCommerce takes one refund ID or a list of them.
 *
 * @return void
 */
function brikpanel_order_delete_guard_refund() {
	if ( ! check_ajax_referer( 'order-item', 'security', false ) || ! isset( $_POST['refund_id'] ) ) {
		return; // WooCommerce answers a bad or incomplete request itself.
	}
	$refund_ids = array_map( 'absint', (array) wp_unslash( $_POST['refund_id'] ) );
	foreach ( $refund_ids as $refund_id ) {
		$refund = $refund_id ? wc_get_order( $refund_id ) : false;
		if ( ! $refund || 'shop_order_refund' !== $refund->get_type() ) {
			continue;
		}
		if ( ! brikpanel_order_user_can_delete( (int) $refund->get_parent_id() ) ) {
			wp_die( -1, 403 );
		}
	}
}

/**
 * On an orders screen, the order it is about: the edited order's ID, 0 on the
 * lists, null on any other screen.
 *
 * @return int|null
 */
function brikpanel_order_delete_guard_screen_order() {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || empty( $screen->id ) ) {
		return null;
	}
	$ids = array( 'woocommerce_page_wc-orders', 'admin_page_wc-orders', 'shop_order', 'edit-shop_order' );
	if ( function_exists( 'wc_get_page_screen_id' ) ) {
		$ids[] = wc_get_page_screen_id( 'shop-order' );
	}
	if ( ! in_array( $screen->id, $ids, true ) ) {
		return null;
	}
	// WooCommerce sets the edited order on the HPOS screen's load hook, before
	// the page prints; on the posts store the screen has the order's post.
	global $theorder, $post;
	if ( $theorder instanceof WC_Abstract_Order && $theorder->get_id() ) {
		return (int) $theorder->get_id();
	}
	if ( 'shop_order' === $screen->id && $post instanceof WP_Post ) {
		return (int) $post->ID;
	}
	return 0;
}

/**
 * Whether this screen's delete links are taken away from the current user.
 *
 * @return bool
 */
function brikpanel_order_delete_guard_screen_locked() {
	static $locked = null;
	if ( null === $locked ) {
		$order_id = brikpanel_order_delete_guard_screen_order();
		$locked   = null !== $order_id && ! brikpanel_order_user_can_delete( $order_id );
	}
	return $locked;
}

/**
 * Marks the page so the CSS below can hide the delete links.
 *
 * @param string $classes Admin body classes.
 * @return string
 */
function brikpanel_order_delete_guard_body_class( $classes ) {
	return brikpanel_order_delete_guard_screen_locked() ? $classes . ' brikpanel-order-delete-locked' : $classes;
}

/**
 * Hides what this user may not use: the note "Delete" links (also on notes
 * added later over admin-ajax), the refund delete button, the order's "Move to
 * trash" link and "Empty Trash" (WooCommerce prints it without a filter, and
 * BrikPanel's orders list shows a copy with an inline display). The server
 * refuses all of them anyway; this only keeps the screen honest.
 *
 * @return void
 */
function brikpanel_order_delete_guard_styles() {
	if ( ! wp_style_is( 'woocommerce_admin_styles', 'enqueued' ) || ! brikpanel_order_delete_guard_screen_locked() ) {
		return;
	}
	wp_add_inline_style(
		'woocommerce_admin_styles',
		'body.brikpanel-order-delete-locked a.delete_note,'
		. 'body.brikpanel-order-delete-locked .delete_refund,'
		. 'body.brikpanel-order-delete-locked #delete-action .submitdelete,'
		. 'body.brikpanel-order-delete-locked input#delete_all{display:none!important}'
	);
}
