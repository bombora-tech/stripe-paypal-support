<?php
/**
 * Creates, checks and removes this shop's Stripe webhook endpoint automatically (via the
 * Stripe API with the Stripe plugin's key). Nothing has to be configured in the Stripe Dashboard.
 *
 * Signing secrets are stored in non-autoloaded options and never displayed.
 *
 * @package Bombora\StripePayPal
 */

namespace Bombora\StripePayPal;

defined( 'ABSPATH' ) || exit;

final class Webhook_Provisioner {

	public const EVENTS = array(
		'charge.dispute.closed',
		'charge.dispute.created',
		'charge.refund.updated',
		'charge.refunded',
		'payment_intent.canceled',
		'payment_intent.payment_failed',
		'payment_intent.processing',
		'payment_intent.succeeded',
	);

	private const OPTION      = 'bspp_webhook_';
	private const LOCK        = 'bspp_provision_lock';
	private const PREV_SECRET = DAY_IN_SECONDS; // Old secret still accepted after re-creation.

	/** @return array<string,mixed> */
	public static function state( string $mode ): array {
		$s = get_option( self::OPTION . $mode, array() );
		return is_array( $s ) ? $s : array();
	}

	/** @param array<string,mixed> $state */
	private static function save( string $mode, array $state ): void {
		update_option( self::OPTION . $mode, $state, false );
	}

	/** @return string[] Secrets accepted for signature verification. */
	public static function secrets( string $mode ): array {
		$s   = self::state( $mode );
		$out = array();
		if ( ! empty( $s['secret'] ) && is_string( $s['secret'] ) ) {
			$out[] = $s['secret'];
		}
		if ( ! empty( $s['prev_secret'] ) && is_string( $s['prev_secret'] ) && (int) ( $s['prev_until'] ?? 0 ) > time() ) {
			$out[] = $s['prev_secret'];
		}
		return $out;
	}

	public static function is_ok( string $mode ): bool {
		$s = self::state( $mode );
		return ! empty( $s['id'] ) && ! empty( $s['secret'] ) && empty( $s['error'] ) && ( $s['url'] ?? '' ) === Webhook::url();
	}

	/** @param array<string,mixed> $state */
	private static function fail( string $mode, array $state, string $message ): bool {
		$state['error']   = mb_substr( sanitize_text_field( $message ), 0, 300 );
		$state['checked'] = time();
		self::save( $mode, $state );
		Stripe_Client::log( 'Webhook provisioning (' . $mode . ') failed: ' . $message, 'error' );
		return false;
	}

	/**
	 * Make sure an enabled endpoint with our URL and events exists for the mode.
	 */
	public static function ensure( ?string $mode = null, bool $force = false ): bool {
		$mode = $mode ?? Stripe_Client::current_mode();
		if ( ! Stripe_Client::has_keys( $mode ) ) {
			return false;
		}
		if ( ! add_option( self::LOCK, (string) time(), '', false ) ) {
			if ( time() - (int) get_option( self::LOCK, 0 ) < 120 ) {
				return self::is_ok( $mode );
			}
			update_option( self::LOCK, (string) time(), false );
		}

		try {
			$url   = Webhook::url();
			$state = self::state( $mode );

			if ( ! $force && ! empty( $state['id'] ) && ! empty( $state['secret'] ) && ( $state['url'] ?? '' ) === $url && Stripe_Client::is_id( (string) $state['id'], 'we' ) ) {
				$ep = Stripe_Client::request( 'GET', 'webhook_endpoints/' . $state['id'], array(), null, $mode );
				if ( is_array( $ep ) ) {
					$events = isset( $ep['enabled_events'] ) && is_array( $ep['enabled_events'] ) ? $ep['enabled_events'] : array();
					sort( $events );
					if ( ( $ep['url'] ?? '' ) === $url && 'enabled' === ( $ep['status'] ?? '' ) && self::EVENTS === $events ) {
						unset( $state['error'] );
						$state['checked'] = time();
						self::save( $mode, $state );
						return true;
					}
					$upd = Stripe_Client::request(
						'POST',
						'webhook_endpoints/' . $state['id'],
						array(
							'url'            => $url,
							'enabled_events' => self::EVENTS,
							'disabled'       => 'false',
						),
						null,
						$mode
					);
					if ( is_wp_error( $upd ) ) {
						return self::fail( $mode, $state, $upd->get_error_message() );
					}
					unset( $state['error'] );
					$state['checked'] = time();
					self::save( $mode, $state );
					return true;
				}
				if ( 404 !== (int) ( $ep->get_error_data()['status'] ?? 0 ) ) {
					return self::fail( $mode, $state, $ep->get_error_message() );
				}
				// 404 → endpoint was deleted in Stripe, create a new one.
			}

			// Remove endpoints of this shop we no longer hold a secret for (secret is only returned on creation).
			$list = Stripe_Client::request( 'GET', 'webhook_endpoints', array( 'limit' => 100 ), null, $mode );
			if ( is_wp_error( $list ) ) {
				return self::fail( $mode, $state, $list->get_error_message() );
			}
			foreach ( (array) ( $list['data'] ?? array() ) as $ep ) {
				if ( ! is_array( $ep ) || empty( $ep['id'] ) || ! Stripe_Client::is_id( (string) $ep['id'], 'we' ) ) {
					continue;
				}
				$ours = ( $ep['metadata']['bspp'] ?? '' ) === '1'
					&& ( ( $ep['url'] ?? '' ) === $url || ( $ep['metadata']['bspp_site'] ?? '' ) === home_url() );
				if ( $ours ) {
					Stripe_Client::request( 'DELETE', 'webhook_endpoints/' . $ep['id'], array(), null, $mode );
				}
			}

			$created = Stripe_Client::request(
				'POST',
				'webhook_endpoints',
				array(
					'url'            => $url,
					'enabled_events' => self::EVENTS,
					'api_version'    => Stripe_Client::API_VERSION,
					'description'    => 'Bombora PayPal via Stripe – ' . wp_parse_url( home_url(), PHP_URL_HOST ),
					'metadata'       => array(
						'bspp'      => '1',
						'bspp_site' => home_url(),
					),
				),
				null,
				$mode
			);
			if ( is_wp_error( $created ) ) {
				return self::fail( $mode, $state, $created->get_error_message() );
			}
			if ( empty( $created['id'] ) || empty( $created['secret'] ) ) {
				return self::fail( $mode, $state, 'Stripe did not return the webhook signing secret.' );
			}

			$new = array(
				'id'      => (string) $created['id'],
				'secret'  => (string) $created['secret'],
				'url'     => $url,
				'created' => time(),
				'checked' => time(),
			);
			if ( ! empty( $state['secret'] ) ) {
				$new['prev_secret'] = (string) $state['secret'];
				$new['prev_until']  = time() + self::PREV_SECRET;
			}
			self::save( $mode, $new );
			Stripe_Client::log( 'Webhook endpoint ' . $new['id'] . ' created (' . $mode . ').' );
			return true;
		} finally {
			delete_option( self::LOCK );
		}
	}

	/** Delete our endpoints in Stripe (deactivation). */
	public static function remove_all(): void {
		foreach ( array( 'live', 'test' ) as $mode ) {
			$state = self::state( $mode );
			if ( ! empty( $state['id'] ) && Stripe_Client::is_id( (string) $state['id'], 'we' ) && Stripe_Client::has_keys( $mode ) ) {
				Stripe_Client::request( 'DELETE', 'webhook_endpoints/' . $state['id'], array(), null, $mode );
			}
			delete_option( self::OPTION . $mode );
		}
	}
}
