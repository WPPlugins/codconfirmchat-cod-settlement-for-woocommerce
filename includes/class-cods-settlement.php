<?php
/**
 * Payout lines: storage, matching to orders, and the order-side record.
 *
 * @package CODSettlement
 */

defined( 'ABSPATH' ) || exit;

final class CODS_Settlement {

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'cods_payout_lines';
	}

	/**
	 * Create or upgrade the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			batch varchar(32) NOT NULL DEFAULT '',
			courier varchar(80) NOT NULL DEFAULT '',
			order_ref varchar(80) NOT NULL DEFAULT '',
			awb varchar(80) NOT NULL DEFAULT '',
			collected decimal(18,2) NOT NULL DEFAULT 0,
			fee decimal(18,2) NOT NULL DEFAULT 0,
			raw_status varchar(120) NOT NULL DEFAULT '',
			line_status varchar(20) NOT NULL DEFAULT 'other',
			line_date date DEFAULT NULL,
			day date DEFAULT NULL,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			match_state varchar(20) NOT NULL DEFAULT 'new',
			match_note varchar(190) NOT NULL DEFAULT '',
			governorate varchar(120) NOT NULL DEFAULT '',
			order_total decimal(18,2) DEFAULT NULL,
			cost decimal(18,2) DEFAULT NULL,
			currency varchar(8) NOT NULL DEFAULT '',
			line_hash char(32) NOT NULL DEFAULT '',
			imported_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY line_hash (line_hash),
			KEY batch (batch),
			KEY order_id (order_id),
			KEY match_state (match_state),
			KEY line_date (line_date),
			KEY day (day)
		) {$collate};";

		dbDelta( $sql );
		update_option( 'cods_db_version', CODS_VERSION, false );
	}

	/**
	 * A short id for one import run.
	 *
	 * @return string
	 */
	public static function new_batch() {
		return gmdate( 'YmdHis' ) . wp_rand( 100, 999 );
	}

	/**
	 * Stable hash so the same payout line is never counted twice.
	 *
	 * @param array $line Line data.
	 * @return string
	 */
	public static function line_hash( $line ) {
		$parts = array(
			strtolower( (string) $line['courier'] ),
			(string) $line['order_ref'],
			(string) $line['awb'],
			number_format( (float) $line['collected'], 2, '.', '' ),
			(string) $line['line_date'],
		);
		return md5( implode( '|', $parts ) );
	}

	/**
	 * Store one payout line.
	 *
	 * @param array $line Line data.
	 * @return int|string Row id, or 'duplicate'.
	 */
	public static function insert_line( $line ) {
		global $wpdb;

		$line['line_hash'] = self::line_hash( $line );
		$exists            = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE line_hash = %s', $line['line_hash'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( $exists ) {
			return 'duplicate';
		}

		$defaults = array(
			'batch'        => '',
			'courier'      => '',
			'order_ref'    => '',
			'awb'          => '',
			'collected'    => 0,
			'fee'          => 0,
			'raw_status'   => '',
			'line_status'  => 'other',
			'line_date'    => null,
			'day'          => current_time( 'Y-m-d' ),
			'order_id'     => 0,
			'match_state'  => 'new',
			'match_note'   => '',
			'governorate'  => '',
			'order_total'  => null,
			'cost'         => null,
			'currency'     => '',
			'imported_at'  => current_time( 'mysql' ),
		);
		$row      = array_merge( $defaults, $line );

		$formats = array( '%s', '%s', '%s', '%s', '%f', '%f', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%f', '%f', '%s', '%s' );
		$ok      = $wpdb->insert( self::table(), $row, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Update the match side of a line.
	 *
	 * @param int   $id    Line id.
	 * @param array $data  Columns to set.
	 * @return bool
	 */
	public static function update_line( $id, $data ) {
		global $wpdb;
		return false !== $wpdb->update( self::table(), $data, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * One line.
	 *
	 * @param int $id Line id.
	 * @return object|null
	 */
	public static function get_line( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Every line for one order, newest first.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	public static function lines_for_order( $order_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE order_id = %d ORDER BY id DESC', (int) $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Find the order a payout line refers to.
	 *
	 * @param string $ref The merchant order reference from the report.
	 * @param string $awb Optional tracking number.
	 * @return int Order id, or 0.
	 */
	public static function find_order( $ref, $awb = '' ) {
		$ref = trim( (string) $ref );

		if ( '' !== $ref && ctype_digit( $ref ) ) {
			$order = wc_get_order( (int) $ref );
			if ( $order instanceof WC_Order ) {
				return $order->get_id();
			}
		}

		if ( '' !== $ref ) {
			foreach ( array( '_order_number', '_alg_wc_custom_order_number', '_wcj_order_number', '_transaction_id' ) as $key ) {
				$found = self::meta_order_id( $key, $ref );
				if ( $found ) {
					return $found;
				}
			}
		}

		$awb = trim( (string) $awb );
		if ( '' !== $awb ) {
			foreach ( CODS_Plugin::awb_keys() as $key ) {
				$found = self::meta_order_id( $key, $awb );
				if ( $found ) {
					return $found;
				}
			}
		}

		return 0;
	}

	/**
	 * Look an order up by a meta value, whichever table the store uses.
	 *
	 * @param string $key   Meta key.
	 * @param string $value Meta value.
	 * @return int
	 */
	protected static function meta_order_id( $key, $value ) {
		global $wpdb;

		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		if ( $hpos ) {
			$table = $wpdb->prefix . 'wc_orders_meta';
			$id    = $wpdb->get_var( $wpdb->prepare( "SELECT order_id FROM {$table} WHERE meta_key = %s AND meta_value = %s LIMIT 1", $key, $value ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		} else {
			$id = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1", $key, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		}

		return (int) $id;
	}

	/**
	 * What we copy from the order at import time, so reports never need to join.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	public static function order_context( $order_id ) {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order ) {
			return array(
				'total'       => null,
				'currency'    => '',
				'governorate' => '',
				'cost'        => null,
			);
		}

		$state   = $order->get_shipping_state();
		$country = $order->get_shipping_country();
		if ( '' === (string) $state ) {
			$state   = $order->get_billing_state();
			$country = $order->get_billing_country();
		}
		$label = (string) $state;
		if ( '' !== $label && function_exists( 'WC' ) && WC()->countries ) {
			$states = WC()->countries->get_states( $country );
			if ( is_array( $states ) && isset( $states[ $state ] ) ) {
				$label = $states[ $state ];
			}
		}

		return array(
			'total'       => (float) $order->get_total(),
			'currency'    => $order->get_currency(),
			'governorate' => $label,
			'cost'        => self::order_cost( $order ),
		);
	}

	/**
	 * What the goods in this order cost the merchant, or null when no cost is set.
	 *
	 * @param WC_Order $order Order.
	 * @return float|null
	 */
	protected static function order_cost( $order ) {
		$cost  = 0.0;
		$known = false;

		foreach ( $order->get_items() as $item ) {
			$product_id = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
			$product    = wc_get_product( $product_id );
			if ( ! $product ) {
				continue;
			}
			$raw = $product->get_meta( '_cods_cost' );
			if ( '' === $raw && $product->get_parent_id() ) {
				$parent = wc_get_product( $product->get_parent_id() );
				if ( $parent ) {
					$raw = $parent->get_meta( '_cods_cost' );
				}
			}
			if ( '' !== $raw && null !== $raw ) {
				$known = true;
				$cost += (float) $raw * (int) $item->get_quantity();
			}
		}

		return $known ? $cost : null;
	}

	/**
	 * Write the settlement onto the order and leave a note.
	 *
	 * @param int   $order_id Order id.
	 * @param array $line     Line data.
	 * @return bool
	 */
	public static function apply_to_order( $order_id, $line ) {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		$net = (float) $line['collected'] - (float) $line['fee'];

		$order->update_meta_data( '_cods_settled', 'yes' );
		$order->update_meta_data( '_cods_status', (string) $line['line_status'] );
		$order->update_meta_data( '_cods_collected', wc_format_decimal( (float) $line['collected'] ) );
		$order->update_meta_data( '_cods_fee', wc_format_decimal( (float) $line['fee'] ) );
		$order->update_meta_data( '_cods_net', wc_format_decimal( $net ) );
		$order->update_meta_data( '_cods_courier', (string) $line['courier'] );
		$order->save();

		$settings = CODS_Plugin::settings();
		if ( 'yes' === $settings['show_order_notes'] ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: courier, 2: status, 3: collected amount, 4: fee, 5: net. */
					__( 'Courier settlement (%1$s): %2$s. Collected %3$s, fee %4$s, net %5$s.', 'codconfirmchat-cod-settlement-for-woocommerce' ),
					(string) $line['courier'],
					CODS_Importer::status_label( $line['line_status'] ),
					wp_strip_all_tags( wc_price( (float) $line['collected'], array( 'currency' => $order->get_currency() ) ) ),
					wp_strip_all_tags( wc_price( (float) $line['fee'], array( 'currency' => $order->get_currency() ) ) ),
					wp_strip_all_tags( wc_price( $net, array( 'currency' => $order->get_currency() ) ) )
				)
			);
		}

		return true;
	}

	/**
	 * Delete one import run.
	 *
	 * @param string $batch Batch id.
	 * @return int Rows deleted.
	 */
	public static function delete_batch( $batch ) {
		global $wpdb;
		$deleted = $wpdb->delete( self::table(), array( 'batch' => $batch ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (int) $deleted;
	}

	/**
	 * Lines that still need a human.
	 *
	 * @param int $limit How many.
	 * @return array
	 */
	public static function unmatched( $limit = 100 ) {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . " WHERE match_state IN ('not_found','mismatch') ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				(int) $limit
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Recent import runs.
	 *
	 * @return array
	 */
	public static function recent_batches() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT batch, courier, COUNT(*) AS lines, MIN(imported_at) AS imported_at FROM ' . self::table() . ' GROUP BY batch, courier ORDER BY imported_at DESC LIMIT 10' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return is_array( $rows ) ? $rows : array();
	}
}
