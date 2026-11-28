<?php
/**
 * Uninstall: removes plugin options. Order history (order notes, meta) stays.
 * The Stripe webhook endpoint is deleted already on deactivation.
 *
 * @package Bombora\StripePayPal
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'woocommerce_bombora_stripe_paypal_settings', 'bspp_webhook_live', 'bspp_webhook_test', 'bspp_webhook_last_live', 'bspp_webhook_last_test', 'bspp_reconcile_last', 'bspp_provision_lock', 'bspp_connect_blocked_live', 'bspp_connect_blocked_test' ) as $bspp_option ) {
	delete_option( $bspp_option );
}
delete_transient( 'bspp_cap_live' );
delete_transient( 'bspp_cap_test' );
wp_clear_scheduled_hook( 'bspp_reconcile' );
wp_clear_scheduled_hook( 'bspp_ensure_webhook' );
