<?php
/**
 * Discount engine: which tiers apply to a product and what an item costs at a quantity.
 *
 * Prices are worked out from the product's stored (unfiltered) price, so a currency switcher
 * or any other filter on the product price is applied once, on top of the discounted price,
 * exactly as it is for a normal price. Every display helper converts a stored price into the
 * price shoppers see through the same filters.
 *
 * @package DemfilzQuantityDiscounts
 */

defined( 'ABSPATH' ) || exit;

/**
 * Resolves discount sources and prices. Stateless apart from a small per-request cache.
 */
class DQDW_Engine {

	/**
	 * Category ids per parent product, cached for the request.
	 *
	 * @var array
	 */
	private $category_cache = array();

	/**
	 * Every discount source that could apply to a product for the current customer, best first.
	 *
	 * A source is array( 'kind' => 'product'|'rule', 'id' => string, 'name' => string,
	 * 'type' => string, 'count_mode' => string, 'tiers' => array ). A product with its own
	 * tiers returns only those; a product switched to "no quantity discounts" returns nothing.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param array|null $roles   Customer roles, or null for the current visitor.
	 * @return array[]
	 */
	public function sources( $product, $roles = null ) {
		// External products are sold elsewhere and grouped products are priced by their children.
		if ( ! $product instanceof WC_Product || $product->is_type( array( 'external', 'grouped' ) ) ) {
			return array();
		}

		$parent_id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		$own       = DQDW_Store::product_tiers( $parent_id );

		if ( 'none' === $own['mode'] ) {
			return array();
		}

		if ( 'custom' === $own['mode'] && ! empty( $own['tiers'] ) ) {
			$sources = array(
				array(
					'kind'       => 'product',
					'id'         => 'p' . $parent_id,
					'name'       => '',
					'type'       => $own['type'],
					'count_mode' => $own['count_mode'],
					'tiers'      => $own['tiers'],
				),
			);
		} else {
			$sources = array();
			$roles   = null === $roles ? $this->customer_roles() : $roles;
			foreach ( $this->rules_by_priority() as $rule ) {
				if ( $this->rule_applies( $rule, $product, $roles ) ) {
					$sources[] = array(
						'kind'       => 'rule',
						'id'         => $rule['id'],
						'name'       => $rule['name'],
						'type'       => $rule['type'],
						'count_mode' => $rule['count_mode'],
						'tiers'      => $rule['tiers'],
					);
				}
			}
		}

		/**
		 * Filter the discount sources for a product.
		 *
		 * @param array[]    $sources Sources, the one used first.
		 * @param WC_Product $product Product or variation.
		 */
		$sources = (array) apply_filters( 'dqdw_sources', $sources, $product );

		return array_values(
			array_filter(
				$sources,
				function ( $source ) {
					return is_array( $source ) && ! empty( $source['tiers'] ) && isset( $source['kind'], $source['id'], $source['type'], $source['count_mode'] );
				}
			)
		);
	}

	/**
	 * The sources a price is chosen from: the first one, or all of them when the store gives the
	 * customer the best price.
	 *
	 * @param array[] $sources Sources from sources().
	 * @return array[]
	 */
	public function candidates( $sources ) {
		if ( empty( $sources ) ) {
			return array();
		}
		return 'best' === DQDW_Store::setting( 'rule_pick' ) ? array_values( $sources ) : array( $sources[0] );
	}

	/**
	 * Active, in-date rules with tiers, ordered by priority (lowest number first) then stored order.
	 *
	 * @return array[]
	 */
	public function rules_by_priority() {
		$today = current_time( 'Y-m-d' );
		$rules = array();
		$pos   = 0;

		foreach ( DQDW_Store::rules() as $rule ) {
			++$pos;
			if ( empty( $rule['active'] ) || empty( $rule['tiers'] ) ) {
				continue;
			}
			if ( '' !== $rule['date_from'] && $today < $rule['date_from'] ) {
				continue;
			}
			if ( '' !== $rule['date_to'] && $today > $rule['date_to'] ) {
				continue;
			}
			$rule['_pos'] = $pos;
			$rules[]      = $rule;
		}

		usort(
			$rules,
			function ( $a, $b ) {
				if ( (int) $a['priority'] === (int) $b['priority'] ) {
					return $a['_pos'] - $b['_pos'];
				}
				return (int) $a['priority'] - (int) $b['priority'];
			}
		);

		return $rules;
	}

