<?php
/**
 * Functional + attack tests. Run: php tests/run.php
 */

// phpcs:ignoreFile

require __DIR__ . '/bootstrap.php';

use Bombora\StripePayPal\Gateway;
use Bombora\StripePayPal\Intent_Handler;
use Bombora\StripePayPal\Order_Lock;
use Bombora\StripePayPal\Plugin;
use Bombora\StripePayPal\Reconciler;
use Bombora\StripePayPal\Refund_Sync;
use Bombora\StripePayPal\Stripe_Client;
use Bombora\StripePayPal\Webhook;
use Bombora\StripePayPal\Webhook_Provisioner;

$GLOBALS['pass'] = 0;
$GLOBALS['fail'] = array();
function ok( bool $cond, string $msg ): void {
	if ( $cond ) { $GLOBALS['pass']++; } else { $GLOBALS['fail'][] = $GLOBALS['current'] . ': ' . $msg; }
}
function test( string $name, callable $fn ): void {
	T::reset();
	Plugin::$stripe_present = true;
	$_GET = array();
	$GLOBALS['current'] = $name;
	try { $fn(); } catch ( Throwable $e ) { $GLOBALS['fail'][] = $name . ': EXCEPTION ' . get_class( $e ) . ' ' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine(); }
}
function gw(): Gateway { return new Gateway(); }
function pay( WC_Order $o ): array {
	$r  = gw()->process_payment( $o->get_id() );
	$pi = (string) $o->get_meta( Intent_Handler::META_PI );
	return array( $r, $pi );
}
function back( WC_Order $o, ?string $key = null, string $pi = '' ): string {
	$_GET = array( 'order_id' => (string) $o->get_id(), 'key' => $key ?? $o->get_order_key() );
	if ( '' !== $pi ) { $_GET['payment_intent'] = $pi; }
	try { gw()->handle_return(); } catch ( RedirectException $e ) { return $e->url; }
	return '';
}
function provision( string $mode = 'live' ): string {
	Webhook_Provisioner::ensure( $mode );
	return (string) ( Webhook_Provisioner::state( $mode )['secret'] ?? '' );
}
function sig( string $payload, string $secret, ?int $t = null ): string {
	$t = $t ?? time();
	return 't=' . $t . ',v1=' . hash_hmac( 'sha256', $t . '.' . $payload, $secret );
}
function ev( string $type, array $object, bool $live = true ): string {
	return json_encode( array( 'id' => 'evt_' . bin2hex( random_bytes( 6 ) ), 'type' => $type, 'livemode' => $live, 'data' => array( 'object' => $object ) ) );
}
function hook( string $type, array $object, string $secret, bool $live = true ): array {
	$p = ev( $type, $object, $live );
	return Webhook::process( $p, sig( $p, $secret ), time() );
}

// =================================================================================================
test( 'keys: mode & key validation', function () {
	ok( 'live' === Stripe_Client::current_mode(), 'live mode' );
	ok( 'sk_live_LIVEKEY123456' === Stripe_Client::get_secret_key(), 'live key' );
	ok( 'sk_test_TESTKEY123456' === Stripe_Client::get_secret_key( 'test' ), 'test key' );
	T::$options['woocommerce_stripe_settings']['secret_key'] = 'pk_live_PUBLISHABLE1';
	ok( '' === Stripe_Client::get_secret_key(), 'publishable key rejected' );
	T::$options['woocommerce_stripe_settings']['secret_key'] = 'sk_test_TESTKEY123456';
	ok( '' === Stripe_Client::get_secret_key( 'live' ), 'test key in live slot rejected' );
	T::$options['woocommerce_stripe_settings']['secret_key'] = 'rk_live_RESTRICTED123';
	ok( 'rk_live_RESTRICTED123' === Stripe_Client::get_secret_key(), 'restricted key accepted' );
	T::$options['woocommerce_stripe_settings']['testmode'] = 'yes';
	ok( 'test' === Stripe_Client::current_mode(), 'test mode' );
} );

test( 'client: path & id validation, headers', function () {
	$r = Stripe_Client::request( 'GET', '../v2/accounts' );
	ok( is_wp_error( $r ) && 'bspp_bad_path' === $r->get_error_code(), 'path traversal refused' );
	$r = Stripe_Client::request( 'GET', 'payment_intents/pi_x?expand=1' );
	ok( is_wp_error( $r ), 'query injection in path refused' );
	ok( ! Stripe_Client::is_id( 'pi_abc/../x', 'pi' ), 'bad id' );
	ok( Stripe_Client::is_id( 'pi_3PabcDEF12345678', 'pi' ), 'good id' );
	Stripe_Client::request( 'GET', 'account' );
	$l = T::$stripe->last( 'account', 'GET' );
	ok( Stripe_Client::API_VERSION === $l['headers']['Stripe-Version'], 'Stripe-Version pinned' );
	ok( 'Bearer sk_live_LIVEKEY123456' === $l['headers']['Authorization'], 'auth header' );
	ok( 1234 === Stripe_Client::to_minor( '12.34', 'eur' ) && 1235 === Stripe_Client::to_minor( 12.345, 'czk' ) && 500 === Stripe_Client::to_minor( 500, 'jpy' ), 'minor units' );
} );

