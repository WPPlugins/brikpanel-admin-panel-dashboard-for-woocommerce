<?php
/**
 * Stock history: the table and every read and write of it.
 *
 * One row per change of a stock quantity: which product's stock moved
 * (holder_id: the product, or the variation that keeps its own stock), the
 * product it belongs to (product_id, never 0), the variation involved
 * (variation_id: the holder itself, or the variation sold from its parent's
 * shared stock), the time (UTC), the quantity before and after (NULL while
 * stock was not tracked), who did it (a staff member's user ID, 0 for a
 * customer's order or the system), why (source, a small number) and what it
 * points at (ref_id: an order, a stock order).
 *
 * Sizes are kept small on purpose (owner, 29 Nov 2026: the log must never grow
 * the site's database out of hand): rows older than a year go, the table keeps
 * at most BRIKPANEL_STOCK_HISTORY_MAX_ROWS rows, and a day records at most
 * BRIKPANEL_STOCK_HISTORY_DAILY_CAP of them (see the recorder). Lists page by
 * id (newest first), never with OFFSET or a COUNT per page.
 *
 * @package BrikPanel
 * @since   3.3.59
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Brikpanel_Stock_History_Store' ) ) {

	class Brikpanel_Stock_History_Store {

		// Sources. A number is never reused for something else: old rows keep it.
		const SOURCE_OTHER      = 0;
		const SOURCE_SOLD       = 1;
		const SOURCE_RESTORED   = 2;
		const SOURCE_REFUND     = 3;
		const SOURCE_ORDER_EDIT = 4;
		const SOURCE_LIST       = 5;
		const SOURCE_BULK       = 6;
		const SOURCE_EDITOR     = 7;
		const SOURCE_WC_EDITOR  = 8;
		const SOURCE_IMPORT     = 9;
		const SOURCE_API        = 10;
		const SOURCE_CLI        = 11;
		const SOURCE_PO         = 12;
		const SOURCE_SHEETS     = 13;
		const SOURCE_RETURN     = 14;
		const SOURCE_CREATED    = 15;
		const SOURCE_LIMIT      = 16;
		const SOURCE_CRON       = 17;

		/** Rows deleted per DELETE while pruning. */
		const PRUNE_BATCH = 5000;

		/** @var bool[] Whether the table exists, by table name (a network switches sites mid-request). */
		private static $table_ok = array();

		/** Forget what this request remembered (tests, site switches). */
		public static function flush() {
			self::$table_ok = array();
		}

		/** @return string */
		public static function table() {
			global $wpdb;
			return $wpdb->prefix . 'brikpanel_stock_history';
		}

		/**
		 * The table, for dbDelta (brikpanel_create_table() runs it on every
		 * version bump; ensure_table() covers the time before that).
		 *
		 * @return string
		 */
		public static function schema_sql() {
			global $wpdb;
			$table = self::table();
			return "CREATE TABLE {$table} (
				id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
				holder_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				product_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				variation_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				created_gmt DATETIME NOT NULL,
				old_qty DECIMAL(15,4) NULL DEFAULT NULL,
				new_qty DECIMAL(15,4) NULL DEFAULT NULL,
				user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				source TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
				ref_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				KEY idx_product (product_id, id),
				KEY idx_holder (holder_id, id),
				KEY idx_user (user_id, id),
				KEY idx_source (source, id),
				KEY idx_created (created_gmt)
			) {$wpdb->get_charset_collate()};";
		}

		/**
		 * Creates the table when it is missing (the screens and the tests call
		 * it; the recorder only checks, so a checkout never runs dbDelta).
		 *
		 * @return bool Whether the table is there.
		 */
		public static function ensure_table() {
			global $wpdb;
			$table = self::table();
			if ( ! empty( self::$table_ok[ $table ] ) ) {
				return true;
			}
			if ( ! self::table_exists() ) {
				require_once ABSPATH . 'wp-admin/includes/upgrade.php';
				dbDelta( self::schema_sql() );
				unset( self::$table_ok[ $table ] );
			}
			return self::table_exists();
		}

		/**
		 * Whether the table exists (one SHOW TABLES per table per request).
		 *
		 * @return bool
		 */
		public static function table_exists() {
			global $wpdb;
			$table = self::table();
			if ( ! isset( self::$table_ok[ $table ] ) ) {
				self::$table_ok[ $table ] = ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) );
			}
			return self::$table_ok[ $table ];
		}

		/** @return int Rows the table may hold (filterable, clamped). */
		public static function max_rows() {
			$max = (int) apply_filters( 'brikpanel_stock_history_max_rows', 250000 );
			return max( 10000, min( 2000000, $max ) );
		}

		/** @return int Days a row is kept (filterable, clamped). */
		public static function retention_days() {
			$days = (int) apply_filters( 'brikpanel_stock_history_retention_days', 365 );
			return max( 7, min( 3650, $days ) );
		}

		/**
		 * The current Unix time (the tests move it with a filter).
		 *
		 * @return int
		 */
		public static function time() {
			return (int) apply_filters( 'brikpanel_stock_history_now', time() );
		}

		/**
		 * The current time for created_gmt (UTC).
		 *
		 * @return string
		 */
		public static function now() {
			return gmdate( 'Y-m-d H:i:s', self::time() );
		}

		// =====================================================================
		// WRITE
		// =====================================================================

		/**
		 * Adds a row. Errors stay quiet (a stock change must never fail, and a
		 * checkout's JSON must never carry a database message).
		 *
		 * @param array $row holder_id, product_id, variation_id, old_qty, new_qty, user_id, source, ref_id.
		 * @return int The new row's ID, 0 when it was not written.
		 */
		public static function insert( array $row ) {
			global $wpdb;
			$data = array(
				'holder_id'    => absint( $row['holder_id'] ?? 0 ),
				'product_id'   => absint( $row['product_id'] ?? 0 ),
				'variation_id' => absint( $row['variation_id'] ?? 0 ),
				'created_gmt'  => isset( $row['created_gmt'] ) ? (string) $row['created_gmt'] : self::now(),
				'user_id'      => absint( $row['user_id'] ?? 0 ),
				'source'       => min( 255, absint( $row['source'] ?? 0 ) ),
				'ref_id'       => absint( $row['ref_id'] ?? 0 ),
			);
			$formats = array( '%d', '%d', '%d', '%s', '%d', '%d', '%d' );
			foreach ( array( 'old_qty', 'new_qty' ) as $key ) {
				if ( isset( $row[ $key ] ) && null !== $row[ $key ] ) {
					$data[ $key ] = number_format( (float) $row[ $key ], 4, '.', '' );
					$formats[]    = '%s';
				}
			}
			$was = $wpdb->suppress_errors( true );
			try {
				$ok = $wpdb->insert( self::table(), $data, $formats );
			} finally {
				$wpdb->suppress_errors( $was );
			}
			return $ok ? (int) $wpdb->insert_id : 0;
		}

		/**
		 * Changes some columns of a row (the recorder tags a row written a
		 * moment earlier in the same request).
		 *
		 * @param int   $id     Row ID.
		 * @param array $fields Column => value (only the integer columns and new_qty).
		 * @return bool
		 */
		public static function update( $id, array $fields ) {
			global $wpdb;
			$id = absint( $id );
			if ( ! $id ) {
				return false;
			}
			$data    = array();
			$formats = array();
			foreach ( array( 'variation_id', 'user_id', 'source', 'ref_id' ) as $key ) {
				if ( array_key_exists( $key, $fields ) ) {
					$data[ $key ] = absint( $fields[ $key ] );
					$formats[]    = '%d';
				}
			}
			if ( array_key_exists( 'new_qty', $fields ) ) {
				$data['new_qty'] = null === $fields['new_qty'] ? null : number_format( (float) $fields['new_qty'], 4, '.', '' );
				$formats[]       = '%s';
			}
			if ( ! $data ) {
				return false;
			}
			$was = $wpdb->suppress_errors( true );
			try {
				$ok = false !== $wpdb->update( self::table(), $data, array( 'id' => $id ), $formats, array( '%d' ) );
			} finally {
				$wpdb->suppress_errors( $was );
			}
			return $ok;
		}

		/**
		 * Removes one row (the recorder's row for a change that, within the
		 * same request, went back to where it started).
		 *
		 * @param int $id Row ID.
		 * @return bool
		 */
		public static function delete_row( $id ) {
			global $wpdb;
			$id = absint( $id );
			if ( ! $id ) {
				return false;
			}
			$was = $wpdb->suppress_errors( true );
			try {
				$ok = (bool) $wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
			} finally {
				$wpdb->suppress_errors( $was );
			}
			return $ok;
		}

		// =====================================================================
		// READ
		// =====================================================================

		/**
		 * Rows written since a UTC moment (the daily cap's count; the date index
		 * makes it a short range scan).
		 *
		 * @param string $since_gmt 'Y-m-d H:i:s' UTC.
		 * @return int
		 */
		public static function count_since( $since_gmt ) {
			global $wpdb;
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE created_gmt >= %s', self::table(), $since_gmt ) );
		}

		/**
		 * Whether a row of this source exists since a UTC moment.
		 *
		 * @param int    $source    Source code.
		 * @param string $since_gmt 'Y-m-d H:i:s' UTC.
		 * @return bool
		 */
		public static function has_source_since( $source, $since_gmt ) {
			global $wpdb;
			return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE source = %d AND created_gmt >= %s ORDER BY id DESC LIMIT 1', self::table(), absint( $source ), $since_gmt ) );
		}

		/**
		 * One page of rows, newest first, paged by id.
		 *
		 * @param array $args {
		 *     @type int    $product_id   Rows of this product (all its variations).
		 *     @type int    $holder_id    Rows of this stock holder only (one variation).
		 *     @type int    $user_id      Rows by this person (-1 for any, 0 for customers and the system).
		 *     @type int    $source       Rows of this source (-1 for any).
		 *     @type string $from_gmt     Rows at or after this UTC moment.
		 *     @type string $to_gmt       Rows before this UTC moment.
		 *     @type int    $before_id    Older page: rows with a smaller id.
		 *     @type int    $after_id     Newer page: rows with a larger id.
		 *     @type int    $limit        Rows per page (1-100, default 25).
		 * }
		 * @return array{rows: array[], older: bool, newer: bool}
		 */
		public static function query( array $args ) {
			global $wpdb;
			$table = self::table();
			$limit = max( 1, min( 100, (int) ( $args['limit'] ?? 25 ) ) );

			$holder  = absint( $args['holder_id'] ?? 0 );
			$product = $holder ? 0 : absint( $args['product_id'] ?? 0 );
			$user    = isset( $args['user_id'] ) ? (int) $args['user_id'] : -1;
			$source  = isset( $args['source'] ) ? (int) $args['source'] : -1;

			// A date range becomes an id range through the date index, so any
			// mix of filters stays one (column, id) range.
			$low  = 0;
			$high = PHP_INT_MAX;
			if ( ! empty( $args['from_gmt'] ) ) {
				$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE created_gmt >= %s ORDER BY created_gmt ASC, id ASC LIMIT 1', $table, (string) $args['from_gmt'] ) );
				if ( null === $found ) {
					return array( 'rows' => array(), 'older' => false, 'newer' => false );
				}
				$low = (int) $found;
			}
			if ( ! empty( $args['to_gmt'] ) ) {
				$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE created_gmt < %s ORDER BY created_gmt DESC, id DESC LIMIT 1', $table, (string) $args['to_gmt'] ) );
				if ( null === $found ) {
					return array( 'rows' => array(), 'older' => false, 'newer' => false );
				}
				$high = (int) $found;
			}

			// Every filter is always in the query; an unused one is written so
			// MySQL folds it away ("0 = 0 OR ...", "-1 < 0 OR ..."), which keeps
			// the SQL a fixed string and lets the used filter's index work.
			$newer_page = ! empty( $args['after_id'] );
			if ( $newer_page ) {
				$low  = max( $low, absint( $args['after_id'] ) + 1 );
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT id, holder_id, product_id, variation_id, created_gmt, old_qty, new_qty, user_id, source, ref_id FROM %i
						WHERE ( %d = 0 OR holder_id = %d ) AND ( %d = 0 OR product_id = %d ) AND ( %d < 0 OR user_id = %d ) AND ( %d < 0 OR source = %d )
						AND id >= %d AND id <= %d ORDER BY id ASC LIMIT %d',
						$table, $holder, $holder, $product, $product, $user, max( 0, $user ), $source, max( 0, $source ), $low, $high, $limit + 1
					),
					ARRAY_A
				);
			} else {
				if ( ! empty( $args['before_id'] ) ) {
					$high = min( $high, absint( $args['before_id'] ) - 1 );
				}
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT id, holder_id, product_id, variation_id, created_gmt, old_qty, new_qty, user_id, source, ref_id FROM %i
						WHERE ( %d = 0 OR holder_id = %d ) AND ( %d = 0 OR product_id = %d ) AND ( %d < 0 OR user_id = %d ) AND ( %d < 0 OR source = %d )
						AND id >= %d AND id <= %d ORDER BY id DESC LIMIT %d',
						$table, $holder, $holder, $product, $product, $user, max( 0, $user ), $source, max( 0, $source ), $low, $high, $limit + 1
					),
					ARRAY_A
				);
			}
			$rows = is_array( $rows ) ? $rows : array();
			$more = count( $rows ) > $limit;
			if ( $more ) {
				array_pop( $rows );
			}
			if ( $newer_page ) {
				$rows = array_reverse( $rows );
			}
			return array(
				'rows'  => $rows,
				'older' => $newer_page ? true : $more,
				'newer' => $newer_page ? $more : ! empty( $args['before_id'] ),
			);
		}

		/**
		 * The people who appear in the history (for the person filter), at
		 * most 200 (a loose scan of the person index).
		 *
		 * @return int[]
		 */
		public static function people() {
			global $wpdb;
			$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT user_id FROM %i WHERE user_id > 0 LIMIT 200', self::table() ) );
			return array_map( 'intval', is_array( $ids ) ? $ids : array() );
		}

		// =====================================================================
		// PRUNE
		// =====================================================================

		/**
		 * The highest id that has to go: older than the retention, or outside
		 * the row limit counted from the newest id. 0 when nothing has to go.
		 *
		 * Ids only grow and rows only ever leave from the oldest end, so the
		 * row limit is a distance in ids: two index lookups, never a count or
		 * an OFFSET over the table.
		 *
		 * @return int
		 */
		public static function prune_boundary() {
			global $wpdb;
			$table = self::table();
			$ends  = $wpdb->get_row( $wpdb->prepare( 'SELECT MIN(id) AS low, MAX(id) AS high FROM %i', $table ), ARRAY_A );
			$low   = is_array( $ends ) ? (int) $ends['low'] : 0;
			$high  = is_array( $ends ) ? (int) $ends['high'] : 0;
			if ( $high <= 0 ) {
				return 0;
			}

			$cutoff     = gmdate( 'Y-m-d H:i:s', self::time() - self::retention_days() * DAY_IN_SECONDS );
			$first_kept = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE created_gmt >= %s ORDER BY created_gmt ASC, id ASC LIMIT 1', $table, $cutoff ) );
			// Nothing as new as the cutoff: everything is past the retention.
			$by_age  = null === $first_kept ? $high : max( 0, (int) $first_kept - 1 );
			$by_size = max( 0, $high - self::max_rows() );

			$boundary = max( $by_age, $by_size );
			return $boundary >= $low ? $boundary : 0;
		}

		/**
		 * Deletes what has to go, in batches, within a time budget (0 = one
		 * batch). Errors stay quiet: the recorder calls this inside ordinary
		 * requests.
		 *
		 * @param float $seconds Time budget.
		 * @param int   $batch   Rows per DELETE.
		 * @return bool Whether rows that have to go are left.
		 */
		public static function prune( $seconds = 20.0, $batch = self::PRUNE_BATCH ) {
			global $wpdb;
			if ( ! self::table_exists() ) {
				return false;
			}
			$was = $wpdb->suppress_errors( true );
			try {
				$boundary = self::prune_boundary();
				if ( $boundary <= 0 ) {
					return false;
				}
				$table = self::table();
				$batch = max( 100, min( 50000, (int) $batch ) );
				$start = microtime( true );
				do {
					$deleted = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id <= %d ORDER BY id ASC LIMIT %d', $table, $boundary, $batch ) );
				} while ( $batch === $deleted && ( microtime( true ) - $start ) < $seconds );
				return $batch === $deleted;
			} finally {
				$wpdb->suppress_errors( $was );
			}
		}
	}
}
