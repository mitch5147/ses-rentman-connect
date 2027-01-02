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
	const FIELD_WHERE = 'ses/delivery-access';
	const FIELD_TIME  = 'ses/delivery-time';
	const FIELD_NAME  = 'ses/day-contact';
	const FIELD_PHONE = 'ses/day-phone';

	const TRY_HOOK   = 'ses_rc_try_sizes';
	const TRY_OPTION = 'ses_rc_sizes_try';

	/** Delivery prices only go as far as the ground floor or a loading dock. Anything else needs crew. */
	const ACCESS = array( 'ground' => 'Ground floor or loading dock', 'carry' => 'Stairs, a lift or a long carry' );

	private SES_RC_API $api;

	public function __construct( SES_RC_API $api ) {
		$this->api = $api;
	}

	public function register(): void {
		add_action( 'woocommerce_init', array( $this, 'add_fields' ), 20 ); // After the dates and address, before the terms.
		add_action( 'woocommerce_blocks_validate_location_order_fields', array( $this, 'validate' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'forget' ), 30 );
		add_action( self::TRY_HOOK, array( $this, 'try_sizes' ) );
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
			self::FIELD_WHERE => array( 'Where do we unload?', true, $options( self::ACCESS ) ),
			self::FIELD_TIME  => array( 'Preferred time on the first day', true, $options( self::times() ) ),
			self::FIELD_NAME  => array( 'Other contact on the day', false, null ),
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
				) + ( $list ? array( 'options' => $list ) : array() ) + ( self::FIELD_WHERE === $id ? array( 'hidden' => self::unless_delivery() ) : array() )
			);
		}
	}

	/** WooCommerce's rule for hiding a field: everything but delivery. A hidden field isn't required. */
	private static function unless_delivery(): array {
		$field = static fn( array $rule ): array => array( 'type' => 'object', 'properties' => array( 'checkout' => array( 'type' => 'object', 'properties' => array( 'additional_fields' => array( 'type' => 'object', 'properties' => array( self::FIELD_HOW => $rule ) ) ) ) ) );
		return $field( array( 'not' => array( 'const' => 'delivery' ) ) );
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
		foreach ( array( self::FIELD_HOW, self::FIELD_WHERE, self::FIELD_TIME, self::FIELD_NAME, self::FIELD_PHONE ) as $field ) {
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

	/** "Ground floor or loading dock", or that it needs crew. '' for a pickup. */
	public static function access( WC_Order $order ): string {
		$where = 'delivery' === self::how( $order ) ? self::saved( $order, self::FIELD_WHERE ) : '';
		return ( self::ACCESS[ $where ] ?? '' ) . ( 'carry' === $where ? ' (extra crew)' : '' );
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
				'' !== self::access( $order ) ? 'Unloading: ' . self::access( $order ) . ( 'carry' === self::saved( $order, self::FIELD_WHERE ) ? '. Add crew to the project.' : '' ) : '',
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

	/* ---------- Size of the gear ---------- */

	/**
	 * Does Rentman know how heavy and big the webshop gear is? Keeps the answer in the option ses_rc_sizes_try.
	 * wp cron event schedule ses_rc_try_sizes now
	 */
	public function try_sizes(): void {
		$list = $this->api->get_all( 'equipment', array( 'id', 'name', 'in_shop', 'in_archive', 'is_combination', 'weight', 'volume', 'length', 'width', 'height' ) );
		if ( is_wp_error( $list ) ) {
			update_option( self::TRY_OPTION, $list->get_error_code(), false );
			return;
		}
		$list = array_filter( $list, static fn( $row ) => ! empty( $row['in_shop'] ) && empty( $row['in_archive'] ) );
		$has  = static fn( string $key ): int => count( array_filter( $list, static fn( $row ) => (float) ( $row[ $key ] ?? 0 ) > 0 ) );
		$out  = array( 'items' => count( $list ), 'weight' => $has( 'weight' ), 'volume' => $has( 'volume' ), 'length' => $has( 'length' ), 'kits' => $has( 'is_combination' ), 'sample' => array() );
		foreach ( array_slice( array_filter( $list, static fn( $row ) => (float) ( $row['weight'] ?? 0 ) > 0 || ! empty( $row['is_combination'] ) ), 0, 30 ) as $row ) {
			$out['sample'][] = $row['name'] . ': ' . ( $row['weight'] ?? '-' ) . ' / ' . ( $row['volume'] ?? '-' ) . ( empty( $row['is_combination'] ) ? '' : ' kit' );
		}
		$place = json_decode( wp_remote_retrieve_body( wp_remote_get( add_query_arg( array( 'text' => rawurlencode( '16 Carrington Road, Marrickville NSW 2204' ), 'filter' => 'countrycode:au', 'limit' => 1, 'format' => 'json', 'apiKey' => rawurlencode( SES_RC_Places::key() ) ), 'https://api.geoapify.com/v1/geocode/search' ), array( 'headers' => array( 'Referer' => home_url( '/' ), 'Origin' => home_url() ) ) ) ), true )['results'][0] ?? array();
		$out['depot'] = array_intersect_key( $place, array_flip( array( 'formatted', 'lat', 'lon' ) ) );
		update_option( self::TRY_OPTION, $out, false );
	}
}