test( 'checkout: creates PaymentIntent correctly', function () {
	$o = new WC_Order( 49.90 );
	[ $r, $pi ] = pay( $o );
	ok( 'success' === $r['result'], 'success' );
	ok( 0 === strpos( $r['redirect'], 'https://pm-redirects.stripe.com/' ), 'redirect to Stripe/PayPal' );
	$req = T::$stripe->pis[ $pi ]['_req'];
	ok( 4990 === (int) $req['amount'] && 'eur' === $req['currency'], 'amount/currency' );
	ok( array( 'paypal' ) === $req['payment_method_types'], 'only paypal' );
	ok( 'de-DE' === $req['payment_method_options']['paypal']['preferred_locale'], 'locale de-DE' );
	ok( 'Berlin' === $req['shipping']['address']['city'], 'shipping for seller protection' );
	ok( 'true' === $req['confirm'], 'confirm' );
	ok( false !== strpos( $req['return_url'], 'wc-api/bombora_stripe_paypal/' ) && false !== strpos( $req['return_url'], 'key=' . $o->get_order_key() ), 'return url' );
	ok( Intent_Handler::order_token( $o ) === $req['metadata']['bspp_token'], 'token in metadata' );
	ok( false === strpos( json_encode( $req['metadata'] ), $o->get_order_key() ), 'order key NOT sent in metadata' );
	ok( 'live' === $o->get_meta( Intent_Handler::META_MODE ), 'mode stored' );
	ok( $pi === $o->get_transaction_id(), 'transaction id' );
	ok( 'pending' === $o->status, 'still pending' );
	$l = T::$stripe->last( 'payment_intents' );
	ok( ! empty( $l['headers']['Idempotency-Key'] ), 'idempotency key' );
} );

test( 'checkout: nl locale, CZK, unsupported currency', function () {
	T::$locale = 'nl_NL';
	$o = new WC_Order( 100, 'CZK' );
	[ , $pi ] = pay( $o );
	ok( 'nl-NL' === T::$stripe->pis[ $pi ]['_req']['payment_method_options']['paypal']['preferred_locale'], 'nl-NL' );
	ok( 10000 === T::$stripe->pis[ $pi ]['amount'] && 'czk' === T::$stripe->pis[ $pi ]['currency'], 'CZK' );
	T::$locale = 'ka_GE';
	$o2 = new WC_Order( 5 );
	[ , $pi2 ] = pay( $o2 );
	ok( ! isset( T::$stripe->pis[ $pi2 ]['_req']['payment_method_options']['paypal']['preferred_locale'] ), 'unknown locale omitted' );
	$o3 = new WC_Order( 5, 'HUF' );
	[ $r3 ] = pay( $o3 );
	ok( 'failure' === $r3['result'], 'HUF refused' );
	$o4 = new WC_Order( 0 );
	[ $r4 ] = pay( $o4 );
	ok( 'failure' === $r4['result'], 'zero total refused' );
} );

test( 'checkout: Stripe error → failure + notice', function () {
	$o = new WC_Order( 10 );
	T::$stripe->fail_next = true;
	[ $r ] = pay( $o );
	ok( 'failure' === $r['result'], 'failure' );
	ok( ! empty( T::$notices ) && 'error' === T::$notices[0][0], 'error notice' );
	ok( 'pending' === $o->status, 'order untouched' );
} );

test( 'return: success marks paid', function () {
	$o = new WC_Order( 20 );
	[ , $pi ] = pay( $o );
	T::$stripe->succeed( $pi );
	$url = back( $o, null, $pi );
	ok( 'processing' === $o->status, 'processing' );
	ok( false !== strpos( $url, 'order-received' ), 'thank you page' );
	ok( T::$cart_emptied, 'cart emptied' );
	ok( 'py_' . substr( $pi, 3 ) === $o->get_meta( Intent_Handler::META_CHARGE ), 'charge stored' );
	$notes = count( $o->notes );
	back( $o, null, $pi );
	ok( count( $o->notes ) === $notes, 'second return idempotent' );
} );

test( 'return: declined → failed, back to pay page', function () {
	$o = new WC_Order( 20 );
	[ , $pi ] = pay( $o );
	T::$stripe->decline( $pi );
	$url = back( $o, null, $pi );
	ok( 'failed' === $o->status, 'failed' );
	ok( false !== strpos( $url, '/pay/' ), 'pay page' );
	ok( false !== strpos( implode( ' ', $o->notes ), 'cancelled the PayPal payment' ), 'reason noted' );
} );

test( 'return: customer aborted (still requires_action) → not failed', function () {
	$o = new WC_Order( 20 );
	[ , $pi ] = pay( $o );
	back( $o, null, $pi );
	ok( 'pending' === $o->status, 'stays pending' );
} );

test( 'ATTACK return: wrong / missing order key', function () {
	$o = new WC_Order( 20 );
	[ , $pi ] = pay( $o );
	T::$stripe->succeed( $pi );
	ok( false !== strpos( back( $o, 'wc_order_guess' ), 'warenkorb' ), 'redirect to cart' );
	ok( false !== strpos( back( $o, '' ), 'warenkorb' ), 'empty key' );
	ok( 'pending' === $o->status, 'not touched by attacker' );
} );

test( 'ATTACK return: attacker\'s paid PaymentIntent on victim order', function () {
	$attacker = new WC_Order( 1 );
	[ , $api ] = pay( $attacker );
	T::$stripe->succeed( $api );
	$victim = new WC_Order( 500 );
	[ , $vpi ] = pay( $victim );
	back( $victim, null, $api ); // Victim's own key (e.g. attacker is the victim buying cheaply).
	ok( 'pending' === $victim->status, 'foreign PI not accepted' );
	// Attacker copies the victim's order ID into the metadata of an intent he controls? Impossible without our key, but simulate a forged intent:
	$forged = T::$stripe->id( 'pi' );
	T::$stripe->pis[ $forged ] = array( 'id' => $forged, 'status' => 'succeeded', 'amount' => 50000, 'amount_received' => 50000, 'currency' => 'eur', 'livemode' => true, 'metadata' => array( 'bspp' => '1', 'bspp_order_id' => (string) $victim->get_id(), 'bspp_token' => str_repeat( 'a', 64 ) ) );
	back( $victim, null, $forged );
	ok( 'pending' === $victim->status, 'forged token rejected' );
} );

