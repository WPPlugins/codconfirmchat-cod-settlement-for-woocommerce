<?php
/**
 * The screens: import, unmatched lines, report, settings.
 *
 * @package CODSettlement
 */

defined( 'ABSPATH' ) || exit;

final class CODS_Admin {

	/**
	 * Admin page slug.
	 */
	const SLUG = 'cods';

	/**
	 * Register the page under WooCommerce.
	 */
	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'COD Settlement', 'codconfirmchat-cod-settlement-for-woocommerce' ),
			__( 'COD Settlement', 'codconfirmchat-cod-settlement-for-woocommerce' ),
			'manage_woocommerce',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/* ------------------------------------------------------------------ Helpers */

	/**
	 * Where uploaded reports wait between steps.
	 *
	 * @return string
	 */
	protected static function temp_dir() {
		$uploads = wp_upload_dir();
		$dir     = trailingslashit( $uploads['basedir'] ) . 'cods-tmp';
		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		self::protect_dir( $dir );
		return $dir;
	}

	/**
	 * Close the working directory to direct requests.
	 *
	 * The reports carry buyer names, phone numbers and money. The file is
	 * deleted as soon as it has been read, and this keeps anything that is
	 * still there from being fetched by address: Apache is refused by the
	 * .htaccess rule, every server is refused by the index file and by the
	 * random name, and a server that ignores .htaccess still cannot list it.
	 *
	 * @param string $dir Directory.
	 * @return void
	 */
	protected static function protect_dir( $dir ) {
		$htaccess = trailingslashit( $dir ) . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$rules = "# Refuse every direct request.\n"
				. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";
			file_put_contents( $htaccess, $rules ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		$index = trailingslashit( $dir ) . 'index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	/**
	 * Remove report files left behind, once a day.
	 *
	 * A report is deleted the moment it has been read, so this only catches
	 * files from an interrupted import or from an older version.
	 *
	 * @return void
	 */
	public static function sweep() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( get_transient( 'cods_swept' ) ) {
			return;
		}

		set_transient( 'cods_swept', 1, DAY_IN_SECONDS );

		$dir = self::temp_dir();
		foreach ( (array) glob( trailingslashit( $dir ) . '*.csv' ) as $file ) {
			$stamp = @filemtime( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( ! $stamp || $stamp < time() - DAY_IN_SECONDS ) {
				@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			}
		}
	}

	/**
	 * Back to the page with a notice.
	 *
	 * @param array $args Query args.
	 */
	protected static function go( $args ) {
		$url = add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Money for display.
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency code.
	 * @return string
	 */
	protected static function money( $amount, $currency = '' ) {
		return wp_kses_post( wc_price( (float) $amount, '' === $currency ? array() : array( 'currency' => $currency ) ) );
	}

	/* ------------------------------------------------------------------ Actions */

	/**
	 * Step 1: take the uploaded file and send the merchant to the mapper.
	 */
	public static function handle_upload() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'codconfirmchat-cod-settlement-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'cods_upload' );

		$courier    = isset( $_POST['courier'] ) ? sanitize_text_field( wp_unslash( $_POST['courier'] ) ) : '';
		$date_order = isset( $_POST['date_order'] ) && 'mdy' === $_POST['date_order'] ? 'mdy' : 'dmy';

		if ( empty( $_FILES['report']['tmp_name'] ) || ! is_uploaded_file( $_FILES['report']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			self::go( array( 'notice' => 'no_file' ) );
		}

		$tmp  = $_FILES['report']['tmp_name']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$size = (int) ( $_FILES['report']['size'] ?? 0 ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( $size > 5 * MB_IN_BYTES ) {
			self::go( array( 'notice' => 'too_big' ) );
		}

		$token = bin2hex( random_bytes( 10 ) );

		// Read the upload where PHP put it, and keep only the parsed lines:
		// the report itself never lands inside the site's web root.
		$parsed = CODS_Importer::parse_file( $tmp );

		if ( '' !== $parsed['error'] ) {
			self::go( array( 'notice' => 'parse_error' ) );
		}

		set_transient( 'cods_rows_' . $token, $parsed, HOUR_IN_SECONDS );
		set_transient( 'cods_meta_' . $token, array( 'courier' => $courier, 'date_order' => $date_order ), HOUR_IN_SECONDS );

		self::go( array( 'tab' => 'import', 'step' => 'map', 'f' => $token ) );
	}

	/**
	 * Step 2: store the mapping and build the preview.
	 */
	public static function handle_preview() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'codconfirmchat-cod-settlement-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'cods_preview' );

		$token  = isset( $_POST['f'] ) ? sanitize_text_field( wp_unslash( $_POST['f'] ) ) : '';
		$parsed = get_transient( 'cods_rows_' . $token );
		if ( ! is_array( $parsed ) ) {
			self::go( array( 'notice' => 'file_gone' ) );
		}

		$map = array();
		foreach ( array_keys( CODS_Importer::fields() ) as $field ) {
			$map[ $field ] = isset( $_POST[ 'map_' . $field ] ) ? (int) $_POST[ 'map_' . $field ] : -1;
		}

		$meta = get_transient( 'cods_meta_' . $token );
		if ( ! is_array( $meta ) ) {
			$meta = array(
				'courier'    => '',
				'date_order' => 'dmy',
			);
		}

		if ( '' !== $parsed['error'] ) {
			self::go( array( 'notice' => 'parse_error' ) );
		}

		$preview = CODS_Importer::preview( $parsed['rows'], $map, $meta['courier'], $meta['date_order'] );

		set_transient( 'cods_map_' . $token, $map, HOUR_IN_SECONDS );
		set_transient( 'cods_preview_' . $token, $preview, HOUR_IN_SECONDS );

		self::go( array( 'tab' => 'import', 'step' => 'preview', 'f' => $token ) );
	}

	/**
	 * Step 3: write the lines.
	 */
	public static function handle_import() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'codconfirmchat-cod-settlement-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'cods_import' );

		$token  = isset( $_POST['f'] ) ? sanitize_text_field( wp_unslash( $_POST['f'] ) ) : '';
		$parsed = get_transient( 'cods_rows_' . $token );
		$map    = get_transient( 'cods_map_' . $token );

		if ( ! is_array( $parsed ) || ! is_array( $map ) ) {
			self::go( array( 'notice' => 'file_gone' ) );
		}

		$meta = get_transient( 'cods_meta_' . $token );
		if ( ! is_array( $meta ) ) {
			$meta = array(
				'courier'    => '',
				'date_order' => 'dmy',
			);
		}

		if ( '' !== $parsed['error'] ) {
			self::go( array( 'notice' => 'parse_error' ) );
		}

		$preview = CODS_Importer::preview( $parsed['rows'], $map, $meta['courier'], $meta['date_order'] );
		$result  = CODS_Importer::run_import( $preview['lines'] );

		delete_transient( 'cods_rows_' . $token );
		delete_transient( 'cods_map_' . $token );
		delete_transient( 'cods_preview_' . $token );
		delete_transient( 'cods_meta_' . $token );

		self::go(
			array(
				'tab'     => 'import',
				'step'    => 'done',
				'batch'   => rawurlencode( $result['batch'] ),
				'saved'   => (int) $result['saved'],
				'dupe'    => (int) $result['duplicate'],
				'matched' => (int) $result['matched'],
				'mism'    => (int) $result['mismatch'],
				'missing' => (int) $result['not_found'],
			)
		);
	}

	/**
	 * Link an unmatched line to an order by hand.
	 */
	public static function handle_link() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'codconfirmchat-cod-settlement-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'cods_link' );

		$line_id  = isset( $_POST['line_id'] ) ? (int) $_POST['line_id'] : 0;
		$order_id = isset( $_POST['order_id'] ) ? (int) $_POST['order_id'] : 0;
		$line     = CODS_Settlement::get_line( $line_id );

		if ( ! $line || ! $order_id ) {
			self::go( array( 'tab' => 'unmatched', 'notice' => 'link_failed' ) );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			self::go( array( 'tab' => 'unmatched', 'notice' => 'link_failed' ) );
		}

		$context = CODS_Settlement::order_context( $order_id );
		CODS_Settlement::update_line(
			$line_id,
			array(
				'order_id'    => $order_id,
				'match_state' => 'linked',
				'match_note'  => __( 'Linked by hand.', 'codconfirmchat-cod-settlement-for-woocommerce' ),
				'governorate' => $context['governorate'],
				'order_total' => $context['total'],
				'cost'        => $context['cost'],
				'currency'    => $context['currency'],
			)
		);

		CODS_Settlement::apply_to_order(
			$order_id,
			array(
				'courier'     => $line->courier,
				'line_status' => $line->line_status,
				'collected'   => $line->collected,
				'fee'         => $line->fee,
			)
		);

		self::go( array( 'tab' => 'unmatched', 'notice' => 'linked' ) );
	}

	/**
	 * Remove one import run.
	 */
	public static function handle_delete() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'codconfirmchat-cod-settlement-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'cods_delete' );

		$batch = isset( $_POST['batch'] ) ? sanitize_text_field( wp_unslash( $_POST['batch'] ) ) : '';
		if ( '' !== $batch ) {
			CODS_Settlement::delete_batch( $batch );
		}
		self::go( array( 'tab' => 'import', 'notice' => 'deleted' ) );
	}

	/**
	 * Save the settings.
	 */
	public static function handle_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'codconfirmchat-cod-settlement-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'cods_settings' );

		$settings = CODS_Plugin::settings();

		$settings['tolerance']        = isset( $_POST['tolerance'] ) ? (string) wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['tolerance'] ) ) ) : '1';
		$settings['delivered_words']  = isset( $_POST['delivered_words'] ) ? sanitize_textarea_field( wp_unslash( $_POST['delivered_words'] ) ) : $settings['delivered_words'];
		$settings['returned_words']   = isset( $_POST['returned_words'] ) ? sanitize_textarea_field( wp_unslash( $_POST['returned_words'] ) ) : $settings['returned_words'];
		$settings['awb_keys']         = isset( $_POST['awb_keys'] ) ? sanitize_text_field( wp_unslash( $_POST['awb_keys'] ) ) : $settings['awb_keys'];
		$settings['show_order_notes'] = ( isset( $_POST['show_order_notes'] ) && 'yes' === $_POST['show_order_notes'] ) ? 'yes' : 'no';

		update_option( CODS_Plugin::OPTION, $settings );

		self::go( array( 'tab' => 'settings', 'notice' => 'saved' ) );
	}

	/* ------------------------------------------------------------------ Screens */

	/**
	 * The page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'codconfirmchat-cod-settlement-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'import'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tabs = array(
			'import'    => __( 'Import a report', 'codconfirmchat-cod-settlement-for-woocommerce' ),
			'unmatched' => __( 'Needs a match', 'codconfirmchat-cod-settlement-for-woocommerce' ),
			'report'    => __( 'Report', 'codconfirmchat-cod-settlement-for-woocommerce' ),
			'settings'  => __( 'Settings', 'codconfirmchat-cod-settlement-for-woocommerce' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'import';
		}

		echo '<div class="wrap cods-wrap"><h1>' . esc_html__( 'COD Settlement', 'codconfirmchat-cod-settlement-for-woocommerce' ) . '</h1>';

		self::notice();

		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			$url   = add_query_arg(
				array(
					'page' => self::SLUG,
					'tab'  => $key,
				),
				admin_url( 'admin.php' )
			);
			$class = ( $key === $tab ) ? 'nav-tab nav-tab-active' : 'nav-tab';
			echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';

		switch ( $tab ) {
			case 'unmatched':
				self::tab_unmatched();
				break;
			case 'report':
				self::tab_report();
				break;
			case 'settings':
				self::tab_settings();
				break;
			default:
				self::tab_import();
		}

		echo '</div>';
	}

	/**
	 * One notice line.
	 */
	protected static function notice() {
		$notice = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$map    = array(
			'no_file'     => array( 'error', __( 'No file arrived. Choose the report file and try again.', 'codconfirmchat-cod-settlement-for-woocommerce' ) ),
			'too_big'     => array( 'error', __( 'That file is larger than 5 MB. Split it and import in parts.', 'codconfirmchat-cod-settlement-for-woocommerce' ) ),
			'file_gone'   => array( 'error', __( 'The uploaded file is no longer there. Upload it again.', 'codconfirmchat-cod-settlement-for-woocommerce' ) ),
			'parse_error' => array( 'error', __( 'That file could not be read as a table.', 'codconfirmchat-cod-settlement-for-woocommerce' ) ),
			'link_failed' => array( 'error', __( 'That order was not found, so nothing was linked.', 'codconfirmchat-cod-settlement-for-woocommerce' ) ),
			'linked'      => array( 'success', __( 'Line linked to the order and the order was updated.', 'codconfirmchat-cod-settlement-for-woocommerce' ) ),
			'deleted'     => array( 'success', __( 'That import was removed.', 'codconfirmchat-cod-settlement-for-woocommerce' ) ),
			'saved'       => array( 'success', __( 'Settings saved.', 'codconfirmchat-cod-settlement-for-woocommerce' ) ),
		);

		if ( ! isset( $map[ $notice ] ) ) {
			return;
		}

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $map[ $notice ][0] ),
			esc_html( $map[ $notice ][1] )
		);
	}

	/**
	 * Import tab, three steps.
	 */
	protected static function tab_import() {
		$step = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( 'map' === $step ) {
			self::step_map();
			return;
		}
		if ( 'preview' === $step ) {
			self::step_preview();
			return;
		}
		if ( 'done' === $step ) {
			self::step_done();
			return;
		}

		?>
		<div class="cods-panel">
			<h2><?php esc_html_e( 'Import the payout report from your courier', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></h2>
			<p class="cods-muted">
				<?php esc_html_e( 'Export the report your courier sends you, usually a CSV or Excel file, and upload it here. Nothing is written until you have seen the preview.', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?>
			</p>
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cods_upload" />
				<?php wp_nonce_field( 'cods_upload' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="cods-file"><?php esc_html_e( 'Report file', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></label></th>
						<td>
							<input type="file" id="cods-file" name="report" accept=".csv,.txt,text/csv" required />
							<p class="description"><?php esc_html_e( 'CSV or tab separated. Up to 5 MB.', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cods-courier"><?php esc_html_e( 'Courier', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="cods-courier" name="courier" class="regular-text" placeholder="<?php esc_attr_e( 'For example the name on the report', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?>" />
							<p class="description"><?php esc_html_e( 'Only a label for you. This plugin does not connect to any courier; you import the file they give you.', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Dates in the file', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
						<td>
							<label><input type="radio" name="date_order" value="dmy" checked /> <?php esc_html_e( 'Day first (31/12/2026)', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></label><br />
							<label><input type="radio" name="date_order" value="mdy" /> <?php esc_html_e( 'Month first (12/31/2026)', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></label>
							<p class="description"><?php esc_html_e( 'Only matters when a date could be read either way.', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Read the file', 'codconfirmchat-cod-settlement-for-woocommerce' ) ); ?>
			</form>
		</div>
		<?php
		self::recent_imports();
	}

	/**
	 * Step 2: the column mapper.
	 */
	protected static function step_map() {
		$token  = isset( $_GET['f'] ) ? sanitize_text_field( wp_unslash( $_GET['f'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$parsed = get_transient( 'cods_rows_' . $token );

		if ( ! is_array( $parsed ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The uploaded file is no longer there. Upload it again.', 'codconfirmchat-cod-settlement-for-woocommerce' ) . '</p></div>';
			return;
		}

		if ( '' !== $parsed['error'] ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $parsed['error'] ) . '</p></div>';
			return;
		}

		$map = CODS_Importer::guess_mapping( $parsed['headers'] );
		$raw = array_slice( $parsed['rows'], 0, 3 );

		?>
		<div class="cods-panel">
			<h2><?php esc_html_e( 'Which column is which?', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></h2>
			<p class="cods-muted">
				<?php
				printf(
					/* translators: 1: number of rows, 2: delimiter name. */
					esc_html__( '%1$d rows found. The guesses below come from the column names; change any that are wrong.', 'codconfirmchat-cod-settlement-for-woocommerce' ),
					(int) count( $parsed['rows'] )
				);
				?>
			</p>

			<table class="widefat striped cods-sample">
				<thead>
					<tr>
						<?php foreach ( $parsed['headers'] as $header ) : ?>
							<th><?php echo esc_html( '' === $header ? '—' : $header ); ?></th>
						<?php endforeach; ?>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $raw as $row ) : ?>
						<tr>
							<?php foreach ( $parsed['headers'] as $index => $header ) : ?>
								<td><?php echo esc_html( isset( $row[ $index ] ) ? $row[ $index ] : '' ); ?></td>
							<?php endforeach; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cods_preview" />
				<input type="hidden" name="f" value="<?php echo esc_attr( $token ); ?>" />
				<?php wp_nonce_field( 'cods_preview' ); ?>
				<table class="form-table" role="presentation">
					<?php foreach ( CODS_Importer::fields() as $field => $label ) : ?>
						<tr>
							<th scope="row"><label for="cods-map-<?php echo esc_attr( $field ); ?>"><?php echo esc_html( $label ); ?></label></th>
							<td>
								<select id="cods-map-<?php echo esc_attr( $field ); ?>" name="map_<?php echo esc_attr( $field ); ?>">
									<option value="-1"><?php esc_html_e( 'Not in this file', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></option>
									<?php foreach ( $parsed['headers'] as $index => $header ) : ?>
										<option value="<?php echo esc_attr( (string) $index ); ?>" <?php selected( (int) $map[ $field ], (int) $index ); ?>>
											<?php echo esc_html( '' === $header ? sprintf( /* translators: %d: column number. */ __( 'Column %d', 'codconfirmchat-cod-settlement-for-woocommerce' ), (int) $index + 1 ) : $header ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
					<?php endforeach; ?>
				</table>
				<?php submit_button( __( 'Preview the match', 'codconfirmchat-cod-settlement-for-woocommerce' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Step 3: what will be written.
	 */
	protected static function step_preview() {
		$token = isset( $_GET['f'] ) ? sanitize_text_field( wp_unslash( $_GET['f'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$data  = get_transient( 'cods_preview_' . $token );

		if ( ! is_array( $data ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The preview expired. Upload the file again.', 'codconfirmchat-cod-settlement-for-woocommerce' ) . '</p></div>';
			return;
		}

		$count = $data['count'];
		?>
		<div class="cods-panel">
			<h2><?php esc_html_e( 'Check the match before importing', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></h2>
			<div class="cods-cards">
				<div class="cods-card cods-card--ok"><div class="cods-card__label"><?php esc_html_e( 'Matched', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></div><div class="cods-card__value"><?php echo esc_html( number_format_i18n( $count['matched'] ) ); ?></div></div>
				<div class="cods-card cods-card--wait"><div class="cods-card__label"><?php esc_html_e( 'Amount does not match', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></div><div class="cods-card__value"><?php echo esc_html( number_format_i18n( $count['mismatch'] ) ); ?></div></div>
				<div class="cods-card cods-card--bad"><div class="cods-card__label"><?php esc_html_e( 'Order not found', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></div><div class="cods-card__value"><?php echo esc_html( number_format_i18n( $count['not_found'] ) ); ?></div></div>
			</div>

			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Order', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Tracking', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Status', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Collected', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Fee', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Date', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Match', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( array_slice( $data['lines'], 0, 25 ) as $line ) : ?>
						<tr>
							<td><?php echo esc_html( '' !== $line['order_ref'] ? $line['order_ref'] : '—' ); ?></td>
							<td><?php echo esc_html( '' !== $line['awb'] ? $line['awb'] : '—' ); ?></td>
							<td><?php echo esc_html( '' !== $line['raw_status'] ? $line['raw_status'] : CODS_Importer::status_label( $line['line_status'] ) ); ?></td>
							<td><?php echo esc_html( null === $line['collected'] ? '—' : (string) $line['collected'] ); ?></td>
							<td><?php echo esc_html( (string) $line['fee'] ); ?></td>
							<td><?php echo esc_html( null === $line['line_date'] ? '—' : $line['line_date'] ); ?></td>
							<td class="cods-state cods-state--<?php echo esc_attr( $line['match_state'] ); ?>">
								<?php echo esc_html( self::match_label( $line['match_state'] ) ); ?>
								<?php if ( '' !== $line['match_note'] ) : ?>
									<div class="cods-note"><?php echo esc_html( $line['match_note'] ); ?></div>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( count( $data['lines'] ) > 25 ) : ?>
				<p class="cods-muted">
					<?php
					printf(
						/* translators: %d: number of lines. */
						esc_html__( 'Showing the first 25 of %d lines.', 'codconfirmchat-cod-settlement-for-woocommerce' ),
						(int) count( $data['lines'] )
					);
					?>
				</p>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cods_import" />
				<input type="hidden" name="f" value="<?php echo esc_attr( $token ); ?>" />
				<?php wp_nonce_field( 'cods_import' ); ?>
				<p>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Import these lines', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></button>
					<a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'import' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Cancel', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></a>
				</p>
				<p class="cods-muted"><?php esc_html_e( 'Lines whose order was not found are kept so you can match them by hand. Nothing is deleted.', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></p>
			</form>
		</div>
		<?php
	}

	/**
	 * Step 4: what happened.
	 */
	protected static function step_done() {
		$saved   = isset( $_GET['saved'] ) ? (int) $_GET['saved'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$dupe    = isset( $_GET['dupe'] ) ? (int) $_GET['dupe'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$matched = isset( $_GET['matched'] ) ? (int) $_GET['matched'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$mism    = isset( $_GET['mism'] ) ? (int) $_GET['mism'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$missing = isset( $_GET['missing'] ) ? (int) $_GET['missing'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="cods-panel">
			<h2><?php esc_html_e( 'Imported', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></h2>
			<ul class="cods-list">
				<li><?php echo esc_html( sprintf( /* translators: %d: count. */ __( '%d lines saved.', 'codconfirmchat-cod-settlement-for-woocommerce' ), $saved ) ); ?></li>
				<li><?php echo esc_html( sprintf( /* translators: %d: count. */ __( '%d matched an order and updated it.', 'codconfirmchat-cod-settlement-for-woocommerce' ), $matched ) ); ?></li>
				<li><?php echo esc_html( sprintf( /* translators: %d: count. */ __( '%d matched but the amount differs from the order total.', 'codconfirmchat-cod-settlement-for-woocommerce' ), $mism ) ); ?></li>
				<li><?php echo esc_html( sprintf( /* translators: %d: count. */ __( '%d could not be matched to an order.', 'codconfirmchat-cod-settlement-for-woocommerce' ), $missing ) ); ?></li>
				<?php if ( $dupe > 0 ) : ?>
					<li><?php echo esc_html( sprintf( /* translators: %d: count. */ __( '%d were already imported earlier and were skipped.', 'codconfirmchat-cod-settlement-for-woocommerce' ), $dupe ) ); ?></li>
				<?php endif; ?>
			</ul>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'report' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'See the report', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></a>
				<?php if ( $missing + $mism > 0 ) : ?>
					<a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'unmatched' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Fix the lines that need a match', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Recent imports with an undo.
	 */
	protected static function recent_imports() {
		$batches = CODS_Settlement::recent_batches();
		if ( empty( $batches ) ) {
			return;
		}
		?>
		<div class="cods-panel">
			<h2><?php esc_html_e( 'Recent imports', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Imported', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Courier', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Lines', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
						<th></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $batches as $batch ) : ?>
						<tr>
							<td><?php echo esc_html( mysql2date( 'Y-m-d H:i', $batch->imported_at ) ); ?></td>
							<td><?php echo esc_html( '' === $batch->courier ? '—' : $batch->courier ); ?></td>
							<td><?php echo esc_html( number_format_i18n( (int) $batch->lines ) ); ?></td>
							<td>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Remove this import? The orders keep their notes.', 'codconfirmchat-cod-settlement-for-woocommerce' ) ); ?>');">
									<input type="hidden" name="action" value="cods_delete" />
									<input type="hidden" name="batch" value="<?php echo esc_attr( $batch->batch ); ?>" />
									<?php wp_nonce_field( 'cods_delete' ); ?>
									<button type="submit" class="button-link cods-bad"><?php esc_html_e( 'Remove', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Lines that need a human.
	 */
	protected static function tab_unmatched() {
		$lines = CODS_Settlement::unmatched( 200 );
		?>
		<div class="cods-panel">
			<h2><?php esc_html_e( 'Lines that need a match', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></h2>
			<p class="cods-muted"><?php esc_html_e( 'Either no order on this site carries that number, or the amount collected is not the order total. Type the order number to link it, and the order is updated the same way an automatic match would.', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></p>
			<?php if ( empty( $lines ) ) : ?>
				<p><?php esc_html_e( 'Nothing waiting. Every imported line found its order.', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Courier', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Order ref', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Tracking', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Status', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Collected', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Reason', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Link to order', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $lines as $line ) : ?>
							<tr>
								<td><?php echo esc_html( '' === $line->courier ? '—' : $line->courier ); ?></td>
								<td><?php echo esc_html( '' === $line->order_ref ? '—' : $line->order_ref ); ?></td>
								<td><?php echo esc_html( '' === $line->awb ? '—' : $line->awb ); ?></td>
								<td><?php echo esc_html( '' === $line->raw_status ? CODS_Importer::status_label( $line->line_status ) : $line->raw_status ); ?></td>
								<td><?php echo esc_html( (string) $line->collected ); ?></td>
								<td class="cods-note"><?php echo esc_html( $line->match_note ); ?></td>
								<td>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cods-inline">
										<input type="hidden" name="action" value="cods_link" />
										<input type="hidden" name="line_id" value="<?php echo esc_attr( (string) $line->id ); ?>" />
										<?php wp_nonce_field( 'cods_link' ); ?>
										<input type="number" name="order_id" min="1" class="small-text" placeholder="<?php esc_attr_e( 'Order ID', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?>" required />
										<button type="submit" class="button button-small"><?php esc_html_e( 'Link', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The report.
	 */
	protected static function tab_report() {
		$to   = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : gmdate( 'Y-m-d' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$from = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) {
			$from = gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS );
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
			$to = gmdate( 'Y-m-d' );
		}

		$totals      = CODS_Report::totals( $from, $to );
		$governorates = CODS_Report::by( 'governorate', $from, $to, 50 );
		$couriers    = CODS_Report::by( 'courier', $from, $to, 20 );
		$currency    = get_woocommerce_currency();

		?>
		<div class="cods-panel">
			<form method="get" class="cods-range">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>" />
				<input type="hidden" name="tab" value="report" />
				<label for="cods-from"><?php esc_html_e( 'From', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></label>
				<input type="date" id="cods-from" name="from" value="<?php echo esc_attr( $from ); ?>" />
				<label for="cods-to"><?php esc_html_e( 'To', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></label>
				<input type="date" id="cods-to" name="to" value="<?php echo esc_attr( $to ); ?>" />
				<button type="submit" class="button"><?php esc_html_e( 'Show', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></button>
			</form>

			<div class="cods-cards">
				<div class="cods-card cods-card--money">
					<div class="cods-card__label"><?php esc_html_e( 'Net cash', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></div>
					<div class="cods-card__value"><?php echo wp_kses_post( wp_strip_all_tags( wc_price( $totals['net'], array( 'currency' => $currency ) ) ) ); ?></div>
					<div class="cods-card__sub"><?php echo esc_html( sprintf( /* translators: 1: collected, 2: fees. */ __( 'Collected %1$s, fees %2$s', 'codconfirmchat-cod-settlement-for-woocommerce' ), wp_strip_all_tags( wc_price( $totals['collected'], array( 'currency' => $currency ) ) ), wp_strip_all_tags( wc_price( $totals['fees'], array( 'currency' => $currency ) ) ) ) ); ?></div>
				</div>
				<div class="cods-card cods-card--ok">
					<div class="cods-card__label"><?php esc_html_e( 'Delivered', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></div>
					<div class="cods-card__value"><?php echo esc_html( number_format_i18n( $totals['delivered'] ) ); ?></div>
					<div class="cods-card__sub"><?php echo esc_html( sprintf( /* translators: %d: count. */ __( 'of %d lines', 'codconfirmchat-cod-settlement-for-woocommerce' ), $totals['lines'] ) ); ?></div>
				</div>
				<div class="cods-card cods-card--bad">
					<div class="cods-card__label"><?php esc_html_e( 'Returned or refused', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></div>
					<div class="cods-card__value"><?php echo esc_html( number_format_i18n( $totals['returned'] ) ); ?></div>
					<div class="cods-card__sub"><?php echo esc_html( sprintf( /* translators: %s: percentage. */ __( '%s%% of delivered and returned lines', 'codconfirmchat-cod-settlement-for-woocommerce' ), number_format_i18n( $totals['return_rate'], 1 ) ) ); ?></div>
				</div>
				<div class="cods-card cods-card--wait">
					<div class="cods-card__label"><?php esc_html_e( 'Difference from order totals', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></div>
					<div class="cods-card__value"><?php echo wp_kses_post( wp_strip_all_tags( wc_price( $totals['variance'], array( 'currency' => $currency ) ) ) ); ?></div>
					<div class="cods-card__sub"><?php esc_html_e( 'collected against the order totals', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></div>
				</div>
				<div class="cods-card">
					<div class="cods-card__label"><?php esc_html_e( 'Profit', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></div>
					<div class="cods-card__value"><?php echo wp_kses_post( wp_strip_all_tags( wc_price( $totals['profit'], array( 'currency' => $currency ) ) ) ); ?></div>
					<div class="cods-card__sub">
						<?php
						if ( $totals['cost_lines'] > 0 ) {
							echo esc_html( sprintf( /* translators: %d: count. */ __( 'after item costs on %d lines', 'codconfirmchat-cod-settlement-for-woocommerce' ), (int) $totals['cost_lines'] ) );
						} else {
							esc_html_e( 'set a cost per item to see real profit', 'codconfirmchat-cod-settlement-for-woocommerce' );
						}
						?>
					</div>
				</div>
			</div>

			<h2><?php esc_html_e( 'By governorate', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></h2>
			<?php self::group_table( $governorates, $currency, __( 'Governorate', 'codconfirmchat-cod-settlement-for-woocommerce' ) ); ?>

			<h2><?php esc_html_e( 'By courier', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></h2>
			<?php self::group_table( $couriers, $currency, __( 'Courier', 'codconfirmchat-cod-settlement-for-woocommerce' ) ); ?>
		</div>
		<?php
	}

	/**
	 * A grouped table.
	 *
	 * @param array  $rows     Rows from CODS_Report::by.
	 * @param string $currency Currency.
	 * @param string $heading  First column heading.
	 */
	protected static function group_table( $rows, $currency, $heading ) {
		if ( empty( $rows ) ) {
			echo '<p class="cods-muted">' . esc_html__( 'Nothing in this period.', 'codconfirmchat-cod-settlement-for-woocommerce' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php echo esc_html( $heading ); ?></th>
					<th><?php esc_html_e( 'Payout lines', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Delivered', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Returned', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Return rate', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Collected', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Fees', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Net', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td><?php echo esc_html( '' === (string) $row['label'] ? __( 'Not set', 'codconfirmchat-cod-settlement-for-woocommerce' ) : $row['label'] ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (int) $row['lines'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (int) $row['delivered'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (int) $row['returned'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $row['return_rate'], 1 ) . '%' ); ?></td>
						<td><?php echo wp_kses_post( wp_strip_all_tags( wc_price( (float) $row['collected'], array( 'currency' => $currency ) ) ) ); ?></td>
						<td><?php echo wp_kses_post( wp_strip_all_tags( wc_price( (float) $row['fees'], array( 'currency' => $currency ) ) ) ); ?></td>
						<td><?php echo wp_kses_post( wp_strip_all_tags( wc_price( (float) $row['net'], array( 'currency' => $currency ) ) ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Settings.
	 */
	protected static function tab_settings() {
		$s = CODS_Plugin::settings();
		?>
		<div class="cods-panel">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cods_settings" />
				<?php wp_nonce_field( 'cods_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="cods-tolerance"><?php esc_html_e( 'Amount tolerance', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></label></th>
						<td>
							<input type="number" step="0.01" min="0" id="cods-tolerance" name="tolerance" value="<?php echo esc_attr( (string) $s['tolerance'] ); ?>" class="small-text" />
							<p class="description"><?php esc_html_e( 'How far the collected amount may differ from the order total before the line is flagged.', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cods-delivered"><?php esc_html_e( 'Delivered words', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></label></th>
						<td>
							<textarea id="cods-delivered" name="delivered_words" rows="3" class="large-text"><?php echo esc_textarea( (string) $s['delivered_words'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Comma separated, English or Arabic. A status containing one of these counts as delivered.', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cods-returned"><?php esc_html_e( 'Returned words', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></label></th>
						<td>
							<textarea id="cods-returned" name="returned_words" rows="3" class="large-text"><?php echo esc_textarea( (string) $s['returned_words'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Checked before the delivered words, so a status like "returned to sender" counts as returned.', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cods-awb"><?php esc_html_e( 'Tracking number meta keys', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="cods-awb" name="awb_keys" value="<?php echo esc_attr( (string) $s['awb_keys'] ); ?>" class="large-text" />
							<p class="description"><?php esc_html_e( 'Used only when the report has a tracking number and no order number. Leave the default unless your tracking plugin stores it elsewhere.', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Order notes', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></th>
						<td>
							<label><input type="checkbox" name="show_order_notes" value="yes" <?php checked( 'yes', $s['show_order_notes'] ); ?> /> <?php esc_html_e( 'Add a note to the order for each settlement line', 'codconfirmchat-cod-settlement-for-woocommerce' ); ?></label>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Label for a match state.
	 *
	 * @param string $state State.
	 * @return string
	 */
	protected static function match_label( $state ) {
		switch ( $state ) {
			case 'matched':
				return __( 'Matched', 'codconfirmchat-cod-settlement-for-woocommerce' );
			case 'mismatch':
				return __( 'Amount differs', 'codconfirmchat-cod-settlement-for-woocommerce' );
			case 'linked':
				return __( 'Linked by hand', 'codconfirmchat-cod-settlement-for-woocommerce' );
			default:
				return __( 'Order not found', 'codconfirmchat-cod-settlement-for-woocommerce' );
		}
	}
}
