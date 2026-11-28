<?php
/**
 * Test harness: minimal in-memory WordPress + WooCommerce doubles and a stateful fake Stripe API.
 * Run: php tests/run.php
 */

// phpcs:ignoreFile

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );
set_error_handler(
	static function ( $no, $str, $file, $line ) {
		throw new ErrorException( $str, 0, $no, $file, $line );
	}
);

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

final class T {
	public static array $options    = array();
	public static array $transients = array();
	public static array $actions    = array();
	public static array $filters    = array();
	public static array $cron       = array();
	public static array $notices    = array();
	public static array $orders     = array();
	public static int $next_id      = 100;
	public static string $locale    = 'de_DE';
	public static string $currency  = 'EUR';
	public static ?FakeStripe $stripe = null;
	public static bool $cart_emptied = false;

	public static function reset(): void {
		self::$options    = array(
			'woocommerce_stripe_settings' => array(
				'testmode'        => 'no',
				'secret_key'      => 'sk_live_LIVEKEY123456',
				'test_secret_key' => 'sk_test_TESTKEY123456',
			),
			'woocommerce_bombora_stripe_paypal_settings' => array( 'enabled' => 'yes', 'title' => 'PayPal', 'description' => 'x', 'debug' => 'no' ),
		);
		self::$transients  = array();
		self::$cron        = array();
		self::$notices     = array();
		self::$orders      = array();
		self::$next_id     = 100;
		self::$locale      = 'de_DE';
		self::$currency    = 'EUR';
		self::$stripe      = new FakeStripe();
		self::$cart_emptied = false;
	}
}

class RedirectException extends Exception {
	public string $url;
	public function __construct( string $url ) {
		parent::__construct( 'redirect' );
		$this->url = $url;
	}
}

class WP_Error {
	private string $code;
	private string $message;
	private $data;
	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = (string) $code;
		$this->message = (string) $message;
		$this->data    = $data;
	}
	public function get_error_message() { return $this->message; }
	public function get_error_code() { return $this->code; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $t ) { return $t instanceof WP_Error; }

// ---- hooks / options ------------------------------------------------------------------------
function add_action( $h, $cb, $p = 10, $a = 1 ) { T::$actions[ $h ][] = $cb; return true; }
function add_filter( $h, $cb, $p = 10, $a = 1 ) { T::$filters[ $h ][] = $cb; return true; }
function do_action( $h, ...$args ) { foreach ( T::$actions[ $h ] ?? array() as $cb ) { $cb( ...$args ); } }
function apply_filters( $h, $v, ...$args ) { foreach ( T::$filters[ $h ] ?? array() as $cb ) { $v = $cb( $v, ...$args ); } return $v; }
function did_action( $h ) { return 1; }
function get_option( $k, $d = false ) { return array_key_exists( $k, T::$options ) ? T::$options[ $k ] : $d; }
function update_option( $k, $v, $a = null ) { T::$options[ $k ] = $v; return true; }
function add_option( $k, $v = '', $dep = '', $a = true ) { if ( array_key_exists( $k, T::$options ) ) { return false; } T::$options[ $k ] = $v; return true; }
function delete_option( $k ) { unset( T::$options[ $k ] ); return true; }
function wp_cache_delete( $k, $g = '' ) { return true; }
function get_transient( $k ) { return T::$transients[ $k ] ?? false; }
function set_transient( $k, $v, $e = 0 ) { T::$transients[ $k ] = $v; return true; }
function delete_transient( $k ) { unset( T::$transients[ $k ] ); return true; }
function wp_next_scheduled( $h, $a = array() ) { return T::$cron[ $h . serialize( $a ) ] ?? false; }
function wp_schedule_event( $t, $r, $h, $a = array() ) { T::$cron[ $h . serialize( $a ) ] = $t; return true; }
function wp_schedule_single_event( $t, $h, $a = array() ) { T::$cron[ $h . serialize( $a ) ] = $t; return true; }
function wp_clear_scheduled_hook( $h, $a = array() ) { foreach ( array_keys( T::$cron ) as $k ) { if ( 0 === strpos( $k, $h ) ) { unset( T::$cron[ $k ] ); } } return 1; }