test( 'ATTACK amount mismatch → on-hold, not paid', function () {
	$o = new WC_Order( 100 );
	[ , $pi ] = pay( $o );
	T::$stripe->succeed( $pi, 100 ); // 1.00 instead of 100.00
	back( $o, null, $pi );
	ok( 'on-hold' === $o->status && ! $o->paid_flag, 'on-hold' );
	ok( false !== strpos( end( $o->notes ), 'amount mismatch' ), 'note' );
	T::$stripe->pis[ $pi ]['amount_received'] = 10000;
	T::$stripe->pis[ $pi ]['currency']        = 'czk';
	$o2 = new WC_Order( 100 );
	[ , $pi2 ] = pay( $o2 );
	T::$stripe->succeed( $pi2 );
	T::$stripe->pis[ $pi2 ]['currency'] = 'usd';
	back( $o2, null, $pi2 );
	ok( 'on-hold' === $o2->status, 'currency mismatch on-hold' );
} );

test( 'ATTACK test-mode intent for live order', function () {
	$o = new WC_Order( 20 );
	[ , $pi ] = pay( $o );
	T::$stripe->succeed( $pi );
	T::$stripe->pis[ $pi ]['livemode'] = false;
	ok( ! Intent_Handler::belongs_to_order( T::$stripe->pis[ $pi ], $o ), 'livemode mismatch rejected' );
	$o->payment_method = 'bacs';
	T::$stripe->pis[ $pi ]['livemode'] = true;
	ok( ! Intent_Handler::belongs_to_order( T::$stripe->pis[ $pi ], $o ), 'other payment method rejected' );
} );

test( 'retry: previous attempt cancelled, cancel webhook does not fail order', function () {
	$s = provision();
	$o = new WC_Order( 30 );
	[ , $pi1 ] = pay( $o );
	[ $r2, $pi2 ] = pay( $o );
	ok( $pi1 !== $pi2 && 'success' === $r2['result'], 'new intent' );
	ok( 'canceled' === T::$stripe->pis[ $pi1 ]['status'], 'old intent cancelled' );
	$res = hook( 'payment_intent.canceled', array( 'id' => $pi1 ), $s );
	ok( 200 === $res[0] && 'pending' === $o->status, 'order not failed by superseded intent' );
	T::$stripe->succeed( $pi2 );
	hook( 'payment_intent.succeeded', array( 'id' => $pi2 ), $s );
	ok( 'processing' === $o->status, 'paid with second attempt' );
} );

test( 'retry: previous attempt paid in the meantime → no second charge', function () {
	$o = new WC_Order( 30 );
	[ , $pi1 ] = pay( $o );
	T::$stripe->succeed( $pi1 );
	$before = T::$stripe->count( 'POST', 'payment_intents' );
	[ $r ] = pay( $o );
	ok( T::$stripe->count( 'POST', 'payment_intents' ) === $before, 'no new intent' );
	ok( 'success' === $r['result'] && false !== strpos( $r['redirect'], 'order-received' ), 'thank you page' );
	ok( 'processing' === $o->status, 'paid' );
} );

test( 'duplicate payment for paid order → warning note', function () {
	$s = provision();
	$o = new WC_Order( 30 );
	[ , $pi1 ] = pay( $o );
	// Simulate: second intent created by another tab before the first was settled.
	T::$stripe->succeed( $pi1 );
	$pi2 = T::$stripe->id( 'pi' );
	T::$stripe->pis[ $pi2 ] = T::$stripe->pis[ $pi1 ];
	T::$stripe->pis[ $pi2 ]['id'] = $pi2;
	hook( 'payment_intent.succeeded', array( 'id' => $pi1 ), $s );
	hook( 'payment_intent.succeeded', array( 'id' => $pi2 ), $s );
	hook( 'payment_intent.succeeded', array( 'id' => $pi2 ), $s );
	ok( 1 === count( array_filter( $o->notes, static fn( $n ) => false !== strpos( $n, 'second successful payment' ) ) ), 'one warning note' );
} );

test( 'webhook: signature checks', function () {
	$s = provision();
	$o = new WC_Order( 20 );
	[ , $pi ] = pay( $o );
	T::$stripe->succeed( $pi );
	$p = ev( 'payment_intent.succeeded', array( 'id' => $pi ) );
	ok( 400 === Webhook::process( $p, '', time() )[0], 'no signature' );
	ok( 400 === Webhook::process( $p, sig( $p, 'whsec_wrong' ), time() )[0], 'wrong secret' );
	ok( 400 === Webhook::process( $p, sig( $p, $s, time() - 600 ), time() )[0], 'expired timestamp (replay)' );
	ok( 400 === Webhook::process( $p . ' ', sig( $p, $s ), time() )[0], 'modified payload' );
	ok( 400 === Webhook::process( $p, 't=' . time() . ',v1=', time() )[0], 'empty v1' );
	$test = ev( 'payment_intent.succeeded', array( 'id' => $pi ), false );
	ok( 400 === Webhook::process( $test, sig( $test, $s ), time() )[0], 'live secret not valid for test events' );
	ok( 'pending' === $o->status, 'nothing changed so far' );
	ok( 200 === Webhook::process( $p, 't=1,v1=abc,' . sig( $p, $s ), time() )[0], 'multiple v1 accepted' );
	ok( 'processing' === $o->status, 'paid by valid webhook' );
	ok( 400 === Webhook::process( '{bad json', 'x', time() )[0], 'bad json' );
} );

