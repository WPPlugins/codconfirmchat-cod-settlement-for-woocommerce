<?php
/**
 * Wiring: hooks, settings, product cost field, order screen box.
 *
 * @package CODSettlement
 */

defined( 'ABSPATH' ) || exit;

final class CODS_Plugin {

	/** @var CODS_Plugin|null */
	private static $instance = null;

	/**
	 * Settings option name.
	 */
	const OPTION = 'cods_settings';

	/**
	 * Singleton.
	 *
	 * @return CODS_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hook everything.
	 */
	private function __construct() {
		add_action( 'before_woocommerce_init', array( $this, 'declare_hpos' ) );
		add_action( 'admin_menu', array( 'CODS_Admin', 'menu' ) );
		add_action( 'admin_init', array( 'CODS_Admin', 'sweep' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'add_meta_boxes', array( $this, 'order_box' ) );

		// Product cost, so profit can be real.
		add_action( 'woocommerce_product_options_inventory_product_data', array( $this, 'cost_field' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_cost' ) );

		// Form posts.
		$actions = array(
			'cods_upload'   => 'handle_upload',
			'cods_preview'  => 'handle_preview',
			'cods_import'   => 'handle_import',
			'cods_link'     => 'handle_link',
			'cods_delete'   => 'handle_delete',
			'cods_settings' => 'handle_settings',
		);
		foreach ( $actions as $action => $method ) {
			add_action( 'admin_post_' . $action, array( 'CODS_Admin', $method ) );
		}
	}

	/**
	 * Tell WooCommerce this plugin is HPOS safe.
	 */
	public function declare_hpos() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CODS_FILE, true );
		}
	}

	/**
	 * Admin CSS, only on our screens and the product editor.
	 *
	 * @param string $hook Current admin page.
	 */
	public function assets( $hook ) {
		$is_ours = false !== strpos( (string) $hook, 'cods' ) || in_array( $hook, array( 'post.php', 'post-new.php' ), true );
		if ( ! $is_ours ) {
			return;
		}
		wp_enqueue_style( 'cods-admin', CODS_URL . 'assets/css/admin.css', array(), CODS_VERSION );
	}

