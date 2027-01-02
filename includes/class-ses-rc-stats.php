<?php
/**
 * Visitor numbers in Google Analytics, and if set the Facebook pixel and Microsoft Clarity: what people search for, where they come from, and where they stop before booking.
 *
 * - Counts only on the main address. Any other copy of the site, like new., loads nothing from Google, Facebook or Microsoft.
 * - Staff aren't counted, and neither is a device that has opened /?ses-stats=off.
 * - No names, emails, phone numbers, addresses or order keys are sent. On pages where people type or see those,
 *   Google's script runs in an empty page of its own (assets/stats.html), because it can read form fields by itself.
 * - Facebook's own script never loads. stats.js sends it each step as a plain picture request, with the same cleaned details.
 * - Clarity records the screen, so it only loads on pages without a form, for people who aren't signed in.
 *
 * Event names are Google's own, so its "Purchase journey" and "Checkout journey" reports work without any setup.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Stats {

	const HOST   = 'sydneyeventservices.com.au';
	const COOKIE = 'ses_signed_up'; // Set for a moment when someone makes an account. Holds no details.
	const FRESH  = 30 * MINUTE_IN_SECONDS; // A booking counts when its page is first seen, not when they come back to it.

	public function register(): void {
		if ( '' === self::id() . self::pixel() . self::clarity() ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', array( $this, 'script' ), 30 );
		add_filter( 'woocommerce_loop_add_to_cart_args', array( $this, 'button_data' ), 20, 2 );
		add_action( 'woocommerce_created_customer', array( $this, 'signed_up' ) );
	}

	public static function id(): string {
		return (string) SES_RC_Settings::get( 'ga_id' );
	}

	public static function clean_id( string $id ): string {
		$id = strtoupper( trim( $id ) );
		return preg_match( '/^G-[A-Z0-9]{6,14}$/', $id ) ? $id : '';
	}

	public static function pixel(): string {
		return (string) SES_RC_Settings::get( 'fb_pixel_id' );
	}

	public static function clean_pixel( string $id ): string {
		return preg_match( '/^\d{10,20}$/', trim( $id ) ) ? trim( $id ) : '';
	}

	public static function clarity(): string {
		return (string) SES_RC_Settings::get( 'clarity_id' );
	}

	public static function clean_clarity( string $id ): string {
		$id = strtolower( trim( $id ) );
		return preg_match( '/^[a-z0-9]{6,20}$/', $id ) ? $id : '';
	}

	/** The test site and any other copy never count. */
	public static function counts_here(): bool {
		return self::HOST === preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	}

	public function signed_up(): void {
		if ( ! is_admin() && ! headers_sent() ) {
			wc_setcookie( self::COOKIE, '1', time() + 10 * MINUTE_IN_SECONDS );
		}
	}

	public function button_data( $args, $product ) {
		$args['attributes']['data-ses-item'] = wp_json_encode( self::item( $product ) );
		return $args;
	}

	public function script(): void {
		// Someone's own account, a pay link and a password reset are nobody's business.
		if ( is_wc_endpoint_url( 'order-pay' ) || is_wc_endpoint_url( 'lost-password' ) || ( is_account_page() && is_user_logged_in() ) ) {
			return;
		}
		$url = static fn( string $file ): string => plugins_url( 'assets/' . $file, SES_RC_DIR . 'ses-rentman-connect.php' );
		wp_enqueue_script( 'ses-rc-stats', $url( 'stats.js' ), array(), SES_RC_VERSION, true );
		wp_add_inline_script(
			'ses-rc-stats',
			'window.sesRcStats=' . wp_json_encode(
				array(
					'id'     => self::id(),
					'pixel'  => self::pixel(),
					'clarity' => is_user_logged_in() ? '' : self::clarity(),
					'live'   => self::counts_here(),
					'staff'  => current_user_can( 'edit_posts' ) || SES_RC_Staff::allowed(),
					'sealed' => is_account_page() || is_checkout(),
					'frame'  => $url( 'stats.html' ),
					'cookie' => self::COOKIE,
					'events' => $this->events(),
				),
				JSON_HEX_TAG | JSON_UNESCAPED_SLASHES
			) . ';',
			'before'
		);
	}

	/** What this page means, as [ name, details ]. Pages that get cached (gear, search) hold nothing about the visitor. */
	private function events(): array {
		if ( is_order_received_page() ) {
			return $this->booking();
		}
		if ( is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			return $product ? array( array( 'view_item', self::basket( array( self::item( $product ) ) ) ) ) : array();
		}
		if ( is_search() ) {
			global $wp_query;
			return 0 === (int) $wp_query->found_posts ? array( array( 'search_no_results', array( 'search_term' => get_search_query( false ) ) ) ) : array();
		}
		if ( ! WC()->cart || WC()->cart->is_empty() ) {
			return array();
		}
		if ( is_cart() ) {
			return array( array( 'view_cart', $this->cart() ) );
		}
		if ( is_account_page() ) {
			return SES_RC_Accounts::is_booking() ? array( array( 'begin_checkout', $this->cart() ) ) : array();
		}
		if ( is_checkout() ) {
			return array( array( 'begin_checkout', $this->cart() ), array( SES_RC_Guest::is_guest() ? 'booking_form_guest' : 'booking_form_account', array() ) );
		}
		return array();
	}

	private function booking(): array {
		$order = wc_get_order( absint( get_query_var( 'order-received' ) ) );
		// phpcs:ignore WordPress.Security.NonceVerification -- the order key is the check.
		$key = is_string( $_GET['key'] ?? null ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		if ( ! $order || ! hash_equals( $order->get_order_key(), $key ) || ! $order->get_date_created() || $order->get_date_created()->getTimestamp() < time() - self::FRESH ) {
			return array();
		}
		$stage = SES_RC_Guest::stage( $order );
		if ( in_array( $stage, array( '', 'cancelled', 'extra' ), true ) ) {
			return array();
		}
		$items = array();
		foreach ( $order->get_items() as $line ) {
			$product = $line->get_product();
			if ( $product ) {
				$items[] = self::item( $product, $line->get_quantity(), (float) $line->get_total() );
			}
		}
		return array( array( 'purchase', array( 'transaction_id' => (string) $order->get_order_number(), 'value' => round( (float) $order->get_total(), 2 ) ) + self::basket( $items ) ) );
	}

	private function cart(): array {
		$items = array();
		foreach ( WC()->cart->get_cart() as $line ) {
			$items[] = self::item( $line['data'], $line['quantity'], isset( $line['line_total'] ) ? (float) $line['line_total'] : null );
		}
		return self::basket( $items );
	}

	private static function basket( array $items ): array {
		return array(
			'currency' => 'AUD',
			'value'    => round( array_sum( array_map( static fn( $i ) => $i['price'] * $i['quantity'], $items ) ), 2 ),
			'items'    => $items,
		);
	}

	/** Prices include GST. Gear priced on request counts as 0. */
	private static function item( WC_Product $product, $quantity = 1, ?float $total = null ): array {
		$quantity = max( 1, (int) $quantity );
		$price    = null !== $total ? $total / $quantity : ( 'request' === SES_RC_Shop::mode( $product ) ? 0 : (float) $product->get_price() );
		$terms    = get_the_terms( $product->get_id(), 'product_cat' );
		return array(
			'item_id'       => (string) ( $product->get_sku() ? $product->get_sku() : $product->get_id() ),
			'item_name'     => html_entity_decode( $product->get_name(), ENT_QUOTES, 'UTF-8' ),
			'item_category' => is_array( $terms ) ? html_entity_decode( $terms[0]->name, ENT_QUOTES, 'UTF-8' ) : '',
			'price'         => round( $price, 2 ),
			'quantity'      => $quantity,
		);
	}
}
