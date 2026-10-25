<?php
/**
 * Storage and sanitising for discount rules, product tiers and settings.
 *
 * @package DemfilzQuantityDiscounts
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads, writes and cleans everything the plugin stores.
 */
class DQDW_Store {

	/**
	 * Option holding the rule list.
	 */
	const RULES = 'dqdw_rules';

	/**
	 * Option holding the display and pricing settings.
	 */
	const SETTINGS = 'dqdw_settings';

	/**
	 * Product meta holding a product's own tiers.
	 */
	const PRODUCT_META = '_dqdw_tiers';

	/**
	 * Pseudo role that stands for visitors who are not signed in.
	 */
	const GUEST_ROLE = 'dqdw_guest';

	/**
	 * Most tiers a single rule or product may carry.
	 */
	const MAX_TIERS = 20;

	/**
	 * Per-request settings cache.
	 *
	 * @var array|null
	 */
	private static $settings = null;

	/**
	 * Per-request rules cache.
	 *
	 * @var array|null
	 */
	private static $rules = null;

	/**
	 * Discount kinds.
	 *
	 * @return array Value => label.
	 */
	public static function types() {
		return array(
			'percent' => __( 'Percentage off each item', 'demfilz-quantity-discounts-for-woocommerce' ),
			'fixed'   => __( 'Amount off each item', 'demfilz-quantity-discounts-for-woocommerce' ),
			'price'   => __( 'Fixed price per item', 'demfilz-quantity-discounts-for-woocommerce' ),
		);
	}

	/**
	 * Ways of counting the quantity that selects a tier.
	 *
	 * @param bool $with_rule Include the mix and match option (rules only).
	 * @return array Value => label.
	 */
	public static function count_modes( $with_rule = true ) {
		$modes = array(
			'product' => __( 'Per product (variations count together)', 'demfilz-quantity-discounts-for-woocommerce' ),
			'line'    => __( 'Per cart line (each variation counts alone)', 'demfilz-quantity-discounts-for-woocommerce' ),
		);
		if ( $with_rule ) {
			$modes['rule'] = __( 'Mix and match (everything this rule covers)', 'demfilz-quantity-discounts-for-woocommerce' );
		}
		return $modes;
	}

