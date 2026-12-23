<?php
/**
 * Reading the courier's file: column names, numbers, dates, status words.
 *
 * @package CODSettlement
 */

defined( 'ABSPATH' ) || exit;

final class CODS_Importer {

	/**
	 * The fields a payout file can give us.
	 *
	 * @return array
	 */
	public static function fields() {
		return array(
			'order_ref'  => __( 'Order number or reference', 'codconfirmchat-cod-settlement-for-woocommerce' ),
			'awb'        => __( 'Tracking number (optional)', 'codconfirmchat-cod-settlement-for-woocommerce' ),
			'collected'  => __( 'Amount collected', 'codconfirmchat-cod-settlement-for-woocommerce' ),
			'fee'        => __( 'Courier fee (optional)', 'codconfirmchat-cod-settlement-for-woocommerce' ),
			'status'     => __( 'Delivery status (optional)', 'codconfirmchat-cod-settlement-for-woocommerce' ),
			'date'       => __( 'Date (optional)', 'codconfirmchat-cod-settlement-for-woocommerce' ),
		);
	}

	/**
	 * Header names we recognise, English and Arabic.
	 *
	 * @return array
	 */
	public static function aliases() {
		return array(
			'order_ref' => array(
				'order', 'order id', 'order no', 'order number', 'order ref', 'order reference', 'reference',
				'ref', 'invoice', 'invoice number', 'merchant order', 'client order', 'orderno', 'order_id',
				'رقم الطلب', 'كود الطلب', 'الطلب', 'مرجع الطلب', 'رقم الاوردر', 'الاوردر', 'رقم الفاتورة', 'الفاتورة',
			),
			'awb'       => array(
				'awb', 'awb no', 'tracking', 'tracking number', 'tracking no', 'waybill', 'waybill number',
				'shipment', 'shipment number', 'shipment id', 'consignment', 'parcel', 'parcel id', 'barcode',
				'بوليصة', 'رقم البوليصة', 'رقم الشحنة', 'الشحنة', 'تتبع', 'رقم التتبع', 'باركود', 'رقم الارسالية',
			),
			'collected' => array(
				'collected', 'cod', 'cod amount', 'amount', 'amount collected', 'cash', 'cash collected',
				'total collected', 'collection', 'collect', 'value', 'total', 'net collected', 'paid amount',
				'المبلغ المحصل', 'المحصل', 'التحصيل', 'قيمة التحصيل', 'المبلغ', 'الكاش', 'الاجمالي', 'الإجمالي',
				'المبلغ المستلم', 'الدفع عند الاستلام',
			),
			'fee'       => array(
				'fee', 'fees', 'shipping fee', 'delivery fee', 'service fee', 'commission', 'charges',
				'deduction', 'courier fee', 'cod fee', 'shipping charges', 'الرسوم', 'العمولة', 'مصاريف الشحن',
				'الشحن', 'خصم', 'الاستقطاع', 'اجرة الشحن', 'أجرة الشحن',
			),
			'status'    => array(
				'status', 'state', 'delivery status', 'shipment status', 'order status', 'result',
				'الحالة', 'حالة التسليم', 'حالة الشحنة', 'الوضع', 'النتيجة',
			),
			'date'      => array(
				'date', 'delivery date', 'delivered at', 'settlement date', 'payout date', 'collected at',
				'created at', 'التاريخ', 'تاريخ التسليم', 'تاريخ التحصيل', 'تاريخ الشحن', 'يوم التحصيل',
			),
		);
	}

	/**
	 * Clean a header cell for comparison.
	 *
	 * @param string $header Raw header.
	 * @return string
	 */
	public static function normalize_header( $header ) {
		$h = str_replace( "\xEF\xBB\xBF", '', (string) $header );
		$h = self::normalize_digits( $h );
		$h = mb_strtolower( $h, 'UTF-8' );
		$h = preg_replace( '/[\x{064B}-\x{065F}\x{0670}]/u', '', $h ); // Arabic diacritics.
		$h = str_replace( array( 'ـ' ), '', $h ); // Tatweel.
		$h = preg_replace( '/[_\-\.\/\\\\]+/u', ' ', $h );
		$h = preg_replace( '/[^\p{L}\p{N} ]+/u', '', $h );
		$h = preg_replace( '/\s+/u', ' ', $h );
		return trim( $h );
	}

