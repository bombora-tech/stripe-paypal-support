<?php
/**
 * Mirrors refunds made in the Stripe Dashboard into WooCommerce refunds (money is NOT moved again).
 * Refunds started from the WooCommerce order screen are tagged and only recorded.
 *
 * @package Bombora\StripePayPal
 */

namespace Bombora\StripePayPal;

defined( 'ABSPATH' ) || exit;

final class Refund_Sync {

	public const META_MAP       = '_bspp_refunds';         // stripe refund id => wc refund id | 'wc' | 'skipped'.
	public const META_WC_REFUND = '_bspp_stripe_refund';   // on WC_Order_Refund.

	/** @return array<string,string> */
	private static function map( \WC_Order $order ): array {
		$m = $order->get_meta( self::META_MAP );
		return is_array( $m ) ? $m : array();
	}

	/**
	 * @return bool False when the order is locked by another request.
	 */
	public static function sync( \WC_Order $order ): bool {
		$pi_id = (string) $order->get_meta( Intent_Handler::META_PI );
		if ( ! Stripe_Client::is_id( $pi_id, 'pi' ) ) {
			return true;
		}
		$mode    = (string) $order->get_meta( Intent_Handler::META_MODE );
		$refunds = Stripe_Client::request(
			'GET',
			'refunds',
			array(
				'payment_intent' => $pi_id,
				'limit'          => 100,
			),
			null,
			'' !== $mode ? $mode : null
		);
		if ( is_wp_error( $refunds ) || empty( $refunds['data'] ) || ! is_array( $refunds['data'] ) ) {
			return true;
		}

		$order_id = $order->get_id();
		if ( ! Order_Lock::acquire( $order_id ) ) {
			return false;
		}
		try {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof \WC_Order ) {
				return true;
			}
			$map     = self::map( $order );
			$changed = false;

			// Oldest first, so notes read chronologically.
			$list = array_reverse( $refunds['data'] );
			foreach ( $list as $r ) {
				if ( ! is_array( $r ) || empty( $r['id'] ) || ( $r['payment_intent'] ?? '' ) !== $pi_id ) {
					continue;
				}
				$rid    = (string) $r['id'];
				$status = (string) ( $r['status'] ?? '' );
				$known  = $map[ $rid ] ?? null;
				$meta   = isset( $r['metadata'] ) && is_array( $r['metadata'] ) ? $r['metadata'] : array();

				if ( null === $known && 'woocommerce' === ( $meta['bspp_source'] ?? '' ) ) {
					$map[ $rid ] = 'wc'; // Created from WooCommerce – already a WC refund.
					$changed     = true;
					continue;
				}

				if ( null === $known && in_array( $status, array( 'succeeded', 'pending', 'requires_action' ), true ) ) {
					$amount    = Stripe_Client::from_minor( (int) ( $r['amount'] ?? 0 ), (string) ( $r['currency'] ?? $order->get_currency() ) );
					$remaining = (float) $order->get_remaining_refund_amount();
					if ( $amount <= 0 || $amount - $remaining > 0.001 ) {
						$map[ $rid ] = 'skipped';
						$changed     = true;
						$order->add_order_note( sprintf( 'PayPal via Stripe: Stripe refund %s (%s %s) exceeds the refundable amount in WooCommerce – not mirrored, adjust the order manually.', $rid, wc_format_decimal( $amount, 2 ), strtoupper( (string) ( $r['currency'] ?? '' ) ) ) );
						continue;
					}
					$wc_refund = wc_create_refund(
						array(
							'order_id'       => $order_id,
							'amount'         => wc_format_decimal( $amount, wc_get_price_decimals() ),
							'reason'         => sprintf( 'Stripe refund %s', $rid ),
							'refund_payment' => false,
							'restock_items'  => false,
						)
					);
					if ( is_wp_error( $wc_refund ) ) {
						Stripe_Client::log( 'Refund mirror failed for order ' . $order_id . ': ' . $wc_refund->get_error_message(), 'error' );
						continue; // Retry with the next event / reconciler run.
					}
					$wc_refund->update_meta_data( self::META_WC_REFUND, $rid );
					$wc_refund->save();
					$map[ $rid ] = (string) $wc_refund->get_id();
					$changed     = true;
					$order       = wc_get_order( $order_id ); // Totals changed.
					if ( ! $order instanceof \WC_Order ) {
						return true;
					}
					$order->add_order_note( sprintf( 'PayPal via Stripe: refund %s %s from Stripe recorded as WooCommerce refund #%d (%s).', wc_format_decimal( $amount, 2 ), strtoupper( (string) ( $r['currency'] ?? '' ) ), $wc_refund->get_id(), $rid ) );
					continue;
				}

				// A mirrored refund that later failed or was cancelled in Stripe → remove the WC refund.
				if ( null !== $known && ctype_digit( $known ) && in_array( $status, array( 'failed', 'canceled' ), true ) ) {
					$wc_refund = wc_get_order( (int) $known );
					if ( $wc_refund instanceof \WC_Order_Refund && (string) $wc_refund->get_meta( self::META_WC_REFUND ) === $rid ) {
						$wc_refund->delete( true );
					}
					$map[ $rid ] = $status;
					$changed     = true;
					$order       = wc_get_order( $order_id );
					if ( ! $order instanceof \WC_Order ) {
						return true;
					}
					$order->add_order_note( sprintf( 'PayPal via Stripe: Stripe refund %s %s – WooCommerce refund #%s removed.', $rid, $status, $known ) );
				}
			}

			if ( $changed ) {
				$order->update_meta_data( self::META_MAP, $map );
				$order->save();
			}
			return true;
		} finally {
			Order_Lock::release( $order_id );
		}
	}
}
