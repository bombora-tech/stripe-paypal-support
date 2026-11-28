<?php
/**
 * Bootstrap, activation/deactivation, admin status and notices.
 *
 * @package Bombora\StripePayPal
 */

namespace Bombora\StripePayPal;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	public const GATEWAY_ID  = 'bombora_stripe_paypal';
	public const ACTION_SYNC = 'bspp_reprovision';

	public static function init(): void {
		add_action(
			'before_woocommerce_init',
			static function () {
				if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
					\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', BSPP_FILE, true );
					\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', BSPP_FILE, false );
				}
			}
		);

		add_action( 'init', array( __CLASS__, 'load_textdomain' ), 0 );
		add_action( 'plugins_loaded', array( __CLASS__, 'boot' ), 20 );
		add_filter( 'plugin_action_links_' . BSPP_BASENAME, array( __CLASS__, 'action_links' ) );
	}

	public static function load_textdomain(): void {
		load_plugin_textdomain( 'bombora-stripe-paypal', false, dirname( BSPP_BASENAME ) . '/languages' );
	}

	public static function boot(): void {
		if ( ! class_exists( '\WC_Payment_Gateway' ) ) {
			return;
		}
		require_once BSPP_DIR . 'includes/class-gateway.php';
		add_filter(
			'woocommerce_payment_gateways',
			static function ( $gateways ) {
				$gateways   = is_array( $gateways ) ? $gateways : array();
				$gateways[] = Gateway::class;
				return $gateways;
			}
		);

		Webhook::init();
		Reconciler::init();

		// Stripe connection or mode changed → check / create the webhook for the (new) mode.
		add_action( 'update_option_woocommerce_stripe_settings', array( __CLASS__, 'stripe_settings_changed' ) );

		if ( is_admin() ) {
			add_action( 'admin_post_' . self::ACTION_SYNC, array( __CLASS__, 'handle_reprovision' ) );
			add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );
		}
	}

	public static function activate(): void {
		add_filter( 'cron_schedules', array( Reconciler::class, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval
		Reconciler::schedule();
		wp_schedule_single_event( time() + 10, Reconciler::HOOK_WEBHOOK );
	}

	public static function deactivate(): void {
		Reconciler::unschedule();
		Webhook_Provisioner::remove_all();
		delete_transient( 'bspp_cap_live' );
		delete_transient( 'bspp_cap_test' );
	}

	public static function stripe_settings_changed(): void {
		delete_transient( 'bspp_cap_live' );
		delete_transient( 'bspp_cap_test' );
		if ( ! wp_next_scheduled( Reconciler::HOOK_WEBHOOK, array( 'changed' ) ) ) {
			wp_schedule_single_event( time() + 5, Reconciler::HOOK_WEBHOOK, array( 'changed' ) );
		}
	}

	/**
	 * @param mixed $fallback
	 * @return mixed
	 */
	public static function setting( string $key, $fallback = '' ) {
		$s = get_option( 'woocommerce_' . self::GATEWAY_ID . '_settings', array() );
		return is_array( $s ) && array_key_exists( $key, $s ) ? $s[ $key ] : $fallback;
	}

	public static function empty_cart(): void {
		if ( function_exists( 'WC' ) && isset( WC()->cart ) && is_object( WC()->cart ) ) {
			WC()->cart->empty_cart();
		}
	}

	public static function is_enabled(): bool {
		return 'yes' === self::setting( 'enabled', 'no' );
	}

	/**
	 * PayPal capability of the Stripe account: active | inactive | pending | unknown (cached 6 h).
	 */
	public static function paypal_capability( ?string $mode = null ): string {
		$mode   = $mode ?? Stripe_Client::current_mode();
		$cached = get_transient( 'bspp_cap_' . $mode );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		$account = Stripe_Client::request( 'GET', 'account', array(), null, $mode );
		if ( is_wp_error( $account ) ) {
			$cap = 'unknown'; // Restricted key without account read – do not block the checkout.
			set_transient( 'bspp_cap_' . $mode, $cap, HOUR_IN_SECONDS );
			return $cap;
		}
		$raw = (string) ( $account['capabilities']['paypal_payments'] ?? 'unknown' );
		$cap = in_array( $raw, array( 'active', 'inactive', 'pending' ), true ) ? $raw : 'unknown';
		set_transient( 'bspp_cap_' . $mode, $cap, 6 * HOUR_IN_SECONDS );
		return $cap;
	}

	/** @var bool|null Test override. */
	public static $stripe_present = null;

	public static function stripe_plugin_present(): bool {
		if ( null !== self::$stripe_present ) {
			return self::$stripe_present;
		}
		return class_exists( '\WC_Stripe' ) || class_exists( '\WC_Stripe_API' ) || defined( 'WC_STRIPE_VERSION' );
	}

	/**
	 * @param array<int|string,string> $links
	 * @return array<int|string,string>
	 */
	public static function action_links( $links ) {
		$links = is_array( $links ) ? $links : array();
		array_unshift( $links, '<a href="' . esc_url( self::settings_url() ) . '">' . esc_html__( 'Settings', 'bombora-stripe-paypal' ) . '</a>' );
		return $links;
	}

	public static function settings_url(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . self::GATEWAY_ID );
	}

	/** Status table on the gateway settings page. */
	public static function render_status(): void {
		$mode  = Stripe_Client::current_mode();
		$keys  = Stripe_Client::has_keys( $mode );
		$cap   = $keys ? self::paypal_capability( $mode ) : 'unknown';
		$state = Webhook_Provisioner::state( $mode );
		$ok    = Webhook_Provisioner::is_ok( $mode );
		$last  = (int) get_option( 'bspp_webhook_last_' . $mode, 0 );
		$rec   = (int) get_option( 'bspp_reconcile_last', 0 );

		$yes  = static function ( bool $v, string $good, string $bad ): string {
			return '<span style="color:' . ( $v ? '#008a20' : '#d63638' ) . '">' . esc_html( $v ? $good : $bad ) . '</span>';
		};
		$caps = array(
			'active'   => __( 'active', 'bombora-stripe-paypal' ),
			'inactive' => __( 'not active – turn on PayPal in Stripe Dashboard → Settings → Payment methods', 'bombora-stripe-paypal' ),
			'pending'  => __( 'pending approval by Stripe', 'bombora-stripe-paypal' ),
			'unknown'  => __( 'could not be checked', 'bombora-stripe-paypal' ),
		);

		echo '<table class="widefat striped" style="max-width:820px;margin:12px 0"><tbody>';
		echo '<tr><th>' . esc_html__( 'Stripe plugin', 'bombora-stripe-paypal' ) . '</th><td>' . esc_html( self::stripe_plugin_present() ? __( 'WooCommerce Stripe Gateway found (not required)', 'bombora-stripe-paypal' ) : __( 'not installed – not required', 'bombora-stripe-paypal' ) ) . '</td></tr>';
		$from = 'stripe_plugin' === Stripe_Client::mode_source() ? __( 'taken from the Stripe plugin', 'bombora-stripe-paypal' ) : __( 'set in this module', 'bombora-stripe-paypal' );
		echo '<tr><th>' . esc_html__( 'Mode', 'bombora-stripe-paypal' ) . '</th><td>' . esc_html( 'live' === $mode ? 'LIVE' : 'TEST' ) . ' <small>(' . esc_html( $from ) . ')</small></td></tr>';
		$source = Stripe_Client::key_source( $mode );
		$conn   = 'own' === $source ? __( 'connected – own API key of this module', 'bombora-stripe-paypal' ) : __( 'connected – key of the Stripe plugin', 'bombora-stripe-paypal' );
		echo '<tr><th>' . esc_html__( 'Stripe connection', 'bombora-stripe-paypal' ) . '</th><td>' . $yes( $keys, $conn, __( 'no API key – enter your Stripe API key below', 'bombora-stripe-paypal' ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $yes.
		if ( Stripe_Client::connect_blocked( $mode ) ) {
			echo '<tr><th>PayPal</th><td>' . $yes( false, '', __( 'Stripe refuses PayPal for the Stripe plugin key (it belongs to the “Connect with Stripe” app). Enter your own API key below – PayPal is hidden at checkout until then.', 'bombora-stripe-paypal' ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $yes.
		}
		echo '<tr><th>PayPal</th><td>' . $yes( 'active' === $cap, $caps[ $cap ] ?? $cap, $caps[ $cap ] ?? $cap ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $yes.
		$wh = $ok ? __( 'set up automatically', 'bombora-stripe-paypal' ) : ( ! empty( $state['error'] ) ? __( 'error:', 'bombora-stripe-paypal' ) . ' ' . (string) $state['error'] : __( 'not set up yet', 'bombora-stripe-paypal' ) );
		echo '<tr><th>Webhook</th><td>' . $yes( $ok, $wh, $wh ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $yes.
		if ( $last ) {
			/* translators: %s: date and time */
			echo ' <small>' . esc_html( sprintf( __( 'last event: %s', 'bombora-stripe-paypal' ), (string) wp_date( 'j. n. Y H:i', $last ) ) ) . '</small>';
		}
		echo ' <a class="button button-small" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION_SYNC ), self::ACTION_SYNC ) ) . '">' . esc_html__( 'Set up again', 'bombora-stripe-paypal' ) . '</a>';
		if ( ! $ok ) {
			echo '<br><small>' . esc_html__( 'Without a webhook, payments are still confirmed when the customer returns and checked against Stripe every 15 minutes.', 'bombora-stripe-paypal' ) . '</small>';
		}
		echo '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Background check', 'bombora-stripe-paypal' ) . '</th><td>' . esc_html( $rec ? (string) wp_date( 'j. n. Y H:i', $rec ) : __( 'not run yet', 'bombora-stripe-paypal' ) ) . '</td></tr>';
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Refunds: make them in the Stripe Dashboard – they are recorded in the WooCommerce order automatically. A dispute puts the order on hold.', 'bombora-stripe-paypal' ) . '</p>';
	}

	public static function handle_reprovision(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bombora-stripe-paypal' ), 403 );
		}
		check_admin_referer( self::ACTION_SYNC );
		delete_transient( 'bspp_cap_' . Stripe_Client::current_mode() );
		$ok = Webhook_Provisioner::ensure( null, true );
		wp_safe_redirect( add_query_arg( 'bspp-msg', $ok ? 'ok' : 'err', self::settings_url() ) );
		exit;
	}

	public static function admin_notices(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$msg = isset( $_GET['bspp-msg'] ) ? sanitize_key( wp_unslash( $_GET['bspp-msg'] ) ) : '';
		if ( 'ok' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Stripe webhook for PayPal is set up.', 'bombora-stripe-paypal' ) . '</p></div>';
		} elseif ( 'err' === $msg ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'The Stripe webhook could not be set up – see the status table.', 'bombora-stripe-paypal' ) . '</p></div>';
		}

		if ( ! self::is_enabled() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ( false === strpos( (string) $screen->id, 'woocommerce' ) && 'plugins' !== $screen->id && false === strpos( (string) $screen->id, 'bombora' ) ) ) {
			return;
		}
		$problems = array();
		if ( ! Stripe_Client::has_keys() ) {
			$problems[] = __( 'No Stripe API key for the current mode – enter it in the module settings.', 'bombora-stripe-paypal' );
		} elseif ( Stripe_Client::connect_blocked() ) {
			$problems[] = __( 'Stripe refuses PayPal for the key of the Stripe plugin’s Connect app. Enter your own Stripe API key in the module settings.', 'bombora-stripe-paypal' );
		} elseif ( 'inactive' === self::paypal_capability() ) {
			$problems[] = __( 'PayPal is not active in your Stripe account, so it is hidden at checkout.', 'bombora-stripe-paypal' );
		}
		if ( $problems ) {
			echo '<div class="notice notice-warning"><p><strong>PayPal via Stripe:</strong> ' . esc_html( implode( ' ', $problems ) ) . ' <a href="' . esc_url( self::settings_url() ) . '">' . esc_html__( 'Settings', 'bombora-stripe-paypal' ) . '</a></p></div>';
		}
	}
}