	/**
	 * Whether a rule covers a product for a set of customer roles.
	 *
	 * @param array      $rule    Rule.
	 * @param WC_Product $product Product or variation. For a variable product, a rule listing
	 *                            any of its variations counts as covering it.
	 * @param array      $roles   Customer roles.
	 * @return bool
	 */
	public function rule_applies( $rule, $product, $roles ) {
		if ( ! empty( $rule['roles'] ) && ! array_intersect( $rule['roles'], $roles ) ) {
			return false;
		}

		$id        = $product->get_id();
		$parent_id = $product->get_parent_id() ? $product->get_parent_id() : $id;
		$ids       = array_unique( array( $id, $parent_id ) );

		if ( array_intersect( $ids, $rule['skip_products'] ) ) {
			return false;
		}

		if ( 'products' === $rule['scope'] ) {
			if ( array_intersect( $ids, $rule['products'] ) ) {
				return true;
			}
			return $product->is_type( 'variable' ) && array_intersect( $product->get_children(), $rule['products'] );
		}

		if ( 'categories' === $rule['scope'] ) {
			return (bool) array_intersect( $this->category_ids( $parent_id ), $rule['categories'] );
		}

		return true;
	}

	/**
	 * A product's category ids including every ancestor category, so a rule on "Clothing" covers "Clothing > Shirts".
	 *
	 * @param int $product_id Parent product id.
	 * @return int[]
	 */
	public function category_ids( $product_id ) {
		if ( ! isset( $this->category_cache[ $product_id ] ) ) {
			$ids = wc_get_product_term_ids( $product_id, 'product_cat' );
			$all = $ids;
			foreach ( $ids as $term_id ) {
				$all = array_merge( $all, get_ancestors( $term_id, 'product_cat', 'taxonomy' ) );
			}
			$this->category_cache[ $product_id ] = array_values( array_unique( array_map( 'intval', $all ) ) );
		}
		return $this->category_cache[ $product_id ];
	}

	/**
	 * Roles of the current visitor; signed-out visitors carry the guest pseudo role.
	 *
	 * @return string[]
	 */
	public function customer_roles() {
		$user  = wp_get_current_user();
		$roles = ( $user && $user->exists() ) ? (array) $user->roles : array( DQDW_Store::GUEST_ROLE );

		/**
		 * Filter the roles used to match role-restricted rules.
		 *
		 * @param string[] $roles Role slugs.
		 */
		return (array) apply_filters( 'dqdw_customer_roles', $roles );
	}

	/**
	 * The tier reached at a quantity.
	 *
	 * @param array $tiers Sorted tiers.
	 * @param float $qty   Counted quantity.
	 * @return array|null
	 */
	public function tier_for( $tiers, $qty ) {
		$found = null;
		foreach ( $tiers as $tier ) {
			if ( $qty >= $tier['min'] ) {
				$found = $tier;
			}
		}
		return $found;
	}

	/**
	 * Apply one tier to a unit price.
	 *
	 * @param float  $base   Unit price before the discount.
	 * @param string $type   percent|fixed|price.
	 * @param float  $amount Tier amount.
	 * @param float  $extras Amount another extension added to this line (paid options), kept on top of a fixed price.
	 * @return float Never below zero and never above the base price.
	 */
	public function apply( $base, $type, $amount, $extras = 0.0 ) {
		$base = (float) $base;

		if ( 'percent' === $type ) {
			$price = $base * ( 1 - min( 100, (float) $amount ) / 100 );
		} elseif ( 'fixed' === $type ) {
			$price = $base - (float) $amount;
		} else {
			$price = (float) $amount + (float) $extras;
		}

		return max( 0.0, min( $base, $price ) );
	}

	/**
	 * The stored unit prices a quantity discount starts from, honouring the sale price setting.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return array|null array( 'base' => price the discount applies to, 'current' => price the
	 *                    customer would pay without it, 'extras' => amount another extension
	 *                    added to the line ), or null when discounts must not apply.
	 */
	public function base_prices( $product ) {
		$current = $product->get_price( 'edit' );
		if ( '' === $current || null === $current || ! is_numeric( $current ) ) {
			return null;
		}
		$current = (float) $current;

		// The price as loaded from the database; anything above it was added by another extension.
		$data   = $product->get_data();
		$stored = isset( $data['price'] ) && is_numeric( $data['price'] ) ? (float) $data['price'] : $current;
		$extras = max( 0.0, $current - $stored );
		$base   = $current;

		if ( $product->is_on_sale( 'edit' ) ) {
			$mode = DQDW_Store::setting( 'sale_mode' );
			if ( 'skip' === $mode ) {
				return null;
			}
			$regular = $product->get_regular_price( 'edit' );
			if ( 'regular' === $mode && is_numeric( $regular ) ) {
				$base = (float) $regular + $extras;
			}
		}

		return array(
			'base'    => $base,
			'current' => $current,
			'extras'  => $extras,
		);
	}