test( 'ATTACK webhook: signed event claims success but API says not paid', function () {
	$s = provision();
	$o = new WC_Order( 20 );
	[ , $pi ] = pay( $o );
	$res = hook( 'payment_intent.succeeded', array( 'id' => $pi, 'status' => 'succeeded', 'amount_received' => 2000 ), $s );
	ok( 200 === $res[0] && 'pending' === $o->status, 'state re-fetched from API' );
} );

test( 'webhook: foreign intents (cards/Klarna of Stripe plugin) ignored', function () {
	$s   = provision();
	$pid = T::$stripe->id( 'pi' );
	T::$stripe->pis[ $pid ] = array( 'id' => $pid, 'status' => 'succeeded', 'livemode' => true, 'metadata' => array( 'order_id' => '100' ), 'amount' => 1, 'currency' => 'eur' );
	$o = new WC_Order( 20 );
	$res = hook( 'payment_intent.succeeded', array( 'id' => $pid ), $s );
	ok( 200 === $res[0] && 'ignored' === $res[1], 'ignored' );
	ok( 'pending' === $o->status, 'untouched' );
	ok( 'ignored' === hook( 'customer.created', array( 'id' => 'cus_1' ), $s )[1], 'other event types ignored' );
	ok( 'ignored' === hook( 'payment_intent.succeeded', array( 'id' => 'pi_doesnotexist000' ), $s )[1], 'unknown intent ignored' );
} );

test( 'webhook: lock contention → 409 so Stripe retries', function () {
	$s = provision();
	$o = new WC_Order( 20 );
	[ , $pi ] = pay( $o );
	T::$stripe->succeed( $pi );
	ok( Order_Lock::acquire( $o->get_id() ), 'lock taken' );
	ok( ! Order_Lock::acquire( $o->get_id() ), 'second acquire fails' );
	ok( 409 === hook( 'payment_intent.succeeded', array( 'id' => $pi ), $s )[0], '409' );
	T::$options[ 'bspp_lock_' . $o->get_id() ] = (string) ( time() - 120 );
	ok( 200 === hook( 'payment_intent.succeeded', array( 'id' => $pi ), $s )[0], 'stale lock recovered' );
	ok( ! isset( T::$options[ 'bspp_lock_' . $o->get_id() ] ), 'lock released' );
} );

test( 'refunds from Stripe Dashboard mirrored into WooCommerce', function () {
	$s = provision();
	$o = new WC_Order( 50 );
	[ , $pi ] = pay( $o );
	T::$stripe->succeed( $pi );
	back( $o, null, $pi );
	$r1 = T::$stripe->add_refund( $pi, 1500 );
	hook( 'charge.refunded', array( 'id' => 'py_x', 'payment_intent' => $pi ), $s );
	ok( 1 === count( $o->refunds ) && 15.0 === array_values( $o->refunds )[0]->amount, 'partial refund mirrored' );
	ok( 'processing' === $o->status, 'still processing' );
	hook( 'charge.refunded', array( 'id' => 'py_x', 'payment_intent' => $pi ), $s );
	hook( 'charge.refund.updated', array( 'id' => $r1['id'], 'payment_intent' => $pi ), $s );
	ok( 1 === count( $o->refunds ), 'no duplicates on repeated events' );
	T::$stripe->add_refund( $pi, 3500 );
	hook( 'charge.refunded', array( 'id' => 'py_x', 'payment_intent' => $pi ), $s );
	ok( 2 === count( $o->refunds ) && 'refunded' === $o->status, 'full refund → refunded' );
	$wcr = array_values( $o->refunds )[0];
	ok( $r1['id'] === $wcr->get_meta( Refund_Sync::META_WC_REFUND ), 'Stripe refund id on WC refund' );
} );

test( 'refund failed later in Stripe → WC refund removed', function () {
	$s = provision();
	$o = new WC_Order( 50 );
	[ , $pi ] = pay( $o );
	T::$stripe->succeed( $pi );
	back( $o, null, $pi );
	$r = T::$stripe->add_refund( $pi, 2000, array(), 'pending' );
	hook( 'charge.refunded', array( 'payment_intent' => $pi ), $s );
	ok( 1 === count( $o->refunds ), 'pending refund mirrored' );
	T::$stripe->refunds[ $r['id'] ]['status'] = 'failed';
	hook( 'charge.refund.updated', array( 'id' => $r['id'], 'payment_intent' => $pi ), $s );
	ok( 0 === count( $o->refunds ), 'removed after failure' );
	ok( false !== strpos( end( $o->notes ), 'removed' ), 'note' );
} );

test( 'refund from WooCommerce: Stripe refund tagged, not mirrored twice', function () {
	$s = provision();
	$o = new WC_Order( 50 );
	[ , $pi ] = pay( $o );
	T::$stripe->succeed( $pi );
	back( $o, null, $pi );
	$res = gw()->process_refund( $o->get_id(), 10, '<b>Bruch</b>' );
	ok( true === $res, 'refund ok' );
	$req = T::$stripe->last( 'refunds' );
	ok( 1000 === (int) $req['body']['amount'] && 'woocommerce' === $req['body']['metadata']['bspp_source'], 'tagged' );
	ok( 'Bruch' === $req['body']['metadata']['bspp_reason'], 'reason sanitized' );
	// WC itself creates the WC refund around process_refund; simulate it:
	wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 10, 'reason' => 'x', 'refund_payment' => false ) );
	hook( 'charge.refunded', array( 'payment_intent' => $pi ), $s );
	ok( 1 === count( $o->refunds ), 'not duplicated by webhook' );
	ok( is_wp_error( gw()->process_refund( $o->get_id(), 0 ) ), 'zero amount refused' );
	$unpaid = new WC_Order( 5 );
	pay( $unpaid );
	ok( is_wp_error( gw()->process_refund( $unpaid->get_id(), 5 ) ), 'unpaid order refused' );
} );

