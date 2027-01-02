<?php
/**
 * Apple Pay and Google Pay for bookings, through the WooCommerce Stripe plugin.
 *
 * The wallet buttons normally skip the checkout form. A hire needs its dates and the same details as an
 * account, so here the buttons sit after the form, wait until it is filled in, and send what the guest
 * typed instead of the address stored in their wallet. On a pay link there is nothing to fill in.
 *
 * @package SES_Rentman_Connect
 */

defined( 'ABSPATH' ) || exit;

class SES_RC_Wallets {

	const KEY = 'ses-rentman-wallet'; // What assets/wallets.js adds to the checkout request.

	/** @var int|null Total on the guest's screen when they pressed the wallet button, in cents. */
	private static $shown = null;

	public function register(): void {
		add_filter( 'render_block_woocommerce/checkout', array( $this, 'payment_last' ) );
		add_filter( 'pre_option_woocommerce_enable_guest_checkout', array( $this, 'no_login_popup' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'script' ), 20 );
		add_filter( 'wc_stripe_params', array( $this, 'no_link' ) );
		add_filter( 'wc_stripe_upe_params', array( $this, 'no_link' ) );
		add_filter( 'rest_pre_dispatch', array( $this, 'use_typed_details' ), 5, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'check_total' ), 4 );
	}

	/** Part of SES_RC_Guest::stripe_settings(): on at the checkout and on pay links, nowhere else. */
	public static function settings( array $settings ): array {
		$settings['express_checkout']                  = 'yes';
		$settings['express_checkout_button_locations'] = array( 'checkout' );
		$settings['link_button_locations']             = array();
		$settings['amazon_pay_button_locations']       = array();
		return $settings;
	}

	/** Stripe Link ("Save my information") asks guests for their details a second time, so it's left out of the card form. */
	public function no_link( $params ) {
		if ( is_array( $params ) && isset( $params['paymentMethodsConfig']['link'] ) ) {
			unset( $params['paymentMethodsConfig']['link'] );
		}
		return $params;
	}

	/** With accounts required, the Stripe plugin answers a wallet button with "you must log in". Not for guests and pay links. */
	public function no_login_popup( $value ) {
		return ! is_admin() && ( SES_RC_Guest::is_guest() || SES_RC_Guest::is_pay_page() ) ? 'yes' : $value;
	}

	/** Moves the wallet buttons and the card form below the hire dates. */
	public function payment_last( $html ) {
		if ( ! SES_RC_Guest::pays_here() ) {
			return $html;
		}
		$moved = '';
		$rest  = $html;
		foreach ( array( 'express-payment', 'payment' ) as $name ) {
			$rest = preg_replace_callback(
				'~<div[^>]*\bwp-block-woocommerce-checkout-' . $name . '-block\b[^>]*>\s*</div>~',
				static function ( $m ) use ( &$moved ) {
					$moved .= $m[0];
					return '';
				},
				$rest
			);
		}
		$at = preg_match( '~<div[^>]*\bwp-block-woocommerce-checkout-actions-block\b~', (string) $rest, $m, PREG_OFFSET_CAPTURE ) ? $m[0][1] : null;
		return '' === $moved || null === $at ? $html : substr_replace( $rest, $moved, $at, 0 );
	}

	public function script(): void {
		if ( ! is_checkout() || is_wc_endpoint_url() || ! SES_RC_Guest::pays_here() ) {
			return;
		}
		wp_enqueue_script( 'ses-rc-wallets', plugins_url( 'assets/wallets.js', SES_RC_DIR . 'ses-rentman-connect.php' ), array( 'wp-data', 'wp-hooks', 'wc-blocks-data-store' ), SES_RC_VERSION, true );
		wp_register_style( 'ses-rc-wallets', false, array(), SES_RC_VERSION );
		wp_enqueue_style( 'ses-rc-wallets' );
		wp_add_inline_style(
			'ses-rc-wallets',
			'.ses-wallet-wait .wc-block-components-express-payment__event-buttons{cursor:pointer}'
			. '.ses-wallet-wait .wc-block-components-express-payment__event-buttons>*{opacity:.4;pointer-events:none}'
			. '.ses-wallet-wait .wc-block-components-express-payment__event-buttons::after{content:"Fill in your details and hire dates first";display:block;grid-column:1/-1;width:100%;text-align:center;font-size:.9em;margin-top:8px}'
		);
	}

	/** Runs before WooCommerce checks the request, so the typed details get the same checks as any other booking. */
	public function use_typed_details( $result, $server, $request ) {
		if ( preg_match( '~^/wc/store(?:/v1)?/checkout/(\d+)$~', $request->get_route(), $m ) ) {
			self::use_booking_details( (int) $m[1], $request );
			return $result;
		}
		$extra = $request['extensions'][ self::KEY ] ?? null;
		if ( ! is_array( $extra ) || ! preg_match( '~^/wc/store(/v1)?/checkout$~', $request->get_route() ) ) {
			return $result;
		}
		foreach ( array( 'billing_address', 'shipping_address' ) as $key ) {
			if ( ! empty( $extra[ $key ] ) && is_array( $extra[ $key ] ) ) {
				$request->set_param( $key, $extra[ $key ] );
			}
		}
		self::$shown = isset( $extra['total'] ) ? (int) $extra['total'] : null;
		$extensions  = $request['extensions'];
		unset( $extensions[ self::KEY ] );
		$request->set_param( 'extensions', $extensions ? $extensions : new stdClass() );
		return $result;
	}

	/** A pay link: the booking already has everything, so the wallet only pays and changes nothing on it. */
	private static function use_booking_details( int $order_id, $request ): void {
		$order = wc_get_order( $order_id );
		if ( ! SES_RC_Guest::pays_by_card( $order ) || ! hash_equals( $order->get_order_key(), (string) $request['key'] ) ) {
			return;
		}
		$main   = wc_get_order( (int) $order->get_meta( SES_RC_Guest::META_EXTRA_FOR ) );
		$source = $main ? $main : $order;
		$fields = array();
		foreach ( array( SES_RC_Shop::FIELD_START, SES_RC_Shop::FIELD_END, SES_RC_Shop::FIELD_VENUE, SES_RC_Guest::FIELD_ABN ) as $field ) {
			$fields[ $field ] = (string) $source->get_meta( '_wc_other/' . $field );
		}
		if ( is_user_logged_in() ) {
			unset( $fields[ SES_RC_Guest::FIELD_ABN ] ); // Not a checkout field for them: theirs is on the account.
		}
		$hire = SES_RC_Shop::hire_details( $source ); // Bookings from before the calendar have DD/MM/YYYY and no address.
		$fields[ SES_RC_Shop::FIELD_START ]   = $hire['start'] ? $hire['start']->format( 'Y-m-d' ) : '';
		$fields[ SES_RC_Shop::FIELD_END ]     = $hire['end'] ? $hire['end']->format( 'Y-m-d' ) : '';
		$fields[ SES_RC_Shop::FIELD_ADDRESS ] = '' !== $hire['address'] ? $hire['address'] : $hire['name'];
		$request->set_param( 'billing_address', $order->get_address( 'billing' ) );
		$request->set_param( 'additional_fields', $fields );
	}

	/** The wallet showed the guest an amount: never hold a different one. */
	public function check_total( $order ): void {
		if ( null !== self::$shown && (int) round( (float) $order->get_total() * 100 ) !== self::$shown ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'ses_total_changed', 'The total has just changed to ' . esc_html( html_entity_decode( wp_strip_all_tags( wc_price( $order->get_total() ) ) ) ) . '. Please refresh the page and try again.', 409 );
		}
	}
}
