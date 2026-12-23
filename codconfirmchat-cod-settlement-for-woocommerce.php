<?php
/**
 * Plugin Name:       CodConfirmChat COD Settlement for WooCommerce
 * Description:       Import the cash-on-delivery payout report from your courier and see what was collected, what the courier kept, what came back, and the real profit per order and per governorate.
 * Version:           1.0.1
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            codconfirmchat
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       codconfirmchat-cod-settlement-for-woocommerce
 * Domain Path:       /languages
 * WC requires at least: 8.2
 * WC tested up to:   11.3
 *
 * @package CODSettlement
 */

defined( 'ABSPATH' ) || exit;

define( 'CODS_VERSION', '1.0.1' );
define( 'CODS_FILE', __FILE__ );
define( 'CODS_PATH', plugin_dir_path( __FILE__ ) );
define( 'CODS_URL', plugin_dir_url( __FILE__ ) );

// The storage class is needed by the activation hook, so load it before any hook runs.
require_once CODS_PATH . 'includes/class-cods-settlement.php';

/**
 * Load the plugin once WooCommerce is known to be present.
 */
function cods_bootstrap() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action(
			'admin_notices',
			function () {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'COD Settlement needs WooCommerce to be active.', 'codconfirmchat-cod-settlement-for-woocommerce' ) . '</p></div>';
			}
		);
		return;
	}

	require_once CODS_PATH . 'includes/class-cods-importer.php';
	require_once CODS_PATH . 'includes/class-cods-report.php';
	require_once CODS_PATH . 'includes/class-cods-admin.php';
	require_once CODS_PATH . 'includes/class-cods-plugin.php';

	CODS_Plugin::instance();
}
add_action( 'plugins_loaded', 'cods_bootstrap', 20 );

register_activation_hook( __FILE__, array( 'CODS_Settlement', 'install' ) );