test( 'refund larger than refundable → skipped with note', function () {
	$s = provision();
	$o = new WC_Order( 50 );
	[ , $pi ] = pay( $o );
	T::$stripe->succeed( $pi );
	back( $o, null, $pi );
	wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 45, 'reason' => 'manual', 'refund_payment' => false ) );
	T::$stripe->add_refund( $pi, 2000 );
	hook( 'charge.refunded', array( 'payment_intent' => $pi ), $s );
	ok( 1 === count( $o->refunds ), 'not mirrored' );
	ok( false !== strpos( end( $o->notes ), 'exceeds' ), 'note' );
} );

test( 'disputes: on-hold once, closed note, XSS sanitized', function () {
	$s = provision();
	$o = new WC_Order( 50 );
	[ , $pi ] = pay( $o );
	T::$stripe->succeed( $pi );
	back( $o, null, $pi );
	T::$stripe->disputes['dp_TEST12345678'] = array( 'id' => 'dp_TEST12345678', 'payment_intent' => $pi, 'amount' => 5000, 'currency' => 'eur', 'reason' => '<script>alert(1)</script>fraudulent', 'status' => 'needs_response' );
	hook( 'charge.dispute.created', array( 'id' => 'dp_TEST12345678', 'payment_intent' => $pi, 'reason' => 'ignored payload' ), $s );
	ok( 'on-hold' === $o->status, 'on-hold' );
	ok( false === strpos( implode( ' ', $o->notes ), '<script>' ), 'no script tag in note' );
	$n = count( $o->notes );
	hook( 'charge.dispute.created', array( 'id' => 'dp_TEST12345678' ), $s );
	ok( count( $o->notes ) === $n, 'dedup' );
	T::$stripe->disputes['dp_TEST12345678']['status'] = 'won';
	hook( 'charge.dispute.closed', array( 'id' => 'dp_TEST12345678' ), $s );
	ok( false !== strpos( end( $o->notes ), '"won"' ), 'closed note' );
	ok( 'ignored' === hook( 'charge.dispute.created', array( 'id' => '../../x' ), $s )[1], 'bad dispute id ignored' );
} );

test( 'provisioning: create, reuse, repair, orphans, foreign endpoints, remove', function () {
	$foreign = T::$stripe->id( 'we' );
	T::$stripe->endpoints[ $foreign ] = array( 'id' => $foreign, 'url' => 'https://www.allesgeorgische.de/?wc-api=wc_stripe', 'enabled_events' => array( '*' ), 'status' => 'enabled', 'metadata' => array(), 'livemode' => true );
	$orphan = T::$stripe->id( 'we' );
	T::$stripe->endpoints[ $orphan ] = array( 'id' => $orphan, 'url' => 'https://old.allesgeorgische.de/wc-api/x/', 'enabled_events' => array(), 'status' => 'enabled', 'metadata' => array( 'bspp' => '1', 'bspp_site' => home_url() ), 'livemode' => true );

	ok( Webhook_Provisioner::ensure( 'live' ), 'created' );
	$st = Webhook_Provisioner::state( 'live' );
	ok( 0 === strpos( $st['secret'], 'whsec_' ) && Webhook_Provisioner::is_ok( 'live' ), 'secret stored' );
	ok( isset( T::$stripe->endpoints[ $foreign ] ), 'Stripe plugin endpoint untouched' );
	ok( ! isset( T::$stripe->endpoints[ $orphan ] ), 'own orphan removed' );
	$ep = T::$stripe->endpoints[ $st['id'] ];
	ok( Webhook::url() === $ep['url'] && Webhook_Provisioner::EVENTS === $ep['enabled_events'] && Stripe_Client::API_VERSION === $ep['api_version'], 'endpoint config' );

	$posts = T::$stripe->count( 'POST', 'webhook_endpoints' );
	ok( Webhook_Provisioner::ensure( 'live' ), 'healthy' );
	ok( T::$stripe->count( 'POST', 'webhook_endpoints' ) === $posts, 'no re-create when healthy' );

	T::$stripe->endpoints[ $st['id'] ]['status']         = 'disabled';
	T::$stripe->endpoints[ $st['id'] ]['enabled_events'] = array( 'payment_intent.succeeded' );
	ok( Webhook_Provisioner::ensure( 'live' ) && 'enabled' === T::$stripe->endpoints[ $st['id'] ]['status'] && Webhook_Provisioner::EVENTS === T::$stripe->endpoints[ $st['id'] ]['enabled_events'], 'repaired' );

	unset( T::$stripe->endpoints[ $st['id'] ] );
	$old = $st['secret'];
	ok( Webhook_Provisioner::ensure( 'live' ), 're-created after deletion in Stripe' );
	$st2 = Webhook_Provisioner::state( 'live' );
	ok( $st2['id'] !== $st['id'] && in_array( $old, Webhook_Provisioner::secrets( 'live' ), true ), 'old secret accepted for 24 h' );

	ok( Webhook_Provisioner::ensure( 'test' ), 'test mode endpoint' );
	ok( 2 === count( array_filter( T::$stripe->endpoints, static fn( $e ) => ( $e['metadata']['bspp'] ?? '' ) === '1' ) ), 'one per mode' );
	Webhook_Provisioner::remove_all();
	ok( 1 === count( T::$stripe->endpoints ) && isset( T::$stripe->endpoints[ $foreign ] ), 'deactivation removes only ours' );
	ok( array() === Webhook_Provisioner::secrets( 'live' ), 'secrets deleted' );
} );