// ---- misc WP ---------------------------------------------------------------------------------
function wp_salt( $s = 'auth' ) { return 'unit-test-salt-' . $s; }
function home_url( $p = '' ) { return 'https://www.allesgeorgische.de' . $p; }
function admin_url( $p = '' ) { return 'https://www.allesgeorgische.de/wp-admin/' . $p; }
function get_locale() { return T::$locale; }
function get_bloginfo( $k = '' ) { return 'AllesGeorgische.de'; }
function __( $t, $d = '' ) { return $t; }
function esc_html__( $t, $d = '' ) { return htmlspecialchars( $t ); }
function esc_html( $t ) { return htmlspecialchars( (string) $t ); }
function esc_url( $t ) { $t = preg_replace( '|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\x80-\xff]|i', '', (string) $t ); return str_replace( array( '&', "'" ), array( '&#038;', '&#039;' ), $t ); } // Mirrors the WP core character filter.
function esc_attr( $t ) { return htmlspecialchars( (string) $t ); }
function wp_kses_post( $t ) { return $t; }
function wpautop( $t ) { return '<p>' . $t . '</p>'; }
function sanitize_text_field( $s ) { $s = strip_tags( (string) $s ); return trim( preg_replace( '/[\r\n\t ]+/', ' ', $s ) ); }
function remove_accents( $s ) { return strtr( (string) $s, array( 'é' => 'e', 'ü' => 'u', 'ö' => 'o', 'ä' => 'a', 'č' => 'c', 'ř' => 'r', 'ž' => 'z', 'í' => 'i' ) ); }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function absint( $v ) { return abs( (int) $v ); }
function wp_unslash( $v ) { return $v; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function wp_specialchars_decode( $s, $q = 0 ) { return htmlspecialchars_decode( $s ); }
function wp_safe_redirect( $u ) { throw new RedirectException( (string) $u ); }
function nocache_headers() {}
function status_header( $c ) {}
function add_query_arg( $args, $url ) { return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args ); }
function wp_date( $f, $t = null ) { return gmdate( $f, (int) $t ); }
function current_user_can( $c ) { return true; }
function wp_nonce_url( $u, $a = -1 ) { return $u . '&_wpnonce=test'; }
function wc_clean( $v ) { return sanitize_text_field( $v ); }
function wc_add_notice( $m, $t = 'success' ) { T::$notices[] = array( $t, $m ); }
function wc_get_cart_url() { return 'https://www.allesgeorgische.de/warenkorb/'; }
function wc_get_checkout_url() { return 'https://www.allesgeorgische.de/bestellvorgang/'; }
function wc_format_decimal( $n, $dp = false ) { return false === $dp ? (string) $n : number_format( (float) $n, (int) $dp, '.', '' ); }
function wc_get_price_decimals() { return 2; }
function get_woocommerce_currency() { return T::$currency; }
function wc_get_logger() { return new class() { public array $lines = array(); public function log( $l, $m, $c = array() ) { $this->lines[] = "$l: $m"; } }; }

class WC_Cart_Double { public function empty_cart() { T::$cart_emptied = true; } }
class WooCommerce_Double {
	public $cart;
	public function __construct() { $this->cart = new WC_Cart_Double(); }
	public function api_request_url( $r ) { return 'https://www.allesgeorgische.de/wc-api/' . $r . '/'; }
}
function WC() { static $wc; return $wc ??= new WooCommerce_Double(); }

// ---- HTTP → fake Stripe -----------------------------------------------------------------------
function wp_remote_request( $url, $args ) { return T::$stripe->handle( $url, $args ); }
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

// ---- WooCommerce doubles ---------------------------------------------------------------------
class WC_DateTime_Double { public function __construct( public int $ts ) {} public function getTimestamp() { return $this->ts; } }

abstract class WC_Abstract_Order {
	public array $meta = array();
	public function get_meta( $k, $single = true ) { return $this->meta[ $k ] ?? ''; }
	public function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
	public function save() { return $this->get_id(); }
	abstract public function get_id();
}

