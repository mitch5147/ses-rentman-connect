<?php
/**
 * Pickup or delivery at checkout: which one, a preferred time, and who to call on the day.
 *
 * Small orders to Sydney CBD or near our warehouse get a price straight away, as their own line in the total.
 * For anything else, customers are told before they book that it costs extra and we confirm the price first.
 * Either way staff add it under Transport in the Rentman project. The website reads the project's total, transport
 * included, so a dearer total than the card hold becomes a pay link and nobody is charged without seeing the price.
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

	/** Delivery prices only go as far as the ground floor or a loading dock. Anything else needs crew. */
	const ACCESS = array( 'ground' => 'Ground floor or loading dock', 'carry' => 'Stairs, a lift or a long carry' );

	const SESSION = 'ses_rc_delivery';
	const KEY     = 'ses-delivery';

	/** Our warehouse, 16 Carrington Road, Marrickville (Geoapify, 2 January 2027). */
	const DEPOT = array( -33.919272, 151.156485 );

	/** What a booking being sent says, which beats what the page told us earlier. */
	private static array $posted = array();

	public function register(): void {
		add_action( 'woocommerce_init', array( $this, 'add_fields' ), 20 ); // After the dates and address, before the terms.
		add_action( 'woocommerce_blocks_validate_location_order_fields', array( $this, 'validate' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'forget' ), 30 );
		add_action( 'woocommerce_init', array( $this, 'talk_to_checkout' ) );
		add_filter( 'rest_pre_dispatch', array( $this, 'read_answers' ), 10, 3 );
		add_action( 'woocommerce_cart_emptied', static fn() => WC()->session && WC()->session->set( self::SESSION, null ) );
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'add_price' ) );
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

	/* ---------- The price ---------- */

	/** The checkout page tells us the answers as they're picked, and gets the price or the reason there isn't one. */
	public function talk_to_checkout(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => self::KEY,
				'callback'  => static function ( $data ) {
					WC()->session->set( self::SESSION, self::clean( (array) $data ) );
				},
			)
		);
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'cart',
				'namespace'       => self::KEY,
				'data_callback'   => array( self::class, 'quote' ),
				'schema_callback' => static fn() => array(
					'price' => array( 'description' => 'Delivery and collection, with GST. 0 = not priced.', 'type' => 'number', 'readonly' => true ),
					'why'   => array( 'description' => 'Why there is no price.', 'type' => 'string', 'readonly' => true ),
					'area'  => array( 'description' => 'Where the price is for.', 'type' => 'string', 'readonly' => true ),
				),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	private static function clean( array $data ): array {
		$how   = $data['how'] ?? '';
		$where = $data['where'] ?? '';
		return array(
			'how'   => in_array( $how, array( 'pickup', 'delivery' ), true ) ? $how : '',
			'where' => is_string( $where ) && isset( self::ACCESS[ $where ] ) ? $where : '',
		);
	}

	public function read_answers( $result, $server, $request ) {
		$fields = $request['additional_fields'] ?? null;
		if ( is_array( $fields ) && isset( $fields[ self::FIELD_HOW ] ) && preg_match( '~^/wc/store(/v1)?/checkout$~', $request->get_route() ) ) {
			self::$posted = self::clean( array( 'how' => $fields[ self::FIELD_HOW ], 'where' => $fields[ self::FIELD_WHERE ] ?? '' ) );
		}
		return $result;
	}

	/** @return array{price:float,why:string,area:string} */
	public static function quote(): array {
		$no    = static fn( string $why ): array => array( 'price' => 0.0, 'why' => $why, 'area' => '' );
		$saved = self::$posted ?: ( WC()->session ? WC()->session->get( self::SESSION ) : null );
		if ( ! is_array( $saved ) || 'delivery' !== $saved['how'] || ! WC()->cart ) {
			return $no( '' );
		}
		if ( 'carry' === $saved['where'] ) {
			return $no( 'carry' );
		}
		$gear = 0.0;
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( 'request' === SES_RC_Shop::mode( $item['data'] ) ) {
				return $no( 'request' );
			}
			// One day's hire: a long hire isn't a bigger load. Rentman has no weights for most of our gear.
			$gear += (float) wc_get_product( $item['data']->get_id() )->get_price() * $item['quantity'];
		}
		if ( $gear > (float) SES_RC_Settings::get( 'delivery_max' ) ) {
			return $no( 'big' );
		}
		$pin  = WC()->session->get( SES_RC_Places::SESSION_PIN );
		$area = self::area( is_array( $pin ) ? $pin : null );
		$each = 'cbd' === $area ? (float) SES_RC_Settings::get( 'delivery_cbd' ) : ( 'local' === $area ? (float) SES_RC_Settings::get( 'delivery_local' ) : 0.0 );
		if ( $each <= 0 ) {
			return $no( 'pin' === $area ? 'pin' : 'far' );
		}
		if ( 'ground' !== $saved['where'] ) {
			return $no( 'where' );
		}
		return array(
			'price' => round( 2 * $each * ( SES_RC_Settings::add_gst() ? 1.1 : 1 ), 2 ),
			'why'   => '',
			'area'  => 'cbd' === $area ? 'Sydney CBD' : 'Local',
		);
	}

	/** 'cbd', 'local', 'far', or 'pin' when we don't know where it is. The CBD is inside the local distance, so it goes first. */
	private static function area( ?array $pin ): string {
		if ( ! $pin || '' === $pin['postcode'] ) {
			return 'pin';
		}
		if ( in_array( $pin['postcode'], preg_split( '/\D+/', (string) SES_RC_Settings::get( 'delivery_cbd_codes' ) ), true ) ) {
			return 'cbd';
		}
		return self::km( $pin['lat'], $pin['lon'] ) <= (float) SES_RC_Settings::get( 'delivery_km' ) ? 'local' : 'far';
	}

	/** Straight line from our warehouse. */
	private static function km( float $lat, float $lon ): float {
		$a = deg2rad( self::DEPOT[0] );
		$b = deg2rad( $lat );
		$h = sin( ( $b - $a ) / 2 ) ** 2 + cos( $a ) * cos( $b ) * sin( deg2rad( $lon - self::DEPOT[1] ) / 2 ) ** 2;
		return 12742 * asin( sqrt( $h ) );
	}

	public function add_price( $cart ): void {
		$quote = self::quote();
		if ( $quote['price'] > 0 ) {
			$cart->add_fee( 'Delivery and collection (' . $quote['area'] . ')', $quote['price'], false );
		}
	}

	/** What the website charged for delivery, with GST. */
	public static function price( WC_Order $order ): float {
		foreach ( $order->get_fees() as $fee ) {
			if ( str_starts_with( $fee->get_name(), 'Delivery and collection' ) ) {
				return (float) $fee->get_total();
			}
		}
		return 0.0;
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
		$price = self::price( $order );
		$told  = $price > 0 ? 'The customer was shown $' . number_format( SES_RC_Settings::rentman_price( $price ), 2 ) . ' + GST, there and back' : 'No price given yet';
		return array_filter(
			array(
				'delivery' === $how ? 'DELIVERY WANTED, ' . self::time( $order ) . ' on the first day. ' . $told . ': add it under Transport in the project.' : 'PICKUP, ' . self::time( $order ) . ' on the first day.',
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
}
