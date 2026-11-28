<?php
/**
 * Atomic per-order lock (unique option_name INSERT), shared by the return handler, webhook,
 * reconciler and refund sync, so one order is never updated by two requests at once.
 *
 * @package Bombora\StripePayPal
 */

namespace Bombora\StripePayPal;

defined( 'ABSPATH' ) || exit;

final class Order_Lock {

	private const TTL = 60;

	private static function name( int $order_id ): string {
		return 'bspp_lock_' . $order_id;
	}

	public static function acquire( int $order_id ): bool {
		$name = self::name( $order_id );
		if ( add_option( $name, (string) time(), '', false ) ) {
			return true;
		}
		// Stale lock (crashed request) – release and retry once.
		wp_cache_delete( $name, 'options' );
		$since = (int) get_option( $name, 0 );
		if ( $since > 0 && ( time() - $since ) > self::TTL ) {
			delete_option( $name );
			return (bool) add_option( $name, (string) time(), '', false );
		}
		return false;
	}

	public static function release( int $order_id ): void {
		delete_option( self::name( $order_id ) );
	}
}
