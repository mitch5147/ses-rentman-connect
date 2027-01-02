<?php
/**
 * Pickup or delivery at checkout: which one, a preferred time, and who to call on the day.
 *
 * There is no delivery price here yet, so customers are told before they book that we confirm it first.
 * Staff add it under Transport in the Rentman project. The website reads the project's total, transport included,
 * so a dearer total than the card hold becomes a pay link and nobody is charged for delivery without seeing it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Delivery {

	const FIELD_HOW   = 'ses/delivery';
	const FIELD_TIME  = 'ses/delivery-time';
	const FIELD_NAME  = 'ses/day-contact';
	const FIELD_PHONE = 'ses/day-phone';

	const TRY_HOOK   = 'ses_rc_try_transport';
	const TRY_OPTION = 'ses_rc_transport_try';

	private SES_RC_API $api;

	public function __construct( SES_RC_API $api ) {
		$this->api = $api;
	}

	public function register(): void {
		add_action( 'woocommerce_init', array( $this, 'add_fields' ), 20 ); // After the dates and address, before the terms.
		add_action( 'woocommerce_blocks_validate_location_order_fields', array( $this, 'validate' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'forget' ), 30 );
		add_action( self::TRY_HOOK, array( $this, 'try_transport' ) );
	}

	/** Saved value => what it says on the form. */
	private static function times(): array {
		$times = array( 'any' => 'Any time' );
		for ( $hour = 6; $hour <= 20; $hour++ ) {
			$times[ sprintf( '%02d:00', $hour ) ] = gmdate( 'g:ia', $hour * HOUR_IN_SECONDS );
		}
		return $times + array( 'other' => 'Another time (add it in your note)' );
	}

	public function add_fields(): void {
		// Pay links are for bookings that are already made.
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) || SES_RC_Guest::is_pay_page() ) {
			return;
		}
		$options = static fn( array $list ): array => array_map( static fn( $value, $label ) => compact( 'value', 'label' ), array_keys( $list ), $list );
		$fields  = array(
			self::FIELD_HOW   => array( 'Pickup or delivery', true, $options( array( 'pickup' => 'I\'ll pick up and return the gear', 'delivery' => 'Please deliver and collect the gear' ) ) ),
			self::FIELD_TIME  => array( 'Preferred time on the first day', true, $options( self::times() ) ),
			self::FIELD_NAME  => array( 'Contact on the day, if it\'s not you', false, null ),
			self::FIELD_PHONE => array( 'Their mobile number', false, null ),
		);
		foreach ( $fields as $id => list( $label, $required, $list ) ) {
			woocommerce_register_additional_checkout_field(
				array(
					'id'       => $id,
					'label'    => $label,
					'location' => 'order',
					'type'     => $list ? 'select' : 'text',
					'required' => $required,
				) + ( $list ? array( 'options' => $list ) : array() )
			);
		}
	}

	public function validate( WP_Error $errors, $fields ): void {
		$name  = trim( (string) ( $fields[ self::FIELD_NAME ] ?? '' ) );
		$phone = preg_replace( '/\D/', '', (string) ( $fields[ self::FIELD_PHONE ] ?? '' ) );
		if ( '' !== $name && strlen( $phone ) < 8 ) {
			$errors->add( 'ses_day_phone', 'Please add a mobile number for your contact on the day.' );
		} elseif ( '' === $name && '' !== $phone ) {
			$errors->add( 'ses_day_name', 'Please add the name of your contact on the day.' );
		}
	}

	/** WooCommerce fills in the last answers next time. An old contact or a delivery nobody asked for would slip through. */
	public function forget(): void {
		if ( ! WC()->customer ) {
			return;
		}
		foreach ( array( self::FIELD_HOW, self::FIELD_TIME, self::FIELD_NAME, self::FIELD_PHONE ) as $field ) {
			WC()->customer->delete_meta_data( '_wc_other/' . $field );
		}
		WC()->customer->save();
	}

	/* ---------- What the customer chose ---------- */

	private static function saved( WC_Order $order, string $field ): string {
		return trim( (string) $order->get_meta( '_wc_other/' . $field ) );
	}

	/** 'pickup', 'delivery' or '' on bookings from before we asked. */
	public static function how( WC_Order $order ): string {
		$how = self::saved( $order, self::FIELD_HOW );
		return in_array( $how, array( 'pickup', 'delivery' ), true ) ? $how : '';
	}

	/** "Delivery, around 8:00am" or ''. */
	public static function choice( WC_Order $order ): string {
		$how = self::how( $order );
		return '' === $how ? '' : ucfirst( $how ) . ', ' . self::time( $order );
	}

	/** Delivery was asked for and the booking has no price for it yet: once confirmed, Rentman's transport is a line on it. */
	public static function unpriced( WC_Order $order ): bool {
		return 'delivery' === self::how( $order ) && ! $order->is_paid() && ! $order->get_fees() && ! $order->has_status( array( 'cancelled', 'refunded' ) );
	}

	private static function time( WC_Order $order ): string {
		$time  = self::saved( $order, self::FIELD_TIME );
		$words = array( 'any' => 'any time', 'other' => 'time in the note' );
		return $words[ $time ] ?? ( isset( self::times()[ $time ] ) ? 'around ' . self::times()[ $time ] : 'no time given' );
	}

	/** @return array{0:string,1:string} Name and number, both '' when it's the person who booked. */
	public static function contact( WC_Order $order ): array {
		return array( self::saved( $order, self::FIELD_NAME ), self::saved( $order, self::FIELD_PHONE ) );
	}

	/** For Rentman's remark, which is the only place on a project request it can go. Gear lines are for gear. */
	public static function remark( WC_Order $order ): array {
		$how = self::how( $order );
		if ( '' === $how ) {
			return array();
		}
		list( $name, $phone ) = self::contact( $order );
		return array_filter(
			array(
				'delivery' === $how ? 'DELIVERY WANTED, ' . self::time( $order ) . ' on the first day. No price given yet: add it under Transport in the project.' : 'PICKUP, ' . self::time( $order ) . ' on the first day.',
				'' !== $name ? 'Contact on the day: ' . $name . ' ' . $phone : '',
			)
		);
	}

	/** The last step for the customer. */
	public static function event_line( WC_Order $order ): string {
		$how = self::how( $order );
		if ( '' === $how ) {
			return 'We\'ll be in touch about pick-up or delivery.';
		}
		return 'pickup' === $how ? 'You\'re picking up the gear. We\'ll be in touch to lock in the time.' : 'We\'re delivering the gear. We\'ll be in touch to lock in the time.';
	}

	/* ---------- Rentman's own delivery prices ---------- */

	/**
	 * Reads Rentman's transport functions and price rates, and keeps what came back in the option ses_rc_transport_try.
	 * wp cron event schedule ses_rc_try_transport now
	 */
	public function try_transport(): void {
		$out  = array();
		$list = $this->api->get( '/defaultfunctions?limit=300' );
		$out['functions'] = is_wp_error( $list ) ? $list->get_error_code() : array_values(
			array_map(
				static fn( $row ) => array_intersect_key( $row, array_flip( array( 'id', 'name', 'name_external', 'type', 'price_rate', 'price_travel', 'price_other', 'distance', 'twoway', 'use_distance_from_location' ) ) ),
				array_filter( $list['data'] ?? array(), static fn( $row ) => 'transport_function' === ( $row['type'] ?? '' ) )
			)
		);
		$list = $this->api->get( '/rates?limit=300' );
		// Only what customers are charged. What the crew is paid stays in Rentman.
		$out['rates'] = is_wp_error( $list ) ? $list->get_error_code() : array_values( array_filter( $list['data'] ?? array(), static fn( $row ) => 'price' === ( $row['type'] ?? '' ) && ! empty( $row['active'] ) ) );
		update_option( self::TRY_OPTION, $out, false );
	}
}
