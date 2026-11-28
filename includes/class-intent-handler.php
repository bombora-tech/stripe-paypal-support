<?php
/**
 * Maps Stripe PaymentIntents to WooCommerce orders and applies their state. Idempotent –
 * called from the return URL, the webhook and the reconciler.
 *
 * @package Bombora\StripePayPal
 */

namespace Bombora\StripePayPal;

defined( 'ABSPATH' ) || exit;

final class Intent_Handler {

	public const META_PI      = '_bspp_payment_intent';
	public const META_MODE    = '_bspp_mode';
	public const META_ATTEMPT = '_bspp_attempt';
	public const META_CHARGE  = '_bspp_charge';
	public const META_DISPUTE = '_bspp_dispute';

	/**
	 * Secret token tying a PaymentIntent to an order. Neither the order key nor anything usable on
	 * the site leaves for Stripe; only an HMAC keyed with the site's auth salt.
	 */
	public static function order_token( \WC_Order $order ): string {
		return hash_hmac( 'sha256', 'bspp|' . $order->get_id() . '|' . $order->get_order_key(), wp_salt( 'auth' ) );
	}

	/**
	 * @param array<string,mixed> $pi
	 */
	public static function belongs_to_order( array $pi, \WC_Order $order ): bool {
		return self::token_valid( $pi, $order ) && $order->get_payment_method() === Plugin::GATEWAY_ID;
	}

	/**
	 * Intent was created by this plugin for this order (regardless of the order's current payment method).
	 *
	 * @param array<string,mixed> $pi
	 */
	public static function token_valid( array $pi, \WC_Order $order ): bool {
		$meta = isset( $pi['metadata'] ) && is_array( $pi['metadata'] ) ? $pi['metadata'] : array();
		if ( ( $meta['bspp'] ?? '' ) !== '1' || (string) ( $meta['bspp_order_id'] ?? '' ) !== (string) $order->get_id() ) {
			return false;
		}
		if ( ! hash_equals( self::order_token( $order ), (string) ( $meta['bspp_token'] ?? '' ) ) ) {
			return false;
		}
		$mode = (string) $order->get_meta( self::META_MODE );
		if ( '' !== $mode && ( 'live' === $mode ) !== ! empty( $pi['livemode'] ) ) {
			return false; // Test intent can never settle a live order and vice versa.
		}
		return true;
	}

	/**
	 * A PayPal intent succeeded although the customer meanwhile paid the order another way.
	 *
	 * @param array<string,mixed> $pi
	 */
	public static function flag_orphan_payment( array $pi ): void {
		$meta = isset( $pi['metadata'] ) && is_array( $pi['metadata'] ) ? $pi['metadata'] : array();
		if ( 'succeeded' !== ( $pi['status'] ?? '' ) || ( $meta['bspp'] ?? '' ) !== '1' || empty( $meta['bspp_order_id'] ) ) {
			return;
		}
		$order = wc_get_order( absint( $meta['bspp_order_id'] ) );
		if ( ! $order instanceof \WC_Order || $order->get_payment_method() === Plugin::GATEWAY_ID || ! self::token_valid( $pi, $order ) ) {
			return;
		}
		$key = '_bspp_orphan_' . (string) $pi['id'];
		if ( ! $order->get_meta( $key ) ) {
			$order->update_meta_data( $key, '1' );
			$order->save();
			$order->add_order_note( sprintf( 'PayPal via Stripe: WARNING – PayPal payment %s succeeded, but the order now uses another payment method. Refund it in the Stripe Dashboard if the order was paid twice.', (string) $pi['id'] ) );
		}
	}

	/**
	 * Order referenced by a PaymentIntent (verified), or null.
	 *
	 * @param array<string,mixed> $pi
	 */
	public static function order_from_intent( array $pi ): ?\WC_Order {
		$meta = isset( $pi['metadata'] ) && is_array( $pi['metadata'] ) ? $pi['metadata'] : array();
		if ( ( $meta['bspp'] ?? '' ) !== '1' || empty( $meta['bspp_order_id'] ) ) {
			return null; // Not ours (cards, Klarna … of the Stripe plugin).
		}
		$order = wc_get_order( absint( $meta['bspp_order_id'] ) );
		if ( ! $order instanceof \WC_Order || ! self::belongs_to_order( $pi, $order ) ) {
			return null;
		}
		return $order;
	}

