<?php
/**
 * Stock history: writes one row for every change of a stock quantity.
 *
 * Every writer of stock in BrikPanel (the products list, the bulk editor,
 * variations, the product editor, pack sizes, stock orders, Google Sheets,
 * returns) goes through WooCommerce: a product's save, or
 * wc_update_product_stock(). Both announce the change with hooks, so one
 * recorder hung on those hooks sees all of them, and what other plugins do
 * through WooCommerce too. A plugin that writes `_stock` straight to the
 * database is not seen (on purpose: catching raw meta writes would record
 * WooCommerce's own writes twice).
 *
 * One change, one row. wc_update_product_stock() announces one change several
 * times (before; the database write; an echo save that rewrites the meta;
 * after), so the old value is read from the database by the first "before"
 * hook of a change, and the row is written by the first "after" hook that
 * finds the value different; every later hook finds nothing pending or the
 * same number and writes nothing. The product object's own value is never
 * trusted as the old one: inside the echo save it still holds the value from
 * before the database write.
 *
 * Why the stock moved (the source):
 *  1. WooCommerce's per-line order hooks tag the row the change has just
 *     written: sold, back from an order, restocked by a refund (a return when
 *     BrikPanel's returns made the refund). WooCommerce before 7.6 has only
 *     order-wide hooks: those tag the rows the order's lines just wrote.
 *  2. WooCommerce's own order line edit has no hook after the change: the
 *     filter before it arms a tag for that one stock holder, used by its
 *     next change; the next line's filter (or the end of the save) clears a
 *     tag left unused.
 *  3. BrikPanel's own code names its source around the call
 *     (brikpanel_stock_history_context()), with try/finally.
 *  4. Otherwise the request tells: the admin action running now
 *     (doing_action() reads the current hook stack, so nothing leaks into
 *     later work), then WP-CLI, a scheduled task, the REST API.
 * No start/end pairs around WooCommerce's order code: pack sizes writes stock
 * inside WooCommerce's own filters (includes/brikpanel-pack-sizes.php), and
 * an exception would leave such a pair open.
 *
 * Who: the user ID of a staff member (someone who edits products or orders);
 * 0 for a customer's order or the system. No customer identity is stored.
 *
 * Size: no row for a write that changes nothing; changes to one product for
 * the same reason by the same person in one request share a row (and a share
 * that ends where it started is removed); at most a daily cap of rows (then
 * one note row, and the recorder waits for the next day); the nightly prune
 * keeps a year and at most the store's row limit, and the recorder deletes a
 * small batch of what is due at most once an hour, so the table stays within
 * its limits even where scheduled tasks never run.
 *
 * Everything runs inside try/catch and with database errors suppressed: a
 * stock change never fails because of its history, and no database message
 * ever reaches a page or a checkout's answer.
 *
 * @package BrikPanel
 * @since   3.3.59
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Brikpanel_Stock_History_Recorder' ) ) {

	class Brikpanel_Stock_History_Recorder {

		/** Rows the recorder itself deletes in one go when pruning is due. */
		const INLINE_PRUNE_BATCH = 2000;

		/** @var array<int,array{old: ?float}> Changes announced but not written yet, by stock holder ID. */
		private static $pending = array();

		/** @var array<int,int> The row the last change of each stock holder wrote in this request (for the order tags). */
		private static $last_row = array();

		/** @var array<string,array{id:int,old:?float,new:?float}> Rows later changes may fold into, by holder|source|ref|user. */
		private static $merge = array();

		/** @var array<int,array{source:int,ref:int,variation:int}> One-use tags by stock holder (an order line edit). */
		private static $armed = array();

		/** @var array<int,array{source:int,ref:int,variation:int}> Sources BrikPanel's code named, by token. */
		private static $named = array();

		/** @var int */
		private static $next_token = 0;

		/** @var array<int,bool> Products being created, by spl object ID. */
		private static $creating = array();

		/** @var array{day:string,count:int,full:bool}|null Today's row count. */
		private static $today = null;

		/** @var bool Set after a database error: nothing more is written in this request. */
		private static $off = false;

		/** @var bool The once-a-request housekeeping ran. */
		private static $housekept = false;

		/** @var array<string,bool> Whether WooCommerce is older than a version, by version. */
		private static $wc_older = array();

		/**
		 * Hooks. Runs on every request (stock moves at checkout, in REST and
		 * scheduled tasks), and costs nothing until a stock quantity changes.
		 */
		public static function init() {
			add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'before_save' ), 10, 1 );
			add_action( 'woocommerce_before_product_variation_object_save', array( __CLASS__, 'before_save' ), 10, 1 );
			add_action( 'woocommerce_product_before_set_stock', array( __CLASS__, 'before' ), 10, 1 );
			add_action( 'woocommerce_variation_before_set_stock', array( __CLASS__, 'before' ), 10, 1 );
			add_filter( 'woocommerce_update_product_stock_query', array( __CLASS__, 'before_sql' ), 10, 4 );
			add_action( 'woocommerce_updated_product_stock', array( __CLASS__, 'after_sql' ), 10, 1 );
			add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'after' ), 10, 1 );
			add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'after' ), 10, 1 );
			add_action( 'woocommerce_after_product_object_save', array( __CLASS__, 'forget' ), 10, 1 );
			add_action( 'woocommerce_after_product_variation_object_save', array( __CLASS__, 'forget' ), 10, 1 );

			add_action( 'woocommerce_reduce_order_item_stock', array( __CLASS__, 'tag_sold' ), 10, 3 );
			add_action( 'woocommerce_restore_order_item_stock', array( __CLASS__, 'tag_restored' ), 10, 4 );
			add_action( 'woocommerce_restock_refunded_item', array( __CLASS__, 'tag_refund' ), 10, 5 );
			// WooCommerce before 7.6 has no per-line hooks: the order-wide ones.
			add_action( 'woocommerce_reduce_order_stock', array( __CLASS__, 'tag_order_sold' ), 10, 1 );
			add_action( 'woocommerce_restore_order_stock', array( __CLASS__, 'tag_order_restored' ), 10, 1 );
			// After pack sizes (priority 10), which handles its own lines.
			add_filter( 'woocommerce_prevent_adjust_line_item_product_stock', array( __CLASS__, 'arm_order_edit' ), 999, 3 );
			add_action( 'woocommerce_saved_order_items', array( __CLASS__, 'disarm' ), 10, 0 );
		}

		// =====================================================================
		// NAMED SOURCES (BrikPanel's own code)
		// =====================================================================

		/**
		 * BrikPanel code names the source of the stock changes it is about to
		 * make. Close it with end() in a finally block.
		 *
		 * @param int $source    Source code (Brikpanel_Stock_History_Store::SOURCE_*).
		 * @param int $ref       Order ID, stock order ID...
		 * @param int $variation The variation an order line names, when it sells from shared stock.
		 * @return int Token for end().
		 */
		public static function begin( $source, $ref = 0, $variation = 0 ) {
			++self::$next_token;
			self::$named[ self::$next_token ] = array(
				'source'    => absint( $source ),
				'ref'       => absint( $ref ),
				'variation' => absint( $variation ),
			);
			return self::$next_token;
		}

		/**
		 * Closes a named source (and any opened after it and left open).
		 *
		 * @param int $token Token from begin().
		 */
		public static function end( $token ) {
			$token = (int) $token;
			foreach ( array_keys( self::$named ) as $key ) {
				if ( $key >= $token ) {
					unset( self::$named[ $key ] );
				}
			}
		}

		// =====================================================================
		// THE CHANGE
		// =====================================================================

		/**
		 * A product is about to be saved: remember a new one (also a copy), so
		 * its first stock becomes a "created" row. On WooCommerce before 4.9
		 * (no hook before a saved stock change) the old value is read here.
		 *
		 * @param WC_Product $product Product.
		 */
		public static function before_save( $product ) {
			if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
				return;
			}
			if ( ! $product->get_id() ) {
				self::$creating[ spl_object_id( $product ) ] = true;
				return;
			}
			if ( ! self::wc_older_than( '4.9' ) || ! method_exists( $product, 'get_changes' ) ) {
				return;
			}
			$changes = $product->get_changes();
			if ( is_array( $changes ) && array_key_exists( 'stock_quantity', $changes ) ) {
				self::before( $product );
			}
		}

		/**
		 * "Before" (product save, wc_update_product_stock()): the old value.
		 *
		 * @param WC_Product $product The product whose stock is about to change.
		 */
		public static function before( $product ) {
			try {
				$holder = self::own_stock_id( $product );
				if ( $holder && ! isset( self::$pending[ $holder ] ) ) {
					self::$pending[ $holder ] = array( 'old' => self::stored_qty( $holder ) );
				}
			} catch ( \Throwable $e ) {
				self::$pending = array();
			}
		}

		/**
		 * "Before" for a direct stock update (also when another plugin calls the
		 * data store itself). Returns the query unchanged.
		 *
		 * @param string    $sql       The UPDATE.
		 * @param int       $holder    Product ID whose stock changes.
		 * @param int|float $new_stock New stock as WooCommerce worked it out.
		 * @param string    $operation set, increase, decrease.
		 * @return string
		 */
		public static function before_sql( $sql, $holder = 0, $new_stock = null, $operation = 'set' ) {
			try {
				$holder = absint( $holder );
				if ( $holder && ! isset( self::$pending[ $holder ] ) && ! self::skip_product_id( $holder ) ) {
					self::$pending[ $holder ] = array( 'old' => self::stored_qty( $holder ) );
				}
			} catch ( \Throwable $e ) {
				self::$pending = array();
			}
			return $sql;
		}

		/**
		 * "After" a direct stock update: the new value as the database holds it
		 * (another order may have moved it in the same moment).
		 *
		 * @param int $holder Product ID whose stock changed.
		 */
		public static function after_sql( $holder ) {
			try {
				$holder = absint( $holder );
				if ( ! $holder || ! isset( self::$pending[ $holder ] ) ) {
					return;
				}
				$old = self::$pending[ $holder ]['old'];
				unset( self::$pending[ $holder ] );
				self::write( $holder, $old, self::stored_qty( $holder ), null, false );
			} catch ( \Throwable $e ) {
				self::$pending = array();
			}
		}

		/**
		 * "After" a product save (and wc_update_product_stock()'s last hook).
		 *
		 * @param WC_Product $product The product whose stock changed.
		 */
		public static function after( $product ) {
			try {
				$holder = self::own_stock_id( $product );
				if ( ! $holder ) {
					return;
				}
				$object  = spl_object_id( $product );
				$created = isset( self::$creating[ $object ] );
				if ( isset( self::$pending[ $holder ] ) ) {
					$old = self::$pending[ $holder ]['old'];
					unset( self::$pending[ $holder ] );
				} elseif ( $created ) {
					// A new product on WooCommerce before 4.9 (no hook before).
					$old = null;
				} else {
					return;
				}
				// The creation is written once; a later change is a change.
				unset( self::$creating[ $object ] );
				$new = $product->get_stock_quantity( 'edit' );
				self::write( $holder, $old, null === $new ? null : (float) $new, $product, $created );
			} catch ( \Throwable $e ) {
				self::$pending = array();
			}
		}

		/**
		 * A product save finished: nothing of it is pending any more.
		 *
		 * @param WC_Product $product Product.
		 */
		public static function forget( $product ) {
			if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
				return;
			}
			unset( self::$pending[ (int) $product->get_id() ], self::$creating[ spl_object_id( $product ) ] );
		}

		// =====================================================================
		// TAGS FROM WOOCOMMERCE'S ORDER CODE
		// =====================================================================

		/**
		 * An order line took stock (wc_reduce_stock_levels(), WooCommerce 7.6+).
		 *
		 * @param WC_Order_Item_Product $item   Line.
		 * @param array                 $change product, from, to.
		 * @param WC_Order              $order  Order.
		 */
		public static function tag_sold( $item, $change, $order ) {
			$product = is_array( $change ) && isset( $change['product'] ) ? $change['product'] : null;
			if ( ! is_object( $product ) && is_object( $item ) && method_exists( $item, 'get_product' ) ) {
				$product = $item->get_product();
			}
			self::tag( $product, Brikpanel_Stock_History_Store::SOURCE_SOLD, $order, $item );
		}

		/**
		 * An order line gave stock back (wc_increase_stock_levels(): cancelled,
		 * failed, back to pending; WooCommerce 7.6+).
		 *
		 * @param WC_Order_Item_Product $item      Line.
		 * @param int|float             $new_stock New stock.
		 * @param int|float             $old_stock Old stock.
		 * @param WC_Order              $order     Order.
		 */
		public static function tag_restored( $item, $new_stock, $old_stock, $order ) {
			$product = ( is_object( $item ) && method_exists( $item, 'get_product' ) ) ? $item->get_product() : null;
			self::tag( $product, Brikpanel_Stock_History_Store::SOURCE_RESTORED, $order, $item );
		}

		/**
		 * An order took stock, WooCommerce before 7.6 (one hook for the whole
		 * order): tags the rows its lines just wrote.
		 *
		 * @param WC_Order $order Order.
		 */
		public static function tag_order_sold( $order ) {
			if ( self::$last_row && self::wc_older_than( '7.6' ) ) {
				self::tag_order_lines( $order, Brikpanel_Stock_History_Store::SOURCE_SOLD );
			}
		}

		/**
		 * An order gave stock back, WooCommerce before 7.6.
		 *
		 * @param WC_Order $order Order.
		 */
		public static function tag_order_restored( $order ) {
			if ( self::$last_row && self::wc_older_than( '7.6' ) ) {
				self::tag_order_lines( $order, Brikpanel_Stock_History_Store::SOURCE_RESTORED );
			}
		}

		/**
		 * A refund put a line back in stock (wc_restock_refunded_items(), and
		 * pack sizes for a pack line).
		 *
		 * @param int        $product_id Product ID of the line.
		 * @param int|float  $old_stock  Old stock.
		 * @param int|float  $new_stock  New stock.
		 * @param WC_Order   $order      Order.
		 * @param WC_Product $product    Product.
		 */
		public static function tag_refund( $product_id, $old_stock, $new_stock, $order, $product = null ) {
			if ( ! is_object( $product ) ) {
				$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
			}
			$source = ! empty( $GLOBALS['brikpanel_returns_resolving'] )
				? Brikpanel_Stock_History_Store::SOURCE_RETURN
				: Brikpanel_Stock_History_Store::SOURCE_REFUND;
			self::tag( $product, $source, $order, null );
		}

		/**
		 * WooCommerce is about to change stock for an edited order line
		 * (wc_maybe_adjust_line_item_product_stock() has no hook afterwards):
		 * tag that product's next change. Returns the filter value unchanged.
		 *
		 * @param bool                  $prevent       Whether WooCommerce skips the change.
		 * @param WC_Order_Item_Product $item          Line.
		 * @param int|float             $item_quantity Quantity.
		 * @return bool
		 */
		public static function arm_order_edit( $prevent, $item = null, $item_quantity = -1 ) {
			// WooCommerce works one line at a time: a tag the line before left
			// unused (its count did not change) goes now.
			self::$armed = array();
			if ( $prevent || ! is_object( $item ) || ! method_exists( $item, 'get_product' ) ) {
				return $prevent;
			}
			try {
				$holder = self::holder_of( $item->get_product() );
				if ( $holder ) {
					self::$armed[ $holder ] = array(
						'source'    => Brikpanel_Stock_History_Store::SOURCE_ORDER_EDIT,
						'ref'       => (int) $item->get_order_id(),
						'variation' => method_exists( $item, 'get_variation_id' ) ? (int) $item->get_variation_id() : 0,
					);
				}
			} catch ( \Throwable $e ) {
				self::$armed = array();
			}
			return $prevent;
		}

		/** The order's lines are saved: no line edit tag stays armed. */
		public static function disarm() {
			self::$armed = array();
		}

		/**
		 * Tags the rows an order's lines just wrote (WooCommerce before 7.6).
		 *
		 * @param WC_Order $order  Order.
		 * @param int      $source Source.
		 */
		private static function tag_order_lines( $order, $source ) {
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_items' ) ) {
				return;
			}
			try {
				foreach ( $order->get_items() as $item ) {
					if ( is_object( $item ) && method_exists( $item, 'get_product' ) ) {
						self::tag( $item->get_product(), $source, $order, $item );
					}
				}
			} catch ( \Throwable $e ) {
				return;
			}
		}

		/**
		 * Tags the row this product's last change wrote in this request.
		 *
		 * @param WC_Product|null    $product Product or variation the line names.
		 * @param int                $source  Source.
		 * @param WC_Order|mixed     $order   Order.
		 * @param WC_Order_Item|null $item    Line.
		 */
		private static function tag( $product, $source, $order, $item ) {
			try {
				$holder = self::holder_of( $product );
				if ( ! $holder || empty( self::$last_row[ $holder ] ) ) {
					return;
				}
				$fields = array(
					'source' => $source,
					'ref_id' => ( is_object( $order ) && method_exists( $order, 'get_id' ) ) ? (int) $order->get_id() : 0,
				);
				$variation = ( is_object( $item ) && method_exists( $item, 'get_variation_id' ) ) ? (int) $item->get_variation_id() : 0;
				if ( ! $variation && is_object( $product ) && method_exists( $product, 'is_type' ) && $product->is_type( 'variation' ) ) {
					$variation = (int) $product->get_id();
				}
				if ( $variation ) {
					$fields['variation_id'] = $variation;
				}
				Brikpanel_Stock_History_Store::update( self::$last_row[ $holder ], $fields );
				// A later change of this product starts a row of its own.
				unset( self::$last_row[ $holder ] );
				foreach ( array_keys( self::$merge ) as $key ) {
					if ( 0 === strpos( $key, $holder . '|' ) ) {
						unset( self::$merge[ $key ] );
					}
				}
			} catch ( \Throwable $e ) {
				return;
			}
		}

		// =====================================================================
		// WRITING
		// =====================================================================

		/**
		 * Writes (or folds) the row of one change.
		 *
		 * @param int             $holder  Stock holder ID.
		 * @param float|null      $old     Old quantity.
		 * @param float|null      $new     New quantity.
		 * @param WC_Product|null $product The holder, when the hook gave it.
		 * @param bool            $created Whether this is a new product's first stock.
		 */
		private static function write( $holder, $old, $new, $product, $created ) {
			$old = null === $old ? null : round( (float) $old, 4 );
			$new = null === $new ? null : round( (float) $new, 4 );
			if ( $old === $new ) {
				// An echo of a change already written: the row stays the one
				// the order tags will find.
				return;
			}
			// A real change: a row written before belongs to an earlier change.
			unset( self::$last_row[ $holder ] );
			if ( self::$off ) {
				return;
			}

			global $wpdb;
			$was = $wpdb->suppress_errors( true );
			try {
				self::write_row( $holder, $old, $new, $product, $created );
			} finally {
				$wpdb->suppress_errors( $was );
			}
		}

		/**
		 * write() with database errors suppressed.
		 *
		 * @param int             $holder  Stock holder ID.
		 * @param float|null      $old     Old quantity.
		 * @param float|null      $new     New quantity.
		 * @param WC_Product|null $product The holder.
		 * @param bool            $created New product.
		 */
		private static function write_row( $holder, $old, $new, $product, $created ) {
			if ( ! self::table_ready() ) {
				return;
			}

			$context = self::source_for( $holder, $product, $created );
			$user    = self::staff_id();
			$key     = $holder . '|' . $context['source'] . '|' . $context['ref'] . '|' . $user;

			// The same product, reason and person in one request, carrying on
			// from where its row left it: one row.
			if ( isset( self::$merge[ $key ] ) && self::$merge[ $key ]['new'] === $old ) {
				$row = self::$merge[ $key ];
				if ( $row['old'] === $new ) {
					// Back where it started: nothing changed, nothing to keep.
					Brikpanel_Stock_History_Store::delete_row( $row['id'] );
					unset( self::$merge[ $key ] );
					if ( null !== self::$today && self::$today['count'] > 0 ) {
						--self::$today['count'];
					}
					return;
				}
				Brikpanel_Stock_History_Store::update( $row['id'], array( 'new_qty' => $new ) );
				self::$merge[ $key ]['new'] = $new;
				self::$last_row[ $holder ]  = $row['id'];
				return;
			}

			if ( ! self::room_today() ) {
				return;
			}

			$product_id   = $holder;
			$variation_id = 0;
			$parent       = is_object( $product ) && method_exists( $product, 'get_parent_id' ) ? (int) $product->get_parent_id() : (int) wp_get_post_parent_id( $holder );
			if ( $parent ) {
				$product_id   = $parent;
				$variation_id = $holder;
			} elseif ( ! empty( $context['variation'] ) ) {
				// Shared stock: the order line names the variation it sold.
				$variation_id = (int) $context['variation'];
			}

			$id = Brikpanel_Stock_History_Store::insert(
				array(
					'holder_id'    => $holder,
					'product_id'   => $product_id,
					'variation_id' => $variation_id,
					'old_qty'      => $old,
					'new_qty'      => $new,
					'user_id'      => $user,
					'source'       => $context['source'],
					'ref_id'       => $context['ref'],
				)
			);
			if ( ! $id ) {
				// The table is missing or the database refused: stop for this request.
				self::$off = true;
				return;
			}
			if ( null !== self::$today ) {
				++self::$today['count'];
			}
			self::$last_row[ $holder ] = $id;
			self::$merge[ $key ]       = array(
				'id'  => $id,
				'old' => $old,
				'new' => $new,
			);
		}

		/**
		 * Why this change happened (see the file comment for the order).
		 *
		 * @param int             $holder  Stock holder ID.
		 * @param WC_Product|null $product The holder, when known.
		 * @param bool            $created Whether this is a new product's first stock.
		 * @return array{source:int,ref:int,variation:int}
		 */
		private static function source_for( $holder, $product, $created ) {
			if ( isset( self::$armed[ $holder ] ) ) {
				$context = self::$armed[ $holder ];
				unset( self::$armed[ $holder ] );
				return $context;
			}
			if ( self::$named ) {
				return end( self::$named );
			}
			if ( $created ) {
				return array( 'source' => Brikpanel_Stock_History_Store::SOURCE_CREATED, 'ref' => 0, 'variation' => 0 );
			}
			foreach ( self::action_sources() as $hook => $source ) {
				if ( doing_action( $hook ) ) {
					return array( 'source' => $source, 'ref' => 0, 'variation' => 0 );
				}
			}
			if ( defined( 'WP_CLI' ) && WP_CLI ) {
				return array( 'source' => Brikpanel_Stock_History_Store::SOURCE_CLI, 'ref' => 0, 'variation' => 0 );
			}
			if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
				return array( 'source' => Brikpanel_Stock_History_Store::SOURCE_CRON, 'ref' => 0, 'variation' => 0 );
			}
			if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
				return array( 'source' => Brikpanel_Stock_History_Store::SOURCE_API, 'ref' => 0, 'variation' => 0 );
			}
			return array( 'source' => Brikpanel_Stock_History_Store::SOURCE_OTHER, 'ref' => 0, 'variation' => 0 );
		}

		/**
		 * Admin actions that change stock, by the source they mean. BrikPanel's
		 * own come first: its editor's save also runs WordPress's save_post.
		 *
		 * @return array<string,int>
		 */
		public static function action_sources() {
			return array(
				'wp_ajax_brikpanel_quick_edit_product'       => Brikpanel_Stock_History_Store::SOURCE_LIST,
				'wp_ajax_brikpanel_save_variation'           => Brikpanel_Stock_History_Store::SOURCE_LIST,
				'wp_ajax_brikpanel_inline_edit'              => Brikpanel_Stock_History_Store::SOURCE_LIST,
				'wp_ajax_brikpanel_bulk_job_process'         => Brikpanel_Stock_History_Store::SOURCE_BULK,
				'wp_ajax_brikpanel_save_product'             => Brikpanel_Stock_History_Store::SOURCE_EDITOR,
				'wp_ajax_brikpanel_duplicate_product'        => Brikpanel_Stock_History_Store::SOURCE_CREATED,
				'woocommerce_process_product_meta'           => Brikpanel_Stock_History_Store::SOURCE_WC_EDITOR,
				'wp_ajax_woocommerce_save_variations'        => Brikpanel_Stock_History_Store::SOURCE_WC_EDITOR,
				'wp_ajax_woocommerce_bulk_edit_variations'   => Brikpanel_Stock_History_Store::SOURCE_WC_EDITOR,
				// Quick edit and bulk edit on WordPress's products list (both
				// save inside this WooCommerce action).
				'woocommerce_product_bulk_and_quick_edit'    => Brikpanel_Stock_History_Store::SOURCE_WC_EDITOR,
				'wp_ajax_inline-save'                        => Brikpanel_Stock_History_Store::SOURCE_WC_EDITOR,
				'wp_ajax_woocommerce_do_ajax_product_import' => Brikpanel_Stock_History_Store::SOURCE_IMPORT,
				'admin_action_duplicate_product'             => Brikpanel_Stock_History_Store::SOURCE_CREATED,
			);
		}

		// =====================================================================
		// HELPERS
		// =====================================================================

		/**
		 * Whether the running WooCommerce is older than a version (unknown
		 * counts as current).
		 *
		 * @param string $version Version.
		 * @return bool
		 */
		private static function wc_older_than( $version ) {
			if ( ! isset( self::$wc_older[ $version ] ) ) {
				self::$wc_older[ $version ] = defined( 'WC_VERSION' ) && version_compare( WC_VERSION, $version, '<' );
			}
			return self::$wc_older[ $version ];
		}

		/**
		 * The ID of the product whose own stock this is, 0 to ignore it (a
		 * variation that sells from its parent's stock, a translation that
		 * mirrors its original).
		 *
		 * @param WC_Product|mixed $product Product.
		 * @return int
		 */
		private static function holder_of( $product ) {
			if ( ! is_object( $product ) || ! method_exists( $product, 'get_stock_managed_by_id' ) ) {
				return 0;
			}
			$holder = (int) $product->get_stock_managed_by_id();
			if ( ! $holder || self::skip_product_id( $holder ) ) {
				return 0;
			}
			return $holder;
		}

		/**
		 * The product's ID when this hook is about its own stock, else 0. The
		 * save hooks fire for the object being saved: a variation that sells
		 * from its parent's stock writes a stock of its own that means nothing
		 * (WooCommerce announces the parent's real change separately).
		 *
		 * @param WC_Product|mixed $product Product.
		 * @return int
		 */
		private static function own_stock_id( $product ) {
			$holder = self::holder_of( $product );
			return ( $holder && $holder === (int) $product->get_id() ) ? $holder : 0;
		}

		/**
		 * Whether a product's stock is not recorded: a WPML translation (its
		 * stock mirrors the original's, which is recorded).
		 *
		 * @param int $product_id Product ID.
		 * @return bool
		 */
		private static function skip_product_id( $product_id ) {
			if ( ! function_exists( 'brikpanel_wpml_original_of' ) ) {
				return false;
			}
			$original = (int) brikpanel_wpml_original_of( $product_id );
			if ( ! $original ) {
				return false;
			}
			$top = (int) wp_get_post_parent_id( $product_id );
			return $original !== ( $top ? $top : (int) $product_id );
		}

		/**
		 * The stock as the database holds it right now (null when not set).
		 *
		 * @param int $product_id Product ID.
		 * @return float|null
		 */
		private static function stored_qty( $product_id ) {
			global $wpdb;
			$value = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_stock' LIMIT 1", $product_id ) );
			if ( null === $value || '' === $value ) {
				return null;
			}
			return (float) $value;
		}

		/**
		 * The person to write down: a staff member's ID, else 0.
		 *
		 * @return int
		 */
		private static function staff_id() {
			$user = get_current_user_id();
			if ( ! $user ) {
				return 0;
			}
			return ( current_user_can( 'edit_products' ) || current_user_can( 'edit_shop_orders' ) ) ? (int) $user : 0;
		}

		/**
		 * Whether the table exists, plus the once-a-request housekeeping.
		 *
		 * @return bool
		 */
		private static function table_ready() {
			if ( ! Brikpanel_Stock_History_Store::table_exists() ) {
				return false;
			}
			if ( ! self::$housekept ) {
				self::$housekept = true;
				self::maybe_prune_inline();
			}
			return true;
		}

		/**
		 * Room for one more row today. At the cap: one note row, then nothing
		 * until the next day (UTC).
		 *
		 * @return bool
		 */
		private static function room_today() {
			$day = gmdate( 'Y-m-d', Brikpanel_Stock_History_Store::time() );
			if ( null === self::$today || self::$today['day'] !== $day ) {
				$since       = $day . ' 00:00:00';
				self::$today = array(
					'day'   => $day,
					'count' => Brikpanel_Stock_History_Store::count_since( $since ),
					'full'  => Brikpanel_Stock_History_Store::has_source_since( Brikpanel_Stock_History_Store::SOURCE_LIMIT, $since ),
				);
			}
			if ( self::$today['full'] ) {
				return false;
			}
			if ( self::$today['count'] < self::daily_cap() ) {
				return true;
			}
			self::$today['full'] = true;
			Brikpanel_Stock_History_Store::insert( array( 'source' => Brikpanel_Stock_History_Store::SOURCE_LIMIT ) );
			return false;
		}

		/** @return int Rows a day may add (filterable, clamped). */
		public static function daily_cap() {
			$cap = (int) apply_filters( 'brikpanel_stock_history_daily_cap', 30000 );
			return max( 1000, min( 200000, $cap ) );
		}

		/**
		 * At most once an hour (a transient), one small batch of what is due
		 * goes: the table keeps to its year and its row limit even where the
		 * nightly job never runs (2,000 rows an hour is more than the daily cap
		 * can add). Where the nightly job runs, this finds little or nothing.
		 */
		private static function maybe_prune_inline() {
			if ( false !== get_transient( 'brikpanel_stock_history_check' ) ) {
				return;
			}
			set_transient( 'brikpanel_stock_history_check', 1, HOUR_IN_SECONDS );
			try {
				Brikpanel_Stock_History_Store::prune( 0.0, self::INLINE_PRUNE_BATCH );
			} catch ( \Throwable $e ) {
				return;
			}
		}

		/** Forget everything this request remembered (tests). */
		public static function reset() {
			self::$pending   = array();
			self::$last_row  = array();
			self::$merge     = array();
			self::$armed     = array();
			self::$named     = array();
			self::$creating  = array();
			self::$today     = null;
			self::$off       = false;
			self::$housekept = false;
		}
	}
}
