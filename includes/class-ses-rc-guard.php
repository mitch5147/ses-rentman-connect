<?php
/**
 * Checks on who is paying: asks the card's bank to check the buyer, and slows down repeat bookings.
 *
 * @package SES_Rentman_Connect
 */

defined( 'ABSPATH' ) || exit;

class SES_RC_Guard {

	/** Tries that get as far as payment, for one person: name => array( seconds, most ). Declined cards count too. */
	const BOOKINGS = array( 'hour' => array( HOUR_IN_SECONDS, 6 ), 'day' => array( DAY_IN_SECONDS, 15 ) );
	const PAY_LINK = array( 'link' => array( HOUR_IN_SECONDS, 10 ) );

	public function register(): void {
		add_filter( 'wc_stripe_request_body', array( $this, 'ask_bank' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'not_too_many' ), 3 ); // Before any payment.
	}

	/**
	 * Cards typed in at checkout or on a pay link: the bank decides whether to send the buyer a code (3D Secure).
	 * Apple Pay and Google Pay send a token instead, and have already checked the face, finger or passcode.
	 */
	public function ask_bank( $request, $api ) {
		// phpcs:ignore WordPress.Security.NonceVerification -- only whether a wallet button was pressed.
		if ( is_array( $request ) && ! empty( $request['payment_method'] ) && empty( $_POST['express_payment_type'] ) && preg_match( '~^payment_intents(/[^/]+/confirm)?$~', (string) $api ) ) {
			$options                                   = (array) ( $request['payment_method_options'] ?? array() );
			$options['card']                           = (array) ( $options['card'] ?? array() );
			$options['card']['request_three_d_secure'] = 'any';
			$request['payment_method_options']         = $options;
		}
		return $request;
	}

	public function not_too_many( $order ): void {
		if ( SES_RC_Staff::allowed() ) {
			return;
		}
		$limits = SES_RC_Guest::is_pay_page() ? self::PAY_LINK : self::BOOKINGS;
		foreach ( self::people( $order ) as $who ) {
			foreach ( $limits as $name => $limit ) {
				if ( ! self::take( $name . '_' . $who, $limit[0], $limit[1] ) ) {
					throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'ses_too_many', 'That\'s a lot of tries in a short time, so we\'ve paused online booking for you. Please call us on 02 8593 2889 and we\'ll sort it out.', 429 );
				}
			}
		}
	}

	/** The same person by connection, account or email, scrambled so none of them is stored. */
	private static function people( WC_Order $order ): array {
		$ip  = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) ); // Never a header: anyone can make those up.
		$who = array( 'mail' => strtolower( $order->get_billing_email() ), 'user' => get_current_user_id() ? (string) get_current_user_id() : '' );
		// Our own server's address would mean everyone shares one limit, so that is left out.
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			$who['ip'] = str_contains( $ip, ':' ) ? bin2hex( substr( (string) inet_pton( $ip ), 0, 8 ) ) : $ip; // IPv6 gives one home many addresses.
		}
		$out = array();
		foreach ( array_filter( $who ) as $kind => $value ) {
			$out[] = substr( wp_hash( $kind . '|' . $value ), 0, 32 );
		}
		return $out;
	}

	/** Uses up one try, in one database step so many at once can't slip past. False when none are left. */
	private static function take( string $key, int $seconds, int $most ): bool {
		global $wpdb;
		$key = 'ses_book_' . $key;
		$now = time();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- WooCommerce's own table for limits; it clears old rows itself.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->prefix}wc_rate_limits (rate_limit_key, rate_limit_expiry, rate_limit_remaining) VALUES (%s, %d, %d)
				ON DUPLICATE KEY UPDATE
					rate_limit_remaining = IF(rate_limit_expiry < %d, VALUES(rate_limit_remaining), GREATEST(rate_limit_remaining - 1, -1)),
					rate_limit_expiry = IF(rate_limit_expiry < %d, VALUES(rate_limit_expiry), rate_limit_expiry)",
				$key,
				$now + $seconds,
				$most - 1,
				$now,
				$now
			)
		);
		$left = $wpdb->get_var( $wpdb->prepare( "SELECT rate_limit_remaining FROM {$wpdb->prefix}wc_rate_limits WHERE rate_limit_key = %s", $key ) );
		// phpcs:enable
		return null === $left || (int) $left >= 0;
	}
}
