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
		// Rentman day rates are ex GST. 1 = add 10% GST to website prices (Australian consumer prices must include GST).
		'add_gst'       => 1,
		// Rentman folders whose items are left off the website (comma separated names, any level), e.g. goods for sale.
		'skip_folders'  => 'Shop',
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
			'add_gst'       => empty( $input['add_gst'] ) ? 0 : 1,
			'skip_folders'  => implode( ', ', array_filter( array_map( 'trim', explode( ',', sanitize_text_field( (string) ( $input['skip_folders'] ?? '' ) ) ) ) ) ),
		);
		update_option( self::OPTION, $clean, false );
	}

	public static function notify_email(): string {
		$email = (string) self::get( 'notify_email' );
		return '' !== $email ? $email : (string) get_option( 'admin_email' );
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
