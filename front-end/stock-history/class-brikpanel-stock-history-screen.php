<?php
/**
 * Stock history: the Products > Stock history page, the product editor's
 * history window, and their requests.
 *
 * Seeing the history needs manage_woocommerce (it names staff members). The
 * page and the window draw rows the server has already formatted (dates in the
 * store's time zone and format, numbers through brikpanel_number(), names,
 * links), so the script only places text.
 *
 * @package BrikPanel
 * @since   3.3.59
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Brikpanel_Stock_History_Screen' ) ) {

	class Brikpanel_Stock_History_Screen {

		const PAGE  = 'brikpanel-stock-history';
		const NONCE = 'brikpanel_stock_history';

		/** Rows per page on the page and in the window. */
		const PER_PAGE = 25;

		/** Hooks (wp-admin only). */
		public static function init() {
			add_action( 'admin_menu', array( __CLASS__, 'register_page' ), 60 );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
			add_action( 'wp_ajax_brikpanel_sh_list', array( __CLASS__, 'ajax_list' ) );
			add_action( 'wp_ajax_brikpanel_sh_products', array( __CLASS__, 'ajax_products' ) );
		}

		/** @return bool Whether the current user may see stock history. */
		public static function can_view() {
			return current_user_can( 'manage_woocommerce' );
		}

		/** @return string The page's address. */
		public static function url( array $args = array() ) {
			return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
		}

		/** Products > Stock history. */
		public static function register_page() {
			$hook = add_submenu_page(
				'edit.php?post_type=product',
				__( 'Stock history', 'brikpanel' ),
				__( 'Stock history', 'brikpanel' ),
				'manage_woocommerce',
				self::PAGE,
				array( __CLASS__, 'render_page' )
			);
			if ( $hook ) {
				add_action(
					'load-' . $hook,
					static function () {
						Brikpanel_Stock_History_Store::ensure_table();
					}
				);
			}
		}

		// =====================================================================
		// ASSETS
		// =====================================================================

		/**
		 * The page's script and style, and the same pair on the product editor
		 * for its history window.
		 *
		 * @param string $hook Admin page hook.
		 */
		public static function enqueue( $hook ) {
			$hook      = (string) $hook;
			$on_page   = false !== strpos( $hook, self::PAGE );
			$on_editor = false !== strpos( $hook, 'brikpanel-product-editor' );
			if ( ( ! $on_page && ! $on_editor ) || ! self::can_view() ) {
				return;
			}

			$base = BRIKPANEL_URL . 'front-end/stock-history/';
			$path = BRIKPANEL_PATH . 'front-end/stock-history/';
			$ver  = static function ( $file ) use ( $path ) {
				return file_exists( $path . $file ) ? (string) filemtime( $path . $file ) : BRIKPANEL_VERSION;
			};

			$style_deps  = function_exists( 'brikpanel_narrow_deps' ) ? brikpanel_narrow_deps( array( 'ui' ), 'style' ) : array();
			$script_deps = array();
			if ( $on_page ) {
				$style_deps  = array_merge( $style_deps, function_exists( 'brikpanel_fit_table_dep' ) ? brikpanel_fit_table_dep( 'style' ) : array() );
				$script_deps = function_exists( 'brikpanel_fit_table_dep' ) ? brikpanel_fit_table_dep() : array();
			}
			wp_enqueue_style( 'brikpanel-stock-history', $base . 'brikpanel-stock-history.css', $style_deps, $ver( 'brikpanel-stock-history.css' ) );
			wp_enqueue_script( 'brikpanel-stock-history', $base . 'brikpanel-stock-history.js', $script_deps, $ver( 'brikpanel-stock-history.js' ), true );

			$config = array(
				'mode'     => $on_page ? 'page' : 'window',
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( self::NONCE ),
				'i18n'     => self::i18n(),
			);
			if ( $on_page ) {
				$config['sources'] = self::source_options();
				$config['people']  = self::people_options();
			}
			wp_localize_script( 'brikpanel-stock-history', 'brikpanelStockHistory', $config );
		}

		/**
		 * Every text the script shows.
		 *
		 * @return array<string,string>
		 */
		private static function i18n() {
			return array(
				'title'        => __( 'Stock history', 'brikpanel' ),
				'close'        => __( 'Close', 'brikpanel' ),
				'loading'      => __( 'Loading…', 'brikpanel' ),
				'empty'        => __( 'No stock changes recorded yet.', 'brikpanel' ),
				'empty_filter' => __( 'No stock changes match these filters.', 'brikpanel' ),
				'error'        => __( 'The history could not be loaded. Please try again.', 'brikpanel' ),
				'more'         => __( 'Show older changes', 'brikpanel' ),
				'no_products'  => __( 'No products found.', 'brikpanel' ),
			);
		}

		/**
		 * The reason filter's choices.
		 *
		 * @return array<int,array{value:int,label:string}>
		 */
		private static function source_options() {
			$out = array();
			foreach ( brikpanel_stock_history_source_labels() as $code => $label ) {
				if ( Brikpanel_Stock_History_Store::SOURCE_LIMIT === $code ) {
					continue;
				}
				$out[] = array(
					'value' => (int) $code,
					'label' => $label,
				);
			}
			return $out;
		}

		/**
		 * The person filter's choices: staff members who appear in the history,
		 * then "Customers and the system".
		 *
		 * @return array<int,array{value:int,label:string}>
		 */
		private static function people_options() {
			$out = array();
			if ( Brikpanel_Stock_History_Store::table_exists() ) {
				$ids = Brikpanel_Stock_History_Store::people();
				if ( $ids ) {
					foreach ( get_users( array( 'include' => $ids, 'fields' => array( 'ID', 'display_name' ), 'orderby' => 'display_name' ) ) as $user ) {
						$out[] = array(
							'value' => (int) $user->ID,
							'label' => (string) $user->display_name,
						);
					}
				}
			}
			$out[] = array(
				'value' => 0,
				'label' => __( 'Customers and the system', 'brikpanel' ),
			);
			return $out;
		}

		// =====================================================================
		// PAGE
		// =====================================================================

		/** Products > Stock history. */
		public static function render_page() {
			if ( ! self::can_view() ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to see the stock history.', 'brikpanel' ), 403 );
			}
			$retention = Brikpanel_Stock_History_Store::retention_days();
			$max_rows  = Brikpanel_Stock_History_Store::max_rows();
			?>
			<div class="wrap brikpanel-sh-wrap brikpanel-shell__page" id="brikpanel-stock-history">
				<div class="brikpanel-sh-header">
					<h1><?php esc_html_e( 'Stock history', 'brikpanel' ); ?></h1>
					<p class="brikpanel-sh-subtitle"><?php esc_html_e( 'Every change of a stock quantity: when, how much, by whom and why.', 'brikpanel' ); ?></p>
				</div>
				<?php brikpanel_header_end(); ?>

				<div class="brikpanel-sh-card brikpanel-sh-filters">
					<div class="brikpanel-filter-bar brikpanel-sh-filter-row">
						<div class="brikpanel-field brikpanel-sh-field brikpanel-sh-field-product">
							<label for="brikpanel-sh-product"><?php esc_html_e( 'Product', 'brikpanel' ); ?></label>
							<div class="brikpanel-sh-product-picker">
								<input type="search" class="brikpanel-control" id="brikpanel-sh-product" placeholder="<?php esc_attr_e( 'All products', 'brikpanel' ); ?>" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="brikpanel-sh-product-list" aria-autocomplete="list" />
								<div class="brikpanel-sh-product-list" id="brikpanel-sh-product-list" role="listbox" hidden></div>
							</div>
						</div>
						<div class="brikpanel-field brikpanel-sh-field">
							<label for="brikpanel-sh-person"><?php esc_html_e( 'By', 'brikpanel' ); ?></label>
							<select class="brikpanel-control" id="brikpanel-sh-person">
								<option value="-1"><?php esc_html_e( 'Everyone', 'brikpanel' ); ?></option>
							</select>
						</div>
						<div class="brikpanel-field brikpanel-sh-field">
							<label for="brikpanel-sh-source"><?php esc_html_e( 'Reason', 'brikpanel' ); ?></label>
							<select class="brikpanel-control" id="brikpanel-sh-source">
								<option value="-1"><?php esc_html_e( 'All reasons', 'brikpanel' ); ?></option>
							</select>
						</div>
						<div class="brikpanel-field brikpanel-sh-field">
							<label for="brikpanel-sh-from"><?php esc_html_e( 'From', 'brikpanel' ); ?></label>
							<input type="date" class="brikpanel-control" id="brikpanel-sh-from" />
						</div>
						<div class="brikpanel-field brikpanel-sh-field">
							<label for="brikpanel-sh-to"><?php esc_html_e( 'To', 'brikpanel' ); ?></label>
							<input type="date" class="brikpanel-control" id="brikpanel-sh-to" />
						</div>
					</div>
				</div>

				<div class="brikpanel-sh-card brikpanel-sh-table-card">
					<table class="brikpanel-sh-table brikpanel-fit-table" id="brikpanel-sh-table">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Date', 'brikpanel' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Product', 'brikpanel' ); ?></th>
								<th scope="col" class="brikpanel-sh-num"><?php echo esc_html_x( 'Change', 'stock history column: the quantity before and after', 'brikpanel' ); ?></th>
								<th scope="col"><?php esc_html_e( 'By', 'brikpanel' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Reason', 'brikpanel' ); ?></th>
							</tr>
						</thead>
						<tbody id="brikpanel-sh-tbody">
							<tr class="brikpanel-sh-message"><td colspan="5"><?php esc_html_e( 'Loading…', 'brikpanel' ); ?></td></tr>
						</tbody>
					</table>
					<div class="brikpanel-sh-pager" id="brikpanel-sh-pager" hidden>
						<button type="button" class="brikpanel-btn brikpanel-btn--secondary" id="brikpanel-sh-newer" disabled><?php esc_html_e( 'Newer', 'brikpanel' ); ?></button>
						<button type="button" class="brikpanel-btn brikpanel-btn--secondary" id="brikpanel-sh-older" disabled><?php esc_html_e( 'Older', 'brikpanel' ); ?></button>
					</div>
				</div>

				<p class="brikpanel-sh-note">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: number of days kept, 2: largest number of changes kept. */
							__( 'Changes are kept for %1$s days, at most the latest %2$s.', 'brikpanel' ),
							brikpanel_number( $retention ),
							brikpanel_number( $max_rows )
						)
					);
					?>
				</p>
			</div>
			<?php
		}

		// =====================================================================
		// REQUESTS
		// =====================================================================

		/** One page of the history (the page and the editor window). */
		public static function ajax_list() {
			check_ajax_referer( self::NONCE, 'nonce' );
			if ( ! self::can_view() ) {
				wp_send_json_error( array( 'message' => __( 'Permission denied.', 'brikpanel' ) ), 403 );
			}
			if ( ! Brikpanel_Stock_History_Store::ensure_table() ) {
				wp_send_json_success( array( 'rows' => array(), 'older' => false, 'newer' => false ) );
			}

			$args = array(
				'product_id' => isset( $_POST['product'] ) ? absint( wp_unslash( $_POST['product'] ) ) : 0,
				'holder_id'  => isset( $_POST['holder'] ) ? absint( wp_unslash( $_POST['holder'] ) ) : 0,
				'user_id'    => isset( $_POST['person'] ) ? (int) sanitize_text_field( wp_unslash( $_POST['person'] ) ) : -1,
				'source'     => isset( $_POST['source'] ) ? (int) sanitize_text_field( wp_unslash( $_POST['source'] ) ) : -1,
				'before_id'  => isset( $_POST['before'] ) ? absint( wp_unslash( $_POST['before'] ) ) : 0,
				'after_id'   => isset( $_POST['after'] ) ? absint( wp_unslash( $_POST['after'] ) ) : 0,
				'limit'      => self::PER_PAGE,
			);
			$from = isset( $_POST['from'] ) ? self::local_day_to_gmt( sanitize_text_field( wp_unslash( $_POST['from'] ) ), 0 ) : '';
			$to   = isset( $_POST['to'] ) ? self::local_day_to_gmt( sanitize_text_field( wp_unslash( $_POST['to'] ) ), 1 ) : '';
			if ( '' !== $from ) {
				$args['from_gmt'] = $from;
			}
			if ( '' !== $to ) {
				$args['to_gmt'] = $to;
			}

			$page = Brikpanel_Stock_History_Store::query( $args );
			$out  = array(
				'rows'  => self::format_rows( $page['rows'] ),
				'older' => (bool) $page['older'],
				'newer' => (bool) $page['newer'],
			);
			// The page opened from a product (the products list, the editor)
			// shows that product's name in its filter box.
			if ( $args['product_id'] ) {
				$out['product_name'] = self::product_name( $args['product_id'], 0 );
			}
			wp_send_json_success( $out );
		}

		/** Products for the page's product filter. */
		public static function ajax_products() {
			check_ajax_referer( self::NONCE, 'nonce' );
			if ( ! self::can_view() ) {
				wp_send_json_error( array( 'message' => __( 'Permission denied.', 'brikpanel' ) ), 403 );
			}
			$term = isset( $_POST['term'] ) ? sanitize_text_field( wp_unslash( $_POST['term'] ) ) : '';
			if ( brikpanel_strlen( $term ) < 2 ) {
				wp_send_json_success( array( 'products' => array() ) );
			}
			$store = WC_Data_Store::load( 'product' );
			$ids   = $store->search_products( $term, '', false, true, 20 );
			$out   = array();
			foreach ( array_filter( array_map( 'absint', (array) $ids ) ) as $id ) {
				$out[] = array(
					'id'   => $id,
					'name' => self::product_name( $id, 0 ),
				);
			}
			wp_send_json_success( array( 'products' => $out ) );
		}

		/**
		 * A store-time day ('Y-m-d') as the UTC moment it starts, or (offset 1)
		 * the moment the next day starts. '' for anything else.
		 *
		 * @param string $day    Day.
		 * @param int    $offset 0 or 1 days.
		 * @return string
		 */
		private static function local_day_to_gmt( $day, $offset ) {
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ) {
				return '';
			}
			try {
				$moment = new DateTimeImmutable( $day . ' 00:00:00', wp_timezone() );
				if ( $offset ) {
					$moment = $moment->modify( '+1 day' );
				}
				return $moment->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
			} catch ( Exception $e ) {
				return '';
			}
		}

		// =====================================================================
		// FORMATTING
		// =====================================================================

		/**
		 * Rows as the screens show them.
		 *
		 * @param array[] $rows Raw rows.
		 * @return array[]
		 */
		private static function format_rows( array $rows ) {
			if ( ! $rows ) {
				return array();
			}
			$product_ids = array();
			$user_ids    = array();
			foreach ( $rows as $row ) {
				$product_ids[] = (int) $row['product_id'];
				$product_ids[] = (int) $row['variation_id'];
				$user_ids[]    = (int) $row['user_id'];
			}
			$product_ids = array_values( array_filter( array_unique( $product_ids ) ) );
			if ( $product_ids ) {
				_prime_post_caches( $product_ids, false, true );
			}
			$names    = array();
			$user_ids = array_values( array_filter( array_unique( $user_ids ) ) );
			if ( $user_ids ) {
				foreach ( get_users( array( 'include' => $user_ids, 'fields' => array( 'ID', 'display_name' ) ) ) as $user ) {
					$names[ (int) $user->ID ] = (string) $user->display_name;
				}
			}

			$order_sources = array(
				Brikpanel_Stock_History_Store::SOURCE_SOLD,
				Brikpanel_Stock_History_Store::SOURCE_RESTORED,
				Brikpanel_Stock_History_Store::SOURCE_REFUND,
				Brikpanel_Stock_History_Store::SOURCE_RETURN,
				Brikpanel_Stock_History_Store::SOURCE_ORDER_EDIT,
			);

			$out = array();
			foreach ( $rows as $row ) {
				$source  = (int) $row['source'];
				$user_id = (int) $row['user_id'];
				$old     = null === $row['old_qty'] ? null : (float) $row['old_qty'];
				$new     = null === $row['new_qty'] ? null : (float) $row['new_qty'];
				$time    = strtotime( $row['created_gmt'] . ' UTC' );

				if ( $user_id ) {
					$who = isset( $names[ $user_id ] ) ? $names[ $user_id ] : __( 'Deleted user', 'brikpanel' );
				} elseif ( Brikpanel_Stock_History_Store::SOURCE_SOLD === $source ) {
					$who = __( 'Customer', 'brikpanel' );
				} else {
					$who = __( 'System', 'brikpanel' );
				}

				$ref_label = '';
				$ref_url   = '';
				$ref_id    = (int) $row['ref_id'];
				if ( $ref_id && in_array( $source, $order_sources, true ) ) {
					$order = wc_get_order( $ref_id );
					/* translators: %s: order number. */
					$ref_label = sprintf( __( 'Order #%s', 'brikpanel' ), $order ? $order->get_order_number() : $ref_id );
					if ( $order ) {
						$ref_url = brikpanel_wc_order_edit_url( $ref_id );
					}
				} elseif ( $ref_id && Brikpanel_Stock_History_Store::SOURCE_PO === $source ) {
					/* translators: %s: stock order number. */
					$ref_label = sprintf( __( 'Stock order #%s', 'brikpanel' ), $ref_id );
					$ref_url   = add_query_arg( array( 'page' => 'brikpanel-stock-orders', 'action' => 'edit', 'id' => $ref_id ), admin_url( 'admin.php' ) );
				}

				$product_id = (int) $row['product_id'];
				$out[]      = array(
					'id'          => (int) $row['id'],
					'date'        => $time ? wp_date( function_exists( 'brikpanel_datetime_format' ) ? brikpanel_datetime_format() : get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) : '',
					'product'     => $product_id ? self::product_name( $product_id, (int) $row['variation_id'] ) : '',
					'product_url' => $product_id ? self::product_url( $product_id ) : '',
					'old'         => self::qty( $old ),
					'new'         => self::qty( $new ),
					'delta'       => ( null !== $old && null !== $new ) ? self::delta( $new - $old ) : '',
					'direction'   => ( null !== $old && null !== $new ) ? ( $new > $old ? 'up' : 'down' ) : '',
					'who'         => $who,
					'reason'      => brikpanel_stock_history_source_label( $source ),
					'ref_label'   => $ref_label,
					'ref_url'     => $ref_url ? esc_url_raw( $ref_url ) : '',
					'note'        => Brikpanel_Stock_History_Store::SOURCE_LIMIT === $source,
				);
			}
			return $out;
		}

		/**
		 * A product's name; a variation's name carries its options.
		 *
		 * @param int $product_id   Product ID.
		 * @param int $variation_id Variation ID or 0.
		 * @return string
		 */
		private static function product_name( $product_id, $variation_id ) {
			$item = $variation_id ? wc_get_product( $variation_id ) : wc_get_product( $product_id );
			if ( $item ) {
				return wp_strip_all_tags( $item->get_name() );
			}
			/* translators: %d: product ID. */
			return sprintf( __( 'Deleted product #%d', 'brikpanel' ), $variation_id ? $variation_id : $product_id );
		}

		/**
		 * Where a product is edited. WordPress's own address: BrikPanel sends it
		 * on to its editor when that is in use, and it works when it is not.
		 *
		 * @param int $product_id Product ID.
		 * @return string
		 */
		private static function product_url( $product_id ) {
			if ( ! get_post( $product_id ) || ! current_user_can( 'edit_post', $product_id ) ) {
				return '';
			}
			return esc_url_raw( (string) get_edit_post_link( $product_id, 'raw' ) );
		}

		/**
		 * A quantity as the store writes numbers ("Not tracked" for NULL).
		 *
		 * @param float|null $qty Quantity.
		 * @return string
		 */
		private static function qty( $qty ) {
			if ( null === $qty ) {
				return __( 'Not tracked', 'brikpanel' );
			}
			return brikpanel_number( $qty, self::decimals( $qty ), true );
		}

		/**
		 * A change with its sign (+5, -3).
		 *
		 * @param float $delta Change.
		 * @return string
		 */
		private static function delta( $delta ) {
			$text = brikpanel_number( abs( $delta ), self::decimals( $delta ), true );
			return ( $delta > 0 ? '+' : '-' ) . $text;
		}

		/**
		 * Decimals a quantity needs (stock is whole for most stores).
		 *
		 * @param float $qty Quantity.
		 * @return int
		 */
		private static function decimals( $qty ) {
			return ( abs( $qty - round( $qty ) ) < 0.00001 ) ? 0 : 4;
		}
	}

	Brikpanel_Stock_History_Screen::init();
}
