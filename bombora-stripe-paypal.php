<?php
/**
 * Plugin Name:          Bombora PayPal via Stripe
 * Plugin URI:           https://github.com/bombora-tech/stripe-paypal-support
 * Description:          PayPal as a WooCommerce payment method processed by Stripe (no direct PayPal integration). Works standalone with a Stripe API key, with or without the WooCommerce Stripe Gateway; the Stripe webhook is created automatically.
 * Version:              1.3.0
 * Requires at least:    6.5
 * Requires PHP:         8.0
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.0
 * Author:               Bombora group s.r.o.
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          bombora-stripe-paypal
 * Domain Path:          /languages
 * Update URI:           https://github.com/bombora-tech/stripe-paypal-support
 *
 * @package Bombora\StripePayPal
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'BSPP_VERSION' ) ) {
	return; // Second copy of the plugin – do not load twice.
}

define( 'BSPP_VERSION', '1.3.0' );
define( 'BSPP_FILE', __FILE__ );
define( 'BSPP_DIR', plugin_dir_path( __FILE__ ) );
define( 'BSPP_BASENAME', plugin_basename( __FILE__ ) );

require_once BSPP_DIR . 'includes/class-stripe-client.php';
require_once BSPP_DIR . 'includes/class-order-lock.php';
require_once BSPP_DIR . 'includes/class-intent-handler.php';
require_once BSPP_DIR . 'includes/class-refund-sync.php';
require_once BSPP_DIR . 'includes/class-webhook.php';
require_once BSPP_DIR . 'includes/class-webhook-provisioner.php';
require_once BSPP_DIR . 'includes/class-reconciler.php';
require_once BSPP_DIR . 'includes/class-plugin.php';

register_activation_hook( __FILE__, array( Bombora\StripePayPal\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Bombora\StripePayPal\Plugin::class, 'deactivate' ) );

Bombora\StripePayPal\Plugin::init();
