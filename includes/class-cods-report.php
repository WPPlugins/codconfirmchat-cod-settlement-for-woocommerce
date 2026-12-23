<?php
/**
 * Numbers over the imported payout lines.
 *
 * The rows in the period are read once and added up in PHP: one query per
 * report however many lines there are, and no dependence on SQL dialect.
 *
 * @package CODSettlement
 */

defined( 'ABSPATH' ) || exit;

final class CODS_Report {

	/**
	 * Every line in the period, with only the columns the report needs.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array
	 */
	protected static function rows( $from, $to ) {
		global $wpdb;
		$table = CODS_Settlement::table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare(
				"SELECT line_status, collected, fee, cost, order_total, governorate, courier FROM {$table} WHERE day BETWEEN %s AND %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$from,
				$to
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Headline numbers for the period.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array
	 */
	public static function totals( $from, $to ) {
		$out = array(
			'lines'       => 0,
			'delivered'   => 0,
			'returned'    => 0,
			'other'       => 0,
			'collected'   => 0.0,
			'fees'        => 0.0,
			'net'         => 0.0,
			'expected'    => 0.0,
			'variance'    => 0.0,
			'cost'        => 0.0,
			'profit'      => 0.0,
			'cost_lines'  => 0,
			'return_rate' => 0.0,
		);

		foreach ( self::rows( $from, $to ) as $row ) {
			++$out['lines'];

			$status = (string) $row['line_status'];
			if ( 'delivered' === $status ) {
				++$out['delivered'];
			} elseif ( 'returned' === $status ) {
				++$out['returned'];
			} else {
				++$out['other'];
			}

			$out['collected'] += (float) $row['collected'];
			$out['fees']      += (float) $row['fee'];

			if ( null !== $row['order_total'] && '' !== $row['order_total'] ) {
				$out['expected'] += (float) $row['order_total'];
			}

			if ( null !== $row['cost'] && '' !== $row['cost'] ) {
				++$out['cost_lines'];
				if ( 'delivered' === $status ) {
					$out['cost'] += (float) $row['cost'];
				}
			}
		}

		$out['net']      = $out['collected'] - $out['fees'];
		$out['variance'] = $out['collected'] - $out['expected'];
		$out['profit']   = $out['net'] - $out['cost'];

		$judged = $out['delivered'] + $out['returned'];
		if ( $judged > 0 ) {
			$out['return_rate'] = round( 100 * $out['returned'] / $judged, 1 );
		}

		return $out;
	}

	/**
	 * One row per group.
	 *
	 * @param string $group governorate or courier.
	 * @param string $from  Y-m-d.
	 * @param string $to    Y-m-d.
	 * @param int    $limit How many rows.
	 * @return array
	 */
	public static function by( $group, $from, $to, $limit = 50 ) {
		if ( ! in_array( $group, array( 'governorate', 'courier' ), true ) ) {
			return array();
		}

		$buckets = array();

		foreach ( self::rows( $from, $to ) as $row ) {
			$label = (string) $row[ $group ];

			if ( ! isset( $buckets[ $label ] ) ) {
				$buckets[ $label ] = array(
					'label'       => $label,
					'lines'       => 0,
					'delivered'   => 0,
					'returned'    => 0,
					'collected'   => 0.0,
					'fees'        => 0.0,
					'cost'        => 0.0,
					'net'         => 0.0,
					'profit'      => 0.0,
					'return_rate' => 0.0,
				);
			}

			$bucket =& $buckets[ $label ];
			++$bucket['lines'];

			if ( 'delivered' === $row['line_status'] ) {
				++$bucket['delivered'];
				if ( null !== $row['cost'] && '' !== $row['cost'] ) {
					$bucket['cost'] += (float) $row['cost'];
				}
			} elseif ( 'returned' === $row['line_status'] ) {
				++$bucket['returned'];
			}

			$bucket['collected'] += (float) $row['collected'];
			$bucket['fees']      += (float) $row['fee'];

			unset( $bucket );
		}

		foreach ( $buckets as &$bucket ) {
			$bucket['net']    = $bucket['collected'] - $bucket['fees'];
			$bucket['profit'] = $bucket['net'] - $bucket['cost'];
			$judged           = $bucket['delivered'] + $bucket['returned'];
			$bucket['return_rate'] = $judged > 0 ? round( 100 * $bucket['returned'] / $judged, 1 ) : 0.0;
		}
		unset( $bucket );

		$rows = array_values( $buckets );
		usort(
			$rows,
			function ( $a, $b ) {
				return $b['net'] <=> $a['net'];
			}
		);

		return array_slice( $rows, 0, (int) $limit );
	}

	/**
	 * Net cash per day.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array day => net
	 */
	public static function daily_net( $from, $to ) {
		global $wpdb;
		$table = CODS_Settlement::table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare(
				"SELECT day, collected, fee FROM {$table} WHERE day BETWEEN %s AND %s ORDER BY day ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$from,
				$to
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$day = (string) $row['day'];
			if ( ! isset( $out[ $day ] ) ) {
				$out[ $day ] = 0.0;
			}
			$out[ $day ] += (float) $row['collected'] - (float) $row['fee'];
		}
		return $out;
	}
}