class WC_Order extends WC_Abstract_Order {
	public int $id;
	public string $status = 'pending';
	public float $total;
	public string $currency;
	public string $key;
	public string $payment_method = 'bombora_stripe_paypal';
	public string $transaction_id = '';
	public array $notes = array();
	public array $refunds = array();
	public int $created;
	public bool $paid_flag = false;
	public array $addr = array( 'first_name' => 'Max', 'last_name' => 'Mustermann', 'address_1' => 'Hauptstr. 1', 'address_2' => '', 'city' => 'Berlin', 'postcode' => '10115', 'state' => '', 'country' => 'DE' );

	public function __construct( float $total, string $currency = 'EUR' ) {
		$this->id       = T::$next_id++;
		$this->total    = $total;
		$this->currency = $currency;
		$this->key      = 'wc_order_' . bin2hex( random_bytes( 6 ) );
		$this->created  = time() - 3600;
		T::$orders[ $this->id ] = $this;
	}
	public function get_id() { return $this->id; }
	public function get_order_key() { return $this->key; }
	public function get_order_number() { return (string) $this->id; }
	public function get_total() { return $this->total; }
	public function get_currency() { return $this->currency; }
	public function get_payment_method() { return $this->payment_method; }
	public function get_status() { return $this->status; }
	public function has_status( $s ) { return in_array( $this->status, (array) $s, true ); }
	public function is_paid() { return in_array( $this->status, array( 'processing', 'completed', 'refunded' ), true ) || $this->paid_flag; }
	public function needs_payment() { return in_array( $this->status, array( 'pending', 'failed' ), true ); }
	public function get_checkout_payment_url() { return 'https://www.allesgeorgische.de/pay/' . $this->id; }
	public function add_order_note( $n ) { $this->notes[] = $n; return 1; }
	public function update_status( $s, $note = '' ) { $this->status = $s; if ( $note ) { $this->notes[] = $note; } return true; }
	public function payment_complete( $tx = '' ) {
		if ( ! in_array( $this->status, array( 'pending', 'on-hold', 'failed', 'cancelled' ), true ) ) { return false; }
		$this->transaction_id = (string) $tx;
		$this->status         = 'processing';
		$this->paid_flag      = true;
		return true;
	}
	public function set_transaction_id( $t ) { $this->transaction_id = (string) $t; }
	public function get_transaction_id() { return $this->transaction_id; }
	public function get_refunds() { return array_values( $this->refunds ); }
	public function get_total_refunded() { return array_sum( array_map( static fn( $r ) => $r->amount, $this->refunds ) ); }
	public function get_remaining_refund_amount() { return round( $this->total - $this->get_total_refunded(), 2 ); }
	public function get_date_created() { return new WC_DateTime_Double( $this->created ); }
	public function has_shipping_address() { return true; }
	public function get_billing_email() { return 'kunde@example.com'; }
	public function __call( $m, $a ) {
		if ( preg_match( '/^get_(billing|shipping)_(.+)$/', $m, $x ) ) { return $this->addr[ $x[2] ] ?? ''; }
		throw new BadMethodCallException( $m );
	}
}

class WC_Order_Refund extends WC_Abstract_Order {
	public function __construct( public int $id, public int $parent, public float $amount, public string $reason ) {}
	public function get_id() { return $this->id; }
	public function delete( $force = false ) {
		unset( T::$orders[ $this->parent ]->refunds[ $this->id ], T::$orders[ $this->id ] );
		$p = T::$orders[ $this->parent ];
		if ( 'refunded' === $p->status && $p->get_total_refunded() < $p->total ) { $p->status = 'processing'; }
		return true;
	}
}

