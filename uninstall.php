<?php
/**
 * Uninstall: remove the rules, settings and per-product tiers.
 *
 * Discount details already recorded on order lines are part of the order history and are kept.
 *
 * @package DemfilzQuantityDiscounts
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'dqdw_rules' );
delete_option( 'dqdw_settings' );
delete_post_meta_by_key( '_dqdw_tiers' );
