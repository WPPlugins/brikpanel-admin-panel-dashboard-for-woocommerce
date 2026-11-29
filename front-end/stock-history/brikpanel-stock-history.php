<?php
/**
 * Stock history: who changed a product's stock, when, and why.
 *
 * Like Shopify's inventory adjustment history: every change of a stock
 * quantity is kept with the quantity before and after, the staff member (or
 * "customer" / "system"), and the reason (an order, a refund, the product
 * editor, the bulk editor, an import, a stock order...). Shown on the product
 * editor (product and variations) and on Products > Stock history for the
 * whole store. Always on, no setting (owner's call, 29 Nov 2026, on a wp.org
 * request from a store with warehouse and sales staff).
 *
 * Files:
 *   class-brikpanel-stock-history-store.php     the table, reads, pruning.
 *   class-brikpanel-stock-history-recorder.php  writes one row per change.
 *   class-brikpanel-stock-history-screen.php    the page, the editor window, AJAX.
 *
 * Loaded on every request, outside the is_admin gate: stock moves at
 * checkout, in payment webhooks, the REST API and scheduled tasks. The
 * recorder costs nothing until a stock quantity changes.
 *
 * @package BrikPanel
 * @since   3.3.59
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-brikpanel-stock-history-store.php';
require_once __DIR__ . '/class-brikpanel-stock-history-recorder.php';

Brikpanel_Stock_History_Recorder::init();

if ( is_admin() ) {
	require_once __DIR__ . '/class-brikpanel-stock-history-screen.php';
}

/**
 * BrikPanel code names why it is about to change stock. Always close it with
 * brikpanel_stock_history_context_end() in a finally block.
 *
 * @param int $source    Brikpanel_Stock_History_Store::SOURCE_* code.
 * @param int $ref       Order ID, stock order ID, or 0.
 * @param int $variation The variation an order line names (shared stock), or 0.
 * @return int Token.
 */
function brikpanel_stock_history_context( $source, $ref = 0, $variation = 0 ) {
	return Brikpanel_Stock_History_Recorder::begin( $source, $ref, $variation );
}

/**
 * Closes what brikpanel_stock_history_context() opened.
 *
 * @param int $token Token.
 * @return void
 */
function brikpanel_stock_history_context_end( $token ) {
	Brikpanel_Stock_History_Recorder::end( $token );
}

/**
 * The reason of a row, in the screen's language.
 *
 * @param int $source Source code.
 * @return string
 */
function brikpanel_stock_history_source_label( $source ) {
	$labels = brikpanel_stock_history_source_labels();
	$source = (int) $source;
	return isset( $labels[ $source ] ) ? $labels[ $source ] : $labels[ Brikpanel_Stock_History_Store::SOURCE_OTHER ];
}

/**
 * Every reason's label, by source code (the screens' filter list too).
 *
 * @return array<int,string>
 */
function brikpanel_stock_history_source_labels() {
	return array(
		Brikpanel_Stock_History_Store::SOURCE_SOLD       => __( 'Order placed', 'brikpanel' ),
		Brikpanel_Stock_History_Store::SOURCE_RESTORED   => __( 'Back from an order', 'brikpanel' ),
		Brikpanel_Stock_History_Store::SOURCE_REFUND     => __( 'Restocked by a refund', 'brikpanel' ),
		Brikpanel_Stock_History_Store::SOURCE_RETURN     => __( 'Return received', 'brikpanel' ),
		Brikpanel_Stock_History_Store::SOURCE_ORDER_EDIT => __( 'Order edited', 'brikpanel' ),
		Brikpanel_Stock_History_Store::SOURCE_LIST       => __( 'Products list', 'brikpanel' ),
		Brikpanel_Stock_History_Store::SOURCE_BULK       => __( 'Bulk editor', 'brikpanel' ),
		Brikpanel_Stock_History_Store::SOURCE_EDITOR     => __( 'Product editor', 'brikpanel' ),
		Brikpanel_Stock_History_Store::SOURCE_WC_EDITOR  => __( 'WooCommerce product screen', 'brikpanel' ),
		Brikpanel_Stock_History_Store::SOURCE_CREATED    => __( 'Product created', 'brikpanel' ),
		Brikpanel_Stock_History_Store::SOURCE_PO         => __( 'Stock order received', 'brikpanel' ),
		Brikpanel_Stock_History_Store::SOURCE_SHEETS     => __( 'Google Sheets', 'brikpanel' ),
		Brikpanel_Stock_History_Store::SOURCE_IMPORT     => _x( 'Import', 'stock history reason: a product import', 'brikpanel' ),
		Brikpanel_Stock_History_Store::SOURCE_API        => __( 'API', 'brikpanel' ),
		Brikpanel_Stock_History_Store::SOURCE_CLI        => __( 'WP-CLI', 'brikpanel' ),
		Brikpanel_Stock_History_Store::SOURCE_CRON       => __( 'Scheduled task', 'brikpanel' ),
		Brikpanel_Stock_History_Store::SOURCE_OTHER      => __( 'Other', 'brikpanel' ),
		Brikpanel_Stock_History_Store::SOURCE_LIMIT      => __( 'Too many changes today: recording starts again tomorrow', 'brikpanel' ),
	);
}

// =============================================================================
// NIGHTLY PRUNE
// =============================================================================

add_action( 'brikpanel_cron_register', 'brikpanel_stock_history_register_prune' );
/**
 * The nightly prune: about 04:00 store time, a year and the row limit.
 *
 * @return void
 */
function brikpanel_stock_history_register_prune() {
	if ( ! class_exists( 'Brikpanel_Cron' ) ) {
		return;
	}
	Brikpanel_Cron::register_handler(
		'brikpanel_stock_history_prune',
		'brikpanel_stock_history_run_prune',
		static function () {
			return array(
				'label'       => __( 'Stock history cleanup', 'brikpanel' ),
				'description' => __( 'Every night, removes stock history older than a year and keeps the history within its size limit.', 'brikpanel' ),
			);
		}
	);
	// Only the offset may carry time: the job's fingerprint must not change
	// from one request to the next.
	try {
		$next = ( new DateTimeImmutable( 'tomorrow 04:20', wp_timezone() ) )->getTimestamp();
	} catch ( Exception $e ) {
		$next = time() + DAY_IN_SECONDS;
	}
	Brikpanel_Cron::schedule_recurring( 'brikpanel_stock_history_prune', DAY_IN_SECONDS, array(), max( 60, $next - time() ) );
}

/**
 * The prune job: small batches within 20 seconds; when rows that have to go
 * are left, the next batch is queued right away.
 *
 * @return void
 */
function brikpanel_stock_history_run_prune() {
	if ( ! Brikpanel_Stock_History_Store::table_exists() ) {
		return;
	}
	set_transient( 'brikpanel_stock_history_check', 1, 6 * HOUR_IN_SECONDS );
	if ( Brikpanel_Stock_History_Store::prune( 20.0 ) && class_exists( 'Brikpanel_Cron' ) ) {
		Brikpanel_Cron::enqueue_async( 'brikpanel_stock_history_prune', array(), array( 'unique' => true ) );
	}
}