test( 'provisioning: permission error recorded, fallback works', function () {
	T::$stripe->fail_next = true;
	ok( ! Webhook_Provisioner::ensure( 'live' ), 'failed' );
	ok( 'boom' === Webhook_Provisioner::state( 'live' )['error'], 'error recorded' );
	ok( ! Webhook_Provisioner::is_ok( 'live' ), 'not ok' );
	ok( ! isset( T::$options['bspp_provision_lock'] ), 'lock released' );
	ok( Webhook_Provisioner::ensure( 'live' ) && Webhook_Provisioner::is_ok( 'live' ), 'recovers' );
} );

test( 'settings save provisions webhook automatically', function () {
	gw()->process_admin_options();
	ok( Webhook_Provisioner::is_ok( 'live' ), 'endpoint after enabling' );
} );

test( 'availability: capability, currency, keys', function () {
	ok( gw()->is_available(), 'available' );
	T::$transients = array();
	T::$stripe->paypal_cap = 'inactive';
	ok( ! gw()->is_available(), 'inactive capability hides gateway' );
	T::$transients = array();
	T::$stripe->paypal_cap = 'active';
	T::$currency = 'HUF';
	ok( ! gw()->is_available(), 'HUF hidden' );
	T::$currency = 'EUR';
	T::$options['woocommerce_stripe_settings']['secret_key'] = '';
	ok( ! gw()->is_available(), 'no key hidden' );
	T::$options['woocommerce_stripe_settings']['secret_key'] = 'sk_live_LIVEKEY123456';
	T::$transients = array();
	T::$stripe->fail_next = true;
	ok( gw()->is_available(), 'unknown capability does not block checkout' );
	T::$options['woocommerce_bombora_stripe_paypal_settings']['enabled'] = 'no';
	ok( ! gw()->is_available(), 'disabled' );
} );

test( 'reconciler: settles unpaid orders without webhook', function () {
	$o = new WC_Order( 20 );
	[ , $pi ] = pay( $o );
	T::$stripe->succeed( $pi );
	$fresh = new WC_Order( 20 );
	[ , $pi2 ] = pay( $fresh );
	$fresh->created = time() - 60;
	T::$stripe->succeed( $pi2 );
	Reconciler::run();
	ok( 'processing' === $o->status, 'old unpaid order settled' );
	ok( 'pending' === $fresh->status, 'fresh order left alone' );
	T::$stripe->add_refund( $pi, 500 );
	Reconciler::run();
	ok( 1 === count( $o->refunds ), 'refund synced by reconciler when webhook missing' );
} );

test( 'scheduling & uninstall', function () {
	Reconciler::schedule();
	ok( false !== wp_next_scheduled( Reconciler::HOOK ) && false !== wp_next_scheduled( Reconciler::HOOK_WEBHOOK ), 'cron scheduled' );
	$s = Reconciler::schedules( array() );
	ok( 900 === $s[ Reconciler::SCHEDULE ]['interval'], '15 min interval' );
	Plugin::deactivate();
	ok( false === wp_next_scheduled( Reconciler::HOOK ), 'cron cleared on deactivate' );
	define( 'WP_UNINSTALL_PLUGIN', true );
	T::$options['bspp_webhook_live'] = array( 'secret' => 'whsec_x' );
	include dirname( __DIR__ ) . '/uninstall.php';
	ok( ! isset( T::$options['bspp_webhook_live'] ) && ! isset( T::$options['woocommerce_bombora_stripe_paypal_settings'] ), 'options removed' );
} );

test( 'admin status renders without leaking secrets', function () {
	provision();
	ob_start();
	Plugin::render_status();
	$html = ob_get_clean();
	ok( false !== strpos( $html, 'LIVE' ), 'mode shown' );
	ok( false === strpos( $html, 'whsec_' ) && false === strpos( $html, 'sk_live' ), 'no secrets in output' );
	ok( false !== strpos( $html, 'set up automatically' ), 'webhook ok shown' );
} );

test( 'ATTACK redirect host allow-list', function () {
	ok( Gateway::is_payment_redirect( 'https://pm-redirects.stripe.com/authorize/x' ), 'stripe ok' );
	ok( Gateway::is_payment_redirect( 'https://www.paypal.com/checkoutnow?token=1' ), 'paypal ok' );
	ok( ! Gateway::is_payment_redirect( 'http://pm-redirects.stripe.com/x' ), 'http refused' );
	ok( ! Gateway::is_payment_redirect( 'https://evilstripe.com/x' ), 'lookalike refused' );
	ok( ! Gateway::is_payment_redirect( 'https://stripe.com.evil.io/x' ), 'suffix trick refused' );
	ok( ! Gateway::is_payment_redirect( 'https://user@stripe.com/x' ), 'userinfo refused' );
	ok( ! Gateway::is_payment_redirect( 'javascript:alert(1)' ), 'javascript refused' );
	T::$stripe->redirect_override = 'https://evil.example/phish';
	$o = new WC_Order( 10 );
	[ $r ] = pay( $o );
	ok( 'failure' === $r['result'], 'non-Stripe redirect from API never sent to customer' );
} );