	/**
	 * Arabic-Indic and Persian digits to ASCII.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function normalize_digits( $value ) {
		$map = array(
			'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
			'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
			'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
			'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
		);
		return strtr( (string) $value, $map );
	}

	/**
	 * Read a CSV file into headers and rows.
	 *
	 * @param string $path File path.
	 * @return array
	 */
	public static function parse_file( $path ) {
		$out = array(
			'headers'   => array(),
			'rows'      => array(),
			'delimiter' => ',',
			'error'     => '',
		);

		if ( ! is_readable( $path ) ) {
			$out['error'] = __( 'The file could not be read.', 'codconfirmchat-cod-settlement-for-woocommerce' );
			return $out;
		}

		$handle = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			$out['error'] = __( 'The file could not be opened.', 'codconfirmchat-cod-settlement-for-woocommerce' );
			return $out;
		}

		$first = fgets( $handle );
		if ( false === $first ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$out['error'] = __( 'The file is empty.', 'codconfirmchat-cod-settlement-for-woocommerce' );
			return $out;
		}

		$counts = array(
			','  => substr_count( $first, ',' ),
			';'  => substr_count( $first, ';' ),
			"\t" => substr_count( $first, "\t" ),
			'|'  => substr_count( $first, '|' ),
		);
		arsort( $counts );
		$delimiter          = (string) key( $counts );
		$out['delimiter']   = $delimiter;

