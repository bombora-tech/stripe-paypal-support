<?php
/**
 * WooCommerce payment gateway "PayPal" processed by Stripe (PaymentIntent, redirect flow).
 *
 * @package Bombora\StripePayPal
 */

namespace Bombora\StripePayPal;

defined( 'ABSPATH' ) || exit;

final class Gateway extends \WC_Payment_Gateway {

	/** Presentment currencies Stripe supports for PayPal. */
	public const CURRENCIES = array( 'EUR', 'GBP', 'USD', 'CHF', 'CZK', 'DKK', 'NOK', 'PLN', 'SEK', 'AUD', 'CAD', 'HKD', 'NZD', 'SGD' );

	/** Accepted values of payment_method_options[paypal][preferred_locale]. */
	private const LOCALES = array( 'cs-CZ', 'da-DK', 'de-AT', 'de-DE', 'de-LU', 'el-GR', 'en-GB', 'en-US', 'es-ES', 'fi-FI', 'fr-BE', 'fr-FR', 'fr-LU', 'hu-HU', 'it-IT', 'nl-BE', 'nl-NL', 'pl-PL', 'pt-PT', 'sk-SK', 'sv-SE' );

	public function __construct() {
		$this->id                 = Plugin::GATEWAY_ID;
		$this->method_title       = __( 'PayPal (via Stripe)', 'bombora-stripe-paypal' );
		$this->method_description = __( 'PayPal payments processed by Stripe with your Stripe API key – works with or without the WooCommerce Stripe Gateway plugin. The customer is redirected to PayPal and back. The Stripe webhook is set up automatically.', 'bombora-stripe-paypal' );
		$this->has_fields         = false;
		$this->supports           = array( 'products', 'refunds' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = (string) $this->get_option( 'title' );
		$this->description = (string) $this->get_option( 'description' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_api_' . $this->id, array( $this, 'handle_return' ) );
	}

	/** @return array{0:string,1:string} Default title + description in the shop language. */
	private static function default_texts(): array {
		$lang  = substr( (string) get_locale(), 0, 2 );
		$texts = array(
			'de' => 'Sie werden zu PayPal weitergeleitet, um die Zahlung abzuschließen.',
			'nl' => 'U wordt doorgestuurd naar PayPal om de betaling af te ronden.',
			'cs' => 'Budete přesměrováni na PayPal, kde platbu dokončíte.',
			'sk' => 'Budete presmerovaní na PayPal, kde platbu dokončíte.',
			'fr' => 'Vous serez redirigé vers PayPal pour finaliser le paiement.',
		);
		return array( 'PayPal', $texts[ $lang ] ?? 'You will be redirected to PayPal to complete the payment.' );
	}

	public function init_form_fields(): void {
		list( $title, $desc ) = self::default_texts();
		$this->form_fields    = array(
			'enabled'              => array(
				'title'   => __( 'Enable', 'bombora-stripe-paypal' ),
				'type'    => 'checkbox',
				'label'   => __( 'Offer PayPal (via Stripe) at checkout', 'bombora-stripe-paypal' ),
				'default' => 'no',
			),
			'title'                => array(
				'title'   => __( 'Title', 'bombora-stripe-paypal' ),
				'type'    => 'safe_text',
				'default' => $title,
			),
			'description'          => array(
				'title'   => __( 'Description', 'bombora-stripe-paypal' ),
				'type'    => 'textarea',
				'default' => $desc,
			),
			'icon_url'             => array(
				'title'       => __( 'Logo at checkout', 'bombora-stripe-paypal' ),
				'type'        => 'url',
				'description' => __( 'Empty = PayPal logo included in the module. Enter a URL (https) to use another logo, or - to show no logo.', 'bombora-stripe-paypal' ),
				'default'     => '',
				'placeholder' => 'https://…/paypal-logo.svg',
			),
			'icon_height'          => array(
				'title'             => __( 'Logo height (px)', 'bombora-stripe-paypal' ),
				'type'              => 'number',
				'default'           => '35',
				'custom_attributes' => array(
					'min' => '12',
					'max' => '80',
				),
			),
			'statement_descriptor' => array(
				'title'       => __( 'Name on the customer\'s statement', 'bombora-stripe-paypal' ),
				'type'        => 'text',
				'description' => __( 'Shown as PAYPAL*NAME in PayPal and on the bank/card statement. 5–22 characters: letters, digits, spaces, . and -. Should match your shop name or domain. Empty = the shop domain.', 'bombora-stripe-paypal' ),
				'default'     => '',
				'placeholder' => self::statement_descriptor( '' ),
			),
			'mode'                 => array(
				'title'   => __( 'Mode', 'bombora-stripe-paypal' ),
				'type'    => 'select',
				'options' => array(
					'auto' => __( 'Automatic – same as the WooCommerce Stripe Gateway (live if it is not installed)', 'bombora-stripe-paypal' ),
					'live' => __( 'Live', 'bombora-stripe-paypal' ),
					'test' => __( 'Test', 'bombora-stripe-paypal' ),
				),
				'default' => 'auto',
			),
			'own_key_live'         => array(
				'title'       => __( 'Stripe API key (live)', 'bombora-stripe-paypal' ),
				'type'        => 'bspp_secret',
				'description' => __( 'Restricted key of your Stripe account: Stripe Dashboard → Developers → API keys → Create secret key → Building your own integration → Custom permissions: Payment Intents Write, Payment Methods Write, Charges and Refunds Write, Payment Disputes Read, Webhook Endpoints Write, Accounts Read. The WooCommerce Stripe Gateway plugin is not needed. Leave empty to keep the saved key, enter - to remove it.', 'bombora-stripe-paypal' ),
				'default'     => '',
			),
			'own_key_test'         => array(
				'title'       => __( 'Stripe API key (test)', 'bombora-stripe-paypal' ),
				'type'        => 'bspp_secret',
				'description' => __( 'Optional, for test mode (rk_test_… / sk_test_…).', 'bombora-stripe-paypal' ),
				'default'     => '',
			),
			'debug'                => array(
				'title'   => __( 'Debug log', 'bombora-stripe-paypal' ),
				'type'    => 'checkbox',
				'label'   => __( 'Log details to WooCommerce → Status → Logs (source bombora-stripe-paypal). Errors are always logged.', 'bombora-stripe-paypal' ),
				'default' => 'no',
			),
		);
	}

	public function admin_options(): void {
		echo '<h2>' . esc_html( $this->get_method_title() ) . '</h2>';
		echo wp_kses_post( wpautop( $this->get_method_description() ) );
		Plugin::render_status();
		echo '<table class="form-table">';
		$this->generate_settings_html();
		echo '</table>';
	}

	/**
	 * Secret input: the saved value is never printed into the page.
	 *
	 * @param string              $key
	 * @param array<string,mixed> $data
	 */
	public function generate_bspp_secret_html( $key, $data ): string {
		$field = $this->get_field_key( $key );
		$saved = (string) $this->get_option( $key );
		$hint  = '' !== $saved ? sprintf( '%s…%s', substr( $saved, 0, 8 ), substr( $saved, -4 ) ) : '';
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><label for="<?php echo esc_attr( $field ); ?>"><?php echo esc_html( (string) $data['title'] ); ?></label></th>
			<td class="forminp">
				<input class="input-text regular-input" type="password" autocomplete="new-password" name="<?php echo esc_attr( $field ); ?>" id="<?php echo esc_attr( $field ); ?>" value="" placeholder="<?php echo esc_attr( '' !== $hint ? $hint : 'rk_live_… / sk_live_…' ); ?>" />
				<?php if ( '' !== $hint ) : ?>
					<span style="color:#008a20"><?php echo esc_html__( 'saved', 'bombora-stripe-paypal' ); ?></span>
				<?php endif; ?>
				<p class="description"><?php echo esc_html( (string) ( $data['description'] ?? '' ) ); ?></p>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * @param string $key
	 * @param mixed  $value
	 */
	public function validate_bspp_secret_field( $key, $value ): string {
		$value = trim( sanitize_text_field( (string) $value ) );
		$old   = (string) $this->get_option( $key );
		if ( '' === $value ) {
			return $old;
		}
		if ( '-' === $value ) {
			return '';
		}
		$mode = 'own_key_test' === $key ? 'test' : 'live';
		if ( ! Stripe_Client::valid_key( $value, $mode ) ) {
			if ( class_exists( '\WC_Admin_Settings' ) ) {
				\WC_Admin_Settings::add_error( 'test' === $mode ? __( 'The test key must start with rk_test_ or sk_test_. The previous value was kept.', 'bombora-stripe-paypal' ) : __( 'The live key must start with rk_live_ or sk_live_. The previous value was kept.', 'bombora-stripe-paypal' ) );
			}
			return $old;
		}
		return $value;
	}

	public function process_admin_options() {
		$before = Stripe_Client::current_mode() . '|' . Stripe_Client::get_secret_key();
		$saved  = parent::process_admin_options();
		$this->init_settings();
		$mode = Stripe_Client::current_mode();

		foreach ( array( 'live', 'test' ) as $m ) {
			delete_option( 'bspp_connect_blocked_' . $m );
			delete_transient( 'bspp_cap_' . $m );
		}
		if ( 'yes' === $this->get_option( 'enabled' ) ) {
			// Different key (e.g. own key instead of the Connect key) → create the endpoint again with it.
			Webhook_Provisioner::ensure( $mode, $mode . '|' . Stripe_Client::get_secret_key( $mode ) !== $before );
		}
		return $saved;
	}

	public function is_available() {
		if ( 'yes' !== $this->enabled || ! Stripe_Client::has_keys() ) {
			return false;
		}
		if ( ! in_array( strtoupper( (string) get_woocommerce_currency() ), self::CURRENCIES, true ) ) {
			return false;
		}
		if ( Stripe_Client::connect_blocked() || 'inactive' === Plugin::paypal_capability() ) {
			return false;
		}
		return parent::is_available();
	}

	private static function paypal_locale(): ?string {
		$loc = str_replace( '_', '-', (string) get_locale() );
		if ( in_array( $loc, self::LOCALES, true ) ) {
			return $loc;
		}
		$lang = substr( $loc, 0, 2 );
		foreach ( self::LOCALES as $l ) {
			if ( 0 === strpos( $l, $lang . '-' ) ) {
				return $l;
			}
		}
		return null;
	}

	/** @return array<string,mixed> */
	private static function shipping( \WC_Order $order ): array {
		$type = $order->has_shipping_address() ? 'shipping' : 'billing';
		$get  = static function ( string $field ) use ( $order, $type ): string {
			$m = 'get_' . $type . '_' . $field;
			return (string) $order->$m();
		};
		$name = trim( $get( 'first_name' ) . ' ' . $get( 'last_name' ) );
		if ( '' === $name || '' === $get( 'address_1' ) || '' === $get( 'country' ) ) {
			return array();
		}
		return array(
			'name'    => mb_substr( $name, 0, 200 ),
			'address' => array_filter(
				array(
					'line1'       => $get( 'address_1' ),
					'line2'       => $get( 'address_2' ),
					'city'        => $get( 'city' ),
					'postal_code' => $get( 'postcode' ),
					'state'       => $get( 'state' ),
					'country'     => $get( 'country' ),
				),
				static fn( $v ): bool => '' !== (string) $v
			),
		);
	}

	/**
	 * Statement descriptor (Stripe rules: 5–22 chars, Latin letters/digits/space . -, at least one letter).
	 * Falls back to the shop domain, e.g. UITGEORGIE.NL.
	 */
	public static function statement_descriptor( string $value = '' ): string {
		$clean = static function ( string $v ): string {
			$v = strtoupper( remove_accents( $v ) );
			$v = (string) preg_replace( '/[^A-Z0-9 .\-]/', '', $v );
			$v = trim( (string) preg_replace( '/\s+/', ' ', $v ) );
			return substr( $v, 0, 22 );
		};
		$valid = static function ( string $v ): bool {
			return strlen( $v ) >= 5 && strlen( $v ) <= 22 && 1 === preg_match( '/[A-Z]/', $v );
		};
		$v     = $clean( $value );
		if ( $valid( $v ) ) {
			return $v;
		}
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$v    = $clean( (string) preg_replace( '/^www\./i', '', $host ) );
		return $valid( $v ) ? $v : '';
	}

	/**
	 * Logo with a fixed height, so it matches the other payment methods regardless of theme CSS.
	 *
	 * @return string
	 */
	public function get_icon() {
		$custom = trim( (string) $this->get_option( 'icon_url' ) );
		if ( '-' === $custom ) {
			return (string) apply_filters( 'woocommerce_gateway_icon', '', $this->id ); // Logo turned off.
		}
		// Own logo (https only) or the PayPal logo bundled with the module.
		$url = '' !== $custom ? esc_url( $custom ) : esc_url( plugins_url( 'assets/paypal-logo.svg', BSPP_FILE ) );
		if ( '' === $url || ( '' !== $custom && 0 !== strpos( $url, 'https://' ) ) ) {
			return (string) apply_filters( 'woocommerce_gateway_icon', '', $this->id );
		}
		$h    = max( 12, min( 80, (int) $this->get_option( 'icon_height', '35' ) ) );
		$icon = sprintf(
			'<img src="%1$s" alt="PayPal" class="bspp-paypal-icon" height="%2$d" style="height:%2$dpx;width:auto;max-height:%2$dpx;vertical-align:middle;display:inline-block" loading="lazy" decoding="async" />',
			$url,
			$h
		);
		return (string) apply_filters( 'woocommerce_gateway_icon', $icon, $this->id );
	}

	/**
	 * @param string $key
	 * @param mixed  $value
	 */
	public function validate_statement_descriptor_field( $key, $value ): string {
		$raw = trim( sanitize_text_field( (string) $value ) );
		if ( '' === $raw ) {
			return '';
		}
		$clean = self::statement_descriptor( $raw );
		$host  = self::statement_descriptor( '' );
		if ( $clean === $host && strtoupper( $raw ) !== $host && class_exists( '\WC_Admin_Settings' ) ) {
			\WC_Admin_Settings::add_error( __( 'The statement name must have 5–22 characters (letters, digits, spaces, . and -). The shop domain is used instead.', 'bombora-stripe-paypal' ) );
			return '';
		}
		return $clean;
	}

	/** Only redirect customers to Stripe or PayPal over HTTPS. */
	public static function is_payment_redirect( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['port'] ) ) {
			return false;
		}
		$host = strtolower( (string) $parts['host'] );
		foreach ( array( 'stripe.com', 'paypal.com' ) as $domain ) {
			if ( $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) {
				return true;
			}
		}
		return false;
	}

	private function error_notice(): void {
		wc_add_notice( __( 'The PayPal payment could not be started. Please try again or choose another payment method.', 'bombora-stripe-paypal' ), 'error' );
	}

	/**
	 * Before a new attempt: settle or cancel the previous PaymentIntent, so a customer can never
	 * pay one order twice.
	 *
	 * @return string|null 'paid' when the previous intent already paid the order.
	 */
	private function resolve_previous_intent( \WC_Order $order ): ?string {
		$prev = (string) $order->get_meta( Intent_Handler::META_PI );
		if ( '' === $prev ) {
			return null;
		}
		$mode = (string) $order->get_meta( Intent_Handler::META_MODE );
		$pi   = Intent_Handler::fetch( $prev, '' !== $mode ? $mode : null );
		if ( ! is_array( $pi ) || ! Intent_Handler::belongs_to_order( $pi, $order ) ) {
			return null;
		}
		if ( in_array( $pi['status'] ?? '', array( 'succeeded', 'processing' ), true ) ) {
			Intent_Handler::apply( $order, $pi, 'checkout' );
			return 'paid';
		}
		if ( in_array( $pi['status'] ?? '', array( 'requires_action', 'requires_payment_method', 'requires_confirmation' ), true ) ) {
			// Mark first, so the "canceled" webhook of this intent does not fail the order.
			$order->update_meta_data( '_bspp_superseded_' . $prev, '1' );
			$order->save();
			$c = Stripe_Client::request( 'POST', 'payment_intents/' . $prev . '/cancel', array( 'cancellation_reason' => 'abandoned' ), null, '' !== $mode ? $mode : null );
			if ( is_wp_error( $c ) ) {
				// Could have succeeded in the meantime – look again.
				$again = Intent_Handler::fetch( $prev, '' !== $mode ? $mode : null );
				if ( is_array( $again ) && in_array( $again['status'] ?? '', array( 'succeeded', 'processing' ), true ) ) {
					Intent_Handler::apply( $order, $again, 'checkout' );
					return 'paid';
				}
			}
		}
		return null;
	}

	/**
	 * @param int $order_id
	 * @return array<string,string>
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			$this->error_notice();
			return array( 'result' => 'failure' );
		}

		if ( 'paid' === $this->resolve_previous_intent( $order ) ) {
			Plugin::empty_cart();
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		$currency = strtoupper( $order->get_currency() );
		$amount   = Stripe_Client::to_minor( $order->get_total(), $currency );
		if ( $amount <= 0 || ! in_array( $currency, self::CURRENCIES, true ) ) {
			$this->error_notice();
			return array( 'result' => 'failure' );
		}

		$mode    = Stripe_Client::current_mode();
		$attempt = (int) $order->get_meta( Intent_Handler::META_ATTEMPT ) + 1;
		$order->update_meta_data( Intent_Handler::META_ATTEMPT, (string) $attempt );
		$order->update_meta_data( Intent_Handler::META_MODE, $mode );
		$order->save();

		$return_url = add_query_arg(
			array(
				'order_id' => $order->get_id(),
				'key'      => $order->get_order_key(),
			),
			WC()->api_request_url( $this->id )
		);

		$params     = array(
			'amount'                 => $amount,
			'currency'               => strtolower( $currency ),
			'payment_method_types'   => array( 'paypal' ),
			'payment_method_data'    => array(
				'type'            => 'paypal',
				'billing_details' => array_filter(
					array(
						'email' => $order->get_billing_email(),
						'name'  => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
					),
					static fn( $v ): bool => '' !== (string) $v
				),
			),
			'payment_method_options' => array(
				'paypal' => array( 'reference' => mb_substr( (string) $order->get_order_number(), 0, 127 ) ),
			),
			'confirm'                => 'true',
			'return_url'             => $return_url,
			'description'            => mb_substr( sprintf( '%s – %s', wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ), $order->get_order_number() ), 0, 300 ),
			'metadata'               => array(
				'bspp'          => '1',
				'bspp_order_id' => (string) $order->get_id(),
				'bspp_order_no' => (string) $order->get_order_number(),
				'bspp_token'    => Intent_Handler::order_token( $order ),
				'bspp_site'     => home_url(),
			),
		);
		$descriptor = self::statement_descriptor( (string) $this->get_option( 'statement_descriptor' ) );
		if ( '' !== $descriptor ) {
			$params['statement_descriptor'] = $descriptor; // PayPal shows PAYPAL*<descriptor>.
		}
		$locale = self::paypal_locale();
		if ( null !== $locale ) {
			$params['payment_method_options']['paypal']['preferred_locale'] = $locale;
		}
		$shipping = self::shipping( $order );
		if ( $shipping ) {
			$params['shipping'] = $shipping; // Needed for PayPal seller protection.
		}

		$idem = 'bspp-' . $order->get_id() . '-' . $attempt . '-' . substr( hash( 'sha256', Intent_Handler::order_token( $order ) . '|' . $amount . '|' . $currency . '|' . $mode ), 0, 16 );
		$pi   = Stripe_Client::request( 'POST', 'payment_intents', $params, $idem, $mode );

		if ( is_wp_error( $pi ) || empty( $pi['id'] ) ) {
			if ( is_wp_error( $pi ) ) {
				Stripe_Client::note_error( $pi, $mode );
			}
			$order->add_order_note( 'PayPal via Stripe: payment could not be started – ' . ( is_wp_error( $pi ) ? sanitize_text_field( $pi->get_error_message() ) : 'empty response' ) );
			$this->error_notice();
			return array( 'result' => 'failure' );
		}

		$order->update_meta_data( Intent_Handler::META_PI, (string) $pi['id'] );
		$order->set_transaction_id( (string) $pi['id'] );
		$order->save();
		Stripe_Client::log( 'Order ' . $order->get_id() . ': PaymentIntent ' . $pi['id'] . ' → ' . ( $pi['status'] ?? '' ) );

		$redirect = (string) ( $pi['next_action']['redirect_to_url']['url'] ?? '' );
		if ( 'requires_action' === ( $pi['status'] ?? '' ) && self::is_payment_redirect( $redirect ) ) {
			return array(
				'result'   => 'success',
				'redirect' => $redirect,
			);
		}

		if ( in_array( $pi['status'] ?? '', array( 'succeeded', 'processing' ), true ) ) {
			Intent_Handler::apply( $order, $pi, 'checkout' );
			Plugin::empty_cart();
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		$this->error_notice();
		return array( 'result' => 'failure' );
	}

	/** Return URL after PayPal (exits with a redirect). */
	public function handle_return(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Return from Stripe; authorised by the order key and verified server-side against the Stripe API.
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$param_pi = isset( $_GET['payment_intent'] ) ? sanitize_text_field( wp_unslash( $_GET['payment_intent'] ) ) : '';
		// phpcs:enable

		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof \WC_Order || '' === $key || ! hash_equals( $order->get_order_key(), $key ) || $order->get_payment_method() !== $this->id ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}

		$mode  = (string) $order->get_meta( Intent_Handler::META_MODE );
		$pi_id = (string) $order->get_meta( Intent_Handler::META_PI );
		$pi    = '' !== $pi_id ? Intent_Handler::fetch( $pi_id, '' !== $mode ? $mode : null ) : null;

		// The intent named in the URL may be an older attempt that was paid after all.
		if ( '' !== $param_pi && $param_pi !== $pi_id && Stripe_Client::is_id( $param_pi, 'pi' ) ) {
			$other = Intent_Handler::fetch( $param_pi, '' !== $mode ? $mode : null );
			if ( is_array( $other ) && Intent_Handler::belongs_to_order( $other, $order ) && 'succeeded' === ( $other['status'] ?? '' ) ) {
				$pi = $other;
			}
		}

		if ( ! is_array( $pi ) || ! Intent_Handler::belongs_to_order( $pi, $order ) ) {
			wc_add_notice( __( 'We could not verify the PayPal payment. If money was charged, the order will be updated automatically.', 'bombora-stripe-paypal' ), 'error' );
			wp_safe_redirect( $order->needs_payment() ? $order->get_checkout_payment_url() : $this->get_return_url( $order ) );
			exit;
		}

		Intent_Handler::apply( $order, $pi, 'return' );

		if ( in_array( $pi['status'] ?? '', array( 'succeeded', 'processing' ), true ) ) {
			Plugin::empty_cart();
			wp_safe_redirect( $this->get_return_url( $order ) );
			exit;
		}

		wc_add_notice( __( 'The PayPal payment was cancelled or declined. Please try again or choose another payment method.', 'bombora-stripe-paypal' ), 'error' );
		$order = wc_get_order( $order->get_id() );
		wp_safe_redirect( $order instanceof \WC_Order && $order->needs_payment() ? $order->get_checkout_payment_url() : wc_get_checkout_url() );
		exit;
	}

