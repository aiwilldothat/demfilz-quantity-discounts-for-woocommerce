<?php
/**
 * Cart integration: sets discounted unit prices, shows them, and records them on orders.
 *
 * @package DemfilzQuantityDiscounts
 */

defined( 'ABSPATH' ) || exit;

/**
 * Applies quantity tiers to cart lines. Works for the classic cart and checkout and for the
 * cart and checkout blocks, because both calculate totals through the same cart object.
 */
class DQDW_Cart {

	/**
	 * Cart item key holding the plugin's per-line result.
	 */
	const ITEM_KEY = 'dqdw';

	/**
	 * Order item meta key for the visible discount label.
	 */
	const ORDER_META = 'dqdw_discount';

	/**
	 * Engine.
	 *
	 * @var DQDW_Engine
	 */
	private $engine;

	/**
	 * Prices per product object: the stored price before this plugin touched it and the price
	 * it set, so repeated total calculations never compound and changes made by other
	 * extensions in between are respected.
	 *
	 * @var array Keyed by spl_object_id(), each array( 'product' => object, 'price' => string, 'set' => string|null ).
	 */
	private $originals = array();

	/**
	 * Constructor.
	 *
	 * @param DQDW_Engine $engine Engine.
	 */
	public function __construct( $engine ) {
		$this->engine = $engine;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'apply' ), 20 );
		// The mini cart and cart fragments render restored carts without recalculating totals.
		add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'apply' ), 20 );
		add_filter( 'woocommerce_cart_item_price', array( $this, 'item_price_html' ), 20, 3 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'item_data' ), 20, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'order_item_meta' ), 20, 3 );
		add_filter( 'woocommerce_order_item_display_meta_key', array( $this, 'meta_key_label' ), 20, 2 );
	}

	/**
	 * Set discounted prices on every qualifying cart line.
	 *
	 * @param WC_Cart $cart Cart.
	 * @return void
	 */
	public function apply( $cart ) {
		if ( ! $cart instanceof WC_Cart || ( is_admin() && ! wp_doing_ajax() ) ) {
			return;
		}

		/**
		 * Whether quantity discounts apply to this cart at all.
		 *
		 * @param bool    $apply Default true.
		 * @param WC_Cart $cart  Cart.
		 */
		if ( ! apply_filters( 'dqdw_should_apply', true, $cart ) ) {
			$this->restore_all( $cart );
			return;
		}

		$roles  = $this->engine->customer_roles();
		$lines  = array();
		$counts = array();

		// Pass one: restore original prices, collect each line's sources and count quantities.
		foreach ( $cart->get_cart() as $key => $item ) {
			unset( $cart->cart_contents[ $key ][ self::ITEM_KEY ] );

			if ( empty( $item['data'] ) || ! $item['data'] instanceof WC_Product ) {
				continue;
			}
			$product = $item['data'];
			$this->restore( $product );

			/**
			 * Whether a cart line may receive a quantity discount. Return false for bundle
			 * children, free gifts and similar lines another plugin prices.
			 *
			 * @param bool  $eligible Default true.
			 * @param array $item     Cart item.
			 */
			if ( ! apply_filters( 'dqdw_cart_item_eligible', true, $item ) ) {
				continue;
			}

			$sources = $this->engine->sources( $product, $roles );
			if ( empty( $sources ) ) {
				continue;
			}

			$qty       = (float) $item['quantity'];
			$parent_id = ! empty( $item['product_id'] ) ? (int) $item['product_id'] : $product->get_id();

			foreach ( $sources as $i => $source ) {
				$count_key                  = $this->count_key( $source, $key, $parent_id );
				$sources[ $i ]['count_key'] = $count_key;
				$counts[ $count_key ]       = ( isset( $counts[ $count_key ] ) ? $counts[ $count_key ] : 0 ) + $qty;
			}

			$lines[ $key ] = $sources;
		}

		$counted = function ( $source ) use ( &$counts ) {
			return isset( $counts[ $source['count_key'] ] ) ? $counts[ $source['count_key'] ] : 0;
		};

		// Pass two: price each line from the tier its counted quantity reaches.
		foreach ( $lines as $key => $sources ) {
			$product = $cart->cart_contents[ $key ]['data'];
			$prices  = $this->engine->base_prices( $product );
			if ( null === $prices ) {
				continue;
			}

			$candidates = $this->engine->candidates( $sources );
			$result     = $this->engine->best_price( $product, $candidates, $counted, $prices );
			$shown      = (float) $product->get_price();
			$data       = array();

			if ( null !== $result ) {
				$product->set_price( $result['price'] );
				$after = (float) $product->get_price();

				if ( $after < $shown - 0.000001 ) {
					$this->originals[ spl_object_id( $product ) ]['set'] = $product->get_price( 'edit' );

					$regular_base = 'regular' === DQDW_Store::setting( 'sale_mode' ) && $prices['base'] > $prices['current'];
					$data         = array(
						'source' => $result['source']['kind'] . ':' . $result['source']['id'],
						'base'   => $regular_base ? $this->engine->shown_price( $product, $prices['base'] ) : $shown,
						'price'  => $after,
						'label'  => $this->engine->result_label( $product, $result, 'cart' ),
					);
				} else {
					// A price filter replaces the price outright, so the discount cannot take effect.
					$product->set_price( $prices['current'] );
					$result = null;
				}
			}

			$now  = null === $result ? $prices['current'] : $result['price'];
			$next = $this->engine->next_saving( $product, $candidates, $counted, $prices, $now );
			if ( null !== $next ) {
				$data['next_qty']   = $next['need'];
				$data['next_price'] = $this->engine->shown_price( $product, $next['price'] );
			}

			if ( $data ) {
				$cart->cart_contents[ $key ][ self::ITEM_KEY ] = $data;
			}
		}
	}

	/**
	 * The key that groups quantities for a source. Every source counts in its own groups, so a
	 * line covered by several rules adds its quantity once to each rule, never twice to one.
	 *
	 * @param array  $source    Source.
	 * @param string $item_key  Cart item key.
	 * @param int    $parent_id Parent product id.
	 * @return string
	 */
	private function count_key( $source, $item_key, $parent_id ) {
		$owner = $source['kind'] . ':' . $source['id'];
		if ( 'line' === $source['count_mode'] ) {
			return $owner . '|line:' . $item_key;
		}
		if ( 'rule' === $source['count_mode'] && 'rule' === $source['kind'] ) {
			return $owner;
		}
		return $owner . '|product:' . $parent_id;
	}

	/**
	 * Put back the price a product had before this plugin changed it in this request. When
	 * another extension changed the price since, its price becomes the new starting point.
	 *
	 * @param WC_Product $product Product.
	 * @return void
	 */
	private function restore( $product ) {
		$oid   = spl_object_id( $product );
		$known = isset( $this->originals[ $oid ] ) && $this->originals[ $oid ]['product'] === $product ? $this->originals[ $oid ] : null;
		$now   = (string) $product->get_price( 'edit' );

		if ( null !== $known ) {
			$expected = null === $known['set'] ? (string) $known['price'] : (string) $known['set'];
			if ( $now === $expected ) {
				$product->set_price( $known['price'] );
				$this->originals[ $oid ]['set'] = null;
				return;
			}
		}

		// First sight of this object, or someone else repriced it: take a new snapshot. The map
		// holds the object itself, so its id cannot be recycled for another product.
		$this->originals[ $oid ] = array(
			'product' => $product,
			'price'   => $now,
			'set'     => null,
		);
	}

	/**
	 * Restore every line, used when discounts are switched off for this cart.
	 *
	 * @param WC_Cart $cart Cart.
	 * @return void
	 */
	private function restore_all( $cart ) {
		foreach ( $cart->get_cart() as $key => $item ) {
			unset( $cart->cart_contents[ $key ][ self::ITEM_KEY ] );
			if ( ! empty( $item['data'] ) && $item['data'] instanceof WC_Product ) {
				$this->restore( $item['data'] );
			}
		}
	}

	/**
	 * Show the undiscounted unit price struck through next to the discounted one.
	 *
	 * @param string $html     Price HTML.
	 * @param array  $item     Cart item.
	 * @param string $item_key Cart item key.
	 * @return string
	 */
	public function item_price_html( $html, $item, $item_key ) {
		unset( $item_key );
		if ( ! DQDW_Store::setting( 'cart_strike' ) || ! isset( $item[ self::ITEM_KEY ]['price'], $item[ self::ITEM_KEY ]['base'] ) || empty( $item['data'] ) ) {
			return $html;
		}
		$data = $item[ self::ITEM_KEY ];

		return wc_format_sale_price(
			$this->cart_display_price( $item['data'], $data['base'] ),
			$this->cart_display_price( $item['data'], $data['price'] )
		);
	}

	/**
	 * A shown unit price (already through the price filters) with tax as the cart displays it.
	 *
	 * @param WC_Product $product Product.
	 * @param float      $price   Shown price.
	 * @return float
	 */
	public function cart_display_price( $product, $price ) {
		$args = array(
			'qty'   => 1,
			'price' => $price,
		);
		if ( WC()->cart && WC()->cart->display_prices_including_tax() ) {
			return (float) wc_get_price_including_tax( $product, $args );
		}
		return (float) wc_get_price_excluding_tax( $product, $args );
	}

	/**
	 * Add the discount and the next-tier hint under the cart line (classic and block cart, mini cart).
	 *
	 * @param array $data Item data rows.
	 * @param array $item Cart item.
	 * @return array
	 */
	public function item_data( $data, $item ) {
		if ( empty( $item[ self::ITEM_KEY ] ) || empty( $item['data'] ) ) {
			return $data;
		}
		$info = $item[ self::ITEM_KEY ];

		if ( isset( $info['label'] ) ) {
			$data[] = array(
				'key'   => __( 'Quantity discount', 'demfilz-quantity-discounts-for-woocommerce' ),
				'value' => $info['label'],
			);
		}

		if ( DQDW_Store::setting( 'cart_hint' ) && isset( $info['next_qty'], $info['next_price'] ) && ! is_checkout() ) {
			$next   = (int) ceil( $info['next_qty'] );
			$data[] = array(
				'key'   => __( 'Save more', 'demfilz-quantity-discounts-for-woocommerce' ),
				'value' => sprintf(
					/* translators: 1: number of extra items, 2: unit price at that quantity */
					_n( 'Add %1$d more to pay %2$s each', 'Add %1$d more to pay %2$s each', $next, 'demfilz-quantity-discounts-for-woocommerce' ),
					$next,
					$this->engine->money_text( $this->cart_display_price( $item['data'], $info['next_price'] ) )
				),
			);
		}

		return $data;
	}

	/**
	 * Record the discount on the order line (classic checkout and the checkout block).
	 *
	 * @param WC_Order_Item_Product $order_item Order line.
	 * @param string                $item_key   Cart item key.
	 * @param array                 $values     Cart item.
	 * @return void
	 */
	public function order_item_meta( $order_item, $item_key, $values ) {
		unset( $item_key );
		if ( empty( $values[ self::ITEM_KEY ]['label'] ) ) {
			return;
		}
		$info = $values[ self::ITEM_KEY ];
		$order_item->add_meta_data( self::ORDER_META, sanitize_text_field( $info['label'] ), true );
		$order_item->add_meta_data( '_dqdw_original_price', wc_format_decimal( $info['base'] ), true );
		$order_item->add_meta_data( '_dqdw_source', sanitize_text_field( $info['source'] ), true );
	}

	/**
	 * Translate the order meta key for display on the order screen, emails and invoices.
	 *
	 * @param string       $display_key Display key.
	 * @param WC_Meta_Data $meta        Meta object.
	 * @return string
	 */
	public function meta_key_label( $display_key, $meta ) {
		if ( isset( $meta->key ) && self::ORDER_META === $meta->key ) {
			return __( 'Quantity discount', 'demfilz-quantity-discounts-for-woocommerce' );
		}
		return $display_key;
	}
}