	/**
	 * The stored unit price of a product at a counted quantity under one source.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param array      $source  Discount source.
	 * @param float      $qty     Counted quantity.
	 * @param array|null $prices  Result of base_prices(), when the caller already has it.
	 * @return array|null array( 'price', 'current', 'tier', 'source' ), or null when no tier is
	 *                    reached or the tier would not lower the price.
	 */
	public function price_at( $product, $source, $qty, $prices = null ) {
		$prices = null === $prices ? $this->base_prices( $product ) : $prices;
		if ( null === $prices ) {
			return null;
		}

		$tier = $this->tier_for( $source['tiers'], $qty );
		if ( null === $tier ) {
			return null;
		}

		$price = min( $prices['current'], $this->apply( $prices['base'], $source['type'], $tier['amount'], $prices['extras'] ) );

		/**
		 * Filter the discounted unit price (a stored price, before tax display and price filters).
		 *
		 * @param float      $price   Discounted unit price.
		 * @param WC_Product $product Product or variation.
		 * @param array      $source  Discount source.
		 * @param array      $tier    Tier reached.
		 * @param float      $qty     Counted quantity.
		 */
		$price = (float) apply_filters( 'dqdw_discounted_price', $price, $product, $source, $tier, $qty );

		// Whole cents (or the store's decimals), so quantity x unit price always equals the line.
		$price = max( 0.0, (float) wc_format_decimal( $price, wc_get_price_decimals() ) );

		if ( $price >= $prices['current'] ) {
			return null;
		}

		return array(
			'price'   => $price,
			'current' => $prices['current'],
			'tier'    => $tier,
			'source'  => $source,
		);
	}

	/**
	 * The lowest price among candidate sources.
	 *
	 * @param WC_Product     $product    Product or variation.
	 * @param array[]        $candidates Sources to choose from.
	 * @param float|callable $qty        Counted quantity, or a callback returning it for a source.
	 * @param array          $prices     Result of base_prices().
	 * @return array|null Result of price_at() for the winning source.
	 */
	public function best_price( $product, $candidates, $qty, $prices ) {
		$best = null;
		foreach ( $candidates as $source ) {
			$counted = is_callable( $qty ) ? (float) call_user_func( $qty, $source ) : (float) $qty;
			$try     = $this->price_at( $product, $source, $counted, $prices );
			if ( null !== $try && ( null === $best || $try['price'] < $best['price'] ) ) {
				$best = $try;
			}
		}
		return $best;
	}

	/**
	 * The nearest tier that would lower the price below what the customer pays now.
	 *
	 * @param WC_Product     $product    Product or variation.
	 * @param array[]        $candidates Sources to choose from.
	 * @param float|callable $qty        Counted quantity, or a callback returning it for a source.
	 * @param array          $prices     Result of base_prices().
	 * @param float          $now        Stored unit price paid now.
	 * @return array|null array( 'need' => extra items, 'price' => stored unit price then ).
	 */
	public function next_saving( $product, $candidates, $qty, $prices, $now ) {
		$best = null;
		foreach ( $candidates as $source ) {
			$counted = is_callable( $qty ) ? (float) call_user_func( $qty, $source ) : (float) $qty;
			foreach ( $source['tiers'] as $tier ) {
				if ( $tier['min'] <= $counted ) {
					continue;
				}
				$try = $this->price_at( $product, $source, $tier['min'], $prices );
				if ( null === $try || $try['price'] >= $now ) {
					continue;
				}
				$need = $tier['min'] - $counted;
				if ( null === $best || $need < $best['need'] || ( $need === $best['need'] && $try['price'] < $best['price'] ) ) {
					$best = array(
						'need'  => $need,
						'price' => $try['price'],
					);
				}
				break;
			}
		}
		return $best;
	}

	/**
	 * The price table for one product or variation, priced exactly the way the cart prices it.
	 *
	 * Rows start at quantity 1 and at every tier of the candidate sources; rows that would not
	 * change the price are merged into the row before.
	 *
	 * @param WC_Product $product Simple product or variation.
	 * @return array|null array( 'rows' => array of array( 'min', 'max' (0 = no limit), 'price'
	 *                    (stored), 'result' (price_at() or null) ), 'prices' => base_prices(),
	 *                    'candidates' => sources ), or null when no tier lowers the price.
	 */
	public function schedule( $product ) {
		$sources = $this->sources( $product );
		$prices  = empty( $sources ) ? null : $this->base_prices( $product );
		if ( null === $prices ) {
			return null;
		}

		$candidates = $this->candidates( $sources );
		$mins       = array( 1 );
		foreach ( $candidates as $source ) {
			foreach ( $source['tiers'] as $tier ) {
				$mins[] = (int) $tier['min'];
			}
		}
		$mins = array_values( array_unique( $mins ) );
		sort( $mins, SORT_NUMERIC );

		$rows = array();
		foreach ( $mins as $min ) {
			$best  = $this->best_price( $product, $candidates, $min, $prices );
			$price = null === $best ? $prices['current'] : $best['price'];
			$count = count( $rows );
			if ( $count > 0 && abs( $rows[ $count - 1 ]['price'] - $price ) < 0.000001 ) {
				continue;
			}
			$rows[] = array(
				'min'    => $min,
				'price'  => $price,
				'result' => $best,
			);
		}

		$discounted = false;
		foreach ( $rows as $i => $row ) {
			$rows[ $i ]['max'] = isset( $rows[ $i + 1 ] ) ? $rows[ $i + 1 ]['min'] - 1 : 0;
			$discounted        = $discounted || null !== $row['result'];
		}
		if ( ! $discounted ) {
			return null;
		}

		return array(
			'rows'       => $rows,
			'prices'     => $prices,
			'candidates' => $candidates,
		);
	}