function wc_get_order( $id ) { return T::$orders[ (int) $id ] ?? false; }
function wc_get_orders( $q ) {
	$out = array();
	foreach ( T::$orders as $o ) {
		if ( ! $o instanceof WC_Order || $o->payment_method !== $q['payment_method'] || ! in_array( $o->status, $q['status'], true ) ) { continue; }
		$out[] = $o;
	}
	return $out;
}
function wc_create_refund( $a ) {
	$o = T::$orders[ $a['order_id'] ];
	if ( (float) $a['amount'] > $o->get_remaining_refund_amount() + 0.0001 ) { return new WP_Error( 'x', 'Invalid refund amount' ); }
	$r = new WC_Order_Refund( T::$next_id++, $o->id, (float) $a['amount'], (string) $a['reason'] );
	T::$orders[ $r->id ] = $r;
	$o->refunds[ $r->id ] = $r;
	if ( ! empty( $a['refund_payment'] ) ) { throw new LogicException( 'refund_payment must be false for mirrored refunds' ); }
	if ( $o->get_remaining_refund_amount() <= 0 ) { $o->status = 'refunded'; }
	return $r;
}

class WC_Admin_Settings { public static array $errors = array(); public static function add_error( $m ) { self::$errors[] = $m; } }

class WC_Payment_Gateway {
	public $id = '';
	public $enabled = 'no';
	public $title = '';
	public $description = '';
	public $method_title = '';
	public $method_description = '';
	public $has_fields = false;
	public $supports = array();
	public $form_fields = array();
	public $settings = array();
	public function init_settings() {
		$this->settings = (array) get_option( 'woocommerce_' . $this->id . '_settings', array() );
		$this->enabled  = $this->settings['enabled'] ?? 'no';
	}
	public function get_option( $k, $d = null ) { return $this->settings[ $k ] ?? ( $this->form_fields[ $k ]['default'] ?? $d ); }
	public function is_available() { return 'yes' === $this->enabled; }
	public function get_return_url( $o = null ) { return 'https://www.allesgeorgische.de/bestellvorgang/order-received/' . ( $o ? $o->get_id() : '' ); }
	public function process_admin_options() {
		$post = $GLOBALS['bspp_test_post'] ?? array();
		$settings = (array) get_option( 'woocommerce_' . $this->id . '_settings', array() );
		foreach ( $post as $k => $v ) {
			$type = $this->form_fields[ $k ]['type'] ?? 'text';
			$m    = 'validate_' . $type . '_field';
			$settings[ $k ] = method_exists( $this, $m ) ? $this->$m( $k, $v ) : $v;
		}
		update_option( 'woocommerce_' . $this->id . '_settings', $settings );
		return true;
	}
	public function get_method_title() { return $this->method_title; }
	public function get_method_description() { return $this->method_description; }
	public function generate_settings_html( $f = array(), $e = true ) {}
	public function get_field_key( $k ) { return 'woocommerce_' . $this->id . '_' . $k; }
}

// ---- fake Stripe -------------------------------------------------------------------------------
final class FakeStripe {
	public array $pis       = array();
	public array $refunds   = array();
	public array $endpoints = array();
	public array $disputes  = array();
	public array $idem      = array();
	public array $log       = array();
	public string $paypal_cap = 'active';
	public bool $fail_next  = false;
	public ?string $redirect_override = null;
	public ?string $connect_key = null;
	private int $seq        = 0;

	public function id( string $p ): string { return $p . '_' . str_pad( (string) ++$this->seq, 12, 'A', STR_PAD_LEFT ); }

