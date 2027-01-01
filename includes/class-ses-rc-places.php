<?php
/**
 * Address suggestions and the map pin at checkout, by Geoapify (free plan, "Powered by Geoapify" must show).
 */

defined( 'ABSPATH' ) || exit;

class SES_RC_Places {

	const KEY_OPTION  = 'ses_rc_geoapify_key';
	const SESSION_PIN = 'ses_venue_pin';
	const META_PIN    = '_ses_venue_pin';
	const TRY_HOOK    = 'ses_rc_try_places';

	public static function key(): string {
		return (string) get_option( self::KEY_OPTION, '' );
	}

	public function register(): void {
		add_action( 'admin_post_ses_rc_save_places', array( $this, 'save' ) );
		add_action( 'woocommerce_init', array( $this, 'accept_pin' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'keep_pin' ) );
		add_action( 'woocommerce_cart_emptied', array( $this, 'forget_pin' ) );
		add_action( self::TRY_HOOK, array( $this, 'try_searches' ), 10, 2 );
		if ( '' === self::key() ) {
			return;
		}
		// WooCommerce has suggestions for the billing address built in. It only needs a service.
		add_filter( 'pre_option_woocommerce_address_autocomplete_enabled', static fn() => 'yes' );
		add_filter( 'woocommerce_address_providers', array( $this, 'provider' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'script' ), 30 );
	}

	public function provider( $providers ) {
		$ours = new class() extends WC_Address_Provider {};

		$ours->id            = 'ses-geoapify';
		$ours->name          = 'Geoapify';
		$ours->branding_html = 'Powered by&nbsp;<a href="https://www.geoapify.com/" target="_blank" rel="noopener">Geoapify</a>';
		return array_merge( (array) $providers, array( $ours ) );
	}