	/**
	 * Defaults for the settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'tolerance'        => '1',
			'delivered_words'  => 'delivered, delivered successfully, collected, paid, done, تم التسليم, تسليم, محصل, تم التحصيل, ناجح',
			'returned_words'   => 'returned, refused, cancelled, canceled, failed, مرتجع, مرفوض, رفض, ملغي, إلغاء, لم يتم التسليم, فشل',
			'awb_keys'         => '_tracking_number, _cods_awb, _wc_shipment_tracking_items',
			'show_order_notes' => 'yes',
		);
	}

	/**
	 * Current settings merged over the defaults.
	 *
	 * @return array
	 */
	public static function settings() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::defaults(), $saved );
	}

	/**
	 * The keywords for one status group, as an array.
	 *
	 * @param string $group delivered or returned.
	 * @return array
	 */
	public static function status_words( $group ) {
		$s    = self::settings();
		$key  = ( 'returned' === $group ) ? 'returned_words' : 'delivered_words';
		$list = array_filter( array_map( 'trim', explode( ',', (string) $s[ $key ] ) ) );
		return array_values( $list );
	}

	/**
	 * The order meta keys that may hold a tracking number.
	 *
	 * @return array
	 */
	public static function awb_keys() {
		$s = self::settings();
		return array_filter( array_map( 'trim', explode( ',', (string) $s['awb_keys'] ) ) );
	}

	/**
	 * Product cost field in the Inventory tab.
	 */
	public function cost_field() {
		woocommerce_wp_text_input(
			array(
				'id'          => '_cods_cost',
				'label'       => __( 'Cost per item', 'codconfirmchat-cod-settlement-for-woocommerce' ),
				'description' => __( 'What this item costs you, used to show real profit. Excluding tax and shipping.', 'codconfirmchat-cod-settlement-for-woocommerce' ),
				'desc_tip'    => true,
				'type'        => 'number',
				'custom_attributes' => array(
					'step' => '0.01',
					'min'  => '0',
				),
			)
		);
	}

	/**
	 * Save the cost field.
	 *
	 * @param int $post_id Product id.
	 */
	public function save_cost( $post_id ) {
		if ( ! isset( $_POST['_cods_cost'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the product nonce before this hook.
			return;
		}
		$raw  = sanitize_text_field( wp_unslash( $_POST['_cods_cost'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$cost = '' === $raw ? '' : wc_format_decimal( $raw );
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}
		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			return;
		}
		$product->update_meta_data( '_cods_cost', $cost );
		$product->save();
	}

	/**
	 * The box on the order screen.
	 */
	public function order_box() {
		$screens = array( 'shop_order', 'woocommerce_page_wc-orders' );
		foreach ( $screens as $screen ) {
			add_meta_box(
				'cods-order-box',
				__( 'COD settlement', 'codconfirmchat-cod-settlement-for-woocommerce' ),
				array( $this, 'render_order_box' ),
				$screen,
				'side',
				'default'
			);
		}
	}

	/**
	 * What the courier said about this order.
	 *
	 * @param WP_Post|WC_Order $post_or_order Post or order object.
	 */
	public function render_order_box( $post_or_order ) {
		$order = ( $post_or_order instanceof WC_Order ) ? $post_or_order : wc_get_order( is_object( $post_or_order ) ? $post_or_order->ID : (int) $post_or_order );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			echo '<p>' . esc_html__( 'You are not allowed to see this.', 'codconfirmchat-cod-settlement-for-woocommerce' ) . '</p>';
			return;
		}

		$lines = CODS_Settlement::lines_for_order( $order->get_id() );
		if ( empty( $lines ) ) {
			echo '<p class="cods-muted">' . esc_html__( 'No courier settlement imported for this order yet.', 'codconfirmchat-cod-settlement-for-woocommerce' ) . '</p>';
			return;
		}

		$currency = $order->get_currency();
		echo '<table class="cods-order-table">';
		foreach ( $lines as $line ) {
			$net = (float) $line->collected - (float) $line->fee;
			echo '<tr><th>' . esc_html( $line->courier ) . '</th><td>' . esc_html( CODS_Importer::status_label( $line->line_status ) ) . '</td></tr>';
			echo '<tr><th>' . esc_html__( 'Collected', 'codconfirmchat-cod-settlement-for-woocommerce' ) . '</th><td>' . wp_kses_post( wc_price( (float) $line->collected, array( 'currency' => $currency ) ) ) . '</td></tr>';
			echo '<tr><th>' . esc_html__( 'Courier fee', 'codconfirmchat-cod-settlement-for-woocommerce' ) . '</th><td>' . wp_kses_post( wc_price( (float) $line->fee, array( 'currency' => $currency ) ) ) . '</td></tr>';
			echo '<tr><th>' . esc_html__( 'Net to you', 'codconfirmchat-cod-settlement-for-woocommerce' ) . '</th><td><strong>' . wp_kses_post( wc_price( $net, array( 'currency' => $currency ) ) ) . '</strong></td></tr>';
			if ( '' !== (string) $line->order_total ) {
				$diff = (float) $line->collected - (float) $line->order_total;
				if ( abs( $diff ) > 0.009 ) {
					echo '<tr><th>' . esc_html__( 'Difference from order total', 'codconfirmchat-cod-settlement-for-woocommerce' ) . '</th><td class="cods-bad">' . wp_kses_post( wc_price( $diff, array( 'currency' => $currency ) ) ) . '</td></tr>';
				}
			}
			if ( '' !== (string) $line->line_date ) {
				echo '<tr><th>' . esc_html__( 'Courier date', 'codconfirmchat-cod-settlement-for-woocommerce' ) . '</th><td>' . esc_html( $line->line_date ) . '</td></tr>';
			}
		}
		echo '</table>';
	}
}