test( 'orphan PayPal payment after switching payment method is flagged', function () {
	$s = provision();
	$o = new WC_Order( 20 );
	[ , $pi ] = pay( $o );
	$o->payment_method = 'comgate-all-cards';
	$o->status         = 'processing';
	T::$stripe->succeed( $pi );
	hook( 'payment_intent.succeeded', array( 'id' => $pi ), $s );
	hook( 'payment_intent.succeeded', array( 'id' => $pi ), $s );
	ok( 1 === count( array_filter( $o->notes, static fn( $n ) => false !== strpos( $n, 'another payment method' ) ) ), 'flagged once' );
	ok( 'processing' === $o->status, 'status untouched' );
} );

test( 'Connect key refused by Stripe → blocked, own key fixes it', function () {
	T::$stripe->connect_key = 'sk_live_LIVEKEY123456'; // Key from the "Connect with Stripe" app.
	$s = provision();
	$o = new WC_Order( 25 );
	[ $r ] = pay( $o );
	ok( 'failure' === $r['result'], 'payment refused' );
	ok( Stripe_Client::connect_blocked(), 'blocked flag set' );
	ok( ! gw()->is_available(), 'PayPal hidden at checkout while blocked' );
	ob_start(); Plugin::render_status(); $html = ob_get_clean();
	ok( false !== strpos( $html, 'Connect with Stripe' ), 'status explains the cause' );
	$old_ep = Webhook_Provisioner::state( 'live' )['id'];

	$GLOBALS['bspp_test_post'] = array( 'own_key_live' => 'rk_live_OWNACCOUNTKEY99' );
	gw()->process_admin_options();
	ok( 'own' === Stripe_Client::key_source() && 'rk_live_OWNACCOUNTKEY99' === Stripe_Client::get_secret_key(), 'own key wins' );
	ok( ! Stripe_Client::connect_blocked() && gw()->is_available(), 'unblocked' );
	$st = Webhook_Provisioner::state( 'live' );
	ok( $st['id'] !== $old_ep && ! isset( T::$stripe->endpoints[ $old_ep ] ), 'webhook re-created with own key, old one removed' );
	$o2 = new WC_Order( 25 );
	[ $r2, $pi2 ] = pay( $o2 );
	ok( 'success' === $r2['result'], 'payment starts with own key' );
	ok( 'Bearer rk_live_OWNACCOUNTKEY99' === T::$stripe->last( 'payment_intents' )['headers']['Authorization'], 'own key used' );
	T::$stripe->succeed( $pi2 );
	back( $o2, null, $pi2 );
	ok( 'processing' === $o2->status, 'paid' );
	unset( $GLOBALS['bspp_test_post'] );
} );

test( 'own key field: validation and no secret in HTML', function () {
	$g = gw();
	T::$options['woocommerce_bombora_stripe_paypal_settings']['own_key_live'] = 'rk_live_SAVEDKEY12345678';
	$g = gw();
	ok( 'rk_live_SAVEDKEY12345678' === $g->validate_bspp_secret_field( 'own_key_live', '' ), 'empty keeps saved key' );
	ok( '' === $g->validate_bspp_secret_field( 'own_key_live', '-' ), 'dash removes key' );
	ok( 'rk_live_SAVEDKEY12345678' === $g->validate_bspp_secret_field( 'own_key_live', 'pk_live_PUBLIC123' ) && WC_Admin_Settings::$errors, 'publishable key refused' );
	ok( 'rk_live_SAVEDKEY12345678' === $g->validate_bspp_secret_field( 'own_key_live', 'sk_test_TESTKEY1234' ), 'test key in live field refused' );
	ok( 'rk_live_SAVEDKEY12345678' === $g->validate_bspp_secret_field( 'own_key_live', '"><script>x</script>' ), 'garbage refused' );
	ok( 'sk_test_NEWTEST12345' === $g->validate_bspp_secret_field( 'own_key_test', ' sk_test_NEWTEST12345 ' ), 'test key accepted' );
	$html = $g->generate_bspp_secret_html( 'own_key_live', array( 'title' => 'Key', 'description' => 'd' ) );
	ok( false === strpos( $html, 'rk_live_SAVEDKEY12345678' ), 'full key never printed' );
	ok( false !== strpos( $html, 'type="password"' ) && false !== strpos( $html, 'value=""' ), 'empty password input' );
	T::$options['woocommerce_bombora_stripe_paypal_settings']['own_key_live'] = 'garbage';
	ok( 'stripe_plugin' === Stripe_Client::key_source(), 'invalid stored key ignored' );
} );

