<?php
/**
 * Guest booking: no account, but the same details, and a card held through Stripe.
 *
 * 1. At the sign-up step a visitor can pick "Book as a guest". This only shows once the
 *    WooCommerce Stripe plugin is connected and switched on.
 * 2. Checkout asks for the same details as an account, works out the total for the hire
 *    dates, and HOLDS that amount on the card. Nothing is charged.
 * 3. On the order screen, Confirm charges the card and Decline lets it go. Stripe holds
 *    last about 7 days; the team is emailed 2 days and 1 day before one runs out.
 * 4. Where there is no usable hold (it ran out, the total went up, or the list had a
 *    "Price on request" item), Confirm emails the guest a link to pay instead.
 *
 * 5. Rentman can answer too: class-ses-rc-watch.php says when a job is confirmed, cancelled
 *    or changed there. Confirmed and cancelled do the same as the buttons. A change after
 *    the guest has paid moves no money until someone presses a button on the order.
 *
 * Built for the block checkout page. People with accounts are not asked to pay.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Guest {

	const SESSION       = 'ses_rc_guest';
	const SESSION_DATES = 'ses_rc_hire_dates';
	const FIELD_ABN     = 'ses/abn';

	const META_GUEST     = '_ses_guest';       // yes.
	const META_HOLD_END  = '_ses_hold_until';  // Unix time Stripe lets go of the card.
	const META_HOLD_SUM  = '_ses_hold_amount';
	const META_PAY_READY = '_ses_pay_ready';   // yes = gear confirmed, guest may pay by link.

	const META_PAID      = '_ses_paid';         // What the guest first paid, before any changes.
	const META_RETURNED  = '_ses_returned';     // Given back through "Refund the difference".
	const META_CANCELLED = '_ses_cancel_refund'; // Given back when a paid booking was cancelled. 0 = nothing.
	const META_EXTRA_FOR = '_ses_extra_for';    // On a small extra order: the booking it belongs to.
	const META_LINK_SUM  = '_ses_link_amount';  // Total in the last pay link we emailed.

	const HOOK_REMIND = 'ses_rc_hold_reminder';
	const HOOK_ENDED  = 'ses_rc_hold_ended';

	private SES_RC_Requests $requests;

	/** Hire dates in the checkout request being handled right now. */
	private static array $posted = array();

	public function __construct( SES_RC_Requests $requests ) {
		$this->requests = $requests;
	}

	public function register(): void {
		// Choosing to be a guest.
		add_action( 'template_redirect', array( $this, 'choose_guest' ), 4 );
		add_action( 'woocommerce_before_customer_login_form', array( $this, 'guest_box' ), 15 );
		add_filter( 'woocommerce_checkout_registration_required', array( $this, 'registration_required' ), 30 );

		// Same details as an account.
		add_action( 'woocommerce_init', array( $this, 'register_abn_field' ) );
		add_action( 'woocommerce_validate_additional_field', array( $this, 'validate_abn' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'check_phone' ) );

		// Total for the hire dates.
		add_filter( 'rest_pre_dispatch', array( $this, 'read_dates' ), 10, 3 );
		add_action( 'woocommerce_init', array( $this, 'accept_dates' ) );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'price_for_dates' ), 30 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'show_days' ), 10, 2 );

		// When a card is needed.
		add_filter( 'woocommerce_cart_needs_payment', array( $this, 'cart_needs_payment' ), 10, 2 );
		add_filter( 'woocommerce_order_needs_payment', array( $this, 'order_needs_payment' ), 10, 2 );
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'card_only' ), 99 );
		add_filter( 'option_woocommerce_stripe_settings', array( $this, 'stripe_settings' ) );
		add_filter( 'woocommerce_payment_complete_order_status', array( $this, 'wait_for_price' ), 20, 3 );
		add_filter( 'woocommerce_cancel_unpaid_order', array( $this, 'keep_unpaid' ), 99, 2 );

		// Wording.
		add_filter( 'render_block_data', array( $this, 'button_label' ) );
		add_filter( 'render_block_woocommerce/checkout', array( $this, 'checkout_note' ) );
		add_filter( 'woocommerce_thankyou_order_received_text', array( $this, 'thank_you' ), 20, 2 );
		foreach ( array( 'on_hold', 'processing', 'completed', 'cancelled', 'failed' ) as $type ) {
			add_filter( 'woocommerce_email_enabled_customer_' . $type . '_order', array( $this, 'mute_shop_email' ), 20, 2 );
		}
		foreach ( array( 'on_hold', 'processing', 'cancelled' ) as $type ) {
			add_filter( 'woocommerce_email_enabled_customer_' . $type . '_order', array( $this, 'mute_account_email' ), 20, 2 );
		}
		foreach ( array( 'on-hold', 'processing', 'cancelled' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this, 'tell_account' ), 20, 2 );
		}
		add_filter( 'woocommerce_email_enabled_cancelled_order', array( $this, 'mute_shop_email' ), 20, 2 ); // We email the team ourselves.

		add_filter( 'woocommerce_email_enabled_new_order', array( $this, 'mute_extra_email' ), 20, 2 );

		// Life of a booking.
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'mark_order' ), 5 );
		add_action( 'wc_gateway_stripe_process_payment_charge', array( $this, 'card_held' ), 10, 2 );
		add_action( 'woocommerce_order_status_on-hold', array( $this, 'on_received' ), 20, 2 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'on_confirmed' ), 20, 2 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_extra_paid' ), 20, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'on_declined' ), 20, 2 );
		add_action( self::HOOK_REMIND, array( $this, 'remind' ), 10, 2 );
		add_action( self::HOOK_ENDED, array( $this, 'hold_ended' ), 10, 2 );

		// Answers from Rentman.
		add_action( 'ses_rc_rentman_confirmed', array( $this, 'rentman_confirmed' ), 10, 2 );
		add_action( 'ses_rc_rentman_cancelled', array( $this, 'rentman_cancelled' ), 10, 2 );
		add_action( 'ses_rc_rentman_changed', array( $this, 'rentman_changed' ) );

		// Order screen.
		add_action( 'add_meta_boxes', array( $this, 'meta_box' ), 10, 2 );
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'handle_button' ), 60 );
	}

	/* ---------- Choosing to be a guest ---------- */

	public static function is_guest(): bool {
		return ! is_user_logged_in() && function_exists( 'WC' ) && WC()->session && 'yes' === WC()->session->get( self::SESSION );
	}

	/** Stripe is installed, connected and switched on. */
	public static function stripe_ready(): bool {
		$gateway = WC()->payment_gateways()->payment_gateways()['stripe'] ?? null;
		return $gateway && $gateway->is_available();
	}

	public function choose_guest(): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- only picks how this visitor books.
		if ( ! isset( $_GET['ses_guest'] ) || is_user_logged_in() || ! is_checkout() || WC()->cart->is_empty() ) {
			return;
		}
		if ( self::stripe_ready() ) {
			WC()->session->set( self::SESSION, 'yes' );
		}
		nocache_headers();
		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	public function guest_box(): void {
		if ( ! SES_RC_Accounts::is_booking() || ! self::stripe_ready() ) {
			return;
		}
		echo '<div class="ses-guest-box" style="display:flex;flex-wrap:wrap;gap:16px;align-items:center;justify-content:space-between;border:1px solid #d9dde3;border-radius:8px;padding:20px 24px;margin:0 0 32px">'
			. '<div style="flex:1 1 280px"><strong style="font-size:1.15em">No account? Book as a guest</strong><br>Pay by card, Apple Pay or Google Pay. We only hold the amount on your card, and charge it once we confirm your gear.</div>'
			. '<a class="button wp-element-button" href="' . esc_url( add_query_arg( 'ses_guest', '1', wc_get_checkout_url() ) ) . '">Book as a guest</a></div>';
	}

	public function registration_required( $required ) {
		return self::is_guest() ? false : $required;
	}

	/* ---------- Same details as an account ---------- */

	public function register_abn_field(): void {
		// Left off for people with accounts: theirs is saved on the account.
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) || ( is_user_logged_in() && ! is_admin() ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => self::FIELD_ABN,
				'label'    => 'ABN',
				'location' => 'order',
				'type'     => 'text',
				'required' => false,
			)
		);
	}

	public function validate_abn( WP_Error $errors, $key, $value ): void {
		if ( self::FIELD_ABN === $key && '' !== trim( (string) $value ) && ! SES_RC_Accounts::is_abn( (string) $value ) ) {
			$errors->add( 'ses_abn', 'Please check your ABN. It should be 11 digits.' );
		}
	}

	public function check_phone( WC_Order $order ): void {
		if ( self::is_guest() && strlen( preg_replace( '/\D/', '', $order->get_billing_phone() ) ) < 8 ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'ses_phone', 'Please check your mobile number.', 400 );
		}
	}

	public static function abn( WC_Order $order ): string {
		return preg_replace( '/\D/', '', (string) $order->get_meta( '_wc_other/' . self::FIELD_ABN ) );
	}

	/* ---------- Total for the hire dates ---------- */

	public function read_dates( $result, $server, $request ) {
		$fields = $request['additional_fields'] ?? null;
		if ( preg_match( '~^/wc/store(/v1)?/checkout$~', $request->get_route() ) && is_array( $fields ) && isset( $fields[ SES_RC_Shop::FIELD_START ], $fields[ SES_RC_Shop::FIELD_END ] ) ) {
			self::$posted = array( (string) $fields[ SES_RC_Shop::FIELD_START ], (string) $fields[ SES_RC_Shop::FIELD_END ] );
		}
		return $result;
	}

	/**
	 * The checkout only sends the fields that just changed, so typing one date and then the other never sent both.
	 * cart.js sends the two together through this.
	 */
	public function accept_dates(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => 'ses-rentman-dates',
				'callback'  => static function ( $data ) {
					$start = sanitize_text_field( (string) ( $data['start'] ?? '' ) );
					$end   = sanitize_text_field( (string) ( $data['end'] ?? '' ) );
					WC()->session->set( self::SESSION_DATES, null !== self::days( $start, $end ) ? array( $start, $end ) : null );
				},
			)
		);
	}

	/** Days from first to last hire day, both counted. Null when the dates are missing or don't make sense. */
	public static function days( string $start, string $end ): ?int {
		$from = SES_RC_Shop::parse_date( $start );
		$to   = SES_RC_Shop::parse_date( $end );
		return $from && $to && $to >= $from ? (int) $from->diff( $to )->days + 1 : null;
	}

	private static function current_days(): ?int {
		if ( self::$posted ) {
			WC()->session->set( self::SESSION_DATES, self::$posted );
		}
		$dates = WC()->session->get( self::SESSION_DATES );
		return is_array( $dates ) && 2 === count( $dates ) ? self::days( $dates[0], $dates[1] ) : null;
	}

	/** What to multiply the day rate by: Rentman's own factor, or the number of days if Rentman has none. */
	public static function factor( WC_Product $product, int $days ): float {
		return SES_RC_Sync::hire_factor( $product, $days ) ?? (float) $days;
	}

	public function price_for_dates( $cart ): void {
		if ( ! WC()->session ) {
			return;
		}
		$days = self::current_days() ?? 1;
		foreach ( $cart->get_cart() as $item ) {
			if ( 'request' === SES_RC_Shop::mode( $item['data'] ) ) {
				continue;
			}
			// Start from the saved product: totals are worked out several times in one request.
			$saved = wc_get_product( $item['data']->get_id() );
			$item['data']->set_price( round( (float) $saved->get_price() * self::factor( $saved, $days ), 2 ) );
		}
	}

	public function show_days( $data, $item ) {
		if ( WC()->session && 'request' !== SES_RC_Shop::mode( $item['data'] ?? null ) ) {
			$days   = self::current_days();
			$data[] = array(
				'key'   => 'Hire',
				'value' => $days ? sprintf( _n( '%d day', '%d days', $days, 'ses-rentman-connect' ), $days ) : '1 day (add your dates to update)',
			);
		}
		return $data;
	}

	/* ---------- When a card is needed ---------- */

	public function cart_needs_payment( $needs, $cart ) {
		if ( ! $needs || ! self::is_guest() ) {
			return false;
		}
		foreach ( $cart->get_cart() as $item ) {
			if ( 'request' === SES_RC_Shop::mode( $item['data'] ) ) {
				return false; // No full amount to hold yet.
			}
		}
		return true;
	}

	private static function has_request_item( WC_Order $order ): bool {
		foreach ( $order->get_items() as $item ) {
			if ( 'request' === SES_RC_Shop::mode( $item->get_product() ) ) {
				return true;
			}
		}
		return false;
	}

	public function order_needs_payment( $needs, $order ) {
		if ( ! $needs ) {
			return false;
		}
		if ( self::pay_ready( $order ) ) {
			return true;
		}
		// Checkout asks before mark_order() has run, so a draft counts as a guest's while they are checking out.
		$guest = self::is_guest_order( $order ) || ( self::is_guest() && ! $order->get_customer_id() );
		return $guest && ! self::is_pay_page() && ! self::has_request_item( $order );
	}

	/** A guest's order that still has to get a card hold at checkout. */
	public static function awaits_card( WC_Order $order ): bool {
		return self::is_guest_order( $order ) && ! $order->get_meta( self::META_HOLD_END ) && ! self::pay_ready( $order ) && ! self::has_request_item( $order );
	}

	/** Once a card is held or a pay link is out, the payment decides the order's status. */
	public static function payment_sets_status( WC_Order $order ): bool {
		return self::is_guest_order( $order ) && ( $order->get_meta( self::META_HOLD_SUM ) || self::pay_ready( $order ) );
	}

	public static function is_guest_order( $order ): bool {
		return $order instanceof WC_Order && 'yes' === $order->get_meta( self::META_GUEST );
	}

	private static function pay_ready( WC_Order $order ): bool {
		return 'yes' === $order->get_meta( self::META_PAY_READY );
	}

	/** The page behind an emailed pay link. Only confirmed orders can be paid there. */
	public static function is_pay_page(): bool {
		$uri = (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only matched.
		return 1 === preg_match( '~/order-pay/\d+|[?&]order-pay=\d+|/wc/store(/v1)?/checkout/\d+~', $uri );
	}

	/**
	 * Hold at checkout, charge straight away from a pay link, whatever is ticked in Stripe's settings.
	 * Apple Pay and Google Pay: see SES_RC_Wallets.
	 */
	public function stripe_settings( $settings ) {
		if ( is_array( $settings ) ) {
			$settings['capture']                    = self::is_pay_page() ? 'yes' : 'no';
			$settings['payment_request']            = 'no';
			$settings['optimized_checkout_element'] = 'no';
			$settings['saved_cards']                = 'no';
			$settings                               = SES_RC_Wallets::settings( $settings );
		}
		return $settings;
	}

	/** Cards only: pay-later services charge a first instalment even for a hold. */
	public function card_only( $gateways ) {
		return is_admin() ? $gateways : array_intersect_key( $gateways, array( 'stripe' => 1 ) );
	}

	/** With nothing to pay at checkout WooCommerce marks the order paid; a guest's price request has to wait for us. */
	public function wait_for_price( $status, $order_id, $order = null ) {
		$order = $order ? $order : wc_get_order( $order_id );
		if ( ! self::is_guest_order( $order ) || $order->get_meta( self::META_EXTRA_FOR ) ) {
			return $status;
		}
		if ( ! self::pay_ready( $order ) && self::has_request_item( $order ) ) {
			return 'on-hold';
		}
		// Lines that only exist in Rentman have no product, and WooCommerce calls such an order finished once paid.
		return 'completed' === $status ? 'processing' : $status;
	}

	/** WooCommerce cancels unpaid orders after an hour; a guest with a pay link needs longer. */
	public function keep_unpaid( $cancel, $order ) {
		return self::pay_ready( $order ) ? false : $cancel;
	}

	/* ---------- Wording ---------- */

	public function button_label( $block ) {
		if ( 'woocommerce/checkout-actions-block' === ( $block['blockName'] ?? '' ) ) {
			$block['attrs']['placeOrderButtonLabel'] = WC()->cart && WC()->cart->needs_payment() ? 'Hold my card and book' : 'Send hire request';
		}
		return $block;
	}

	public function checkout_note( $html ) {
		if ( ! self::is_guest() || ! WC()->cart || WC()->cart->is_empty() ) {
			return $html;
		}
		$text = WC()->cart->needs_payment()
			? 'We hold the total on your card, but don\'t charge it yet. We check your gear is free, then confirm your booking and charge the card. If we can\'t do your dates, the hold is released.'
			: 'Your list has an item priced on request, so there is nothing to pay yet. We\'ll confirm the price, then email you a link to pay.';
		return '<div class="ses-guest-note" style="background:#eef8f1;border-left:4px solid #0BA14B;padding:14px 18px;margin:0 0 24px">' . esc_html( $text ) . '</div>' . $html;
	}

	public function thank_you( $text, $order ) {
		if ( ! self::is_guest_order( $order ) || $order->has_status( 'failed' ) ) {
			return $text;
		}
		if ( $order->is_paid() ) {
			return 'Thank you. Your hire is paid and your booking is confirmed.';
		}
		return $order->get_meta( self::META_HOLD_END )
			? 'Thank you. We have your booking and the amount is held on your card, not charged. We\'ll email you once we confirm your gear.'
			: 'Thank you. We have your hire request. We\'ll confirm the price and email you a link to pay.';
	}

	/** Shop emails talk about orders being processed; guests get the plain ones below instead. */
	public function mute_shop_email( $enabled, $order ) {
		return self::is_guest_order( $order ) ? false : $enabled;
	}

	/** A hire booked from an account: same emails as a guest gets, without the card. */
	private static function is_account_hire( $order ): bool {
		return $order instanceof WC_Order && $order->get_customer_id() && ! self::is_guest_order( $order ) && SES_RC_Shop::hire_details( $order )['start'];
	}

	public function mute_account_email( $enabled, $order ) {
		return self::is_account_hire( $order ) ? false : $enabled;
	}

	/** Each email goes once, however often staff move the booking back and forth. */
	public function tell_account( $order_id, $order ): void {
		$mails = array(
			'on-hold'    => array( 'received', 'We have your hire request', array( 'Thanks for booking with us. We\'re checking your gear is free on your dates.', 'There\'s nothing to pay right now. We\'ll email you when it\'s confirmed.' ) ),
			'processing' => array( 'booked', 'Your hire is booked', array( 'Good news, your gear is confirmed for your dates.', 'We\'ll be in touch about pick-up or delivery.' ) ),
			'cancelled'  => array( 'cancelled', 'Your booking is cancelled', array( 'We\'ve cancelled your booking.', 'Reply to this email if you have a question, or if you\'d like other dates or different gear.' ) ),
		);
		$mail  = self::is_account_hire( $order ) ? ( $mails[ $order->get_status() ] ?? null ) : null;
		if ( ! $mail || $order->get_meta( '_ses_told_' . $mail[0] ) ) {
			return;
		}
		$order->update_meta_data( '_ses_told_' . $mail[0], '1' );
		$order->save_meta_data();
		$this->mail_guest( $order, $mail[1], $mail[2], $mail[0] );
	}

	/* ---------- Life of a booking ---------- */

	public function mute_extra_email( $enabled, $order ) {
		return $order instanceof WC_Order && $order->get_meta( self::META_EXTRA_FOR ) ? false : $enabled;
	}

	public function mark_order( $order ): void {
		if ( self::is_guest() && ! $order->get_customer_id() ) {
			$order->update_meta_data( self::META_GUEST, 'yes' );
			$order->save_meta_data();
		}
	}

	/** Stripe has answered with a charge. Not captured = the amount is only held. */
	public function card_held( $charge, $order ): void {
		if ( ! self::is_guest_order( $order ) || ! empty( $charge->captured ) || 'succeeded' !== ( $charge->status ?? '' ) ) {
			return;
		}
		// Stripe says when the hold ends. If that's ever missing, be careful and assume 5 days.
		$until = (int) ( $charge->payment_method_details->card->capture_before ?? time() + 5 * DAY_IN_SECONDS );
		if ( (int) $order->get_meta( self::META_HOLD_END ) === $until ) {
			return; // Stripe told us twice.
		}
		$order->update_meta_data( self::META_HOLD_END, $until );
		$order->update_meta_data( self::META_HOLD_SUM, wc_format_decimal( $charge->amount / 100, 2 ) );
		$order->save_meta_data();

		$args = array( 'order_id' => $order->get_id(), 'until' => $until );
		foreach ( array( 2, 1 ) as $days ) {
			$when = $until - $days * DAY_IN_SECONDS;
			if ( $when > time() ) {
				as_schedule_single_action( $when, self::HOOK_REMIND, $args, SES_RC_Sync::GROUP );
			}
		}
		as_schedule_single_action( $until + MINUTE_IN_SECONDS, self::HOOK_ENDED, $args, SES_RC_Sync::GROUP );
	}

	public function on_received( $order_id, $order ): void {
		if ( ! self::is_guest_order( $order ) || $order->get_meta( '_ses_guest_received' ) ) {
			return;
		}
		$order->update_meta_data( '_ses_guest_received', '1' );
		$order->save_meta_data();

		$held = (float) $order->get_meta( self::META_HOLD_SUM );
		if ( $held > 0 ) {
			$this->requests->on_order( $order ); // Held back until now, so a declined card never becomes a request.
		}
		$this->mail_guest(
			$order,
			'We have your hire request',
			$held > 0
				? array( 'Thanks for booking with us. We\'re checking your gear is free on your dates.', sprintf( '%s is held on your card. It has not been charged. We\'ll charge it only when we confirm your booking.', self::money( $held ) ) )
				: array( 'Thanks for your hire request. We\'re checking your gear is free on your dates and working out the price.', 'Nothing to pay yet. We\'ll email you a link to pay once it\'s confirmed.' ),
			'received'
		);
	}

	/** An extra is only a fee, so WooCommerce goes straight to "completed" when it is paid. */
	public function on_extra_paid( $order_id, $order ): void {
		if ( $order->get_meta( self::META_EXTRA_FOR ) ) {
			$this->on_confirmed( $order_id, $order );
		}
	}

	public function on_confirmed( $order_id, $order ): void {
		if ( ! self::is_guest_order( $order ) || $order->get_meta( '_ses_guest_confirmed' ) || self::is_authorized_only( wc_get_order( $order_id ) ) ) {
			return;
		}
		$order->update_meta_data( '_ses_guest_confirmed', '1' );
		$order->update_meta_data( self::META_PAID, $order->get_total() );
		$order->save_meta_data();

		$main = self::main_order( $order );
		if ( $main ) {
			$paid = self::money( $order->get_total() );
			$main->add_order_note( 'Guest paid the extra ' . $paid . ' (order #' . $order->get_order_number() . ').' );
			$this->mail_guest( $main, 'Your extra payment is in', array( 'Thanks, we\'ve received ' . $paid . ' and your booking is up to date.' ), 'changed' );
			$this->mail_team( $main, 'Guest has paid the extra', array( 'Paid: ' . $paid ) );
			return;
		}
		$this->mail_guest( $order, 'Your hire is booked', array( sprintf( 'Your gear is confirmed and we\'ve charged %s to your card.', self::money( $order->get_total() ) ), 'We\'ll be in touch about pick-up or delivery.' ), 'booked' );
		if ( self::pay_ready( $order ) ) {
			$this->mail_team( $order, 'Guest has paid', array( 'The guest used the payment link. Paid: ' . self::money( $order->get_total() ) ) );
		}
	}

	public function on_declined( $order_id, $order ): void {
		// Only for requests we really received, not checkouts someone walked away from.
		if ( ! self::is_guest_order( $order ) || ! $order->get_meta( '_ses_guest_received' ) || $order->get_meta( '_ses_guest_confirmed' ) ) {
			return;
		}
		$lines = array( 'Sorry, we can\'t do this hire on your dates, so we\'ve cancelled your request.' );
		if ( $order->get_meta( self::META_HOLD_SUM ) ) {
			$lines[] = 'Your card was not charged and the hold has been released. Your bank can take a few days to show this.';
		}
		$lines[] = 'Reply to this email if you\'d like other dates or different gear.';
		$this->mail_guest( $order, 'About your hire request', $lines, 'cancelled' );
	}

	/** Still waiting for our answer, on the same hold this job was made for. */
	private static function still_waiting( $order, $until ): bool {
		return self::is_guest_order( $order ) && $order->has_status( array( 'on-hold', 'failed' ) )
			&& (int) $order->get_meta( self::META_HOLD_END ) === (int) $until && self::is_authorized_only( $order );
	}

	public function remind( $order_id, $until ): void {
		$order = wc_get_order( $order_id );
		if ( ! self::still_waiting( $order, $until ) || $until <= time() ) {
			return;
		}
		$left = human_time_diff( time(), $until );
		$this->mail_team( $order, 'ACTION NEEDED: card hold runs out in ' . $left, array( sprintf( '%s is held on the guest\'s card until %s.', self::money( $order->get_meta( self::META_HOLD_SUM ) ), self::when( $until ) ), 'Open the order and press Confirm or Decline before then.' ) );
	}

	public function hold_ended( $order_id, $until ): void {
		$order = wc_get_order( $order_id );
		if ( ! self::still_waiting( $order, $until ) ) {
			return;
		}
		$order->add_order_note( 'The card hold ran out. The guest was not charged.' );
		$this->mail_team( $order, 'Card hold ran out', array( 'The guest was not charged and the money is back on their card.', 'You can still take the booking: open the order and press Confirm, and we\'ll email the guest a link to pay.' ) );
	}

	/* ---------- Confirm and Decline ---------- */

	private static function is_authorized_only( $order ): bool {
		return $order && class_exists( 'WC_Stripe_Order_Helper' ) && WC_Stripe_Order_Helper::get_instance()->is_stripe_charge_authorized_only( $order );
	}

	/** There is money on hold right now. */
	private static function is_held( WC_Order $order ): bool {
		return (int) $order->get_meta( self::META_HOLD_END ) > time() && self::is_authorized_only( $order );
	}

	private static function can_charge( WC_Order $order ): bool {
		return self::is_held( $order ) && $order->has_status( 'on-hold' ) && round( (float) $order->get_total(), 2 ) <= (float) $order->get_meta( self::META_HOLD_SUM );
	}

	/**
	 * Run one money step at a time per order, so two presses (or a press and Rentman) can't both act.
	 *
	 * @return string Problem to show, or '' when it worked.
	 */
	private function one_at_a_time( WC_Order $order, callable $step ): string {
		global $wpdb;
		$name = 'ses_rc_money_' . $order->get_id();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- needs the database's own one-winner insert.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", $name, time() - 5 * MINUTE_IN_SECONDS ) );
		$won = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $name, (string) time() ) );
		// phpcs:enable
		if ( ! $won ) {
			return 'This booking is being updated right now. Wait a minute, then refresh the page.';
		}
		try {
			return $step( wc_get_order( $order->get_id() ) );
		} finally {
			$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/** @return string Problem to show, or '' when it worked. */
	public function confirm( WC_Order $order, bool $check_prices = true ): string {
		return $this->one_at_a_time( $order, fn( $fresh ) => $this->do_confirm( $fresh, $check_prices ) );
	}

	private function do_confirm( WC_Order $order, bool $check_prices ): string {
		if ( $order->is_paid() || $order->has_status( array( 'cancelled', 'refunded' ) ) ) {
			return 'This booking is already finished.';
		}
		foreach ( $order->get_items() as $item ) {
			if ( $check_prices && (float) $item->get_total() <= 0 && 'request' === SES_RC_Shop::mode( $item->get_product() ) ) {
				return 'Add a price for "' . $item->get_name() . '" first: press the pencil on that item, type the total, then Save.';
			}
		}
		if ( (float) $order->get_total() <= 0 ) {
			return 'This booking has no amount to pay yet.';
		}
		if ( ! self::can_charge( $order ) ) {
			return $this->send_pay_link( $order );
		}

		// Charge first, so the guest is never told "booked" when the card fails.
		WC_Stripe_Order_Handler::get_instance()->capture_payment( $order->get_id() );
		$order = wc_get_order( $order->get_id() );
		if ( self::is_authorized_only( $order ) ) {
			return 'The card could not be charged, so the booking is not confirmed. The order notes say why. Press Confirm to try again or to email a payment link.';
		}
		$order->update_status( 'processing', 'Booking confirmed and card charged.' );
		return '';
	}

	private function send_pay_link( WC_Order $order ): string {
		if ( ! self::stripe_ready() ) {
			return 'Stripe is switched off, so the guest could not pay. Switch it on first.';
		}
		$problem = $this->release( $order );
		if ( '' !== $problem ) {
			return $problem;
		}
		$order->update_meta_data( self::META_PAY_READY, 'yes' );
		$order->update_meta_data( self::META_LINK_SUM, $order->get_total() );
		$order->save();
		$order->update_status( 'pending', 'Booking confirmed. Payment link emailed to the guest.' );
		$main = self::main_order( $order );
		$this->mail_guest(
			$main ? $main : $order,
			$main ? 'Your booking changed: pay the extra' : 'Your gear is free: pay to lock it in',
			$main
				? array( 'We\'ve updated your booking, and it now costs a bit more.', sprintf( 'Pay the extra %s to keep it locked in.', self::money( $order->get_total() ) ) )
				: array( 'Good news, your gear is free on your dates.', sprintf( 'Pay %s to lock in your booking.', self::money( $order->get_total() ) ) ),
			'pay',
			$order->get_checkout_payment_url()
		);
		return '';
	}

	/** @return string Problem to show, or '' when it worked. */
	public function decline( WC_Order $order ): string {
		return $this->one_at_a_time( $order, fn( $fresh ) => $this->do_decline( $fresh ) );
	}

	private function do_decline( WC_Order $order ): string {
		if ( $order->is_paid() ) {
			return 'This booking is already paid. Use Refund instead.';
		}
		$problem = $this->release( $order );
		if ( '' !== $problem ) {
			return $problem;
		}
		$order->delete_meta_data( self::META_PAY_READY );
		$order->save();
		$order->update_status( 'cancelled', 'Booking declined.' );
		return '';
	}

	/** Let go of any card hold and unlink it from the order, so a later payment starts clean. */
	private function release( WC_Order $order ): string {
		$charge = $order->get_transaction_id();
		$intent = (string) $order->get_meta( '_stripe_intent_id' );
		$held   = self::is_held( $order );

		// Unlinked first: Stripe reports the release straight back, and the order would be marked refunded.
		$order->set_transaction_id( '' );
		$order->delete_meta_data( '_stripe_intent_id' );
		$order->delete_meta_data( '_stripe_charge_captured' );
		$order->save();
		if ( ! $held || '' === $intent ) {
			return '';
		}

		try {
			$result = WC_Stripe_API::request( array(), 'payment_intents/' . $intent . '/cancel' );
			$error  = $result->error->message ?? '';
		} catch ( Exception $e ) {
			$error = $e->getMessage();
		}
		if ( '' !== $error ) {
			$order->set_transaction_id( $charge );
			$order->update_meta_data( '_stripe_intent_id', $intent );
			$order->update_meta_data( '_stripe_charge_captured', 'no' );
			$order->save();
			return 'Stripe could not release the card hold, so nothing was changed: ' . $error;
		}
		$order->delete_meta_data( self::META_HOLD_END );
		$order->add_order_note( 'Card hold released.' );
		$order->save();
		return '';
	}

	/* ---------- Gear changed after the guest paid ---------- */

	/** The booking an extra payment belongs to, or null for a normal booking. */
	private static function main_order( WC_Order $order ): ?WC_Order {
		$id   = (int) $order->get_meta( self::META_EXTRA_FOR );
		$main = $id ? wc_get_order( $id ) : null;
		return $main instanceof WC_Order ? $main : null;
	}

	/** @return WC_Order[] */
	private static function extras( WC_Order $order ): array {
		return wc_get_orders( array( 'limit' => -1, 'type' => 'shop_order', 'meta_key' => self::META_EXTRA_FOR, 'meta_value' => (string) $order->get_id() ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
	}

	public static function unpaid_extra( WC_Order $order ): ?WC_Order {
		foreach ( self::extras( $order ) as $extra ) {
			if ( $extra->has_status( array( 'pending', 'failed' ) ) ) {
				return $extra;
			}
		}
		return null;
	}

	/**
	 * What the guest still owes (above 0) or is owed (below 0), from what they really paid.
	 * WooCommerce's own refunds are left out on purpose: those are separate decisions, such as goodwill.
	 */
	public static function difference( WC_Order $order ): float {
		if ( ! $order->is_paid() || ! $order->meta_exists( self::META_PAID ) || $order->get_meta( self::META_EXTRA_FOR ) || $order->meta_exists( self::META_CANCELLED ) ) {
			return 0.0;
		}
		$paid = (float) $order->get_meta( self::META_PAID ) - (float) $order->get_meta( self::META_RETURNED );
		foreach ( self::extras( $order ) as $extra ) {
			if ( $extra->is_paid() ) {
				$paid += (float) $extra->get_total() - (float) $extra->get_total_refunded();
			}
		}
		return round( (float) $order->get_total() - $paid, 2 );
	}

	private static function cancel_unpaid_extra( WC_Order $order ): void {
		$extra = self::unpaid_extra( $order );
		if ( $extra ) {
			$extra->delete_meta_data( self::META_PAY_READY );
			$extra->save();
			$extra->update_status( 'cancelled', 'The booking changed again, so this amount is no longer right.' );
			$order->add_order_note( 'The unpaid link for ' . self::money( $extra->get_total() ) . ' no longer works.' );
		}
	}

	/** @return string Problem to show, or '' when it worked. */
	public function send_extra_link( WC_Order $order ): string {
		return $this->one_at_a_time(
			$order,
			function ( WC_Order $order ): string {
				$sum = self::difference( $order );
				if ( $sum <= 0 ) {
					return 'There is nothing extra to pay.';
				}
				$extra = self::unpaid_extra( $order );
				if ( ! $extra || abs( (float) $extra->get_total() - $sum ) > 0.001 ) {
					self::cancel_unpaid_extra( $order );
					$fee = new WC_Order_Item_Fee();
					$fee->set_name( 'Extra for booking #' . $order->get_order_number() );
					$fee->set_tax_status( 'none' ); // The amount already includes GST.
					$fee->set_amount( (string) $sum );
					$fee->set_total( (string) $sum );
					$extra = wc_create_order( array( 'created_via' => 'ses-extra' ) );
					$extra->add_item( $fee );
					$extra->set_address( $order->get_address( 'billing' ), 'billing' );
					$extra->update_meta_data( self::META_GUEST, 'yes' );
					$extra->update_meta_data( self::META_EXTRA_FOR, (string) $order->get_id() );
					$extra->update_meta_data( '_ses_rc_queued', '1' ); // Never a Rentman request of its own.
					$extra->calculate_totals( false );
					$extra->save();
				}
				$problem = $this->send_pay_link( $extra );
				if ( '' === $problem ) {
					$order->add_order_note( 'Pay link for the extra ' . self::money( $sum ) . ' emailed to the guest (order #' . $extra->get_order_number() . ').' );
				}
				return $problem;
			}
		);
	}

	/** @return string Problem to show, or '' when it worked. */
	public function refund_difference( WC_Order $order ): string {
		return $this->one_at_a_time(
			$order,
			function ( WC_Order $order ): string {
				$sum = -self::difference( $order );
				if ( $sum <= 0 ) {
					return 'There is nothing to refund.';
				}
				$problem = $this->give_back( $order, $sum, 'Booking changed' );
				if ( '' !== $problem ) {
					return $problem;
				}
				$order = wc_get_order( $order->get_id() );
				$this->mail_guest( $order, 'Your booking changed: refund on its way', array( 'We\'ve updated your booking, and it now costs less.', sprintf( 'We\'ve refunded %s to your card. Your bank can take a few days to show it.', self::money( $sum ) ) ), 'changed' );
				$this->mail_team( $order, 'Refund sent', array( self::money( $sum ) . ' refunded to the guest\'s card.' ) );
				return '';
			}
		);
	}

	/** What can still go back to the card on this one payment. */
	private static function left( WC_Order $order ): float {
		return max( 0.0, round( (float) $order->get_meta( self::META_PAID ) - (float) $order->get_meta( self::META_RETURNED ) - self::refunded_in_woo( $order ), 2 ) );
	}

	/** Refunds staff made in WooCommerce itself. Ours are already counted in META_RETURNED. */
	private static function refunded_in_woo( WC_Order $order ): float {
		$sum = 0.0;
		foreach ( $order->get_refunds() as $refund ) {
			$sum += 'yes' === $refund->get_meta( '_ses_refund' ) ? 0.0 : (float) $refund->get_amount();
		}
		return $sum;
	}

	/**
	 * Write a refund that Stripe already made into WooCommerce, so its sales reports are right.
	 * Moves no money, sends no WooCommerce email and leaves the order's status alone.
	 *
	 * Only for cancelled bookings: "Refund the difference" has already lowered the order's total.
	 */
	private static function record_refund( WC_Order $order, float $sum, string $reason ): void {
		$mark = static fn( $refund ) => $refund->update_meta_data( '_ses_refund', 'yes' );
		$mute = array( 'woocommerce_email_enabled_customer_refunded_order', 'woocommerce_email_enabled_customer_partially_refunded_order' );
		add_action( 'woocommerce_create_refund', $mark );
		add_filter( 'woocommerce_order_fully_refunded_status', '__return_false', 99 );
		foreach ( $mute as $hook ) {
			add_filter( $hook, '__return_false', 99 );
		}
		$result = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => wc_format_decimal( $sum, 2 ), 'reason' => $reason, 'refund_payment' => false, 'restock_items' => false ) );
		remove_action( 'woocommerce_create_refund', $mark );
		remove_filter( 'woocommerce_order_fully_refunded_status', '__return_false', 99 );
		foreach ( $mute as $hook ) {
			remove_filter( $hook, '__return_false', 99 );
		}
		if ( is_wp_error( $result ) ) {
			$order->add_order_note( 'The refund went through, but WooCommerce\'s reports could not record it: ' . $result->get_error_message() );
		}
	}

	/** Send money back on one payment, and remember it. @return string Problem to show, or '' when it worked. */
	private function give_back( WC_Order $order, float $sum, string $reason ): string {
		$gateway  = WC()->payment_gateways()->payment_gateways()['stripe'] ?? null;
		$returned = (float) $order->get_meta( self::META_RETURNED );
		if ( ! $gateway ) {
			return 'Stripe is switched off, so nothing was refunded.';
		}
		if ( $sum > self::left( $order ) ) {
			return sprintf( 'Only %s can go back on this payment. Refund the guest\'s extra payment from its own order instead.', self::money( self::left( $order ) ) );
		}
		// Same key for the same refund: if Stripe's answer gets lost, pressing again can't pay it twice.
		$key    = static fn( $k, $request ) => is_array( $request ) && isset( $request['charge'] ) ? 'ses-refund-' . $order->get_id() . '-' . $order->get_transaction_id() . '-' . $returned . '-' . $sum : $k;
		add_filter( 'wc_stripe_idempotency_key', $key, 10, 2 );
		$result = $gateway->process_refund( $order->get_id(), $sum, $reason );
		remove_filter( 'wc_stripe_idempotency_key', $key, 10 );
		if ( true !== $result ) {
			$why = is_wp_error( $result ) ? trim( strtok( $result->get_error_message(), "\n" ) ) : '';
			$why = '' === $why || str_contains( $why, 'WP_Error' ) ? 'Stripe did not answer. Try again in a minute.' : $why;
			return 'The refund did not go through: ' . $why;
		}
		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( self::META_RETURNED, wc_format_decimal( $returned + $sum, 2 ) );
		$order->save();
		return '';
	}

	/* ---------- Cancelled after the guest paid ---------- */

	/** The booking's own payment, then any extras paid later. @return WC_Order[] */
	private static function payments( WC_Order $order ): array {
		return array_merge( array( $order ), array_filter( self::extras( $order ), static fn( $extra ) => $extra->is_paid() ) );
	}

	/** Everything the guest has paid for this booking that we still hold. */
	public static function refundable( WC_Order $order ): float {
		return round( array_sum( array_map( array( self::class, 'left' ), self::payments( $order ) ) ), 2 );
	}

	/** What was given back when this booking was cancelled, or null while nobody has decided. */
	public static function cancel_refund( WC_Order $order ): ?float {
		return $order->meta_exists( self::META_CANCELLED ) ? (float) $order->get_meta( self::META_CANCELLED ) : null;
	}

	/**
	 * Give back all or part of a cancelled booking. 0 = keep it all, and close the booking.
	 *
	 * @return string Problem to show, or '' when it worked.
	 */
	public function refund_cancelled( WC_Order $order, float $sum ): string {
		return $this->one_at_a_time(
			$order,
			function ( WC_Order $order ) use ( $sum ): string {
				if ( ! $order->is_paid() || 'cancelled' !== $order->get_meta( SES_RC_Watch::META_STATE ) || null !== self::cancel_refund( $order ) ) {
					return 'There is no cancelled booking to refund here.';
				}
				if ( $sum < 0 || $sum > self::refundable( $order ) ) {
					return sprintf( 'You can refund up to %s.', self::money( self::refundable( $order ) ) );
				}
				$to_go = round( $sum, 2 );
				foreach ( self::payments( $order ) as $payment ) {
					$part = min( $to_go, self::left( $payment ) );
					if ( $part <= 0 ) {
						continue;
					}
					$problem = $this->give_back( $payment, $part, 'Booking cancelled' );
					if ( '' !== $problem ) {
						$done = round( $sum - $to_go, 2 );
						return $done > 0 ? self::money( $done ) . ' was refunded, but not the other ' . self::money( $to_go ) . '. ' . $problem : $problem;
					}
					self::record_refund( $payment, $part, 'Booking cancelled' );
					$to_go = round( $to_go - $part, 2 );
				}
				$order = wc_get_order( $order->get_id() );
				$order->update_meta_data( self::META_CANCELLED, wc_format_decimal( $sum, 2 ) );
				$order->save();
				$this->mail_guest(
					$order,
					'Your booking is cancelled',
					array(
						'We\'ve cancelled your booking.',
						$sum > 0
							? sprintf( 'We\'ve refunded %s to your card. Your bank can take a few days to show it.', self::money( $sum ) )
							: 'No refund has been made. Reply to this email if you have a question about that.',
					),
					'cancelled'
				);
				$this->mail_team( $order, $sum > 0 ? 'Cancelled booking refunded' : 'Cancelled booking closed, no refund', array( $sum > 0 ? self::money( $sum ) . ' refunded to the guest\'s card.' : 'Nothing was refunded.', 'The guest has been emailed.' ) );
				return '';
			}
		);
	}

	/* ---------- Answers from Rentman ---------- */

	/** The order's lines and total already match Rentman when this runs. */
	public function rentman_confirmed( $order, $total ): void {
		$order = $order instanceof WC_Order ? wc_get_order( $order->get_id() ) : null;
		if ( ! self::is_guest_order( $order ) || $order->is_paid() ) {
			return;
		}
		if ( $order->has_status( array( 'cancelled', 'refunded' ) ) ) {
			$this->mail_team( $order, 'ACTION NEEDED: confirmed in Rentman, but cancelled on the website', array( 'Nothing was charged. Ask the guest to book again, or cancel the job in Rentman.' ) );
			return;
		}
		if ( (float) $total <= 0 || abs( (float) $order->get_total() - (float) $total ) > 0.011 ) {
			$this->mail_team( $order, 'ACTION NEEDED: confirmed in Rentman, but not charged', array( sprintf( 'The Rentman price (%s with GST) and the website order (%s) don\'t match, so nothing was charged.', self::money( $total ), self::money( $order->get_total() ) ), 'Open the order, check the price and press Confirm.' ) );
			return;
		}
		if ( self::pay_ready( $order ) && abs( (float) $order->get_meta( self::META_LINK_SUM ) - (float) $total ) < 0.011 ) {
			return; // The guest already has a link for this amount.
		}
		$problem = $this->confirm( $order, false );
		$order   = wc_get_order( $order->get_id() );
		if ( '' !== $problem ) {
			$this->mail_team( $order, 'ACTION NEEDED: confirmed in Rentman, but not charged', array( $problem ) );
		} elseif ( $order->is_paid() ) {
			$this->mail_team( $order, 'Booking confirmed, card charged', array( 'Charged: ' . self::money( $order->get_total() ) ) );
		} else {
			$this->mail_team( $order, 'Booking confirmed, waiting for the guest to pay', array( 'There was no card hold big enough to use, so nothing was charged.', 'The guest has been emailed a link to pay ' . self::money( $order->get_total() ) . '. You\'ll get an email when they pay.' ) );
		}
	}

	public function rentman_cancelled( $order, $why = '' ): void {
		$order = $order instanceof WC_Order ? wc_get_order( $order->get_id() ) : null;
		if ( ! self::is_guest_order( $order ) || $order->has_status( array( 'cancelled', 'refunded' ) ) ) {
			return;
		}
		if ( $order->is_paid() ) {
			self::cancel_unpaid_extra( $order );
			$this->mail_team( $order, 'ACTION NEEDED: cancelled in Rentman after the guest paid', array( 'Nothing was refunded. Open the booking and press Refund to choose how much goes back.' ) );
			return;
		}
		$problem = $this->decline( $order );
		$this->mail_team( $order, '' === $problem ? 'Booking cancelled, nothing charged' : 'ACTION NEEDED: cancelled in Rentman, but not on the website', array( '' === $problem ? 'Any card hold has been released and the guest has been told.' : $problem ) );
	}

	/** Money waits for a button; only a link for an old amount is stopped here. */
	public function rentman_changed( $order ): void {
		$order = $order instanceof WC_Order ? wc_get_order( $order->get_id() ) : null;
		$extra = self::is_guest_order( $order ) ? self::unpaid_extra( $order ) : null;
		if ( $extra && abs( self::difference( $order ) - (float) $extra->get_total() ) > 0.001 ) {
			self::cancel_unpaid_extra( $order );
		}
	}

	/* ---------- Order screen ---------- */

	public function meta_box( $screen, $post_or_order = null ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : ( $post_or_order instanceof WP_Post && 'shop_order' === $post_or_order->post_type ? wc_get_order( $post_or_order->ID ) : null );
		if ( self::is_guest_order( $order ) ) {
			add_meta_box( 'ses-rc-guest', 'Guest booking', function () use ( $order ) { $this->render_box( $order ); }, $screen, 'side', 'high' );
		}
	}

	public function render_box( WC_Order $order ): void {
		$total = self::money( $order->get_total() );
		$text  = '';
		$yes   = '';
		$main  = self::main_order( $order );
		if ( $main ) {
			echo '<p>Extra for <a href="' . esc_url( $main->get_edit_order_url() ) . '">booking #' . esc_html( $main->get_order_number() ) . '</a></p>';
		}
		if ( $order->is_paid() ) {
			$this->render_paid( $order );
		} elseif ( $order->has_status( array( 'cancelled', 'refunded' ) ) ) {
			$text = '<strong>Closed. Nothing is held on the card.</strong>';
		} elseif ( self::pay_ready( $order ) ) {
			$text = '<strong>Waiting for the guest to pay ' . $total . '</strong><br>The payment link has been emailed.';
			$yes  = 'Email the link again';
		} elseif ( self::can_charge( $order ) ) {
			$until = (int) $order->get_meta( self::META_HOLD_END );
			$text  = '<strong>' . self::money( $order->get_meta( self::META_HOLD_SUM ) ) . ' is held on the card</strong><br>Runs out ' . self::when( $until ) . ' (' . human_time_diff( time(), $until ) . ' left).';
			$yes   = 'Confirm and charge ' . $total;
		} elseif ( self::is_held( $order ) ) {
			$text = '<strong>The total (' . $total . ') needs a new payment</strong><br>The hold on the card can\'t be used. Confirm releases it and emails the guest a link to pay.';
			$yes  = 'Confirm and email payment link';
		} elseif ( $order->get_meta( '_ses_guest_received' ) ) {
			$text = '<strong>' . ( $order->get_meta( self::META_HOLD_END ) ? 'The card hold ran out. Nothing was charged.' : 'No card held: price on request' ) . '</strong><br>Check the prices, then Confirm to email the guest a link to pay.';
			$yes  = 'Confirm and email payment link';
		} else {
			$text = 'The guest has not finished checkout.';
		}
		if ( '' !== $text ) {
			echo '<p>' . wp_kses_post( $text ) . '</p>';
		}
		if ( '' !== $yes ) {
			echo '<p><button type="submit" name="ses_guest_do" value="confirm" class="button button-primary" style="width:100%">' . esc_html( wp_strip_all_tags( $yes ) ) . '</button></p>'
				. '<p><button type="submit" name="ses_guest_do" value="decline" class="button" style="width:100%" onclick="return confirm(\'Decline this booking? The guest will be emailed.\')">Decline</button></p>';
		}
		$abn = self::abn( $order );
		if ( '' !== $abn ) {
			echo '<p>ABN: ' . esc_html( $abn ) . '</p>';
		}
		if ( class_exists( 'WC_Stripe_Mode' ) && WC_Stripe_Mode::is_test() ) {
			echo '<p style="color:#646970">Stripe test mode: no real money.</p>';
		}
	}

	private function render_paid( WC_Order $order ): void {
		if ( null !== self::cancel_refund( $order ) ) {
			echo '<p><strong>Cancelled. Refunded: ' . esc_html( self::money( self::cancel_refund( $order ) ) ) . '</strong></p>';
			return;
		}
		$owed  = self::difference( $order );
		$extra = self::unpaid_extra( $order );
		if ( abs( $owed ) < 0.01 ) {
			echo '<p><strong style="color:#0BA14B">Booked and paid: ' . esc_html( self::money( $order->get_total() ) ) . '</strong></p>';
			return;
		}
		$sum = self::money( abs( $owed ) );
		if ( $owed > 0 ) {
			$text   = $extra ? 'Waiting for the guest to pay the extra ' . $sum : 'The booking changed. The guest owes ' . $sum . ' more.';
			$value  = 'extra';
			$button = $extra ? 'Email the link again' : 'Send pay link for the extra ' . $sum;
			$ask    = '';
		} else {
			$text   = 'The booking changed. The guest paid ' . $sum . ' too much.';
			$value  = 'refund';
			$button = 'Refund the difference: ' . $sum;
			$ask    = 'Refund ' . $sum . ' to the guest\'s card? This can\'t be undone.';
		}
		echo '<p><strong>' . esc_html( $text ) . '</strong></p><p><button type="submit" name="ses_guest_do" value="' . esc_attr( $value ) . '" class="button button-primary" style="width:100%"'
			. ( '' !== $ask ? ' onclick="return confirm(' . esc_attr( wp_json_encode( $ask ) ) . ')"' : '' ) . '>' . esc_html( $button ) . '</button></p>';
	}

	public function handle_button( $order_id ): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verifies the order screen nonce before this hook.
		$do    = sanitize_key( wp_unslash( $_POST['ses_guest_do'] ?? '' ) );
		$order = wc_get_order( $order_id );
		$steps = array(
			'confirm' => 'confirm',
			'decline' => 'decline',
			'extra'   => 'send_extra_link',
			'refund'  => 'refund_difference',
		);
		if ( ! isset( $steps[ $do ] ) || ! self::is_guest_order( $order ) ) {
			return;
		}
		SES_RC_Email::$by = wp_get_current_user()->display_name;
		$problem          = $this->{ $steps[ $do ] }( $order );
		if ( '' !== $problem ) {
			WC_Admin_Meta_Boxes::add_error( $problem );
		}
	}

	/* ---------- Emails ---------- */

	private static function money( $amount ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount ) ), ENT_QUOTES, 'UTF-8' );
	}

	private static function when( int $time ): string {
		return wp_date( 'D j M, g:ia', $time );
	}

	/** The money on a booking for team emails: label => amount. The last one is shown big. */
	public static function sums( WC_Order $order ): array {
		$total = (float) $order->get_total();
		if ( ! self::is_guest_order( $order ) ) {
			return $total > 0 ? array( 'Total, on account' => $total ) : array();
		}
		if ( $order->get_meta( '_ses_guest_confirmed' ) ) {
			$paid = 0.0;
			$back = 0.0;
			foreach ( self::payments( $order ) as $payment ) {
				$paid += (float) $payment->get_meta( self::META_PAID );
				$back += (float) $payment->get_meta( self::META_RETURNED ) + self::refunded_in_woo( $payment );
			}
			return $back > 0 ? array( 'Paid' => $paid, 'Refunded' => $back, 'Kept' => $paid - $back ) : array( 'Paid' => $paid );
		}
		if ( $total <= 0 ) {
			return array();
		}
		if ( $order->has_status( array( 'cancelled', 'refunded' ) ) ) {
			return array( 'Total, not charged' => $total );
		}
		$held = (float) $order->get_meta( self::META_HOLD_SUM );
		$end  = (int) $order->get_meta( self::META_HOLD_END );
		return $held > 0 && $end > time() ? array( 'Total' => $total, 'Held on their card until ' . self::when( $end ) => $held ) : array( 'Total, not paid yet' => $total );
	}

	/** Plain lines about the booking, for Rentman. */
	public static function summary( WC_Order $order ): string {
		$hire = SES_RC_Shop::hire_details( $order );
		$days = $hire['start'] && $hire['end'] ? (int) $hire['start']->diff( $hire['end'] )->days + 1 : 0;
		$line = 'Guest booking, no account. Website total: ' . self::money( $order->get_total() ) . ( $days ? ' for ' . $days . ( 1 === $days ? ' day' : ' days' ) : '' ) . '.';
		$end  = (int) $order->get_meta( self::META_HOLD_END );
		return $line . ( $end ? ' Card held until ' . self::when( $end ) . ', not charged yet.' : ' No card held.' );
	}

	/**
	 * @param string $stage Where the booking is up to: received, pay, booked, changed or cancelled.
	 */
	private function mail_guest( WC_Order $order, string $subject, array $lines, string $stage, string $pay_url = '' ): void {
		$badges = array( 'received' => 'Checking your gear', 'pay' => 'Payment needed', 'booked' => 'Confirmed', 'changed' => 'Updated', 'cancelled' => 'Cancelled' );
		$steps  = array( 'received' => 1, 'pay' => 1, 'booked' => 2, 'changed' => 2 );
		$total  = (float) $order->get_total();
		$priced = $total > 0 && ( '' !== $pay_url || $order->is_paid() || ! self::has_request_item( $order ) );
		$sums   = array();
		if ( $priced && 'cancelled' !== $stage ) {
			$gst = SES_RC_Shop::gst( $total );
			if ( $gst > 0 ) {
				$sums['GST (10%), included in the total'] = $gst;
			}
			$held = 'received' === $stage && (float) $order->get_meta( self::META_HOLD_SUM ) > 0;
			$guest = self::is_guest_order( $order ); // Only guests pay here; account customers pay later.
			$sums[ $guest && 'booked' === $stage ? 'Total paid' : ( $held ? 'Total, held on your card' : ( $guest && ( 'changed' === $stage || $order->is_paid() ) ? 'New total for the booking' : 'Total' ) ) ] = $total;
		} elseif ( null !== self::cancel_refund( $order ) ) {
			$sums = array( 'Refunded' => self::cancel_refund( $order ) );
		}

		$html = SES_RC_Email::text( $order->get_billing_first_name(), $lines );
		if ( '' !== $pay_url ) {
			$html .= SES_RC_Email::button( $pay_url, 'Pay now' );
		}
		if ( isset( $steps[ $stage ] ) ) {
			$html .= SES_RC_Email::steps( 'pay' === $stage && $order->is_paid() ? 2 : $steps[ $stage ] ); // Paying an extra on a booking that is already confirmed.
		}
		$html .= SES_RC_Email::booking( $order, $sums, $priced && 'cancelled' !== $stage );
		$mail  = SES_RC_Settings::notify_email();
		if ( $sums ) {
			$html .= SES_RC_Email::small( 'This is a booking summary, not a tax invoice.' );
		}
		if ( '' !== SES_RC_Terms::agreed( $order ) && SES_RC_Terms::page() ) {
			$html .= SES_RC_Email::small( '<a href="' . esc_url( get_permalink( SES_RC_Terms::page() ) ) . '" style="color:' . SES_RC_Email::PINK . '">Read the hire terms you agreed to</a>' );
		}
		if ( self::is_guest_order( $order ) ) {
			$html .= SES_RC_Email::small( 'Want your details deleted after your hire? Email <a href="' . esc_url( 'mailto:' . $mail ) . '" style="color:#6b6468">' . esc_html( $mail ) . '</a>.' );
		}
		SES_RC_Email::send( $order->get_billing_email(), $subject . ' (#' . $order->get_order_number() . ')', $subject, $html, $badges[ $stage ] ?? '', (string) $order->get_order_number() );
	}

	private function mail_team( WC_Order $order, string $subject, array $lines ): void {
		SES_RC_Email::team( $subject, $lines, $order );
	}
}
