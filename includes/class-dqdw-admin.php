<?php
/**
 * Admin screens: rule list, rule editor and settings.
 *
 * @package DemfilzQuantityDiscounts
 */

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce > Quantity Discounts.
 */
class DQDW_Admin {

	/**
	 * Admin page slug.
	 */
	const PAGE = 'dqdw';

	/**
	 * Hook suffix of the screen.
	 *
	 * @var string
	 */
	private $hook = '';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_dqdw_save_rule', array( $this, 'handle_save_rule' ) );
		add_action( 'admin_post_dqdw_rule_action', array( $this, 'handle_rule_action' ) );
		add_action( 'admin_post_dqdw_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_filter( 'plugin_action_links_' . DQDW_BASENAME, array( $this, 'action_links' ) );
	}

	/**
	 * Add the screen under WooCommerce.
	 *
	 * @return void
	 */
	public function menu() {
		$this->hook = (string) add_submenu_page(
			'woocommerce',
			__( 'Quantity Discounts', 'demfilz-quantity-discounts-for-woocommerce' ),
			__( 'Quantity Discounts', 'demfilz-quantity-discounts-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * Load assets on the plugin screen and the product editor.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function assets( $hook ) {
		$screen  = get_current_screen();
		$on_page = '' !== $this->hook && $hook === $this->hook;
		$on_edit = $screen && 'product' === $screen->id;

		if ( ! $on_page && ! $on_edit ) {
			return;
		}

		wp_enqueue_style( 'dqdw-admin', DQDW_URL . 'admin/css/admin.css', array(), DQDW_VERSION );
		wp_enqueue_script( 'dqdw-admin', DQDW_URL . 'admin/js/admin.js', array(), DQDW_VERSION, true );
		wp_localize_script(
			'dqdw-admin',
			'dqdwAdmin',
			array(
				'confirmDelete' => __( 'Delete this rule? This cannot be undone.', 'demfilz-quantity-discounts-for-woocommerce' ),
			)
		);

		if ( $on_page ) {
			wp_enqueue_style( 'woocommerce_admin_styles' );
			wp_enqueue_script( 'wc-enhanced-select' );
		}
	}

	/**
	 * Add a Settings link on the plugins list.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function action_links( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( $this->url() ) . '">' . esc_html__( 'Rules', 'demfilz-quantity-discounts-for-woocommerce' ) . '</a>'
		);
		return $links;
	}

	/**
	 * URL of the plugin screen.
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	public function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Result notices after a redirect, on this screen only.
	 *
	 * @return void
	 */
	public function notices() {
		$screen = get_current_screen();
		if ( ! $screen || '' === $this->hook || $screen->id !== $this->hook ) {
			return;
		}
		// Display only: the value selects one of the fixed messages below.
		$done = isset( $_GET['dqdw_done'] ) ? sanitize_key( wp_unslash( $_GET['dqdw_done'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$messages = array(
			'saved'      => __( 'Rule saved.', 'demfilz-quantity-discounts-for-woocommerce' ),
			'deleted'    => __( 'Rule deleted.', 'demfilz-quantity-discounts-for-woocommerce' ),
			'duplicated' => __( 'Rule duplicated. The copy is switched off until you enable it.', 'demfilz-quantity-discounts-for-woocommerce' ),
			'toggled'    => __( 'Rule updated.', 'demfilz-quantity-discounts-for-woocommerce' ),
			'settings'   => __( 'Settings saved.', 'demfilz-quantity-discounts-for-woocommerce' ),
		);
		if ( isset( $messages[ $done ] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $messages[ $done ] ) . '</p></div>';
		}
		if ( 'notiers' === $done ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Rule saved, but it has no valid tiers yet, so it does nothing. Add at least one tier with a quantity and an amount.', 'demfilz-quantity-discounts-for-woocommerce' ) . '</p></div>';
		}
	}

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage quantity discounts.', 'demfilz-quantity-discounts-for-woocommerce' ) );
		}

		// Navigation only; every change goes through a nonce-checked admin-post handler.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'rules'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$edit = isset( $_GET['rule'] ) ? sanitize_key( wp_unslash( $_GET['rule'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap dqdw-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Quantity Discounts', 'demfilz-quantity-discounts-for-woocommerce' ); ?></h1>
			<?php if ( 'rules' === $tab && '' === $edit ) : ?>
				<a href="<?php echo esc_url( $this->url( array( 'rule' => 'new' ) ) ); ?>" class="page-title-action"><?php esc_html_e( 'Add rule', 'demfilz-quantity-discounts-for-woocommerce' ); ?></a>
			<?php endif; ?>
			<hr class="wp-header-end" />

			<nav class="nav-tab-wrapper">
				<a href="<?php echo esc_url( $this->url() ); ?>" class="nav-tab <?php echo 'settings' !== $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Rules', 'demfilz-quantity-discounts-for-woocommerce' ); ?></a>
				<a href="<?php echo esc_url( $this->url( array( 'tab' => 'settings' ) ) ); ?>" class="nav-tab <?php echo 'settings' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Settings', 'demfilz-quantity-discounts-for-woocommerce' ); ?></a>
			</nav>

			<?php
			if ( 'settings' === $tab ) {
				$this->render_settings();
			} elseif ( '' !== $edit ) {
				$this->render_editor( $edit );
			} else {
				$this->render_list();
			}
			?>
		</div>
		<?php
	}

	/**
	 * The rule list.
	 *
	 * @return void
	 */
	private function render_list() {
		$rules  = DQDW_Store::rules();
		$engine = DQDW_Plugin::instance()->engine;
		$live   = wp_list_pluck( $engine->rules_by_priority(), 'id' );
		$order  = array_flip( $live );

		if ( empty( $rules ) ) {
			?>
			<div class="dqdw-empty">
				<h2><?php esc_html_e( 'Reward customers who buy more', 'demfilz-quantity-discounts-for-woocommerce' ); ?></h2>
				<p><?php esc_html_e( 'Create a rule such as "10% off 5 or more, 15% off 10 or more" for the whole store, some categories or chosen products. You can also set tiers on a single product from its Quantity discounts tab.', 'demfilz-quantity-discounts-for-woocommerce' ); ?></p>
				<p><a class="button button-primary" href="<?php echo esc_url( $this->url( array( 'rule' => 'new' ) ) ); ?>"><?php esc_html_e( 'Create your first rule', 'demfilz-quantity-discounts-for-woocommerce' ); ?></a></p>
			</div>
			<?php
			return;
		}
		?>
		<table class="widefat striped table-view-list dqdw-rules">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Rule', 'demfilz-quantity-discounts-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Applies to', 'demfilz-quantity-discounts-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Tiers', 'demfilz-quantity-discounts-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Priority', 'demfilz-quantity-discounts-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'demfilz-quantity-discounts-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rules as $rule ) : ?>
					<tr>
						<td class="has-row-actions column-primary">
							<strong><a href="<?php echo esc_url( $this->url( array( 'rule' => $rule['id'] ) ) ); ?>"><?php echo esc_html( $rule['name'] ); ?></a></strong>
							<div class="row-actions">
								<span><a href="<?php echo esc_url( $this->url( array( 'rule' => $rule['id'] ) ) ); ?>"><?php esc_html_e( 'Edit', 'demfilz-quantity-discounts-for-woocommerce' ); ?></a> | </span>
								<span><a href="<?php echo esc_url( $this->action_url( 'toggle', $rule['id'] ) ); ?>"><?php echo $rule['active'] ? esc_html__( 'Disable', 'demfilz-quantity-discounts-for-woocommerce' ) : esc_html__( 'Enable', 'demfilz-quantity-discounts-for-woocommerce' ); ?></a> | </span>
								<span><a href="<?php echo esc_url( $this->action_url( 'duplicate', $rule['id'] ) ); ?>"><?php esc_html_e( 'Duplicate', 'demfilz-quantity-discounts-for-woocommerce' ); ?></a> | </span>
								<span class="trash"><a class="dqdw-delete" href="<?php echo esc_url( $this->action_url( 'delete', $rule['id'] ) ); ?>"><?php esc_html_e( 'Delete', 'demfilz-quantity-discounts-for-woocommerce' ); ?></a></span>
							</div>
						</td>
						<td><?php echo esc_html( $this->scope_text( $rule ) ); ?></td>
						<td><?php echo esc_html( $this->tiers_text( $rule ) ); ?></td>
						<td><?php echo esc_html( (string) $rule['priority'] ); ?></td>
						<td><?php echo esc_html( $this->status_text( $rule, isset( $order[ $rule['id'] ] ) ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description">
			<?php
			if ( 'best' === DQDW_Store::setting( 'rule_pick' ) ) {
				esc_html_e( 'When several rules cover a product, the customer gets whichever gives the lowest price. Tiers set on a product itself always win over rules.', 'demfilz-quantity-discounts-for-woocommerce' );
			} else {
				esc_html_e( 'When several rules cover a product, the one with the lowest priority number is used (ties go to the rule higher in this list). Tiers set on a product itself always win over rules.', 'demfilz-quantity-discounts-for-woocommerce' );
			}
			?>
		</p>
		<?php
	}

	/**
	 * Nonce-protected URL for a list action.
	 *
	 * @param string $action toggle|duplicate|delete.
	 * @param string $id     Rule id.
	 * @return string
	 */
	private function action_url( $action, $id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'dqdw_rule_action',
					'do'     => $action,
					'rule'   => $id,
				),
				admin_url( 'admin-post.php' )
			),
			'dqdw_rule_' . $action . '_' . $id
		);
	}

	/**
	 * "All products", "Categories: Shirts, Hats" and so on.
	 *
	 * @param array $rule Rule.
	 * @return string
	 */
	public function scope_text( $rule ) {
		if ( 'categories' === $rule['scope'] ) {
			$names = array();
			foreach ( $rule['categories'] as $term_id ) {
				$term = get_term( $term_id, 'product_cat' );
				if ( $term && ! is_wp_error( $term ) ) {
					$names[] = $term->name;
				}
			}
			/* translators: %s: category names */
			$text = sprintf( __( 'Categories: %s', 'demfilz-quantity-discounts-for-woocommerce' ), $names ? implode( ', ', $names ) : __( 'none chosen', 'demfilz-quantity-discounts-for-woocommerce' ) );
		} elseif ( 'products' === $rule['scope'] ) {
			$count = count( $rule['products'] );
			/* translators: %d: number of products */
			$text = sprintf( _n( '%d chosen product', '%d chosen products', $count, 'demfilz-quantity-discounts-for-woocommerce' ), $count );
		} else {
			$text = __( 'All products', 'demfilz-quantity-discounts-for-woocommerce' );
		}

		if ( ! empty( $rule['roles'] ) ) {
			$text = sprintf(
				/* translators: 1: what the rule applies to, such as All products, 2: comma separated role names */
				__( '%1$s / %2$s', 'demfilz-quantity-discounts-for-woocommerce' ),
				$text,
				implode( ', ', array_map( array( $this, 'role_name' ), $rule['roles'] ) )
			);
		}
		return $text;
	}

	/**
	 * A role's display name.
	 *
	 * @param string $role Role slug.
	 * @return string
	 */
	public function role_name( $role ) {
		if ( DQDW_Store::GUEST_ROLE === $role ) {
			return __( 'Guests', 'demfilz-quantity-discounts-for-woocommerce' );
		}
		$roles = wp_roles()->roles;
		return isset( $roles[ $role ] ) ? translate_user_role( $roles[ $role ]['name'] ) : $role;
	}

	/**
	 * "5+: 10% off, 10+: 15% off".
	 *
	 * @param array $rule Rule.
	 * @return string
	 */
	public function tiers_text( $rule ) {
		if ( empty( $rule['tiers'] ) ) {
			return __( 'No tiers', 'demfilz-quantity-discounts-for-woocommerce' );
		}
		$engine = DQDW_Plugin::instance()->engine;
		$parts  = array();
		foreach ( $rule['tiers'] as $tier ) {
			$parts[] = sprintf(
				/* translators: 1: minimum quantity, 2: discount such as 10% off */
				__( '%1$s+: %2$s', 'demfilz-quantity-discounts-for-woocommerce' ),
				number_format_i18n( $tier['min'] ),
				$engine->tier_label( $rule['type'], $tier['amount'] )
			);
		}
		return implode( ', ', $parts );
	}

	/**
	 * Status column text.
	 *
	 * @param array $rule Rule.
	 * @param bool  $live Whether the rule is running today.
	 * @return string
	 */
	private function status_text( $rule, $live ) {
		if ( ! $rule['active'] ) {
			return __( 'Disabled', 'demfilz-quantity-discounts-for-woocommerce' );
		}
		if ( empty( $rule['tiers'] ) ) {
			return __( 'No tiers', 'demfilz-quantity-discounts-for-woocommerce' );
		}
		if ( $live ) {
			if ( '' !== $rule['date_to'] ) {
				/* translators: %s: end date */
				return sprintf( __( 'Active until %s', 'demfilz-quantity-discounts-for-woocommerce' ), $this->date_text( $rule['date_to'] ) );
			}
			return __( 'Active', 'demfilz-quantity-discounts-for-woocommerce' );
		}
		if ( '' !== $rule['date_from'] && current_time( 'Y-m-d' ) < $rule['date_from'] ) {
			/* translators: %s: start date */
			return sprintf( __( 'Scheduled from %s', 'demfilz-quantity-discounts-for-woocommerce' ), $this->date_text( $rule['date_from'] ) );
		}
		return __( 'Ended', 'demfilz-quantity-discounts-for-woocommerce' );
	}

	/**
	 * A stored date in the site's date format.
	 *
	 * @param string $date Y-m-d.
	 * @return string
	 */
	private function date_text( $date ) {
		$ts = strtotime( $date . ' 00:00:00 UTC' );
		return $ts ? wp_date( get_option( 'date_format', 'Y-m-d' ), $ts, new DateTimeZone( 'UTC' ) ) : $date;
	}

	/**
	 * The rule editor.
	 *
	 * @param string $id Rule id or "new".
	 * @return void
	 */
	private function render_editor( $id ) {
		$rule = 'new' === $id ? null : DQDW_Store::rule( $id );
		if ( 'new' !== $id && null === $rule ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'That rule no longer exists.', 'demfilz-quantity-discounts-for-woocommerce' ) . '</p></div>';
			return;
		}
		$is_new = null === $rule;
		if ( $is_new ) {
			$rule = DQDW_Store::empty_rule();
		}
		if ( ! empty( $rule['tiers'] ) ) {
			$tiers = $rule['tiers'];
		} elseif ( $is_new ) {
			// Example values as placeholders only, so changing the discount type never turns them into real amounts.
			$tiers = array(
				array(
					'min'         => '',
					'amount'      => '',
					'min_hint'    => '5',
					'amount_hint' => '10',
				),
				array(
					'min'         => '',
					'amount'      => '',
					'min_hint'    => '10',
					'amount_hint' => '15',
				),
			);
		} else {
			$tiers = array(
				array(
					'min'    => '',
					'amount' => '',
				),
			);
		}

		$categories = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		$categories = is_wp_error( $categories ) ? array() : $categories;
		$roles      = wp_roles()->roles;
		?>
		<h2><?php echo $is_new ? esc_html__( 'Add rule', 'demfilz-quantity-discounts-for-woocommerce' ) : esc_html__( 'Edit rule', 'demfilz-quantity-discounts-for-woocommerce' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dqdw-rule-form">
			<input type="hidden" name="action" value="dqdw_save_rule" />
			<input type="hidden" name="dqdw_rule[id]" value="<?php echo esc_attr( $is_new ? '' : $rule['id'] ); ?>" />
			<?php wp_nonce_field( 'dqdw_save_rule', 'dqdw_rule_nonce' ); ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="dqdw-name"><?php esc_html_e( 'Name', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label></th>
					<td>
						<input type="text" id="dqdw-name" class="regular-text" name="dqdw_rule[name]" value="<?php echo esc_attr( $rule['name'] ); ?>" placeholder="<?php esc_attr_e( 'Bulk discount', 'demfilz-quantity-discounts-for-woocommerce' ); ?>" />
						<p class="description"><?php esc_html_e( 'For your reference. Customers see the discount itself, not this name.', 'demfilz-quantity-discounts-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Status', 'demfilz-quantity-discounts-for-woocommerce' ); ?></th>
					<td><label><input type="checkbox" name="dqdw_rule[active]" value="1" <?php checked( $rule['active'] ); ?> /> <?php esc_html_e( 'Enabled', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="dqdw-scope"><?php esc_html_e( 'Applies to', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label></th>
					<td>
						<select id="dqdw-scope" name="dqdw_rule[scope]" class="dqdw-scope">
							<?php foreach ( DQDW_Store::scopes() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $rule['scope'], $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr class="dqdw-scope-categories"<?php echo 'categories' === $rule['scope'] ? '' : ' hidden'; ?>>
					<th scope="row"><label for="dqdw-categories"><?php esc_html_e( 'Categories', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label></th>
					<td>
						<select id="dqdw-categories" name="dqdw_rule[categories][]" multiple="multiple" class="wc-enhanced-select dqdw-wide" style="width:100%" data-placeholder="<?php esc_attr_e( 'Choose categories', 'demfilz-quantity-discounts-for-woocommerce' ); ?>">
							<?php foreach ( $categories as $term ) : ?>
								<option value="<?php echo esc_attr( (string) $term->term_id ); ?>" <?php selected( in_array( (int) $term->term_id, $rule['categories'], true ) ); ?>><?php echo esc_html( $term->name ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Subcategories are included.', 'demfilz-quantity-discounts-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr class="dqdw-scope-products"<?php echo 'products' === $rule['scope'] ? '' : ' hidden'; ?>>
					<th scope="row"><label for="dqdw-products"><?php esc_html_e( 'Products', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label></th>
					<td><?php $this->product_select( 'dqdw-products', 'dqdw_rule[products][]', $rule['products'] ); ?></td>
				</tr>
				<tr>
					<th scope="row"><label for="dqdw-skip"><?php esc_html_e( 'Leave out products', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label></th>
					<td><?php $this->product_select( 'dqdw-skip', 'dqdw_rule[skip_products][]', $rule['skip_products'] ); ?></td>
				</tr>
				<tr>
					<th scope="row"><label for="dqdw-type"><?php esc_html_e( 'Discount type', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label></th>
					<td>
						<select id="dqdw-type" name="dqdw_rule[type]" class="dqdw-type">
							<?php foreach ( DQDW_Store::types() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $rule['type'], $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Tiers', 'demfilz-quantity-discounts-for-woocommerce' ); ?></th>
					<td class="dqdw-tiers-field"><?php DQDW_Product::tier_table( 'dqdw_rule[tiers]', $tiers, $rule['type'] ); ?></td>
				</tr>
				<tr>
					<th scope="row"><label for="dqdw-count"><?php esc_html_e( 'Count quantity', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label></th>
					<td>
						<select id="dqdw-count" name="dqdw_rule[count_mode]">
							<?php foreach ( DQDW_Store::count_modes() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $rule['count_mode'], $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Mix and match example: a rule for the Socks category with 6 or more at 20% off gives 20% off when the cart holds any 6 pairs, in any styles.', 'demfilz-quantity-discounts-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Customer roles', 'demfilz-quantity-discounts-for-woocommerce' ); ?></th>
					<td>
						<fieldset class="dqdw-roles">
							<legend class="screen-reader-text"><?php esc_html_e( 'Customer roles', 'demfilz-quantity-discounts-for-woocommerce' ); ?></legend>
							<label><input type="checkbox" name="dqdw_rule[roles][]" value="<?php echo esc_attr( DQDW_Store::GUEST_ROLE ); ?>" <?php checked( in_array( DQDW_Store::GUEST_ROLE, $rule['roles'], true ) ); ?> /> <?php esc_html_e( 'Guests (not signed in)', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label>
							<?php foreach ( $roles as $slug => $role ) : ?>
								<label><input type="checkbox" name="dqdw_rule[roles][]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $rule['roles'], true ) ); ?> /> <?php echo esc_html( translate_user_role( $role['name'] ) ); ?></label>
							<?php endforeach; ?>
						</fieldset>
						<p class="description"><?php esc_html_e( 'Leave all unticked for everyone.', 'demfilz-quantity-discounts-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Schedule', 'demfilz-quantity-discounts-for-woocommerce' ); ?></th>
					<td>
						<label for="dqdw-from"><?php esc_html_e( 'From', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label>
						<input type="date" id="dqdw-from" name="dqdw_rule[date_from]" value="<?php echo esc_attr( $rule['date_from'] ); ?>" />
						<label for="dqdw-to"><?php esc_html_e( 'to', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label>
						<input type="date" id="dqdw-to" name="dqdw_rule[date_to]" value="<?php echo esc_attr( $rule['date_to'] ); ?>" />
						<p class="description"><?php esc_html_e( 'Optional. Both dates are included, in the site time zone.', 'demfilz-quantity-discounts-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="dqdw-priority"><?php esc_html_e( 'Priority', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label></th>
					<td>
						<input type="number" id="dqdw-priority" class="small-text" min="0" max="999" name="dqdw_rule[priority]" value="<?php echo esc_attr( (string) $rule['priority'] ); ?>" />
						<p class="description"><?php esc_html_e( 'Lower numbers win when several rules cover the same product. Not used when the settings give the customer the best price.', 'demfilz-quantity-discounts-for-woocommerce' ); ?></p>
					</td>
				</tr>
			</table>

			<p class="submit">
				<?php submit_button( __( 'Save rule', 'demfilz-quantity-discounts-for-woocommerce' ), 'primary', 'dqdw_submit_rule', false ); ?>
				<a class="button" href="<?php echo esc_url( $this->url() ); ?>"><?php esc_html_e( 'Cancel', 'demfilz-quantity-discounts-for-woocommerce' ); ?></a>
			</p>
		</form>
		<?php
	}

	/**
	 * An AJAX product search select, preloaded with the chosen ids.
	 *
	 * @param string $id       Element id.
	 * @param string $name     Input name.
	 * @param int[]  $selected Selected product ids.
	 * @return void
	 */
	private function product_select( $id, $name, $selected ) {
		?>
		<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" multiple="multiple" class="wc-product-search dqdw-wide" style="width:100%" data-action="woocommerce_json_search_products_and_variations" data-placeholder="<?php esc_attr_e( 'Search for a product', 'demfilz-quantity-discounts-for-woocommerce' ); ?>">
			<?php
			foreach ( $selected as $product_id ) {
				$product = wc_get_product( $product_id );
				if ( $product ) {
					echo '<option value="' . esc_attr( (string) $product_id ) . '" selected="selected">' . esc_html( wp_strip_all_tags( $product->get_formatted_name() ) ) . '</option>';
				}
			}
			?>
		</select>
		<?php
	}

	/**
	 * The settings form.
	 *
	 * @return void
	 */
	private function render_settings() {
		$s = DQDW_Store::settings();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="dqdw_save_settings" />
			<?php wp_nonce_field( 'dqdw_save_settings', 'dqdw_settings_nonce' ); ?>

			<h2><?php esc_html_e( 'Pricing', 'demfilz-quantity-discounts-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Products on sale', 'demfilz-quantity-discounts-for-woocommerce' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><?php esc_html_e( 'Products on sale', 'demfilz-quantity-discounts-for-woocommerce' ); ?></legend>
							<label><input type="radio" name="dqdw[sale_mode]" value="sale" <?php checked( $s['sale_mode'], 'sale' ); ?> /> <?php esc_html_e( 'Apply the quantity discount to the sale price', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label><br />
							<label><input type="radio" name="dqdw[sale_mode]" value="regular" <?php checked( $s['sale_mode'], 'regular' ); ?> /> <?php esc_html_e( 'Apply it to the regular price; the customer pays whichever is lower', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label><br />
							<label><input type="radio" name="dqdw[sale_mode]" value="skip" <?php checked( $s['sale_mode'], 'skip' ); ?> /> <?php esc_html_e( 'No quantity discount on sale items', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Several rules match', 'demfilz-quantity-discounts-for-woocommerce' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><?php esc_html_e( 'Several rules match', 'demfilz-quantity-discounts-for-woocommerce' ); ?></legend>
							<label><input type="radio" name="dqdw[rule_pick]" value="priority" <?php checked( $s['rule_pick'], 'priority' ); ?> /> <?php esc_html_e( 'Use the rule with the lowest priority number', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label><br />
							<label><input type="radio" name="dqdw[rule_pick]" value="best" <?php checked( $s['rule_pick'], 'best' ); ?> /> <?php esc_html_e( 'Give the customer the best price', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label>
						</fieldset>
						<p class="description"><?php esc_html_e( 'Discounts never stack: each cart line gets one tier from one rule.', 'demfilz-quantity-discounts-for-woocommerce' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Product page', 'demfilz-quantity-discounts-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Pricing table', 'demfilz-quantity-discounts-for-woocommerce' ); ?></th>
					<td><label><input type="checkbox" name="dqdw[table_enabled]" value="1" <?php checked( $s['table_enabled'] ); ?> /> <?php esc_html_e( 'Show the quantity pricing table on product pages', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="dqdw-position"><?php esc_html_e( 'Position', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label></th>
					<td>
						<select id="dqdw-position" name="dqdw[table_position]">
							<?php foreach ( DQDW_Store::table_positions() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $s['table_position'], $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Shortcode for any page or block theme template: [dqdw_pricing_table] on a product, or [dqdw_pricing_table product="123"] anywhere.', 'demfilz-quantity-discounts-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="dqdw-title"><?php esc_html_e( 'Table heading', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label></th>
					<td><input type="text" id="dqdw-title" class="regular-text" name="dqdw[table_title]" value="<?php echo esc_attr( $s['table_title'] ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Columns and extras', 'demfilz-quantity-discounts-for-woocommerce' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><?php esc_html_e( 'Columns and extras', 'demfilz-quantity-discounts-for-woocommerce' ); ?></legend>
							<label><input type="checkbox" name="dqdw[table_discount]" value="1" <?php checked( $s['table_discount'] ); ?> /> <?php esc_html_e( 'Discount column', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label><br />
							<label><input type="checkbox" name="dqdw[table_price]" value="1" <?php checked( $s['table_price'] ); ?> /> <?php esc_html_e( 'Price per item column', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label><br />
							<label><input type="checkbox" name="dqdw[table_live]" value="1" <?php checked( $s['table_live'] ); ?> /> <?php esc_html_e( 'Live total and saving under the table as the quantity changes', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label>
						</fieldset>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Shop and cart', 'demfilz-quantity-discounts-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Shop badge', 'demfilz-quantity-discounts-for-woocommerce' ); ?></th>
					<td>
						<label><input type="checkbox" name="dqdw[loop_badge]" value="1" <?php checked( $s['loop_badge'] ); ?> /> <?php esc_html_e( 'Show a saving line under products in the shop and category pages', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label>
						<p><input type="text" class="regular-text" name="dqdw[loop_text]" value="<?php echo esc_attr( $s['loop_text'] ); ?>" aria-label="<?php esc_attr_e( 'Shop badge text', 'demfilz-quantity-discounts-for-woocommerce' ); ?>" /></p>
						<p class="description"><?php esc_html_e( '{discount} becomes the best saving, such as 20% or $5.00.', 'demfilz-quantity-discounts-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Cart', 'demfilz-quantity-discounts-for-woocommerce' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><?php esc_html_e( 'Cart', 'demfilz-quantity-discounts-for-woocommerce' ); ?></legend>
							<label><input type="checkbox" name="dqdw[cart_strike]" value="1" <?php checked( $s['cart_strike'] ); ?> /> <?php esc_html_e( 'Show the original price struck through next to the discounted price', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label><br />
							<label><input type="checkbox" name="dqdw[cart_hint]" value="1" <?php checked( $s['cart_hint'] ); ?> /> <?php esc_html_e( 'Tell customers how many more to add for the next tier ("Add 3 more to pay $8.00 each")', 'demfilz-quantity-discounts-for-woocommerce' ); ?></label>
						</fieldset>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Save settings', 'demfilz-quantity-discounts-for-woocommerce' ), 'primary', 'dqdw_submit_settings' ); ?>
		</form>
		<?php
	}

	/**
	 * Save a rule.
	 *
	 * @return void
	 */
	public function handle_save_rule() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage quantity discounts.', 'demfilz-quantity-discounts-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'dqdw_save_rule', 'dqdw_rule_nonce' );

		// Every field is a plain value; DQDW_Store::sanitize_rule() then validates each one strictly.
		$raw  = isset( $_POST['dqdw_rule'] ) && is_array( $_POST['dqdw_rule'] ) ? map_deep( wp_unslash( $_POST['dqdw_rule'] ), 'sanitize_text_field' ) : array();
		$rule = DQDW_Store::sanitize_rule( DQDW_Product::unlocalize( $raw ) );

		DQDW_Store::save_rule( $rule );

		wp_safe_redirect(
			$this->url(
				empty( $rule['tiers'] )
					? array(
						'rule'      => $rule['id'],
						'dqdw_done' => 'notiers',
					)
					: array( 'dqdw_done' => 'saved' )
			)
		);
		exit;
	}

	/**
	 * Toggle, duplicate or delete a rule from the list.
	 *
	 * @return void
	 */
	public function handle_rule_action() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage quantity discounts.', 'demfilz-quantity-discounts-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		$do = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		$id = isset( $_GET['rule'] ) ? sanitize_key( wp_unslash( $_GET['rule'] ) ) : '';
		check_admin_referer( 'dqdw_rule_' . $do . '_' . $id );

		$rule = DQDW_Store::rule( $id );
		$done = '';

		if ( $rule && 'toggle' === $do ) {
			$rule['active'] = $rule['active'] ? 0 : 1;
			DQDW_Store::save_rule( $rule );
			$done = 'toggled';
		} elseif ( $rule && 'duplicate' === $do ) {
			$copy           = $rule;
			$copy['id']     = DQDW_Store::new_id();
			$copy['active'] = 0;
			/* translators: %s: rule name */
			$copy['name'] = sprintf( __( '%s (copy)', 'demfilz-quantity-discounts-for-woocommerce' ), $rule['name'] );
			DQDW_Store::save_rule( $copy );
			$done = 'duplicated';
		} elseif ( $rule && 'delete' === $do ) {
			DQDW_Store::delete_rule( $id );
			$done = 'deleted';
		}

		wp_safe_redirect( $this->url( $done ? array( 'dqdw_done' => $done ) : array() ) );
		exit;
	}

	/**
	 * Save the settings.
	 *
	 * @return void
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage quantity discounts.', 'demfilz-quantity-discounts-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'dqdw_save_settings', 'dqdw_settings_nonce' );

		// Every field is a plain value; DQDW_Store::sanitize_settings() then validates each one strictly.
		$raw = isset( $_POST['dqdw'] ) && is_array( $_POST['dqdw'] ) ? map_deep( wp_unslash( $_POST['dqdw'] ), 'sanitize_text_field' ) : array();
		DQDW_Store::save_settings( DQDW_Store::sanitize_settings( $raw ) );

		wp_safe_redirect(
			$this->url(
				array(
					'tab'       => 'settings',
					'dqdw_done' => 'settings',
				)
			)
		);
		exit;
	}
}