test( 'standalone: no Stripe plugin, own key + own mode', function () {
	Plugin::$stripe_present = false;
	T::$options['woocommerce_stripe_settings'] = array( 'testmode' => 'yes', 'secret_key' => 'sk_live_LEFTOVER1234', 'test_secret_key' => 'sk_test_LEFTOVER1234' );
	ok( 'live' === Stripe_Client::current_mode() && 'module' === Stripe_Client::mode_source(), 'auto = live without Stripe plugin' );
	ok( '' === Stripe_Client::get_secret_key() && ! gw()->is_available(), 'leftover Stripe plugin keys ignored, gateway hidden' );
	T::$options['woocommerce_bombora_stripe_paypal_settings']['own_key_live'] = 'rk_live_STANDALONE1234';
	ok( gw()->is_available(), 'available with own key only' );
	$o = new WC_Order( 12 );
	[ $r, $pi ] = pay( $o );
	ok( 'success' === $r['result'] && 'Bearer rk_live_STANDALONE1234' === T::$stripe->last( 'payment_intents' )['headers']['Authorization'], 'pays with own key' );
	T::$options['woocommerce_bombora_stripe_paypal_settings']['mode']         = 'test';
	T::$options['woocommerce_bombora_stripe_paypal_settings']['own_key_test'] = 'rk_test_STANDALONE1234';
	ok( 'test' === Stripe_Client::current_mode() && 'rk_test_STANDALONE1234' === Stripe_Client::get_secret_key(), 'own test mode' );
	$o2 = new WC_Order( 12 );
	[ , $pi2 ] = pay( $o2 );
	ok( 'test' === $o2->get_meta( Intent_Handler::META_MODE ) && false === T::$stripe->pis[ $pi2 ]['livemode'], 'test intent' );
	T::$stripe->succeed( $pi );
	back( $o, null, $pi );
	ok( 'processing' === $o->status, 'live order created before switch still settles with live key' );
	ob_start(); Plugin::render_status(); $html = ob_get_clean();
	ok( false !== strpos( $html, 'not required' ) && false !== strpos( $html, 'set in this module' ), 'status shows standalone' );
} );

test( 'mode switch re-provisions webhook for new mode', function () {
	T::$options['woocommerce_bombora_stripe_paypal_settings']['own_key_test'] = 'rk_test_OWNTEST12345';
	$GLOBALS['bspp_test_post'] = array( 'mode' => 'test' );
	gw()->process_admin_options();
	ok( Webhook_Provisioner::is_ok( 'test' ), 'test endpoint created after switching to test' );
	unset( $GLOBALS['bspp_test_post'] );
} );

test( 'statement descriptor per shop', function () {
	ok( 'ALLESGEORGISCHE.DE' === Gateway::statement_descriptor( '' ), 'default = domain' );
	ok( 'UITGEORGIE' === Gateway::statement_descriptor( 'UitGeorgie' ), 'custom name' );
	ok( 'GEORGIAN SPIRIT IN EUR' === Gateway::statement_descriptor( 'Georgian Spirit in Europe' ), 'truncated to 22' );
	ok( 'BOMBORA GROUP S.R.O.' === Gateway::statement_descriptor( 'Bombora group s.r.o.' ), 'company name' );
	ok( 'ALLESGEORGISCHE.DE' === Gateway::statement_descriptor( "<b>*'\"" ), 'invalid → domain' );
	ok( 'ALLESGEORGISCHE.DE' === Gateway::statement_descriptor( '1234' ), 'too short / no letter → domain' );
	ok( 'CAFE' !== Gateway::statement_descriptor( 'Café' ) && 'ALLESGEORGISCHE.DE' === Gateway::statement_descriptor( 'Café' ), '4 chars → domain' );
	T::$options['woocommerce_bombora_stripe_paypal_settings']['statement_descriptor'] = 'AllesGeorgische';
	$o = new WC_Order( 10 );
	[ , $pi ] = pay( $o );
	ok( 'ALLESGEORGISCHE' === T::$stripe->pis[ $pi ]['_req']['statement_descriptor'], 'sent with PaymentIntent' );
	ok( '' === gw()->validate_statement_descriptor_field( 'statement_descriptor', '**' ) && WC_Admin_Settings::$errors, 'invalid input refused with message' );
	ok( 'UITGEORGIE' === gw()->validate_statement_descriptor_field( 'statement_descriptor', 'UitGeorgie' ), 'valid input saved' );
} );

test( 'checkout logo with fixed height, https only, escaped', function () {
	$g = gw();
	ok( false !== strpos( $g->get_icon(), 'plugins/bombora-stripe-paypal/assets/paypal-logo.svg' ) && false !== strpos( $g->get_icon(), 'height="35"' ), 'bundled logo by default, 35 px' );
	ok( is_file( dirname( __DIR__ ) . '/assets/paypal-logo.svg' ), 'logo file shipped' );
	ok( 0 === preg_match( '/<script|on[a-z]+=|javascript:|foreignObject/i', (string) file_get_contents( dirname( __DIR__ ) . '/assets/paypal-logo.svg' ) ), 'logo SVG has no active content' );
	T::$options['woocommerce_bombora_stripe_paypal_settings']['icon_url'] = '-';
	ok( '' === gw()->get_icon(), 'dash turns the logo off' );
	T::$options['woocommerce_bombora_stripe_paypal_settings']['icon_url'] = 'https://www.allesgeorgische.de/wp-content/uploads/2026/11/paypal-logo.svg';
	$html = gw()->get_icon();
	ok( false !== strpos( $html, 'height="35"' ) && false !== strpos( $html, 'height:35px' ), 'default 35 px like the other PayPal logo' );
	T::$options['woocommerce_bombora_stripe_paypal_settings']['icon_height'] = '500';
	ok( false !== strpos( gw()->get_icon(), 'height="80"' ), 'height capped' );
	T::$options['woocommerce_bombora_stripe_paypal_settings']['icon_url'] = 'http://insecure.example/x.svg';
	ok( '' === gw()->get_icon(), 'http refused' );
	T::$options['woocommerce_bombora_stripe_paypal_settings']['icon_url'] = 'https://x.example/a.svg" onerror="alert(1)';
	ok( false === strpos( gw()->get_icon(), 'onerror="alert' ), 'attribute injection escaped' );
} );

// =================================================================================================
$f = $GLOBALS['fail'];
echo "\nPassed assertions: {$GLOBALS['pass']}\n";
if ( $f ) {
	echo 'FAILED (' . count( $f ) . "):\n - " . implode( "\n - ", $f ) . "\n";
	exit( 1 );
}
echo "All tests passed.\n";