		rewind( $handle );
		$headers = fgetcsv( $handle, 0, $delimiter ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgetcsv
		if ( ! is_array( $headers ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$out['error'] = __( 'The first row could not be read as a header row.', 'codconfirmchat-cod-settlement-for-woocommerce' );
			return $out;
		}

		$out['headers'] = array_map( 'trim', array_map( 'strval', $headers ) );

		$rows = array();
		while ( false !== ( $row = fgetcsv( $handle, 0, $delimiter ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgetcsv
			if ( ! is_array( $row ) ) {
				continue;
			}
			$cells = array_map( 'trim', array_map( 'strval', $row ) );
			if ( 1 === count( $cells ) && '' === $cells[0] ) {
				continue; // Blank line.
			}
			$rows[] = $cells;
			if ( count( $rows ) > 5000 ) {
				break;
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$out['rows'] = $rows;
		if ( empty( $rows ) ) {
			$out['error'] = __( 'The file has a header row but no data rows.', 'codconfirmchat-cod-settlement-for-woocommerce' );
		}

		return $out;
	}

	/**
	 * Best guess at which column is which field.
	 *
	 * @param array $headers Header row.
	 * @return array field => column index or -1.
	 */
	public static function guess_mapping( $headers ) {
		$aliases = self::aliases();

		$clean = array();
		foreach ( $headers as $i => $header ) {
			$clean[ $i ] = self::normalize_header( $header );
		}

		// Score every field against every column, then let the strongest pairs win.
		$pairs = array();
		foreach ( $aliases as $field => $names ) {
			foreach ( $clean as $i => $header ) {
				if ( '' === $header ) {
					continue;
				}
				foreach ( $names as $name ) {
					$needle = self::normalize_header( $name );
					if ( '' === $needle ) {
						continue;
					}
					$score = 0;
					if ( $header === $needle ) {
						$score = 300 + strlen( $needle );
					} elseif ( 0 === strpos( $header, $needle ) ) {
						$score = 200 + strlen( $needle );
					} elseif ( false !== strpos( $header, $needle ) ) {
						$score = 100 + strlen( $needle );
					}
					if ( $score > 0 ) {
						$pairs[] = array(
							'field' => $field,
							'index' => $i,
							'score' => $score,
						);
					}
				}
			}
		}

		usort(
			$pairs,
			function ( $a, $b ) {
				return $b['score'] <=> $a['score'];
			}
		);

		$map  = array_fill_keys( array_keys( $aliases ), -1 );
		$used = array();

		foreach ( $pairs as $pair ) {
			if ( -1 !== $map[ $pair['field'] ] ) {
				continue;
			}
			if ( isset( $used[ $pair['index'] ] ) ) {
				continue;
			}
			$map[ $pair['field'] ]  = $pair['index'];
			$used[ $pair['index'] ] = $pair['field'];
		}

		return $map;
	}

	/**
	 * Read a money cell, whatever the file does with separators and digits.
	 *
	 * @param string $raw Raw cell.
	 * @return float|null
	 */
	public static function parse_amount( $raw ) {
		$s = self::normalize_digits( (string) $raw );
		$s = str_replace( array( '٫', '٬' ), array( '.', ',' ), $s );
		$s = preg_replace( '/[^\d,.\-]/u', '', $s );
		if ( null === $s || '' === $s || '-' === $s ) {
			return null;
		}

		$negative = ( '-' === substr( $s, 0, 1 ) );
		$s        = str_replace( '-', '', $s );
		if ( '' === $s ) {
			return null;
		}

		$has_comma = false !== strpos( $s, ',' );
		$has_dot   = false !== strpos( $s, '.' );

		if ( $has_comma && $has_dot ) {
			if ( strrpos( $s, ',' ) > strrpos( $s, '.' ) ) {
				$s = str_replace( '.', '', $s );
				$s = str_replace( ',', '.', $s );
			} else {
				$s = str_replace( ',', '', $s );
			}
		} elseif ( $has_comma ) {
			$parts = explode( ',', $s );
			if ( 2 === count( $parts ) && strlen( $parts[1] ) <= 2 ) {
				$s = $parts[0] . '.' . $parts[1];
			} else {
				$s = str_replace( ',', '', $s );
			}
		}

		$value = (float) $s;
		return $negative ? -$value : $value;
	}

	/**
	 * Read a date cell in the formats couriers actually export.
	 *
	 * @param string $raw    Raw cell.
	 * @param string $order  dmy or mdy, used when the value is ambiguous.
	 * @return string|null Y-m-d.
	 */
	public static function parse_date( $raw, $order = 'dmy' ) {
		$s = trim( self::normalize_digits( (string) $raw ) );
		if ( '' === $s ) {
			return null;
		}

		// Excel serial date.
		if ( preg_match( '/^\d{5}$/', $s ) ) {
			$stamp = ( (int) $s - 25569 ) * DAY_IN_SECONDS;
			return gmdate( 'Y-m-d', $stamp );
		}

		$s = preg_replace( '/[Tt]\d{2}:\d{2}.*$/', '', $s );
		$s = preg_replace( '/\s+\d{1,2}:\d{2}(:\d{2})?\s*(am|pm)?$/i', '', $s );
		$s = trim( preg_replace( '/[.\/]/', '-', $s ) );
		$s = preg_replace( '/\s+/', ' ', $s );

		$parts = preg_split( '/-/', $s );
		if ( 3 === count( $parts ) ) {
			$parts[2] = substr( $parts[2], 0, 4 );
			$a        = (int) $parts[0];
			$b        = (int) $parts[1];
			$c        = (int) $parts[2];

			if ( 4 === strlen( $parts[0] ) ) {
				$y = $a;
				$m = $b;
				$d = $c;
			} elseif ( $a > 12 ) {
				$d = $a;
				$m = $b;
				$y = $c;
			} elseif ( $b > 12 ) {
				$m = $a;
				$d = $b;
				$y = $c;
			} elseif ( 'mdy' === $order ) {
				$m = $a;
				$d = $b;
				$y = $c;
			} else {
				$d = $a;
				$m = $b;
				$y = $c;
			}

			if ( $y < 100 ) {
				$y += 2000;
			}
			if ( $m >= 1 && $m <= 12 && $d >= 1 && $d <= 31 && checkdate( $m, $d, $y ) ) {
				return sprintf( '%04d-%02d-%02d', $y, $m, $d );
			}
		}

		$stamp = strtotime( $s );
		if ( false !== $stamp ) {
			return gmdate( 'Y-m-d', $stamp );
		}

		return null;
	}

	/**
	 * delivered, returned, or other.
	 *
	 * @param string $raw Raw status cell.
	 * @return string
	 */
	public static function classify_status( $raw ) {
		$value = mb_strtolower( self::normalize_digits( (string) $raw ), 'UTF-8' );
		if ( '' === trim( $value ) ) {
			return 'other';
		}

		foreach ( CODS_Plugin::status_words( 'returned' ) as $word ) {
			if ( '' !== $word && false !== mb_strpos( $value, mb_strtolower( $word, 'UTF-8' ) ) ) {
				return 'returned';
			}
		}
		foreach ( CODS_Plugin::status_words( 'delivered' ) as $word ) {
			if ( '' !== $word && false !== mb_strpos( $value, mb_strtolower( $word, 'UTF-8' ) ) ) {
				return 'delivered';
			}
		}

		return 'other';
	}

	/**
	 * Human label for a status group.
	 *
	 * @param string $key delivered, returned or other.
	 * @return string
	 */
	public static function status_label( $key ) {
		switch ( $key ) {
			case 'delivered':
				return __( 'Delivered', 'codconfirmchat-cod-settlement-for-woocommerce' );
			case 'returned':
				return __( 'Returned or refused', 'codconfirmchat-cod-settlement-for-woocommerce' );
			default:
				return __( 'Unknown', 'codconfirmchat-cod-settlement-for-woocommerce' );
		}
	}

	/**
	 * Turn one raw row into a payout line and match it.
	 *
	 * @param array  $row      Cells.
	 * @param array  $map      field => column index.
	 * @param string $courier  Courier name as the merchant typed it.
	 * @param string $date_order dmy or mdy.
	 * @return array
	 */
	public static function build_line( $row, $map, $courier, $date_order ) {
		$cell = function ( $field ) use ( $row, $map ) {
			$index = isset( $map[ $field ] ) ? (int) $map[ $field ] : -1;
			return ( $index >= 0 && isset( $row[ $index ] ) ) ? $row[ $index ] : '';
		};

		$line = array(
			'courier'     => $courier,
			'order_ref'   => trim( (string) $cell( 'order_ref' ) ),
			'awb'         => trim( (string) $cell( 'awb' ) ),
			'collected'   => self::parse_amount( $cell( 'collected' ) ),
			'fee'         => self::parse_amount( $cell( 'fee' ) ),
			'raw_status'  => trim( (string) $cell( 'status' ) ),
			'line_date'   => self::parse_date( $cell( 'date' ), $date_order ),
			'match_state' => 'not_found',
			'match_note'  => '',
		);

		if ( null === $line['collected'] ) {
			$line['match_note'] = __( 'No amount could be read in the collected column.', 'codconfirmchat-cod-settlement-for-woocommerce' );
		}
		if ( null === $line['fee'] ) {
			$line['fee'] = 0.0;
		}
		$line['line_status'] = self::classify_status( $line['raw_status'] );
		$line['day']         = null === $line['line_date'] ? current_time( 'Y-m-d' ) : $line['line_date'];

		if ( '' === $line['order_ref'] && '' === $line['awb'] ) {
			$line['match_note'] = __( 'The row has neither an order number nor a tracking number.', 'codconfirmchat-cod-settlement-for-woocommerce' );
			return $line;
		}

		$order_id = CODS_Settlement::find_order( $line['order_ref'], $line['awb'] );
		if ( ! $order_id ) {
			$line['match_note'] = sprintf(
				/* translators: %s: the reference from the file. */
				__( 'No order on this site matches "%s".', 'codconfirmchat-cod-settlement-for-woocommerce' ),
				'' !== $line['order_ref'] ? $line['order_ref'] : $line['awb']
			);
			return $line;
		}

		$context = CODS_Settlement::order_context( $order_id );
		$line['order_id']    = $order_id;
		$line['governorate'] = $context['governorate'];
		$line['order_total'] = $context['total'];
		$line['cost']        = $context['cost'];
		$line['currency']    = $context['currency'];
		$line['match_state'] = 'matched';

		if ( null !== $line['collected'] && null !== $context['total'] ) {
			$tolerance = (float) CODS_Plugin::settings()['tolerance'];
			$diff      = (float) $line['collected'] - (float) $context['total'];
			if ( abs( $diff ) > $tolerance ) {
				$line['match_state'] = 'mismatch';
				$line['match_note']  = sprintf(
					/* translators: 1: collected amount, 2: order total. */
					__( 'Collected %1$s but the order total is %2$s.', 'codconfirmchat-cod-settlement-for-woocommerce' ),
					(string) $line['collected'],
					(string) $context['total']
				);
			}
		}

		return $line;
	}

	/**
	 * Preview without writing anything.
	 *
	 * @param array  $rows       Rows from parse_file.
	 * @param array  $map        field => column index.
	 * @param string $courier    Courier name.
	 * @param string $date_order dmy or mdy.
	 * @return array
	 */
	public static function preview( $rows, $map, $courier, $date_order ) {
		$lines = array();
		$count = array(
			'matched'   => 0,
			'mismatch'  => 0,
			'not_found' => 0,
		);

		foreach ( $rows as $row ) {
			$line = self::build_line( $row, $map, $courier, $date_order );
			if ( isset( $count[ $line['match_state'] ] ) ) {
				++$count[ $line['match_state'] ];
			}
			$lines[] = $line;
		}

		return array(
			'lines' => $lines,
			'count' => $count,
		);
	}

	/**
	 * Write the previewed lines.
	 *
	 * @param array $lines Lines from preview.
	 * @return array Counts.
	 */
	public static function run_import( $lines ) {
		$batch = CODS_Settlement::new_batch();
		$out   = array(
			'batch'      => $batch,
			'saved'      => 0,
			'duplicate'  => 0,
			'matched'    => 0,
			'mismatch'   => 0,
			'not_found'  => 0,
			'failed'     => 0,
		);

		foreach ( $lines as $line ) {
			$line['batch'] = $batch;
			$id            = CODS_Settlement::insert_line( $line );

			if ( 'duplicate' === $id ) {
				++$out['duplicate'];
				continue;
			}
			if ( ! $id ) {
				++$out['failed'];
				continue;
			}

			++$out['saved'];
			if ( 'matched' === $line['match_state'] ) {
				++$out['matched'];
			} elseif ( 'mismatch' === $line['match_state'] ) {
				++$out['mismatch'];
			} else {
				++$out['not_found'];
			}

			if ( ! empty( $line['order_id'] ) ) {
				CODS_Settlement::apply_to_order( (int) $line['order_id'], $line );
			}
		}

		return $out;
	}
}
