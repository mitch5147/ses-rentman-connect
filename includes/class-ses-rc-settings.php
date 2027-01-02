<?php
/**
 * Plugin settings (stored in one option). Never holds the API token.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Settings {

	const OPTION = 'ses_rc_settings';

	const DEFAULTS = array(
		// Key of the Rentman custom field that says "show price" or "price on request", e.g. "custom_3".
		'pricing_field' => '',
		// Test mode is the default: hire requests are saved on the order, NOT sent to Rentman.
		'live_requests' => 0,
		// Where request copies and error alerts go. Empty = the site admin email.
		'notify_email'  => '',
		// Gets missing invoice reminders, and clears a customer in Rentman after they delete their details. Empty = the address above.
		'accounts_email' => '',
		// People with an account may choose bank transfer from this total (with GST). 0 = cards only.
		'bank_from'     => 2000,
		// Delivery prices, each way and before GST. 0 = always "we'll confirm the price".
		'delivery_local'     => 50,
		'delivery_cbd'       => 100,
		'delivery_km'        => 4,       // How far from the warehouse Local goes, in a straight line.
		'delivery_cbd_codes' => '2000',  // Postcodes that count as Sydney CBD.
		'delivery_max'       => 500,     // Gear dearer than this for one day may need a van or truck, so no price is shown.
		// Google Analytics measurement ID (G-...). Empty = no visitor numbers.
		'ga_id'         => '',
		// Facebook (Meta) pixel number and Microsoft Clarity project ID. Empty = off.
		'fb_pixel_id'   => '',
		'clarity_id'    => '',
		// Rentman day rates are ex GST. 1 = add 10% GST to website prices (Australian consumer prices must include GST).
		'add_gst'       => 1,
		// Rentman folders whose items are left off the website (comma separated names, any level), e.g. goods for sale.
		'skip_folders'  => 'Shop',
		// Follow each booking's Rentman job: confirm, update and cancel the website order from Rentman.
		'watch_rentman'    => 0,
		// Rentman status names (comma separated) that mean confirmed, past confirmed, and cancelled.
		'confirm_statuses' => 'Confirmed',
		'later_statuses'   => 'In progress, Execution done, Complete',
		'cancel_statuses'  => 'Cancelled',
	);

	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::DEFAULTS, is_array( $saved ) ? $saved : array() );
	}

	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	public static function save( array $input ): void {
		$clean = array(
			'pricing_field' => preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) ( $input['pricing_field'] ?? '' ) ) ),
			'live_requests' => empty( $input['live_requests'] ) ? 0 : 1,
			'notify_email'  => sanitize_email( (string) ( $input['notify_email'] ?? '' ) ),
			'accounts_email' => sanitize_email( (string) ( $input['accounts_email'] ?? '' ) ),
			'bank_from'     => isset( $input['bank_from'] ) ? max( 0, (int) preg_replace( '/[^0-9]/', '', explode( '.', (string) $input['bank_from'] )[0] ) ) : (int) self::get( 'bank_from' ),
			'add_gst'       => empty( $input['add_gst'] ) ? 0 : 1,
			'skip_folders'  => implode( ', ', array_filter( array_map( 'trim', explode( ',', sanitize_text_field( (string) ( $input['skip_folders'] ?? '' ) ) ) ) ) ),
			'ga_id'         => isset( $input['ga_id'] ) ? SES_RC_Stats::clean_id( (string) $input['ga_id'] ) : self::get( 'ga_id' ),
			'fb_pixel_id'   => isset( $input['fb_pixel_id'] ) ? SES_RC_Stats::clean_pixel( (string) $input['fb_pixel_id'] ) : self::get( 'fb_pixel_id' ),
			'clarity_id'    => isset( $input['clarity_id'] ) ? SES_RC_Stats::clean_clarity( (string) $input['clarity_id'] ) : self::get( 'clarity_id' ),
			'watch_rentman' => empty( $input['watch_rentman'] ) ? 0 : 1,
		);
		foreach ( array( 'confirm_statuses', 'later_statuses', 'cancel_statuses' ) as $key ) {
			$list          = array_filter( array_map( 'trim', explode( ',', sanitize_text_field( (string) ( $input[ $key ] ?? '' ) ) ) ) );
			$clean[ $key ] = $list ? implode( ', ', $list ) : self::DEFAULTS[ $key ];
		}
		foreach ( array( 'delivery_local', 'delivery_cbd', 'delivery_km', 'delivery_max' ) as $key ) {
			$clean[ $key ] = isset( $input[ $key ] ) && is_numeric( $input[ $key ] ) ? max( 0, round( (float) $input[ $key ], 2 ) ) : self::get( $key );
		}
		$clean['delivery_cbd_codes'] = isset( $input['delivery_cbd_codes'] ) ? implode( ', ', array_filter( preg_split( '/\D+/', (string) $input['delivery_cbd_codes'] ) ) ) : self::get( 'delivery_cbd_codes' );
		update_option( self::OPTION, $clean, false );

		// Address of any Rentman job, so the staff page can open the right one. Blank or not Rentman = no links.
		update_option( SES_RC_Staff::JOB_URL, SES_RC_Staff::clean_job_url( (string) ( $input['job_url'] ?? '' ) ), false );

		// Rentman's webhook token: stored encrypted, never shown. Blank keeps the saved one.
		$hook = trim( (string) ( $input['webhook_token'] ?? '' ) );
		if ( '' !== $hook && SES_RC_Token::crypto_ok() ) {
			update_option( 'ses_rc_webhook_token', SES_RC_Token::encrypt( $hook ), false );
		}
	}

	public static function notify_email(): string {
		$email = (string) self::get( 'notify_email' );
		return '' !== $email ? $email : (string) get_option( 'admin_email' );
	}

	public static function accounts_email(): string {
		$email = (string) self::get( 'accounts_email' );
		return '' !== $email ? $email : self::notify_email();
	}

	/** Lower-case folder names to leave off the website. */
	public static function skip_folders(): array {
		return array_values( array_filter( array_map( static fn( $n ) => strtolower( trim( $n ) ), explode( ',', (string) self::get( 'skip_folders' ) ) ) ) );
	}

	public static function add_gst(): bool {
		return 1 === (int) self::get( 'add_gst' );
	}

	/** Website price for a Rentman (ex GST) price. */
	public static function web_price( $rentman_price ): string {
		$price = (float) $rentman_price;
		if ( self::add_gst() ) {
			$price *= 1.1;
		}
		return wc_format_decimal( round( $price, 2 ), 2, true );
	}

	/** Rentman (ex GST) price for a website price. */
	public static function rentman_price( $web_price ): float {
		$price = (float) $web_price;
		return round( self::add_gst() ? $price / 1.1 : $price, 2 );
	}

	public static function live(): bool {
		return 1 === (int) self::get( 'live_requests' );
	}
}
