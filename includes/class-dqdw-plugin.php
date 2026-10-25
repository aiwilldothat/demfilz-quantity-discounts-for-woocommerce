<?php
/**
 * Plugin bootstrap.
 *
 * @package DemfilzQuantityDiscounts
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin components together.
 */
class DQDW_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var DQDW_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Discount engine.
	 *
	 * @var DQDW_Engine
	 */
	public $engine;

	/**
	 * Cart integration.
	 *
	 * @var DQDW_Cart
	 */
	public $cart;

	/**
	 * Storefront output.
	 *
	 * @var DQDW_Frontend
	 */
	public $frontend;

	/**
	 * Product edit screen panel.
	 *
	 * @var DQDW_Product
	 */
	public $product;

	/**
	 * Admin screens.
	 *
	 * @var DQDW_Admin
	 */
	public $admin;

	/**
	 * Get the single instance.
	 *
	 * @return DQDW_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register every component.
	 */
	private function __construct() {
		$this->engine   = new DQDW_Engine();
		$this->cart     = new DQDW_Cart( $this->engine );
		$this->frontend = new DQDW_Frontend( $this->engine );
		$this->product  = new DQDW_Product();
		$this->admin    = new DQDW_Admin();

		$this->cart->register();
		$this->frontend->register();
		$this->product->register();
		$this->admin->register();
	}
}
