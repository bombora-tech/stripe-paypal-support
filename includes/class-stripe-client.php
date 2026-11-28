<?php
/**
 * Minimal Stripe REST client. API keys come from the WooCommerce Stripe Gateway plugin –
 * this plugin never stores or displays its own keys.
 *
 * @package Bombora\StripePayPal
 */

namespace Bombora\StripePayPal;

defined( 'ABSPATH' ) || exit;

final class Stripe_Client {

	public const API_BASE    = 'https://api.stripe.com/v1/';
	public const API_VERSION = '2024-06-20';

	/** Currencies without minor units (Stripe). */
	private const ZERO_DECIMAL = array( 'bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga', 'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf' );

	/** @return array<string,mixed> */
	public static function stripe_settings(): array {
		$s = get_option( 'woocommerce_stripe_settings', array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Active mode: the module's own setting; 'auto' follows the WooCommerce Stripe Gateway
	 * (when installed), otherwise live.
	 */
	public static function current_mode(): string {
		$own = (string) Plugin::setting( 'mode', 'auto' );
		if ( 'live' === $own || 'test' === $own ) {
			return $own;
		}
		if ( ! Plugin::stripe_plugin_present() ) {
			return 'live';
		}
		$s = self::stripe_settings();
		return ( isset( $s['testmode'] ) && 'yes' === $s['testmode'] ) ? 'test' : 'live';
	}

	/** 'module' when the mode is set in this module, 'stripe_plugin' when it follows the Stripe plugin. */
	public static function mode_source(): string {
		$own = (string) Plugin::setting( 'mode', 'auto' );
		if ( 'live' === $own || 'test' === $own || ! Plugin::stripe_plugin_present() ) {
			return 'module';
		}
		return 'stripe_plugin';
	}

	public static function valid_key( string $key, string $mode ): bool {
		$prefix = 'test' === $mode ? '_test_' : '_live_';
		return 1 === preg_match( '/^(sk|rk)' . $prefix . '[A-Za-z0-9]+$/', $key );
	}

	/** Own API key of the Stripe account entered in this module (optional). */
	public static function own_key( string $mode ): string {
		$key = trim( (string) Plugin::setting( 'test' === $mode ? 'own_key_test' : 'own_key_live', '' ) );
		return self::valid_key( $key, $mode ) ? $key : '';
	}

	/** Where the key for the mode comes from: 'own' | 'stripe_plugin' | ''. */
	public static function key_source( ?string $mode = null ): string {
		$mode = $mode ?? self::current_mode();
		if ( '' !== self::own_key( $mode ) ) {
			return 'own';
		}
		return '' !== self::plugin_key( $mode ) ? 'stripe_plugin' : '';
	}

	private static function plugin_key( string $mode ): string {
		if ( ! Plugin::stripe_plugin_present() ) {
			return ''; // Leftover settings of a deactivated Stripe plugin are not used.
		}
		$s   = self::stripe_settings();
		$key = 'test' === $mode ? ( $s['test_secret_key'] ?? '' ) : ( $s['secret_key'] ?? '' );

		// Current mode: fall back to the official API helper (handles future storage changes).
		if ( '' === $key && $mode === self::current_mode() && class_exists( '\WC_Stripe_API' ) && method_exists( '\WC_Stripe_API', 'get_secret_key' ) ) {
			$key = (string) \WC_Stripe_API::get_secret_key();
		}
		$key = is_string( $key ) ? trim( $key ) : '';
		return self::valid_key( $key, $mode ) ? $key : '';
	}

	/**
	 * Own key of the account wins: a key from the Stripe plugin's "Connect with Stripe" app acts as a
	 * Connect platform, and Stripe does not allow PayPal for Connect (direct) charges.
	 */
	public static function get_secret_key( ?string $mode = null ): string {
		$mode = $mode ?? self::current_mode();
		$own  = self::own_key( $mode );
		return '' !== $own ? $own : self::plugin_key( $mode );
	}

	/** Remember that Stripe refused PayPal for the plugin's Connect key. */
	public static function note_error( \WP_Error $error, ?string $mode = null ): void {
		$mode = $mode ?? self::current_mode();
		if ( 'stripe_plugin' === self::key_source( $mode ) && false !== stripos( $error->get_error_message(), 'Connect' ) && false !== stripos( $error->get_error_message(), 'paypal' ) ) {
			update_option( 'bspp_connect_blocked_' . $mode, time(), false );
		}
	}

	/** Stripe refused PayPal for the current (Connect) key and no own key is set. */
	public static function connect_blocked( ?string $mode = null ): bool {
		$mode = $mode ?? self::current_mode();
		return 'stripe_plugin' === self::key_source( $mode ) && (int) get_option( 'bspp_connect_blocked_' . $mode, 0 ) > 0;
	}

	public static function has_keys( ?string $mode = null ): bool {
		return '' !== self::get_secret_key( $mode );
	}

	/**
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function request( string $method, string $path, array $params = array(), ?string $idempotency_key = null, ?string $mode = null ) {
		$key = self::get_secret_key( $mode );
		if ( '' === $key ) {
			return new \WP_Error( 'bspp_no_key', 'Stripe secret key is not configured.' );
		}
		// Path is built only from fixed strings and Stripe object IDs.
		if ( ! preg_match( '#^[a-z_]+(/[A-Za-z0-9_]+)*$#', $path ) ) {
			return new \WP_Error( 'bspp_bad_path', 'Invalid Stripe API path.' );
		}

		$method = strtoupper( $method );
		$url    = self::API_BASE . $path;
		$args   = array(
			'method'      => $method,
			'timeout'     => 15,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => array(
				'Authorization'  => 'Bearer ' . $key,
				'Content-Type'   => 'application/x-www-form-urlencoded',
				'Stripe-Version' => self::API_VERSION,
				'User-Agent'     => 'Bombora-Stripe-PayPal/' . BSPP_VERSION,
			),
		);
		if ( null !== $idempotency_key && 'POST' === $method ) {
			$args['headers']['Idempotency-Key'] = $idempotency_key;
		}
		if ( 'GET' === $method || 'DELETE' === $method ) {
			if ( $params ) {
				$url .= '?' . http_build_query( $params, '', '&' );
			}
		} else {
			$args['body'] = http_build_query( $params, '', '&' );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			self::log( 'HTTP error on ' . $method . ' ' . $path . ': ' . $response->get_error_message(), 'error' );
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( $code >= 400 || ! is_array( $body ) || isset( $body['error'] ) ) {
			$msg = is_array( $body ) && isset( $body['error']['message'] ) ? (string) $body['error']['message'] : 'Stripe HTTP ' . $code;
			self::log( 'Stripe error on ' . $method . ' ' . $path . ' (' . $code . '): ' . $msg, 'error' );
			return new \WP_Error(
				'bspp_stripe_error',
				$msg,
				array(
					'status' => $code,
					'stripe' => is_array( $body ) ? ( $body['error'] ?? array() ) : array(),
				)
			);
		}
		return $body;
	}

	public static function is_id( string $value, string $prefix ): bool {
		return 1 === preg_match( '/^' . preg_quote( $prefix, '/' ) . '_[A-Za-z0-9]{8,}$/', $value );
	}

	/** @param float|int|string $amount */
	public static function to_minor( $amount, string $currency ): int {
		$v = (float) $amount;
		return in_array( strtolower( $currency ), self::ZERO_DECIMAL, true ) ? (int) round( $v ) : (int) round( $v * 100 );
	}

	public static function from_minor( int $amount, string $currency ): float {
		return in_array( strtolower( $currency ), self::ZERO_DECIMAL, true ) ? (float) $amount : $amount / 100;
	}

	public static function log( string $message, string $level = 'info' ): void {
		if ( 'error' !== $level && 'yes' !== Plugin::setting( 'debug', 'no' ) ) {
			return;
		}
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'bombora-stripe-paypal' ) );
		}
	}
}
