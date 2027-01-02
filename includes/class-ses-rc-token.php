<?php
/**
 * Where the Rentman API token lives.
 *
 * 1. SES_RENTMAN_TOKEN in wp-config.php, if set, always wins.
 * 2. Otherwise the token pasted on WooCommerce > Rentman Connect, stored encrypted
 *    (libsodium secretbox, key derived from this site's AUTH_KEY salt) in an option
 *    that is not autoloaded and not exposed through the REST API.
 *
 * The token is never printed back, logged or sent anywhere except api.rentman.net.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Token {

	const OPTION = 'ses_rc_token';

	public static function from_constant(): bool {
		return defined( 'SES_RENTMAN_TOKEN' ) && is_string( SES_RENTMAN_TOKEN ) && '' !== trim( SES_RENTMAN_TOKEN );
	}

	/** "config", "settings" or "" (none). */
	public static function source(): string {
		if ( self::from_constant() ) {
			return 'config';
		}
		return '' !== self::stored() ? 'settings' : '';
	}

	public static function get(): string {
		return self::from_constant() ? trim( SES_RENTMAN_TOKEN ) : self::stored();
	}

	public static function save( string $token ): bool {
		$token = trim( $token );
		if ( '' === $token || ! self::crypto_ok() ) {
			return false;
		}
		$value = self::encrypt( $token );
		delete_option( self::OPTION );
		return add_option( self::OPTION, $value, '', false ); // Not autoloaded.
	}

	public static function remove(): void {
		delete_option( self::OPTION );
	}

	public static function crypto_ok(): bool {
		return function_exists( 'sodium_crypto_secretbox' );
	}

	private static function stored(): string {
		return self::decrypt( get_option( self::OPTION, '' ) );
	}

	/** Encrypts a secret for storing in an option. Check crypto_ok() first. */
	public static function encrypt( string $secret ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return 'v1:' . base64_encode( $nonce . sodium_crypto_secretbox( $secret, $nonce, self::key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/** "" if there is nothing stored, or the site's salts changed: the secret must then be pasted again. */
	public static function decrypt( $value ): string {
		if ( ! is_string( $value ) || ! str_starts_with( $value, 'v1:' ) || ! self::crypto_ok() ) {
			return '';
		}
		$raw = base64_decode( substr( $value, 3 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$plain = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			self::key()
		);
		return false === $plain ? '' : $plain;
	}

	private static function key(): string {
		return hash( 'sha256', wp_salt( 'auth' ) . '|ses-rentman-connect', true );
	}
}
