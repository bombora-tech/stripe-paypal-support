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

	/** Mode selected in the WooCommerce Stripe Gateway: 'live' or 'test'. */
	public static function current_mode(): string {
		$s = self::stripe_settings();
		return ( isset( $s['testmode'] ) && 'yes' === $s['testmode'] ) ? 'test' : 'live';
	}

	public static function get_secret_key( ?string $mode = null ): string {
		$mode = $mode ?? self::current_mode();
		$s    = self::stripe_settings();
		$key  = 'test' === $mode ? ( $s['test_secret_key'] ?? '' ) : ( $s['secret_key'] ?? '' );

		// Current mode: prefer the official API helper (handles future storage changes).
		if ( '' === $key && $mode === self::current_mode() && class_exists( '\WC_Stripe_API' ) && method_exists( '\WC_Stripe_API', 'get_secret_key' ) ) {
			$key = (string) \WC_Stripe_API::get_secret_key();
		}
		$key = is_string( $key ) ? trim( $key ) : '';

		// Accept only secret / restricted keys of the expected mode.
		$prefix = 'test' === $mode ? '_test_' : '_live_';
		if ( ! preg_match( '/^(sk|rk)' . $prefix . '[A-Za-z0-9]+$/', $key ) ) {
			return '';
		}
		return $key;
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
