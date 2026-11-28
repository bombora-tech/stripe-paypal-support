<?php
/**
 * Stripe webhook receiver: https://<shop>/wc-api/bombora_stripe_paypal_webhook/
 * (WooCommerce API endpoint, so REST API restrictions of Perfmatters & co. do not affect it).
 *
 * Security: signature (HMAC-SHA256, timestamp tolerance, constant-time compare) with the
 * secret of the event's mode; payload size limit; objects are always re-fetched from the
 * Stripe API before anything changes; only intents carrying this plugin's HMAC token are used.
 *
 * @package Bombora\StripePayPal
 */

namespace Bombora\StripePayPal;

defined( 'ABSPATH' ) || exit;

final class Webhook {

	public const API_ACTION = 'bombora_stripe_paypal_webhook';
	private const TOLERANCE = 300;
	private const MAX_BODY  = 262144; // 256 KB – Stripe events are far smaller.

	public static function init(): void {
		add_action( 'woocommerce_api_' . self::API_ACTION, array( __CLASS__, 'handle_request' ) );
	}

	public static function url(): string {
		return function_exists( 'WC' ) && WC() ? WC()->api_request_url( self::API_ACTION ) : home_url( '/?wc-api=' . self::API_ACTION );
	}

	/** Entry point (exits). */
	public static function handle_request(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			self::respond( 405, 'method not allowed' );
		}
		$len = isset( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
		if ( $len > self::MAX_BODY ) {
			self::respond( 413, 'payload too large' );
		}
		$payload = (string) file_get_contents( 'php://input', false, null, 0, self::MAX_BODY + 1 );
		if ( strlen( $payload ) > self::MAX_BODY ) {
			self::respond( 413, 'payload too large' );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified as HMAC below.
		$signature = isset( $_SERVER['HTTP_STRIPE_SIGNATURE'] ) ? (string) wp_unslash( $_SERVER['HTTP_STRIPE_SIGNATURE'] ) : '';

		$result = self::process( $payload, $signature, time() );
		self::respond( $result[0], $result[1] );
	}

	private static function respond( int $code, string $message ): void {
		nocache_headers();
		status_header( $code );
		header( 'Content-Type: application/json; charset=utf-8' );
		echo wp_json_encode( array( 'message' => $message ) );
		exit;
	}

	public static function verify_signature( string $payload, string $header, string $secret, int $now ): bool {
		if ( '' === $secret || '' === $header || strlen( $header ) > 2048 ) {
			return false;
		}
		$timestamp  = 0;
		$signatures = array();
		foreach ( explode( ',', $header ) as $part ) {
			$kv = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $kv ) ) {
				continue;
			}
			if ( 't' === $kv[0] && ctype_digit( $kv[1] ) ) {
				$timestamp = (int) $kv[1];
			} elseif ( 'v1' === $kv[0] ) {
				$signatures[] = $kv[1];
			}
		}
		if ( $timestamp <= 0 || ! $signatures || abs( $now - $timestamp ) > self::TOLERANCE ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $timestamp . '.' . $payload, $secret );
		foreach ( $signatures as $sig ) {
			if ( hash_equals( $expected, $sig ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Verify and dispatch an event. Public for tests.
	 *
	 * @return array{0:int,1:string} HTTP status + message.
	 */
	public static function process( string $payload, string $signature, int $now ): array {
		$event = json_decode( $payload, true );
		if ( ! is_array( $event ) || empty( $event['type'] ) || ! is_string( $event['type'] ) || ! isset( $event['data']['object'] ) || ! is_array( $event['data']['object'] ) ) {
			return array( 400, 'invalid payload' );
		}
		$mode = ! empty( $event['livemode'] ) ? 'live' : 'test';

		$valid = false;
		foreach ( Webhook_Provisioner::secrets( $mode ) as $secret ) {
			if ( self::verify_signature( $payload, $signature, $secret, $now ) ) {
				$valid = true;
				break;
			}
		}
		if ( ! $valid ) {
			Stripe_Client::log( 'Webhook signature verification failed (' . $mode . ').', 'warning' );
			return array( 400, 'invalid signature' );
		}

		update_option( 'bspp_webhook_last_' . $mode, time(), false );
		$object = $event['data']['object'];

		switch ( $event['type'] ) {
			case 'payment_intent.succeeded':
			case 'payment_intent.processing':
			case 'payment_intent.payment_failed':
			case 'payment_intent.canceled':
				return self::on_intent( (string) ( $object['id'] ?? '' ), $mode );

			case 'charge.refunded':
			case 'refund.created':
			case 'refund.updated':
			case 'charge.refund.updated':
				return self::on_refund( (string) ( $object['payment_intent'] ?? '' ), $mode );

			case 'charge.dispute.created':
			case 'charge.dispute.closed':
				return self::on_dispute( $event['type'], (string) ( $object['id'] ?? '' ), $mode );
		}
		return array( 200, 'ignored' );
	}

	/** @return array{0:int,1:string} */
	private static function on_intent( string $pi_id, string $mode ): array {
		$pi = Intent_Handler::fetch( $pi_id, $mode );
		if ( is_wp_error( $pi ) ) {
			$status = (int) ( $pi->get_error_data()['status'] ?? 0 );
			return 404 === $status || 'bspp_bad_id' === $pi->get_error_code() ? array( 200, 'ignored' ) : array( 500, 'stripe fetch failed' );
		}
		$order = Intent_Handler::order_from_intent( $pi );
		if ( ! $order ) {
			Intent_Handler::flag_orphan_payment( $pi );
			return array( 200, 'ignored' );
		}
		return Intent_Handler::apply( $order, $pi, 'webhook' ) ? array( 200, 'ok' ) : array( 409, 'locked, retry' );
	}

	/** @return array{0:int,1:string} */
	private static function on_refund( string $pi_id, string $mode ): array {
		if ( '' === $pi_id ) {
			return array( 200, 'ignored' );
		}
		$pi = Intent_Handler::fetch( $pi_id, $mode );
		if ( is_wp_error( $pi ) ) {
			return 'bspp_bad_id' === $pi->get_error_code() ? array( 200, 'ignored' ) : array( 500, 'stripe fetch failed' );
		}
		$order = Intent_Handler::order_from_intent( $pi );
		if ( ! $order || (string) $order->get_meta( Intent_Handler::META_PI ) !== $pi_id ) {
			return array( 200, 'ignored' );
		}
		return Refund_Sync::sync( $order ) ? array( 200, 'ok' ) : array( 409, 'locked, retry' );
	}

	/** @return array{0:int,1:string} */
	private static function on_dispute( string $type, string $dispute_id, string $mode ): array {
		if ( ! Stripe_Client::is_id( $dispute_id, 'dp' ) && ! Stripe_Client::is_id( $dispute_id, 'du' ) ) {
			return array( 200, 'ignored' );
		}
		$dispute = Stripe_Client::request( 'GET', 'disputes/' . $dispute_id, array(), null, $mode );
		if ( is_wp_error( $dispute ) ) {
			return array( 500, 'stripe fetch failed' );
		}
		$pi_id = (string) ( $dispute['payment_intent'] ?? '' );
		$pi    = '' !== $pi_id ? Intent_Handler::fetch( $pi_id, $mode ) : null;
		$order = is_array( $pi ) ? Intent_Handler::order_from_intent( $pi ) : null;
		if ( ! $order ) {
			return array( 200, 'ignored' );
		}
		$order_id = $order->get_id();
		if ( ! Order_Lock::acquire( $order_id ) ) {
			return array( 409, 'locked, retry' );
		}
		try {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof \WC_Order ) {
				return array( 200, 'ignored' );
			}
			$amount   = wc_format_decimal( Stripe_Client::from_minor( (int) ( $dispute['amount'] ?? 0 ), (string) ( $dispute['currency'] ?? '' ) ), 2 );
			$currency = strtoupper( (string) ( $dispute['currency'] ?? '' ) );
			$reason   = sanitize_text_field( (string) ( $dispute['reason'] ?? '' ) );
			$seen     = array_values( array_filter( (array) $order->get_meta( Intent_Handler::META_DISPUTE ) ) );

			if ( 'charge.dispute.created' === $type ) {
				if ( in_array( $dispute_id, $seen, true ) ) {
					return array( 200, 'ok' );
				}
				$seen[] = $dispute_id;
				$order->update_meta_data( Intent_Handler::META_DISPUTE, $seen );
				$order->save();
				$order->update_status( 'on-hold', sprintf( 'PayPal via Stripe: dispute %s opened (reason: %s, %s %s). Respond in the Stripe Dashboard.', $dispute_id, $reason, $amount, $currency ) );
			} else {
				$key = '_bspp_dispute_closed_' . $dispute_id;
				if ( ! $order->get_meta( $key ) ) {
					$order->update_meta_data( $key, '1' );
					$order->save();
					$order->add_order_note( sprintf( 'PayPal via Stripe: dispute %s closed with status "%s". The order status was not changed automatically.', $dispute_id, sanitize_text_field( (string) ( $dispute['status'] ?? '' ) ) ) );
				}
			}
			return array( 200, 'ok' );
		} finally {
			Order_Lock::release( $order_id );
		}
	}
}