	/**
	 * Refund started from the WooCommerce order screen (refunds made in Stripe are mirrored by Refund_Sync).
	 *
	 * @param int        $order_id
	 * @param float|null $amount
	 * @param string     $reason
	 * @return bool|\WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return new \WP_Error( 'bspp_refund', __( 'Order not found.', 'bombora-stripe-paypal' ) );
		}
		$pi_id = (string) $order->get_meta( Intent_Handler::META_PI );
		if ( ! $order->is_paid() || ! Stripe_Client::is_id( $pi_id, 'pi' ) ) {
			return new \WP_Error( 'bspp_refund', __( 'This order has no completed Stripe payment.', 'bombora-stripe-paypal' ) );
		}
		$minor = null === $amount ? 0 : Stripe_Client::to_minor( $amount, $order->get_currency() );
		if ( $minor <= 0 ) {
			return new \WP_Error( 'bspp_refund', __( 'Enter a refund amount.', 'bombora-stripe-paypal' ) );
		}

		$mode   = (string) $order->get_meta( Intent_Handler::META_MODE );
		$count  = count( $order->get_refunds() );
		$refund = Stripe_Client::request(
			'POST',
			'refunds',
			array(
				'payment_intent' => $pi_id,
				'amount'         => $minor,
				'metadata'       => array(
					'bspp'          => '1',
					'bspp_source'   => 'woocommerce',
					'bspp_order_id' => (string) $order->get_id(),
					'bspp_reason'   => mb_substr( sanitize_text_field( (string) $reason ), 0, 450 ),
				),
			),
			'bspp-refund-' . $order->get_id() . '-' . $count . '-' . $minor,
			'' !== $mode ? $mode : null
		);
		if ( is_wp_error( $refund ) ) {
			return new \WP_Error( 'bspp_refund', sanitize_text_field( $refund->get_error_message() ) );
		}
		if ( in_array( $refund['status'] ?? '', array( 'failed', 'canceled' ), true ) ) {
			return new \WP_Error( 'bspp_refund', __( 'Stripe rejected the refund.', 'bombora-stripe-paypal' ) );
		}

		$map                           = $order->get_meta( Refund_Sync::META_MAP );
		$map                           = is_array( $map ) ? $map : array();
		$map[ (string) $refund['id'] ] = 'wc';
		$order->update_meta_data( Refund_Sync::META_MAP, $map );
		$order->save();
		$order->add_order_note( sprintf( 'PayPal via Stripe: refund %s %s sent to Stripe (%s, status %s).', wc_format_decimal( Stripe_Client::from_minor( (int) ( $refund['amount'] ?? 0 ), $order->get_currency() ), 2 ), strtoupper( $order->get_currency() ), (string) $refund['id'], (string) ( $refund['status'] ?? '' ) ) );
		return true;
	}

	/**
	 * @param \WC_Order $order
	 */
	public function get_transaction_url( $order ) {
		$pi = (string) $order->get_transaction_id();
		if ( ! Stripe_Client::is_id( $pi, 'pi' ) ) {
			return '';
		}
		$test = 'test' === (string) $order->get_meta( Intent_Handler::META_MODE );
		return 'https://dashboard.stripe.com/' . ( $test ? 'test/' : '' ) . 'payments/' . $pi;
	}
}