	public function script(): void {
		if ( ! is_checkout() || is_wc_endpoint_url() ) {
			return;
		}
		$url = plugins_url( 'assets/', SES_RC_DIR . 'ses-rentman-connect.php' );
		wp_enqueue_script( 'ses-rc-places', $url . 'places.js', array( 'wp-data', 'wc-blocks-checkout', 'wc-address-autocomplete-common' ), SES_RC_VERSION, true );
		wp_add_inline_script(
			'ses-rc-places',
			'window.sesRcPlaces=' . wp_json_encode(
				array(
					'key'     => self::key(),
					'leaflet' => $url . 'leaflet/',
					'pin'     => WC()->session ? WC()->session->get( self::SESSION_PIN ) : null,
				)
			) . ';',
			'before'
		);
		wp_register_style( 'ses-rc-places', false, array(), SES_RC_VERSION ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters
		wp_enqueue_style( 'ses-rc-places' );
		wp_add_inline_style(
			'ses-rc-places',
			'.ses-venue{position:relative;width:100%;flex:0 0 100%;margin-top:8px}'
			. '.ses-places-at{position:relative;width:100%;flex:0 0 100%;height:0;margin:0!important}.ses-places{position:absolute;z-index:1100;top:0;left:0;right:0;margin:0!important;padding:0!important;list-style:none;background:#fff;color:#222;border:1px solid #888;border-radius:4px;box-shadow:0 6px 18px rgba(0,0,0,.18);overflow:hidden}'
			. '.ses-places[hidden]{display:none}.ses-places b,.ses-places span{display:block}.ses-places span{font-size:13px;color:#555}.ses-places li{margin:0;padding:11px 14px;font-size:15px;line-height:1.35;cursor:pointer}'
			. '.ses-places li:hover,.ses-places li[aria-selected=true]{background:#fdeef5}.ses-places .ses-places-by{cursor:default;background:#fff!important;color:#666;font-size:12px;padding:6px 14px;border-top:1px solid #eee}'
			. '.ses-pin-open{background:none!important;border:0;padding:4px 0;color:#231F20!important;font-size:15px;text-decoration:underline;cursor:pointer;box-shadow:none}'
			. '.ses-ask{font-size:14px;line-height:1.4;color:#222}.ses-ask p{margin:4px 0 10px!important}.ses-ask div{display:flex;gap:8px}.ses-ask button{flex:1;padding:9px 6px;border-radius:4px;font-size:14px;font-weight:600;line-height:1.2;cursor:pointer;box-shadow:none}'
			. '.ses-ask .ses-yes{background:#0B8A43!important;color:#fff!important;border:1px solid #0B8A43}.ses-ask .ses-back{background:#fff!important;color:#222!important;border:1px solid #888}'
			. '.ses-pin-open[hidden]{display:none}.ses-pin-note{margin:4px 0 8px;font-size:14px}.ses-map{height:340px;border:1px solid #888;border-radius:4px;z-index:0}'
		);
	}

	/** The checkout page sends the pin as soon as it's dropped. */
	public function accept_pin(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => 'ses-venue-pin',
				'callback'  => static function ( $data ) {
					WC()->session->set( self::SESSION_PIN, self::clean_pin( $data ) );
				},
			)
		);
	}

	private static function clean_pin( $data ): ?array {
		$lat = $data['lat'] ?? null;
		$lon = $data['lon'] ?? null;
		if ( ! is_numeric( $lat ) || ! is_numeric( $lon ) || abs( (float) $lat ) > 90 || abs( (float) $lon ) > 180 ) {
			return null;
		}
		$pin = array( 'lat' => round( (float) $lat, 6 ), 'lon' => round( (float) $lon, 6 ) );
		foreach ( array( 'number', 'street', 'postcode', 'city' ) as $key ) {
			$value       = $data[ $key ] ?? '';
			$pin[ $key ] = is_scalar( $value ) ? substr( sanitize_text_field( (string) $value ), 0, 100 ) : '';
		}
		return $pin;
	}

	/** WooCommerce saves the order right after this. */
	public function keep_pin( $order ): void {
		$pin = WC()->session ? WC()->session->get( self::SESSION_PIN ) : null;
		if ( is_array( $pin ) ) {
			$order->update_meta_data( self::META_PIN, $pin );
		} else {
			$order->delete_meta_data( self::META_PIN );
		}
	}

	public function forget_pin(): void {
		if ( WC()->session ) {
			WC()->session->set( self::SESSION_PIN, null );
		}
	}

	/** Google Maps link to the pin, or ''. */
	public static function map_link( $order ): string {
		$pin = $order->get_meta( self::META_PIN );
		return is_array( $pin ) && isset( $pin['lat'], $pin['lon'] ) ? 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $pin['lat'] . ',' . $pin['lon'] ) : '';
	}

	/** Rentman's address fields: split up when the address came from a suggestion, else everything on the street line. */
	public static function rentman_address( $order, string $address ): array {
		$pin = $order->get_meta( self::META_PIN );
		if ( is_array( $pin ) && '' !== ( $pin['street'] ?? '' ) && '' !== ( $pin['city'] ?? '' ) && str_starts_with( strtolower( $address ), strtolower( trim( $pin['number'] . ' ' . $pin['street'] ) ) ) ) {
			return array(
				'location_mailing_street'     => $pin['street'],
				'location_mailing_number'     => $pin['number'],
				'location_mailing_postalcode' => $pin['postcode'],
				'location_mailing_city'       => $pin['city'],
			);
		}
		return array( 'location_mailing_street' => $address );
	}

	/**
	 * Runs searches with the saved key and keeps what came back in the option ses_rc_places_try, to see what Geoapify knows.
	 * wp cron event schedule ses_rc_try_places now --texts="Sydney Town Hall|Carriageworks" --type=amenity
	 */
	public function try_searches( $texts = '', $type = '' ): void {
		$out = array();
		foreach ( array_slice( array_filter( array_map( 'trim', explode( '|', (string) $texts ) ) ), 0, 20 ) as $text ) {
			$args = array(
				'text'   => rawurlencode( $text ),
				'filter' => 'countrycode:au',
				'bias'   => 'proximity:151.2093,-33.8688',
				'limit'  => 4,
				'format' => 'json',
				'apiKey' => rawurlencode( self::key() ),
			);
			if ( '' !== (string) $type ) {
				$args['type'] = sanitize_key( $type );
			}
			$reply = wp_remote_get( add_query_arg( $args, 'https://api.geoapify.com/v1/geocode/autocomplete' ), array( 'timeout' => 10, 'headers' => array( 'Referer' => home_url( '/' ), 'Origin' => home_url() ) ) );
			$data  = is_wp_error( $reply ) ? null : json_decode( wp_remote_retrieve_body( $reply ), true );
			$code  = is_wp_error( $reply ) ? 'failed' : wp_remote_retrieve_response_code( $reply );
			$out[ $text ] = array( $code );
			foreach ( $data['results'] ?? array() as $row ) {
				$out[ $text ][] = ( $row['result_type'] ?? '' ) . ': ' . ( $row['name'] ?? '-' ) . ' > ' . ( $row['formatted'] ?? '' );
			}
		}
		update_option( 'ses_rc_places_try', $out, false );
	}

	/** One real lookup, so a wrong key shows up when it's pasted and not at someone's checkout. */
	private static function check( string $key ): string {
		$reply = wp_remote_get(
			add_query_arg(
				array(
					'text'   => rawurlencode( 'Sydney Town Hall' ),
					'filter' => 'countrycode:au',
					'limit'  => 1,
					'format' => 'json',
					'apiKey' => rawurlencode( $key ),
				),
				'https://api.geoapify.com/v1/geocode/autocomplete'
			),
			array(
				'timeout' => 10,
				'headers' => array( 'Referer' => home_url( '/' ), 'Origin' => home_url() ),
			)
		);
		if ( is_wp_error( $reply ) ) {
			return 'unknown';
		}
		$code = (int) wp_remote_retrieve_response_code( $reply );
		if ( 200 === $code ) {
			return 'ok';
		}
		return in_array( $code, array( 401, 403 ), true ) ? 'refused' : 'unknown';
	}

	public function save(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'ses_rc_save_places' );
		$key = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) wp_unslash( $_POST['geoapify_key'] ?? '' ) );
		if ( isset( $_POST['remove'] ) ) {
			delete_option( self::KEY_OPTION );
			$result = 'removed';
		} elseif ( '' === $key ) {
			$result = 'empty';
		} else {
			$result = self::check( $key );
			if ( 'refused' !== $result ) {
				update_option( self::KEY_OPTION, $key, false );
			}
		}
		wp_safe_redirect( add_query_arg( 'ses_places', $result, admin_url( 'admin.php?page=' . SES_RC_Admin::SLUG ) ) . '#address-search' );
		exit;
	}

	public static function settings_box(): void {
		$messages = array(
			'ok'      => array( true, 'Key saved, and a test address search worked.' ),
			'unknown' => array( true, 'Key saved, but Geoapify didn\'t answer the test search. It may still work.' ),
			'refused' => array( false, 'Geoapify refused that key, so it wasn\'t saved. Copy it again and paste it here.' ),
			'empty'   => array( false, 'Paste the key first.' ),
			'removed' => array( true, 'Key removed. Address suggestions are off.' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification -- only picks a message.
		$message = $messages[ sanitize_key( $_GET['ses_places'] ?? '' ) ] ?? null;
		$saved   = '' !== self::key();
		echo '<h2 id="address-search">Address search and map (Geoapify)</h2>';
		if ( $message ) {
			echo '<p style="font-weight:600;color:' . ( $message[0] ? '#0a7d3b' : '#b32d2e' ) . '">' . esc_html( $message[1] ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="ses_rc_save_places">';
		wp_nonce_field( 'ses_rc_save_places' );
		echo '<p><label for="geoapify_key"><strong>Geoapify API key</strong></label><br><input id="geoapify_key" name="geoapify_key" type="password" class="regular-text" autocomplete="off" placeholder="' . ( $saved ? 'Saved (paste a new one to replace)' : 'Paste the key here' ) . '"> ';
		submit_button( 'Save key', 'primary', 'save', false );
		if ( $saved ) {
			echo ' ';
			submit_button( 'Remove key', 'secondary', 'remove', false );
		}
		echo '</p><p class="description">Suggests addresses while customers type at checkout, and shows the map. Customers\' browsers use this key, so in Geoapify limit it to this website\'s address.</p></form>';
	}
}
