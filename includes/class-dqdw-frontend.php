<?php
/**
 * Storefront output: product page pricing table, shop badge and shortcode.
 *
 * @package DemfilzQuantityDiscounts
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shows customers what they save at each quantity.
 */
class DQDW_Frontend {

	/**
	 * Most variations whose price tables are embedded in the page for forms that do not use
	 * WooCommerce's variation events (the Add to Cart with Options block).
	 */
	const MAX_EMBEDDED_VARIATIONS = 100;

	/**
	 * Engine.
	 *
	 * @var DQDW_Engine
	 */
	private $engine;

	/**
	 * Products whose table was already printed in this request.
	 *
	 * @var int[]
	 */
	private $printed = array();

	/**
	 * Whether a variable product has any discount source, cached per parent for the request.
	 *
	 * @var bool[]
	 */
	private $parent_has_sources = array();

	/**
	 * Constructor.
	 *
	 * @param DQDW_Engine $engine Engine.
	 */
	public function __construct( $engine ) {
		$this->engine = $engine;
	}

	/**
	 * Register hooks. Every position hook is registered; each one checks the setting when it runs,
	 * so no translated setting is read before init.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'woocommerce_before_add_to_cart_form', array( $this, 'table_before_cart' ) );
		add_action( 'woocommerce_after_add_to_cart_form', array( $this, 'table_after_cart' ) );
		add_action( 'woocommerce_after_single_product_summary', array( $this, 'table_after_summary' ), 5 );
		add_action( 'woocommerce_after_shop_loop_item_title', array( $this, 'loop_badge' ), 15 );
		add_filter( 'woocommerce_available_variation', array( $this, 'variation_data' ), 20, 3 );
		add_shortcode( 'dqdw_pricing_table', array( $this, 'shortcode' ) );

		// Keep optimisers from bundling the table script, so updates are never served stale.
		add_filter( 'autoptimize_filter_js_exclude', array( $this, 'optimizer_exclude_csv' ) );
		add_filter( 'rocket_exclude_js', array( $this, 'optimizer_exclude_list' ) );
		add_filter( 'litespeed_optimize_js_excludes', array( $this, 'optimizer_exclude_list' ) );
		add_filter( 'sgo_js_minify_exclude', array( $this, 'optimizer_exclude_handles' ) );
	}

	/**
	 * Register the storefront assets and load them where they are needed.
	 *
	 * @return void
	 */
	public function assets() {
		wp_register_style( 'dqdw-frontend', DQDW_URL . 'public/css/frontend.css', array(), DQDW_VERSION );
		wp_register_script( 'dqdw-table', DQDW_URL . 'public/js/pricing-table.js', array(), DQDW_VERSION, true );

		wp_localize_script(
			'dqdw-table',
			'dqdwTable',
			array(
				'decimals'  => wc_get_price_decimals(),
				'decSep'    => wc_get_price_decimal_separator(),
				'thouSep'   => wc_get_price_thousand_separator(),
				'format'    => get_woocommerce_price_format(),
				'symbol'    => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, get_bloginfo( 'charset' ) ),
				// wc_price() drops ".00" when the store trims zeros: 1 then prints shorter than 1.50.
				'trimZeros' => wc_get_price_decimals() > 0 && strlen( $this->engine->money_text( 1 ) ) < strlen( $this->engine->money_text( 1.5 ) ),
				/* translators: 1: quantity, 2: unit price, 3: line total */
				'live'      => __( '%1$s x %2$s = %3$s', 'demfilz-quantity-discounts-for-woocommerce' ),
				/* translators: 1: quantity, 2: unit price, 3: line total, 4: amount saved */
				'liveSave'  => __( '%1$s x %2$s = %3$s (you save %4$s)', 'demfilz-quantity-discounts-for-woocommerce' ),
			)
		);