	/**
	 * Fetch a PaymentIntent from Stripe (never trust payloads) in the order's mode.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function fetch( string $pi_id, ?string $mode = null ) {
		if ( ! Stripe_Client::is_id( $pi_id, 'pi' ) ) {
			return new \WP_Error( 'bspp_bad_id', 'Invalid PaymentIntent ID.' );
		}
		return Stripe_Client::request( 'GET', 'payment_intents/' . $pi_id, array(), null, $mode );
	}

	private static function clean( string $text ): string {
		return mb_substr( sanitize_text_field( $text ), 0, 300 );
	}

	/**
	 * Apply the PaymentIntent state to the order.
	 *
	 * @param array<string,mixed> $pi Fresh PaymentIntent from the API.
	 * @return bool False when another request holds the order lock (caller may retry).
	 */
	public static function apply( \WC_Order $order, array $pi, string $source ): bool {
		$order_id = $order->get_id();
		if ( ! Order_Lock::acquire( $order_id ) ) {
			return false;
		}
		try {
			$order = wc_get_order( $order_id ); // Fresh copy after acquiring the lock.
			if ( ! $order instanceof \WC_Order || ! self::belongs_to_order( $pi, $order ) ) {
				return true;
			}
			$label   = 'PayPal via Stripe (' . $source . ')';
			$pi_id   = (string) $pi['id'];
			$status  = (string) ( $pi['status'] ?? '' );
			$current = (string) $order->get_meta( self::META_PI );

			switch ( $status ) {
				case 'succeeded':
					if ( $order->is_paid() ) {
						if ( $current !== $pi_id && ! $order->get_meta( '_bspp_dup_' . $pi_id ) ) {
							$order->update_meta_data( '_bspp_dup_' . $pi_id, '1' );
							$order->save();
							$order->add_order_note( sprintf( '%s: WARNING – second successful payment %s for an already paid order. Refund it in the Stripe Dashboard.', $label, $pi_id ) );
						}
						break;
					}
					$expected    = Stripe_Client::to_minor( $order->get_total(), $order->get_currency() );
					$received    = (int) ( $pi['amount_received'] ?? 0 );
					$currency_ok = strtolower( $order->get_currency() ) === strtolower( (string) ( $pi['currency'] ?? '' ) );
					if ( $received !== $expected || ! $currency_ok ) {
						if ( ! $order->has_status( 'on-hold' ) ) {
							$order->update_status(
								'on-hold',
								sprintf( '%s: amount mismatch – received %d %s, expected %d %s (minor units). PaymentIntent %s. Check before shipping.', $label, $received, strtoupper( (string) ( $pi['currency'] ?? '' ) ), $expected, strtoupper( $order->get_currency() ), $pi_id )
							);
						}
						break;
					}
					$order->update_meta_data( self::META_PI, $pi_id );
					if ( ! empty( $pi['latest_charge'] ) && is_string( $pi['latest_charge'] ) ) {
						$order->update_meta_data( self::META_CHARGE, $pi['latest_charge'] );
					}
					$order->save();
					$order->add_order_note( sprintf( '%s: payment succeeded. PaymentIntent %s', $label, $pi_id ) );
					$order->payment_complete( $pi_id );
					break;

				case 'processing':
					if ( ! $order->is_paid() && $current === $pi_id && ! $order->has_status( 'on-hold' ) ) {
						$order->update_status( 'on-hold', sprintf( '%s: payment is processing. PaymentIntent %s', $label, $pi_id ) );
					}
					break;

				case 'requires_payment_method':
				case 'canceled':
					if ( $order->is_paid() || $current !== $pi_id || $order->get_meta( '_bspp_superseded_' . $pi_id ) ) {
						break; // Paid already, an older attempt, or cancelled by us for a new attempt.
					}
					$err = isset( $pi['last_payment_error']['message'] ) ? self::clean( (string) $pi['last_payment_error']['message'] ) : ( 'canceled' === $status ? 'cancelled' : 'not completed' );
					if ( $order->has_status( array( 'pending', 'on-hold' ) ) ) {
						$order->update_status( 'failed', sprintf( '%s: payment %s. PaymentIntent %s', $label, $err, $pi_id ) );
					}
					break;
			}
			return true;
		} finally {
			Order_Lock::release( $order_id );
		}
	}
}
