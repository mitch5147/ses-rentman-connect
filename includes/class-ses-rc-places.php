<?php
/**
 * Address suggestions and the map pin at checkout, by Geoapify (free plan, "Powered by Geoapify" must show).
 */

defined( 'ABSPATH' ) || exit;

class SES_RC_Places {

	const KEY_OPTION = 'ses_rc_geoapify_key';

	public static function key(): string {
		return (string) get_option( self::KEY_OPTION, '' );
	}

	public function register(): void {
		add_action( 'admin_post_ses_rc_save_places', array( $this, 'save' ) );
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
