<?php
/**
 * Plugin Name:       Demfilz Quantity Discounts for WooCommerce
 * Plugin URI:        https://demfilz.com/quantity-discounts-for-woocommerce
 * Description:       Bulk and tiered quantity discounts. Buy more, pay less per item: percentage off, amount off or a fixed unit price per quantity tier, storewide, per category or per product, with a live pricing table on the product page.
 * Version:           1.0.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Demfilz
 * Author URI:        https://demfilz.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       demfilz-quantity-discounts-for-woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.0
 *
 * @package DemfilzQuantityDiscounts
 */

defined( 'ABSPATH' ) || exit;

define( 'DQDW_VERSION', '1.0.1' );
define( 'DQDW_FILE', __FILE__ );
define( 'DQDW_PATH', plugin_dir_path( __FILE__ ) );
define( 'DQDW_URL', plugin_dir_url( __FILE__ ) );
define( 'DQDW_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Declare compatibility with High-Performance Order Storage and the cart and checkout blocks.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', DQDW_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', DQDW_FILE, true );
		}
	}
);

/**
 * Boot the plugin once all plugins are loaded, guarding for WooCommerce.
 *
 * @return void
 */
function dqdw_boot() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		// Shown only on the Plugins screen, to people who can install or activate WooCommerce.
		add_action(
			'admin_notices',
			function () {
				$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
				if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) || ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				echo '<div class="notice notice-error"><p>';
				echo esc_html__( 'Demfilz Quantity Discounts for WooCommerce requires WooCommerce to be installed and active.', 'demfilz-quantity-discounts-for-woocommerce' );
				echo '</p></div>';
			}
		);
		return;
	}

	require_once DQDW_PATH . 'includes/class-dqdw-store.php';
	require_once DQDW_PATH . 'includes/class-dqdw-engine.php';
	require_once DQDW_PATH . 'includes/class-dqdw-cart.php';
	require_once DQDW_PATH . 'includes/class-dqdw-frontend.php';
	require_once DQDW_PATH . 'includes/class-dqdw-product.php';
	require_once DQDW_PATH . 'includes/class-dqdw-admin.php';
	require_once DQDW_PATH . 'includes/class-dqdw-plugin.php';

	DQDW_Plugin::instance();
}
add_action( 'plugins_loaded', 'dqdw_boot' );
