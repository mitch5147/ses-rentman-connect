<?php
/**
 * "Found us through": where a booking or an enquiry came from, in plain words, for the staff page and our own emails.
 *
 * WooCommerce remembers how each visit started (cookie sbjs_current) and saves it on the order. The contact form email
 * gets the same line, so anything that reads our inbox can pick it up: "Found us through: Google search".
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Source {

	const LABEL = 'Found us through';

	private const NAMES = array(
		'google'     => 'Google',
		'bing'       => 'Bing',
		'yahoo'      => 'Yahoo',
		'duckduckgo' => 'DuckDuckGo',
		'ecosia'     => 'Ecosia',
		'facebook'   => 'Facebook',
		'fb'         => 'Facebook',
		'instagram'  => 'Instagram',
		'ig'         => 'Instagram',
		'linkedin'   => 'LinkedIn',
		'lnkd'       => 'LinkedIn',
		'tiktok'     => 'TikTok',
		'youtube'    => 'YouTube',
		'chatgpt'    => 'ChatGPT',
		'claude'     => 'Claude',
		'perplexity' => 'Perplexity',
	);

	public function register(): void {
		add_filter( 'otter_form_email_build_body', array( $this, 'contact_email' ), 20 );
	}

	public static function of_order( WC_Order $order ): string {
		$get = static fn( string $key ): string => (string) $order->get_meta( '_wc_order_attribution_' . $key );
		return self::words( $get( 'source_type' ), $get( 'utm_source' ), $get( 'utm_medium' ), $get( 'utm_campaign' ) );
	}

	/** The person sending this request. Comes from their browser, so it is only ever shown, never trusted. */
	public static function of_visitor(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- cleaned below and in words().
		$cookie = is_string( $_COOKIE['sbjs_current'] ?? null ) ? substr( wp_unslash( $_COOKIE['sbjs_current'] ), 0, 2000 ) : '';
		$parts  = array();
		foreach ( explode( '|||', $cookie ) as $pair ) {
			list( $key, $value ) = array_pad( explode( '=', $pair, 2 ), 2, '' );
			$parts[ $key ]       = rawurldecode( $value );
		}
		return self::words( $parts['typ'] ?? '', $parts['src'] ?? '', $parts['mdm'] ?? '', $parts['cmp'] ?? '' );
	}

	public static function words( string $type, string $source, string $medium, string $campaign ): string {
		$clean    = static fn( string $text ): string => in_array( $text, array( '(none)', '(not set)', '(direct)', 'google_cpc' ), true ) ? '' : mb_substr( sanitize_text_field( $text ), 0, 60 );
		$source   = $clean( $source );
		$medium   = strtolower( $clean( $medium ) );
		$campaign = $clean( $campaign );
		if ( 'typein' === $type ) {
			return 'Came straight to the website';
		}
		if ( '' === $source || ! in_array( $type, array( 'organic', 'referral', 'utm' ), true ) ) {
			return '';
		}
		$site = preg_replace( '/^www\./', '', strtolower( $source ) );
		$name = self::NAMES[ $site ] ?? '';
		foreach ( '' === $name ? self::NAMES : array() as $key => $nice ) {
			if ( preg_match( '/(^|\.)' . $key . '\.(com|in|co|ai|org|net)(\.[a-z]{2})?$/', $site ) ) {
				$name = $nice;
				break;
			}
		}
		$name = '' !== $name ? $name : $source;
		if ( 'organic' === $type ) {
			return $name . ' search';
		}
		if ( 'utm' === $type ) {
			$name .= preg_match( '/^(cpc|ppc|cpm|paid.*|.*[_-]paid|ads?)$/', $medium ) ? ' ad' : ( 'email' === $medium ? ' email' : '' );
			return $name . ( '' !== $campaign ? ' (' . $campaign . ')' : '' );
		}
		return $name === $source ? 'A link on ' . $name : $name;
	}

	/** One more line in the contact form email, under what they typed. */
	public function contact_email( $body ) {
		$from = self::of_visitor();
		$at   = is_string( $body ) && '' !== $from ? strpos( $body, '</tbody>' ) : false;
		return false === $at ? $body : substr_replace( $body, '<tr><td><strong>' . self::LABEL . ':</strong> ' . esc_html( $from ) . '</td></tr>', $at, 0 );
	}
}