	public function handle( string $url, array $args ) {
		$method = $args['method'];
		$auth   = $args['headers']['Authorization'] ?? '';
		$path   = substr( parse_url( $url, PHP_URL_PATH ), strlen( '/v1/' ) );
		$query  = array();
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
		$body = array();
		parse_str( (string) ( $args['body'] ?? '' ), $body );
		$live = str_starts_with( substr( $auth, 7 ), 'sk_live_' ) || str_starts_with( substr( $auth, 7 ), 'rk_live_' );
		$this->log[] = array( 'method' => $method, 'path' => $path, 'body' => $body, 'query' => $query, 'headers' => $args['headers'], 'live' => $live );

		if ( 0 !== strpos( $url, 'https://api.stripe.com/v1/' ) ) { throw new LogicException( 'Request to non-Stripe host: ' . $url ); }
		if ( $this->fail_next ) { $this->fail_next = false; return $this->res( 500, array( 'error' => array( 'message' => 'boom' ) ) ); }

		if ( null !== $this->connect_key && 'Bearer ' . $this->connect_key === $auth && 'POST' === $method && 'payment_intents' === $path ) {
			return $this->res( 400, array( 'error' => array( 'message' => 'The Paypal payment method does not support Connect charges created on behalf of connected accounts, including Direct Charges and charges created with on_behalf_of.' ) ) );
		}
		$idem = $args['headers']['Idempotency-Key'] ?? null;
		if ( $idem && isset( $this->idem[ $idem ] ) ) { return $this->idem[ $idem ]; }
		$r = $this->route( $method, $path, $body + $query, $live );
		if ( $idem ) { $this->idem[ $idem ] = $r; }
		return $r;
	}

	private function res( int $code, array $body ) { return array( 'code' => $code, 'body' => json_encode( $body ) ); }
	private function nf() { return $this->res( 404, array( 'error' => array( 'message' => 'No such object' ) ) ); }

	private function route( string $m, string $p, array $b, bool $live ) {
		$parts = explode( '/', $p );
		switch ( true ) {
			case 'POST' === $m && 'payment_intents' === $p:
				$id = $this->id( 'pi' );
				$this->pis[ $id ] = array(
					'id' => $id, 'object' => 'payment_intent', 'amount' => (int) $b['amount'], 'amount_received' => 0, 'currency' => $b['currency'],
					'status' => 'requires_action', 'livemode' => $live, 'metadata' => $b['metadata'] ?? array(), 'latest_charge' => null,
					'next_action' => array( 'type' => 'redirect_to_url', 'redirect_to_url' => array( 'url' => $this->redirect_override ?? 'https://pm-redirects.stripe.com/authorize/' . $id ) ),
					'_req' => $b,
				);
				return $this->res( 200, $this->pis[ $id ] );
			case 'GET' === $m && 'payment_intents' === $parts[0] && 2 === count( $parts ):
				$pi = $this->pis[ $parts[1] ] ?? null;
				return ( $pi && $pi['livemode'] === $live ) ? $this->res( 200, $pi ) : $this->nf();
			case 'POST' === $m && 'payment_intents' === $parts[0] && 'cancel' === ( $parts[2] ?? '' ):
				if ( ! isset( $this->pis[ $parts[1] ] ) ) { return $this->nf(); }
				if ( 'succeeded' === $this->pis[ $parts[1] ]['status'] ) { return $this->res( 400, array( 'error' => array( 'message' => 'cannot cancel' ) ) ); }
				$this->pis[ $parts[1] ]['status'] = 'canceled';
				return $this->res( 200, $this->pis[ $parts[1] ] );
			case 'POST' === $m && 'refunds' === $p:
				$pi = $this->pis[ $b['payment_intent'] ] ?? null;
				if ( ! $pi ) { return $this->nf(); }
				return $this->res( 200, $this->add_refund( $pi['id'], (int) ( $b['amount'] ?? $pi['amount_received'] ), $b['metadata'] ?? array() ) );
			case 'GET' === $m && 'refunds' === $p:
				$list = array_values( array_filter( $this->refunds, static fn( $r ) => $r['payment_intent'] === ( $b['payment_intent'] ?? '' ) ) );
				return $this->res( 200, array( 'object' => 'list', 'data' => array_reverse( $list ) ) );
			case 'GET' === $m && 'account' === $p:
				return $this->res( 200, array( 'id' => 'acct_1', 'capabilities' => array( 'paypal_payments' => $this->paypal_cap ) ) );
			case 'GET' === $m && 'webhook_endpoints' === $p:
				return $this->res( 200, array( 'data' => array_values( array_filter( $this->endpoints, static fn( $e ) => $e['livemode'] === $live ) ) ) );
			case 'POST' === $m && 'webhook_endpoints' === $p:
				$id = $this->id( 'we' );
				$ev = $b['enabled_events'];
				sort( $ev );
				$this->endpoints[ $id ] = array( 'id' => $id, 'url' => $b['url'], 'enabled_events' => $ev, 'status' => 'enabled', 'metadata' => $b['metadata'] ?? array(), 'livemode' => $live, 'api_version' => $b['api_version'] ?? null );
				return $this->res( 200, $this->endpoints[ $id ] + array( 'secret' => 'whsec_' . bin2hex( random_bytes( 8 ) ) ) );
			case 'webhook_endpoints' === $parts[0] && 2 === count( $parts ):
				$e = $this->endpoints[ $parts[1] ] ?? null;
				if ( ! $e || $e['livemode'] !== $live ) { return $this->nf(); }
				if ( 'GET' === $m ) { return $this->res( 200, $e ); }
				if ( 'DELETE' === $m ) { unset( $this->endpoints[ $parts[1] ] ); return $this->res( 200, array( 'id' => $e['id'], 'deleted' => true ) ); }
				if ( 'POST' === $m ) { $ev = $b['enabled_events']; sort( $ev ); $this->endpoints[ $parts[1] ]['enabled_events'] = $ev; $this->endpoints[ $parts[1] ]['status'] = 'enabled'; return $this->res( 200, $this->endpoints[ $parts[1] ] ); }
				break;
			case 'GET' === $m && 'disputes' === $parts[0]:
				return isset( $this->disputes[ $parts[1] ] ) ? $this->res( 200, $this->disputes[ $parts[1] ] ) : $this->nf();
		}
		return $this->res( 400, array( 'error' => array( 'message' => "Unhandled $m $p" ) ) );
	}