	/**
	 * A stored price as the product would report it, through every price filter (currency
	 * switchers and the like), without changing the product itself.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param float      $raw     Stored price.
	 * @return float
	 */
	public function shown_price( $product, $raw ) {
		$copy = clone $product;
		$copy->set_price( $raw );
		return (float) $copy->get_price();
	}

	/**
	 * A stored price as shoppers see it: price filters, then tax shown the way the shop (or the
	 * cart) shows prices.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param float      $raw     Stored price.
	 * @param string     $context shop|cart.
	 * @return float
	 */
	public function display_price( $product, $raw, $context = 'shop' ) {
		$args = array(
			'qty'   => 1,
			'price' => $this->shown_price( $product, $raw ),
		);

		if ( 'cart' === $context ) {
			$incl = WC()->cart ? WC()->cart->display_prices_including_tax() : 'incl' === get_option( 'woocommerce_tax_display_cart' );
			return (float) ( $incl ? wc_get_price_including_tax( $product, $args ) : wc_get_price_excluding_tax( $product, $args ) );
		}

		return (float) wc_get_price_to_display( $product, $args );
	}

	/**
	 * What a tier gives, as shoppers see it: "10% off", "$2.00 off each" or "$8.00 each".
	 *
	 * @param WC_Product $product Product or variation.
	 * @param array      $result  Result of price_at().
	 * @param string     $context shop|cart.
	 * @return string Plain text.
	 */
	public function result_label( $product, $result, $context = 'shop' ) {
		$type   = $result['source']['type'];
		$amount = (float) $result['tier']['amount'];

		if ( 'percent' === $type ) {
			return $this->tier_label( 'percent', $amount );
		}
		if ( 'fixed' === $type ) {
			/* translators: %s: amount such as $2.00 */
			return sprintf( __( '%s off each', 'demfilz-quantity-discounts-for-woocommerce' ), $this->money_text( $this->display_price( $product, $amount, $context ) ) );
		}
		/* translators: %s: unit price such as $8.00 */
		return sprintf( __( '%s each', 'demfilz-quantity-discounts-for-woocommerce' ), $this->money_text( $this->display_price( $product, $result['price'], $context ) ) );
	}

	/**
	 * A tier as entered, for the admin screens: "10% off", "$2.00 off each" or "$8.00 each".
	 *
	 * @param string $type   Discount kind.
	 * @param float  $amount Tier amount.
	 * @return string Plain text.
	 */
	public function tier_label( $type, $amount ) {
		if ( 'percent' === $type ) {
			/* translators: %s: percentage such as 10% */
			return sprintf( __( '%s off', 'demfilz-quantity-discounts-for-woocommerce' ), $this->percent_text( $amount ) );
		}
		if ( 'fixed' === $type ) {
			/* translators: %s: amount such as $2.00 */
			return sprintf( __( '%s off each', 'demfilz-quantity-discounts-for-woocommerce' ), $this->money_text( $amount ) );
		}
		/* translators: %s: unit price such as $8.00 */
		return sprintf( __( '%s each', 'demfilz-quantity-discounts-for-woocommerce' ), $this->money_text( $amount ) );
	}

	/**
	 * A percentage as text without trailing zeros, in the site's number format.
	 *
	 * @param float $value Percentage.
	 * @return string
	 */
	public function percent_text( $value ) {
		/* translators: %s: a percentage number such as 10 or 12.5; %% is the percent sign. */
		return sprintf( __( '%s%%', 'demfilz-quantity-discounts-for-woocommerce' ), wc_format_localized_decimal( wc_format_decimal( $value, 2, true ) ) );
	}

	/**
	 * An amount as plain text in the store currency.
	 *
	 * @param float $value Amount.
	 * @return string
	 */
	public function money_text( $value ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $value ) ), ENT_QUOTES, get_bloginfo( 'charset' ) );
	}
}