		$loop = DQDW_Store::setting( 'loop_badge' ) && ( is_shop() || is_product_taxonomy() );
		if ( is_product() || $loop ) {
			wp_enqueue_style( 'dqdw-frontend' );
		}
	}

	/**
	 * Table above the add to cart form.
	 *
	 * @return void
	 */
	public function table_before_cart() {
		$this->maybe_table( 'before_cart' );
	}

	/**
	 * Table below the add to cart form.
	 *
	 * @return void
	 */
	public function table_after_cart() {
		$this->maybe_table( 'after_cart' );
	}

	/**
	 * Table below the product summary.
	 *
	 * @return void
	 */
	public function table_after_summary() {
		$this->maybe_table( 'after_summary' );
	}

	/**
	 * Print the table on the single product page when this is the chosen position.
	 *
	 * @param string $position Position the calling hook stands for.
	 * @return void
	 */
	private function maybe_table( $position ) {
		global $product;

		if ( ! DQDW_Store::setting( 'table_enabled' ) || DQDW_Store::setting( 'table_position' ) !== $position ) {
			return;
		}
		if ( ! is_product() || ! $product instanceof WC_Product ) {
			return;
		}

		echo wp_kses( $this->table( $product ), $this->allowed_html() );
	}

	/**
	 * Shortcode [dqdw_pricing_table product="123"]. Without a product it uses the current one.
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public function shortcode( $atts ) {
		$atts    = shortcode_atts( array( 'product' => 0 ), $atts, 'dqdw_pricing_table' );
		$product = absint( $atts['product'] ) ? wc_get_product( absint( $atts['product'] ) ) : null;
		if ( ! $product && isset( $GLOBALS['product'] ) ) {
			$product = $GLOBALS['product'];
		}
		if ( ! $product instanceof WC_Product ) {
			return '';
		}

		// Unpublished products keep their prices private unless the viewer may read them.
		$owner_id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		if ( 'publish' !== get_post_status( $owner_id ) && ! current_user_can( 'read_post', $owner_id ) ) {
			return '';
		}

		return wp_kses( $this->table( $product, true ), $this->allowed_html() );
	}

	/**
	 * Build the pricing table for a product.
	 *
	 * @param WC_Product $product Product.
	 * @param bool       $force   Print even if it was already printed (shortcode).
	 * @return string HTML, or empty when the product has no quantity discount.
	 */
	public function table( $product, $force = false ) {
		if ( ! $force && in_array( $product->get_id(), $this->printed, true ) ) {
			return '';
		}

		$variable = $product->is_type( 'variable' );
		$model    = $variable ? $this->preview( $product ) : $this->model( $product );
		if ( null === $model ) {
			return '';
		}

		$columns = array(
			'discount' => DQDW_Store::setting( 'table_discount' ) && $model['discount_column'],
			'price'    => (bool) DQDW_Store::setting( 'table_price' ),
		);
		$config  = array(
			'model'    => $this->client_model( $model ),
			'variable' => $variable,
			'columns'  => $columns,
		);
		if ( $variable && count( $product->get_children() ) <= self::MAX_EMBEDDED_VARIATIONS ) {
			$config['variations'] = array();
			foreach ( $product->get_children() as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( $child && $child->is_purchasable() ) {
					$child_model                       = $this->model( $child );
					$config['variations'][ $child_id ] = null === $child_model ? false : $this->client_model( $child_model );
				}
			}
		}

		$this->printed[] = $product->get_id();
		wp_enqueue_style( 'dqdw-frontend' );
		wp_enqueue_script( 'dqdw-table' );

		$html  = '<div class="dqdw-pricing" data-product="' . esc_attr( (string) $product->get_id() ) . '" data-dqdw="' . esc_attr( wp_json_encode( $config ) ) . '">';
		$html .= '<table class="dqdw-pricing__table">';
		$title = (string) DQDW_Store::setting( 'table_title' );
		if ( '' !== $title ) {
			$html .= '<caption class="dqdw-pricing__title">' . esc_html( $title ) . '</caption>';
		}
		$html .= '<thead><tr>';
		$html .= '<th scope="col">' . esc_html__( 'Quantity', 'demfilz-quantity-discounts-for-woocommerce' ) . '</th>';
		if ( $columns['discount'] ) {
			$html .= '<th scope="col">' . esc_html__( 'Discount', 'demfilz-quantity-discounts-for-woocommerce' ) . '</th>';
		}
		if ( $columns['price'] ) {
			$html .= '<th scope="col">' . esc_html__( 'Price per item', 'demfilz-quantity-discounts-for-woocommerce' ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';

		foreach ( $model['rows'] as $row ) {
			$html .= '<tr class="dqdw-pricing__row" data-min="' . esc_attr( (string) $row['min'] ) . '" data-max="' . esc_attr( (string) $row['max'] ) . '">';
			$html .= '<th scope="row">' . esc_html( $row['range'] ) . '</th>';
			if ( $columns['discount'] ) {
				$html .= '<td>' . esc_html( '' === $row['label'] ? '-' : $row['label'] ) . '</td>';
			}
			if ( $columns['price'] ) {
				$html .= '<td class="dqdw-pricing__price">' . ( null === $row['price'] ? '-' : wp_kses( wc_price( $row['price'] ), $this->allowed_html() ) ) . '</td>';
			}
			$html .= '</tr>';
		}

		$html .= '</tbody></table>';
		if ( $variable ) {
			$html .= '<p class="dqdw-pricing__note" hidden>' . esc_html__( 'No quantity discount for this option.', 'demfilz-quantity-discounts-for-woocommerce' ) . '</p>';
		}
		if ( DQDW_Store::setting( 'table_live' ) ) {
			$html .= '<p class="dqdw-pricing__live" aria-live="polite" aria-atomic="true"></p>';
		}
		$html .= '</div>';

		/**
		 * Filter the pricing table HTML. The result is passed through wp_kses with the table allowlist.
		 *
		 * @param string     $html    Table HTML.
		 * @param WC_Product $product Product.
		 * @param array      $model   Rows shown.
		 */
		return (string) apply_filters( 'dqdw_pricing_table_html', $html, $product, $model );
	}

	/**
	 * The table rows for a simple product or a variation, priced the way the cart prices them.
	 *
	 * @param WC_Product $product Simple product or variation.
	 * @return array|null array( 'rows' => array of array( 'min', 'max', 'range', 'label', 'price'
	 *                    (shown price or null) ), 'base' => shown price without a discount,
	 *                    'discount_column' => bool ), or null when nothing is discounted.
	 */
	public function model( $product ) {
		$schedule = $this->engine->schedule( $product );
		if ( null === $schedule ) {
			return null;
		}

		$current = $this->engine->display_price( $product, $schedule['prices']['current'] );
		$rows    = array();
		foreach ( $schedule['rows'] as $row ) {
			$price  = $this->engine->display_price( $product, $row['price'] );
			$rows[] = array(
				'min'   => (int) $row['min'],
				'max'   => (int) $row['max'],
				'range' => $this->range_text( $row ),
				'label' => null === $row['result'] ? '' : $this->row_label( $product, $row['result'], $price, $current ),
				'price' => $price,
			);
		}

		return array(
			'rows'            => $rows,
			'base'            => $current,
			'discount_column' => $this->has_non_price_type( $schedule['candidates'] ),
		);
	}

	/**
	 * The rows a variable product shows before a variation is chosen: its first rule's tiers,
	 * without prices.
	 *
	 * @param WC_Product $product Variable product.
	 * @return array|null Same shape as model(), with null prices.
	 */
	public function preview( $product ) {
		$candidates = $this->engine->candidates( $this->engine->sources( $product ) );
		if ( empty( $candidates ) ) {
			return null;
		}

		$source = $candidates[0];
		$tiers  = array_values( $source['tiers'] );
		$rows   = array();
		if ( $tiers[0]['min'] > 1 ) {
			$rows[] = array(
				'min'   => 1,
				'max'   => (int) $tiers[0]['min'] - 1,
				'label' => '',
			);
		}
		foreach ( $tiers as $i => $tier ) {
			$label = '';
			if ( 'percent' === $source['type'] ) {
				$label = $this->engine->tier_label( 'percent', $tier['amount'] );
			} elseif ( 'fixed' === $source['type'] ) {
				/* translators: %s: amount such as $2.00 */
				$label = sprintf( __( '%s off each', 'demfilz-quantity-discounts-for-woocommerce' ), $this->engine->money_text( $this->engine->display_price( $product, $tier['amount'] ) ) );
			}
			$rows[] = array(
				'min'   => (int) $tier['min'],
				'max'   => isset( $tiers[ $i + 1 ] ) ? (int) $tiers[ $i + 1 ]['min'] - 1 : 0,
				'label' => $label,
			);
		}
		foreach ( $rows as $i => $row ) {
			$rows[ $i ]['range'] = $this->range_text( $row );
			$rows[ $i ]['price'] = null;
		}

		return array(
			'rows'            => $rows,
			'base'            => null,
			'discount_column' => $this->has_non_price_type( $candidates ),
		);
	}

	/**
	 * The model as sent to the browser: prices also preformatted, so the table cells match the
	 * store's own price formatting exactly.
	 *
	 * @param array $model Result of model() or preview().
	 * @return array
	 */
	private function client_model( $model ) {
		$rows = array();
		foreach ( $model['rows'] as $row ) {
			$rows[] = array(
				'min'       => $row['min'],
				'max'       => $row['max'],
				'range'     => $row['range'],
				'label'     => $row['label'],
				'price'     => $row['price'],
				'priceText' => null === $row['price'] ? '' : $this->engine->money_text( $row['price'] ),
			);
		}
		return array(
			'rows' => $rows,
			'base' => $model['base'],
		);
	}

	/**
	 * Whether any candidate gives a percentage or an amount off, which the Discount column shows.
	 * Fixed unit prices speak for themselves in the price column.
	 *
	 * @param array[] $candidates Sources.
	 * @return bool
	 */
	private function has_non_price_type( $candidates ) {
		foreach ( $candidates as $source ) {
			if ( 'price' !== $source['type'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The Discount column text for a row.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param array      $result  Result of price_at().
	 * @param float      $price   Shown row price.
	 * @param float      $current Shown price without a discount.
	 * @return string
	 */
	private function row_label( $product, $result, $price, $current ) {
		if ( 'price' !== $result['source']['type'] ) {
			return $this->engine->result_label( $product, $result );
		}
		if ( $current <= 0 ) {
			return '';
		}
		/* translators: %s: percentage such as 10% */
		return sprintf( __( '%s off', 'demfilz-quantity-discounts-for-woocommerce' ), $this->engine->percent_text( round( ( 1 - $price / $current ) * 100, 1 ) ) );
	}

	/**
	 * The quantity column text: "1 - 4", "5" or "10+".
	 *
	 * @param array $row Row with min and max (0 = no upper limit).
	 * @return string
	 */
	private function range_text( $row ) {
		if ( 0 === (int) $row['max'] ) {
			/* translators: %s: minimum quantity, as in "10 or more" */
			return sprintf( __( '%s+', 'demfilz-quantity-discounts-for-woocommerce' ), number_format_i18n( $row['min'] ) );
		}
		if ( (int) $row['max'] === (int) $row['min'] ) {
			return number_format_i18n( $row['min'] );
		}
		/* translators: 1: lowest quantity, 2: highest quantity of a range such as 5 - 9 */
		return sprintf( __( '%1$s - %2$s', 'demfilz-quantity-discounts-for-woocommerce' ), number_format_i18n( $row['min'] ), number_format_i18n( $row['max'] ) );
	}

	/**
	 * Give each variation its own rows and prices, so the table fills in when a variation is
	 * chosen (also for variations loaded over AJAX).
	 *
	 * @param array                $data      Variation data.
	 * @param WC_Product_Variable  $variable  Parent product.
	 * @param WC_Product_Variation $variation Variation.
	 * @return array
	 */
	public function variation_data( $data, $variable, $variation ) {
		$parent_id = $variable->get_id();
		if ( ! isset( $this->parent_has_sources[ $parent_id ] ) ) {
			$this->parent_has_sources[ $parent_id ] = (bool) $this->engine->sources( $variable );
		}
		if ( ! $this->parent_has_sources[ $parent_id ] ) {
			return $data;
		}

		$model        = $this->model( $variation );
		$data['dqdw'] = null === $model ? false : $this->client_model( $model );
		return $data;
	}

	/**
	 * "Buy more, save up to 20%" under the product title in shop and category lists.
	 *
	 * @return void
	 */
	public function loop_badge() {
		global $product;

		if ( ! DQDW_Store::setting( 'loop_badge' ) || ! $product instanceof WC_Product ) {
			return;
		}
		$text = $this->best_saving_text( $product );
		if ( '' === $text ) {
			return;
		}

		wp_enqueue_style( 'dqdw-frontend' );
		$label = str_replace( '{discount}', $text, (string) DQDW_Store::setting( 'loop_text' ) );
		echo '<span class="dqdw-badge">' . esc_html( $label ) . '</span>';
	}

	/**
	 * The deepest saving a product really offers, as text.
	 *
	 * @param WC_Product $product Product.
	 * @return string Empty when there is none.
	 */
	public function best_saving_text( $product ) {
		if ( $product->is_type( 'variable' ) ) {
			// Without one price to measure against, only percentage tiers can be summed up.
			$candidates = $this->engine->candidates( $this->engine->sources( $product ) );
			$best       = 0.0;
			foreach ( $candidates as $source ) {
				if ( 'percent' !== $source['type'] ) {
					return '';
				}
				$best = max( $best, (float) max( wp_list_pluck( $source['tiers'], 'amount' ) ) );
			}
			return $best > 0 ? $this->engine->percent_text( $best ) : '';
		}

		$model = $this->model( $product );
		if ( null === $model || $model['base'] <= 0 ) {
			return '';
		}
		$lowest = $model['base'];
		foreach ( $model['rows'] as $row ) {
			$lowest = min( $lowest, (float) $row['price'] );
		}
		$saving = $model['base'] - $lowest;
		if ( $saving <= 0 ) {
			return '';
		}

		$candidates = $this->engine->candidates( $this->engine->sources( $product ) );
		$types      = array_values( array_unique( wp_list_pluck( $candidates, 'type' ) ) );
		if ( array( 'fixed' ) === $types ) {
			return $this->engine->money_text( $saving );
		}
		$pct = floor( $saving / $model['base'] * 1000 ) / 10;
		return $pct >= 1 ? $this->engine->percent_text( $pct ) : '';
	}

	/**
	 * Tags the table may contain.
	 *
	 * @return array
	 */
	private function allowed_html() {
		return array(
			'div'     => array(
				'class'        => true,
				'data-product' => true,
				'data-dqdw'    => true,
			),
			'p'       => array(
				'class'       => true,
				'aria-live'   => true,
				'aria-atomic' => true,
				'hidden'      => true,
			),
			'table'   => array( 'class' => true ),
			'caption' => array( 'class' => true ),
			'thead'   => array(),
			'tbody'   => array(),
			'tr'      => array(
				'class'    => true,
				'data-min' => true,
				'data-max' => true,
			),
			'th'      => array(
				'class' => true,
				'scope' => true,
			),
			'td'      => array( 'class' => true ),
			'span'    => array(
				'class'       => true,
				'translate'   => true,
				'aria-hidden' => true,
			),
			'bdi'     => array(),
			'del'     => array( 'aria-hidden' => true ),
			'ins'     => array(),
		);
	}

	/**
	 * The plugin's script folder relative to the plugins directory, for optimiser exclusions.
	 *
	 * @return string
	 */
	private function script_path() {
		return dirname( DQDW_BASENAME ) . '/public/js/';
	}

	/**
	 * Autoptimize exclusion (comma separated string).
	 *
	 * @param string $excluded Existing exclusions.
	 * @return string
	 */
	public function optimizer_exclude_csv( $excluded ) {
		return trim( (string) $excluded . ', ' . $this->script_path(), ', ' );
	}

	/**
	 * WP Rocket and LiteSpeed exclusions (array of patterns).
	 *
	 * @param array $excluded Existing exclusions.
	 * @return array
	 */
	public function optimizer_exclude_list( $excluded ) {
		$excluded   = is_array( $excluded ) ? $excluded : array();
		$excluded[] = $this->script_path();
		return $excluded;
	}

	/**
	 * SiteGround Optimizer exclusions (array of handles).
	 *
	 * @param array $excluded Existing handles.
	 * @return array
	 */
	public function optimizer_exclude_handles( $excluded ) {
		$excluded   = is_array( $excluded ) ? $excluded : array();
		$excluded[] = 'dqdw-table';
		return $excluded;
	}
}