	public function add_refund( string $pi_id, int $amount, array $meta = array(), string $status = 'succeeded' ): array {
		$id = $this->id( 're' );
		$this->refunds[ $id ] = array( 'id' => $id, 'object' => 'refund', 'amount' => $amount, 'currency' => $this->pis[ $pi_id ]['currency'], 'payment_intent' => $pi_id, 'status' => $status, 'metadata' => $meta );
		return $this->refunds[ $id ];
	}

	/** Customer finishes PayPal successfully. */
	public function succeed( string $pi_id, ?int $amount = null ): void {
		$this->pis[ $pi_id ]['status']          = 'succeeded';
		$this->pis[ $pi_id ]['amount_received'] = $amount ?? $this->pis[ $pi_id ]['amount'];
		$this->pis[ $pi_id ]['latest_charge']   = 'py_' . substr( $pi_id, 3 );
		$this->pis[ $pi_id ]['next_action']     = null;
	}

	public function decline( string $pi_id ): void {
		$this->pis[ $pi_id ]['status']             = 'requires_payment_method';
		$this->pis[ $pi_id ]['last_payment_error'] = array( 'message' => 'The customer cancelled the PayPal payment.' );
	}

	public function last( string $path, string $method = 'POST' ): ?array {
		foreach ( array_reverse( $this->log ) as $l ) {
			if ( $l['path'] === $path && $l['method'] === $method ) { return $l; }
		}
		return null;
	}

	public function count( string $method, string $prefix ): int {
		return count( array_filter( $this->log, static fn( $l ) => $l['method'] === $method && 0 === strpos( $l['path'], $prefix ) ) );
	}
}

// ---- load plugin ----------------------------------------------------------------------------
function plugin_dir_path( $f ) { return dirname( $f ) . '/'; }
function plugins_url( $p = '', $f = '' ) { return 'https://www.allesgeorgische.de/wp-content/plugins/bombora-stripe-paypal/' . ltrim( $p, '/' ); }
function plugin_basename( $f ) { return basename( dirname( $f ) ) . '/' . basename( $f ); }
function register_activation_hook( $f, $cb ) {}
function register_deactivation_hook( $f, $cb ) {}
function load_plugin_textdomain( ...$a ) { return true; }
function is_admin() { return false; }

T::reset();
require dirname( __DIR__ ) . '/bombora-stripe-paypal.php';
do_action( 'plugins_loaded' );