	/**
	 * Which products a rule covers.
	 *
	 * @return array Value => label.
	 */
	public static function scopes() {
		return array(
			'all'        => __( 'All products', 'demfilz-quantity-discounts-for-woocommerce' ),
			'categories' => __( 'Products in chosen categories', 'demfilz-quantity-discounts-for-woocommerce' ),
			'products'   => __( 'Chosen products', 'demfilz-quantity-discounts-for-woocommerce' ),
		);
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'sale_mode'      => 'sale',
			'rule_pick'      => 'priority',
			'table_enabled'  => 1,
			'table_position' => 'before_cart',
			'table_title'    => __( 'Buy more, save more', 'demfilz-quantity-discounts-for-woocommerce' ),
			'table_discount' => 1,
			'table_price'    => 1,
			'table_live'     => 1,
			'cart_strike'    => 1,
			'cart_hint'      => 1,
			'loop_badge'     => 0,
			/* translators: {discount} is replaced with the best saving, for example 20% or $5.00. Keep the braces. */
			'loop_text'      => __( 'Buy more, save up to {discount}', 'demfilz-quantity-discounts-for-woocommerce' ),
		);
	}

	/**
	 * Settings merged over the defaults.
	 *
	 * @return array
	 */
	public static function settings() {
		if ( null === self::$settings ) {
			$stored         = get_option( self::SETTINGS, array() );
			self::$settings = array_merge( self::default_settings(), is_array( $stored ) ? $stored : array() );
		}
		return self::$settings;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function setting( $key ) {
		$settings = self::settings();
		return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
	}

	/**
	 * Clean submitted settings.
	 *
	 * @param array $raw Unslashed input.
	 * @return array
	 */
	public static function sanitize_settings( $raw ) {
		$raw = is_array( $raw ) ? $raw : array();
		$def = self::default_settings();
		$out = array();

		$out['sale_mode']      = self::pick( $raw, 'sale_mode', array( 'sale', 'regular', 'skip' ), $def['sale_mode'] );
		$out['rule_pick']      = self::pick( $raw, 'rule_pick', array( 'priority', 'best' ), $def['rule_pick'] );
		$out['table_position'] = self::pick( $raw, 'table_position', array_keys( self::table_positions() ), $def['table_position'] );

		foreach ( array( 'table_enabled', 'table_discount', 'table_price', 'table_live', 'cart_strike', 'cart_hint', 'loop_badge' ) as $flag ) {
			$out[ $flag ] = empty( $raw[ $flag ] ) ? 0 : 1;
		}

		$out['table_title'] = isset( $raw['table_title'] ) ? sanitize_text_field( $raw['table_title'] ) : $def['table_title'];
		$out['loop_text']   = isset( $raw['loop_text'] ) ? sanitize_text_field( $raw['loop_text'] ) : $def['loop_text'];
		if ( '' === $out['loop_text'] ) {
			$out['loop_text'] = $def['loop_text'];
		}

		return $out;
	}

	/**
	 * Where the product page pricing table can go.
	 *
	 * @return array Value => label.
	 */
	public static function table_positions() {
		return array(
			'before_cart'   => __( 'Above the add to cart button', 'demfilz-quantity-discounts-for-woocommerce' ),
			'after_cart'    => __( 'Below the add to cart button', 'demfilz-quantity-discounts-for-woocommerce' ),
			'after_summary' => __( 'Below the product summary', 'demfilz-quantity-discounts-for-woocommerce' ),
			'shortcode'     => __( 'Only where I place the shortcode', 'demfilz-quantity-discounts-for-woocommerce' ),
		);
	}

	/**
	 * Save settings.
	 *
	 * @param array $settings Clean settings.
	 * @return void
	 */
	public static function save_settings( $settings ) {
		update_option( self::SETTINGS, $settings );
		self::$settings = null;
	}

	/**
	 * Every stored rule, in stored order.
	 *
	 * @return array Keyed by rule id.
	 */
	public static function rules() {
		if ( null === self::$rules ) {
			$stored      = get_option( self::RULES, array() );
			self::$rules = array();
			if ( is_array( $stored ) ) {
				foreach ( $stored as $rule ) {
					if ( is_array( $rule ) && ! empty( $rule['id'] ) ) {
						$rule          = array_merge( self::empty_rule(), $rule );
						$rule['tiers'] = self::sanitize_tiers( $rule['tiers'], $rule['type'] );

						self::$rules[ $rule['id'] ] = $rule;
					}
				}
			}
		}
		return self::$rules;
	}

	/**
	 * One rule.
	 *
	 * @param string $id Rule id.
	 * @return array|null
	 */
	public static function rule( $id ) {
		$rules = self::rules();
		return isset( $rules[ $id ] ) ? $rules[ $id ] : null;
	}

	/**
	 * Store a rule, adding it when the id is new.
	 *
	 * @param array $rule Clean rule.
	 * @return void
	 */
	public static function save_rule( $rule ) {
		$rules                = self::rules();
		$rules[ $rule['id'] ] = $rule;
		self::write_rules( $rules );
	}

	/**
	 * Remove a rule.
	 *
	 * @param string $id Rule id.
	 * @return void
	 */
	public static function delete_rule( $id ) {
		$rules = self::rules();
		unset( $rules[ $id ] );
		self::write_rules( $rules );
	}

	/**
	 * Write the whole rule list.
	 *
	 * @param array $rules Rules keyed by id.
	 * @return void
	 */
	public static function write_rules( $rules ) {
		// Autoloaded: the rules are read on every product page and cart calculation.
		update_option( self::RULES, array_values( $rules ), true );
		self::$rules = null;
	}

	/**
	 * Forget cached options, for example after another request changed them.
	 *
	 * @return void
	 */
	public static function flush() {
		self::$rules    = null;
		self::$settings = null;
	}

	/**
	 * A blank rule with every key present.
	 *
	 * @return array
	 */
	public static function empty_rule() {
		return array(
			'id'            => '',
			'name'          => '',
			'active'        => 1,
			'priority'      => 10,
			'scope'         => 'all',
			'categories'    => array(),
			'products'      => array(),
			'skip_products' => array(),
			'roles'         => array(),
			'count_mode'    => 'product',
			'type'          => 'percent',
			'tiers'         => array(),
			'date_from'     => '',
			'date_to'       => '',
		);
	}

	/**
	 * A new rule id.
	 *
	 * @return string
	 */
	public static function new_id() {
		return 'r' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 12 );
	}

	/**
	 * Clean a submitted rule.
	 *
	 * @param array $raw Unslashed input.
	 * @return array Clean rule. Its tiers may be empty; callers decide whether that is an error.
	 */
	public static function sanitize_rule( $raw ) {
		$raw  = is_array( $raw ) ? $raw : array();
		$rule = self::empty_rule();

		$rule['id'] = isset( $raw['id'] ) ? preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $raw['id'] ) ) : '';
		if ( '' === $rule['id'] ) {
			$rule['id'] = self::new_id();
		}

		$rule['name']       = isset( $raw['name'] ) ? sanitize_text_field( $raw['name'] ) : '';
		$rule['active']     = empty( $raw['active'] ) ? 0 : 1;
		$rule['priority']   = isset( $raw['priority'] ) ? max( 0, min( 999, absint( $raw['priority'] ) ) ) : 10;
		$rule['scope']      = self::pick( $raw, 'scope', array_keys( self::scopes() ), 'all' );
		$rule['count_mode'] = self::pick( $raw, 'count_mode', array_keys( self::count_modes() ), 'product' );
		$rule['type']       = self::pick( $raw, 'type', array_keys( self::types() ), 'percent' );

		$rule['categories']    = self::ids( isset( $raw['categories'] ) ? $raw['categories'] : array() );
		$rule['products']      = self::ids( isset( $raw['products'] ) ? $raw['products'] : array() );
		$rule['skip_products'] = self::ids( isset( $raw['skip_products'] ) ? $raw['skip_products'] : array() );

		$roles = isset( $raw['roles'] ) && is_array( $raw['roles'] ) ? array_map( 'sanitize_key', $raw['roles'] ) : array();
		$valid = array_merge( array_keys( wp_roles()->roles ), array( self::GUEST_ROLE ) );

		$rule['roles'] = array_values( array_intersect( array_unique( $roles ), $valid ) );

		$rule['date_from'] = self::date( isset( $raw['date_from'] ) ? $raw['date_from'] : '' );
		$rule['date_to']   = self::date( isset( $raw['date_to'] ) ? $raw['date_to'] : '' );
		if ( '' !== $rule['date_from'] && '' !== $rule['date_to'] && $rule['date_to'] < $rule['date_from'] ) {
			$swap              = $rule['date_from'];
			$rule['date_from'] = $rule['date_to'];
			$rule['date_to']   = $swap;
		}

		$rule['tiers'] = self::sanitize_tiers( isset( $raw['tiers'] ) ? $raw['tiers'] : array(), $rule['type'] );

		if ( '' === $rule['name'] ) {
			$rule['name'] = __( 'Quantity discount', 'demfilz-quantity-discounts-for-woocommerce' );
		}

		return $rule;
	}

	/**
	 * Clean a tier list: whole minimum quantities of 1 or more, valid amounts, sorted, one tier per quantity.
	 *
	 * Accepts either a list of array( 'min' => , 'amount' => ) rows or the two parallel
	 * arrays a form posts ( 'min' => array(), 'amount' => array() ).
	 *
	 * @param array  $raw  Tier input.
	 * @param string $type Discount kind.
	 * @return array List of array( 'min' => int, 'amount' => float ).
	 */
	public static function sanitize_tiers( $raw, $type ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		if ( isset( $raw['min'] ) && is_array( $raw['min'] ) ) {
			$rows    = array();
			$amounts = isset( $raw['amount'] ) && is_array( $raw['amount'] ) ? array_values( $raw['amount'] ) : array();
			foreach ( array_values( $raw['min'] ) as $i => $min ) {
				$rows[] = array(
					'min'    => $min,
					'amount' => isset( $amounts[ $i ] ) ? $amounts[ $i ] : '',
				);
			}
			$raw = $rows;
		}

		$by_min = array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['min'], $row['amount'] ) ) {
				continue;
			}
			$min    = trim( (string) $row['min'] );
			$amount = trim( (string) $row['amount'] );
			if ( '' === $min || '' === $amount || ! is_numeric( $min ) || ! is_numeric( wc_format_decimal( $amount ) ) ) {
				continue;
			}

			$min    = (int) floor( (float) $min );
			$amount = (float) wc_format_decimal( $amount );

			if ( $min < 1 ) {
				continue;
			}
			if ( 'percent' === $type ) {
				if ( $amount <= 0 ) {
					continue;
				}
				$amount = min( 100.0, $amount );
			} elseif ( 'fixed' === $type && $amount <= 0 ) {
				continue;
			} elseif ( 'price' === $type && $amount < 0 ) {
				continue;
			}

			$by_min[ $min ] = array(
				'min'    => $min,
				'amount' => $amount,
			);
		}

		ksort( $by_min, SORT_NUMERIC );

		return array_slice( array_values( $by_min ), 0, self::MAX_TIERS );
	}

	/**
	 * A product's own tier settings.
	 *
	 * @param int $product_id Parent product id.
	 * @return array Keys mode (inherit|custom|none), type, count_mode, tiers.
	 */
	public static function product_tiers( $product_id ) {
		$stored = get_post_meta( $product_id, self::PRODUCT_META, true );
		if ( ! is_array( $stored ) ) {
			return array(
				'mode'       => 'inherit',
				'type'       => 'percent',
				'count_mode' => 'product',
				'tiers'      => array(),
			);
		}

		// Cleaned on every read: the meta can also be written through the WooCommerce REST API.
		return self::sanitize_product_tiers( $stored );
	}

	/**
	 * Clean a product's submitted tier settings.
	 *
	 * @param array $raw Unslashed input.
	 * @return array
	 */
	public static function sanitize_product_tiers( $raw ) {
		$raw  = is_array( $raw ) ? $raw : array();
		$type = self::pick( $raw, 'type', array_keys( self::types() ), 'percent' );

		return array(
			'mode'       => self::pick( $raw, 'mode', array( 'inherit', 'custom', 'none' ), 'inherit' ),
			'type'       => $type,
			'count_mode' => self::pick( $raw, 'count_mode', array_keys( self::count_modes( false ) ), 'product' ),
			'tiers'      => self::sanitize_tiers( isset( $raw['tiers'] ) ? $raw['tiers'] : array(), $type ),
		);
	}

	/**
	 * One allowed value from input, or a fallback.
	 *
	 * @param array  $raw      Input.
	 * @param string $key      Key.
	 * @param array  $allowed  Allowed values.
	 * @param string $fallback Default.
	 * @return string
	 */
	private static function pick( $raw, $key, $allowed, $fallback ) {
		$value = isset( $raw[ $key ] ) ? sanitize_key( (string) $raw[ $key ] ) : '';
		return in_array( $value, $allowed, true ) ? $value : $fallback;
	}

	/**
	 * A list of positive ids from an array or comma separated string.
	 *
	 * @param mixed $raw Input.
	 * @return int[]
	 */
	private static function ids( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = explode( ',', $raw );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}
		return array_values( array_unique( array_filter( array_map( 'absint', $raw ) ) ) );
	}

	/**
	 * A Y-m-d date or an empty string.
	 *
	 * @param mixed $raw Input.
	 * @return string
	 */
	private static function date( $raw ) {
		$raw = trim( (string) $raw );
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m ) ) {
			return '';
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $raw : '';
	}
}
