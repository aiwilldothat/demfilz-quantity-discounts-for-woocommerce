<?php
/**
 * Product edit screen: a "Quantity discounts" tab for per-product tiers.
 *
 * @package DemfilzQuantityDiscounts
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds and saves the product data panel.
 */
class DQDW_Product {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save' ) );
	}

	/**
	 * Add the tab.
	 *
	 * @param array $tabs Tabs.
	 * @return array
	 */
	public function tab( $tabs ) {
		$tabs['dqdw'] = array(
			'label'    => __( 'Quantity discounts', 'demfilz-quantity-discounts-for-woocommerce' ),
			'target'   => 'dqdw_product_data',
			'class'    => array( 'hide_if_external', 'hide_if_grouped' ),
			'priority' => 65,
		);
		return $tabs;
	}

	/**
	 * Print the panel.
	 *
	 * @return void
	 */
	public function panel() {
		global $post;

		$product_id = $post ? (int) $post->ID : 0;
		$data       = DQDW_Store::product_tiers( $product_id );
		$product    = $product_id ? wc_get_product( $product_id ) : null;
		$rules      = array();

		if ( $product ) {
			$engine    = DQDW_Plugin::instance()->engine;
			$all_roles = array_merge( array_keys( wp_roles()->roles ), array( DQDW_Store::GUEST_ROLE ) );
			foreach ( $engine->rules_by_priority() as $rule ) {
				if ( $engine->rule_applies( $rule, $product, $all_roles ) ) {
					$rules[] = $rule;
				}
			}
		}

		$tiers = $data['tiers'];
		if ( empty( $tiers ) ) {
			$tiers = array(
				array(
					'min'    => '',
					'amount' => '',
				),
			);
		}
		?>
		<div id="dqdw_product_data" class="panel woocommerce_options_panel hidden">
			<div class="options_group">
				<p class="form-field">
					<label for="dqdw_mode"><?php esc_html_e( 'Quantity discounts', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label>
					<select id="dqdw_mode" name="dqdw_product[mode]" class="select dqdw-mode">
						<option value="inherit" <?php selected( $data['mode'], 'inherit' ); ?>><?php esc_html_e( 'Use the store rules', 'demfilz-quantity-discounts-for-woocommerce' ); ?></option>
						<option value="custom" <?php selected( $data['mode'], 'custom' ); ?>><?php esc_html_e( 'Use tiers set for this product', 'demfilz-quantity-discounts-for-woocommerce' ); ?></option>
						<option value="none" <?php selected( $data['mode'], 'none' ); ?>><?php esc_html_e( 'No quantity discounts for this product', 'demfilz-quantity-discounts-for-woocommerce' ); ?></option>
					</select>
				</p>
				<p class="form-field dqdw-inherit-note">
					<span class="description">
						<?php
						if ( empty( $rules ) ) {
							esc_html_e( 'No active store rule covers this product yet.', 'demfilz-quantity-discounts-for-woocommerce' );
						} elseif ( 'best' === DQDW_Store::setting( 'rule_pick' ) ) {
							/* translators: %s: comma separated rule names */
							echo esc_html( sprintf( __( 'Store rules that cover this product (the customer gets the best price among them): %s', 'demfilz-quantity-discounts-for-woocommerce' ), implode( ', ', wp_list_pluck( $rules, 'name' ) ) ) );
						} else {
							/* translators: %s: comma separated rule names */
							echo esc_html( sprintf( __( 'Store rules that cover this product, the first one applies: %s', 'demfilz-quantity-discounts-for-woocommerce' ), implode( ', ', wp_list_pluck( $rules, 'name' ) ) ) );
						}
						?>
					</span>
				</p>
			</div>
			<div class="options_group dqdw-custom">
				<?php if ( 'custom' === $data['mode'] && empty( $data['tiers'] ) ) : ?>
					<p class="form-field dqdw-warning"><?php esc_html_e( 'No valid tiers are saved yet, so the store rules still apply. Add at least one tier with a quantity and an amount.', 'demfilz-quantity-discounts-for-woocommerce' ); ?></p>
				<?php endif; ?>
				<p class="form-field">
					<label for="dqdw_type"><?php esc_html_e( 'Discount type', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label>
					<select id="dqdw_type" name="dqdw_product[type]" class="select dqdw-type">
						<?php foreach ( DQDW_Store::types() as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $data['type'], $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<p class="form-field">
					<label for="dqdw_count_mode"><?php esc_html_e( 'Count quantity', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label>
					<select id="dqdw_count_mode" name="dqdw_product[count_mode]" class="select">
						<?php foreach ( DQDW_Store::count_modes( false ) as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $data['count_mode'], $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<fieldset class="form-field dqdw-tiers-field">
					<legend><?php esc_html_e( 'Tiers', 'demfilz-quantity-discounts-for-woocommerce' ); ?></legend>
					<?php $this->tier_table( 'dqdw_product[tiers]', $tiers, $data['type'] ); ?>
				</fieldset>
			</div>
			<?php wp_nonce_field( 'dqdw_product_save', 'dqdw_product_nonce' ); ?>
		</div>
		<?php
	}

	/**
	 * Print the editable tier table, shared by the product panel and the rule screen.
	 *
	 * @param string $name  Input name prefix.
	 * @param array  $tiers Tiers (at least one row). A row may carry 'min_hint' and 'amount_hint'
	 *                      placeholders, shown while its fields are empty.
	 * @param string $type  Discount kind, used for the amount column heading.
	 * @return void
	 */
	public static function tier_table( $name, $tiers, $type ) {
		$headings = array(
			'percent' => __( 'Percent off', 'demfilz-quantity-discounts-for-woocommerce' ),
			/* translators: %s: currency symbol */
			'fixed'   => sprintf( __( 'Amount off each (%s)', 'demfilz-quantity-discounts-for-woocommerce' ), get_woocommerce_currency_symbol() ),
			/* translators: %s: currency symbol */
			'price'   => sprintf( __( 'Price per item (%s)', 'demfilz-quantity-discounts-for-woocommerce' ), get_woocommerce_currency_symbol() ),
		);
		?>
		<table class="dqdw-tiers widefat striped" data-headings="<?php echo esc_attr( wp_json_encode( $headings ) ); ?>" data-max="<?php echo esc_attr( (string) DQDW_Store::MAX_TIERS ); ?>">
			<thead>
				<tr>
					<th id="dqdw-th-min"><?php esc_html_e( 'From quantity', 'demfilz-quantity-discounts-for-woocommerce' ); ?></th>
					<th id="dqdw-th-amount" class="dqdw-amount-heading"><?php echo esc_html( isset( $headings[ $type ] ) ? $headings[ $type ] : $headings['percent'] ); ?></th>
					<th><span class="screen-reader-text"><?php esc_html_e( 'Remove', 'demfilz-quantity-discounts-for-woocommerce' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $tiers as $tier ) : ?>
					<tr class="dqdw-tier">
						<td><input type="number" min="1" step="1" name="<?php echo esc_attr( $name ); ?>[min][]" value="<?php echo esc_attr( (string) $tier['min'] ); ?>" placeholder="<?php echo esc_attr( isset( $tier['min_hint'] ) ? $tier['min_hint'] : '' ); ?>" aria-labelledby="dqdw-th-min" /></td>
						<td><input type="text" inputmode="decimal" class="wc_input_price" name="<?php echo esc_attr( $name ); ?>[amount][]" value="<?php echo esc_attr( '' === $tier['amount'] ? '' : wc_format_localized_decimal( wc_format_decimal( $tier['amount'], 4, true ) ) ); ?>" placeholder="<?php echo esc_attr( isset( $tier['amount_hint'] ) ? $tier['amount_hint'] : '' ); ?>" aria-labelledby="dqdw-th-amount" /></td>
						<td><button type="button" class="button-link dqdw-remove-tier" aria-label="<?php esc_attr_e( 'Remove tier', 'demfilz-quantity-discounts-for-woocommerce' ); ?>">&times;</button></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p><button type="button" class="button dqdw-add-tier"><?php esc_html_e( 'Add tier', 'demfilz-quantity-discounts-for-woocommerce' ); ?></button></p>
		<p class="description">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %d: most tiers allowed */
					__( 'Each tier applies from its quantity up to the next tier. Example: 5 at 10%% and 10 at 15%% gives 10%% off for 5 to 9 items and 15%% off for 10 or more. Up to %d tiers.', 'demfilz-quantity-discounts-for-woocommerce' ),
					DQDW_Store::MAX_TIERS
				)
			);
			?>
		</p>
		<?php
	}

	/**
	 * Save the panel. WooCommerce has already checked its own nonce and edit_product; the
	 * plugin checks its nonce as well.
	 *
	 * @param WC_Product $product Product being saved.
	 * @return void
	 */
	public function save( $product ) {
		if ( ! isset( $_POST['dqdw_product_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['dqdw_product_nonce'] ) ), 'dqdw_product_save' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_product', $product->get_id() ) ) {
			return;
		}

		// Every field is a plain value; DQDW_Store::sanitize_product_tiers() then validates each one strictly.
		$raw  = isset( $_POST['dqdw_product'] ) && is_array( $_POST['dqdw_product'] ) ? map_deep( wp_unslash( $_POST['dqdw_product'] ), 'sanitize_text_field' ) : array();
		$data = DQDW_Store::sanitize_product_tiers( $this->unlocalize( $raw ) );

		if ( 'inherit' === $data['mode'] && empty( $data['tiers'] ) ) {
			$product->delete_meta_data( DQDW_Store::PRODUCT_META );
			return;
		}
		$product->update_meta_data( DQDW_Store::PRODUCT_META, $data );
	}

	/**
	 * Convert localised decimal amounts (such as 2,5) to the stored format.
	 *
	 * @param array $raw Raw input.
	 * @return array
	 */
	public static function unlocalize( $raw ) {
		if ( isset( $raw['tiers']['amount'] ) && is_array( $raw['tiers']['amount'] ) ) {
			$raw['tiers']['amount'] = array_map(
				function ( $value ) {
					return wc_format_decimal( sanitize_text_field( (string) $value ) );
				},
				$raw['tiers']['amount']
			);
		}
		return $raw;
	}
}
