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
		);
		update_option( self::OPTION, $clean, false );
	}

	public static function notify_email(): string {
		$email = (string) self::get( 'notify_email' );
		return '' !== $email ? $email : (string) get_option( 'admin_email' );
	}

	public static function live(): bool {
		return 1 === (int) self::get( 'live_requests' );
	}
}
