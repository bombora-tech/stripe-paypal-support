<?php
/**
 * Safety net independent of webhooks: every 15 minutes check recent unpaid orders against
 * Stripe and, when the webhook is not healthy, also sync refunds of recently paid orders.
 * Also re-checks the webhook endpoint once a day.
 *
 * @package Bombora\StripePayPal
 */

namespace Bombora\StripePayPal;

defined( 'ABSPATH' ) || exit;

final class Reconciler {

	public const HOOK         = 'bspp_reconcile';
	public const HOOK_WEBHOOK = 'bspp_ensure_webhook';
	public const SCHEDULE     = 'bspp_15min';

	public static function init(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 15 min is intended.
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::HOOK_WEBHOOK, array( __CLASS__, 'ensure_webhook' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/**
	 * @param array<string,array<string,mixed>> $s
	 * @return array<string,array<string,mixed>>
	 */
	public static function schedules( $s ) {
		$s                   = is_array( $s ) ? $s : array();
		$s[ self::SCHEDULE ] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => 'Every 15 minutes (Bombora PayPal via Stripe)',
		);
		return $s;
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK );
		}
		if ( ! wp_next_scheduled( self::HOOK_WEBHOOK ) ) {
			wp_schedule_event( time() + 60, 'daily', self::HOOK_WEBHOOK );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::HOOK_WEBHOOK );
	}

	public static function ensure_webhook(): void {
		if ( Plugin::is_enabled() ) {
			Webhook_Provisioner::ensure();
		}
	}

	public static function run(): void {
		if ( ! function_exists( 'wc_get_orders' ) || ! Plugin::is_enabled() ) {
			return;
		}
		update_option( 'bspp_reconcile_last', time(), false );

		$unpaid = wc_get_orders(
			array(
				'payment_method' => Plugin::GATEWAY_ID,
				'status'         => array( 'pending', 'on-hold', 'failed' ),
				'date_created'   => '>' . ( time() - 3 * DAY_IN_SECONDS ),
				'limit'          => 50,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'return'         => 'objects',
			)
		);
		foreach ( (array) $unpaid as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			$created = $order->get_date_created();
			if ( $created && ( time() - $created->getTimestamp() ) < 5 * MINUTE_IN_SECONDS ) {
				continue; // Customer is probably still on PayPal.
			}
			$pi_id = (string) $order->get_meta( Intent_Handler::META_PI );
			if ( '' === $pi_id ) {
				continue;
			}
			$mode = (string) $order->get_meta( Intent_Handler::META_MODE );
			$pi   = Intent_Handler::fetch( $pi_id, '' !== $mode ? $mode : null );
			if ( is_array( $pi ) && Intent_Handler::belongs_to_order( $pi, $order ) ) {
				Intent_Handler::apply( $order, $pi, 'reconciler' );
			}
		}

		// Without a working webhook, refunds made in Stripe would not reach WooCommerce.
		if ( Webhook_Provisioner::is_ok( Stripe_Client::current_mode() ) ) {
			return;
		}
		$paid = wc_get_orders(
			array(
				'payment_method' => Plugin::GATEWAY_ID,
				'status'         => array( 'processing', 'completed', 'on-hold' ),
				'date_paid'      => '>' . ( time() - 30 * DAY_IN_SECONDS ),
				'limit'          => 30,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'return'         => 'objects',
			)
		);
		foreach ( (array) $paid as $order ) {
			if ( $order instanceof \WC_Order && $order->is_paid() ) {
				Refund_Sync::sync( $order );
			}
		}
	}
}
