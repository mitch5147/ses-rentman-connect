<?php
/**
 * Admin page: WooCommerce > Customer sign-in. Holds the Google and Apple keys.
 * The two secrets are stored encrypted, like the Rentman token, and never shown again.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Signin_Admin {

	const SLUG   = 'ses-customer-signin';
	const ACTION = 'ses_rc_save_signin';

	public function register(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_action( 'admin_menu', array( $this, 'add_menu' ), 20 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'save' ) );
	}

	public function add_menu(): void {
		add_submenu_page( 'woocommerce', 'Customer sign-in', 'Customer sign-in', 'manage_options', self::SLUG, array( $this, 'render' ) );
	}

	private function text( string $name, string $label, string $value, string $hint = '', bool $secret = false ): void {
		echo '<tr><th scope="row"><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td>';
		if ( $secret && 'apple_key' === $name ) {
			echo '<textarea name="apple_key" id="apple_key" rows="6" class="large-text code" style="max-width:520px" autocomplete="off" spellcheck="false" placeholder="' . esc_attr( '' !== $value ? 'Saved. Paste a new key to replace it.' : '-----BEGIN PRIVATE KEY-----' ) . '"></textarea>';
		} else {
			echo '<input name="' . esc_attr( $name ) . '" id="' . esc_attr( $name ) . '" type="' . ( $secret ? 'password' : 'text' ) . '" class="regular-text" style="width:520px;max-width:100%" autocomplete="' . ( $secret ? 'new-password' : 'off' ) . '" spellcheck="false" value="' . esc_attr( $secret ? '' : $value ) . '" placeholder="' . esc_attr( $secret && '' !== $value ? 'Saved. Paste a new one to replace it.' : '' ) . '">';
		}
		echo ( '' !== $hint ? '<p class="description">' . esc_html( $hint ) . '</p>' : '' ) . '</td></tr>';
	}

	private function status( string $provider ): void {
		echo SES_RC_Signin::ready( $provider )
			? '<p style="color:#0a7d3b;font-weight:600;">&#10003; On. The button is showing on the account page.</p>'
			: '<p style="color:#b26200;font-weight:600;">Off. The button stays hidden until every box below is filled in.</p>';
	}

	private function copy_box( string $label, string $value ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><input type="text" readonly class="regular-text code" style="width:520px;max-width:100%" onclick="this.select()" value="' . esc_attr( $value ) . '"><p class="description">Copy this.</p></td></tr>';
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$k      = SES_RC_Signin::keys();
		$key    = 'ses_rc_signin_result_' . get_current_user_id();
		$result = get_transient( $key );
		delete_transient( $key );
		echo '<div class="wrap"><h1>Customer sign-in</h1>';
		if ( is_array( $result ) ) {
			echo '<div class="notice ' . ( $result['ok'] ? 'notice-success' : 'notice-error' ) . '"><p>' . esc_html( $result['text'] ) . '</p></div>';
		}
		if ( ! SES_RC_Token::crypto_ok() ) {
			echo '<div class="notice notice-error"><p>This server\'s PHP has no sodium encryption, so the keys can\'t be stored.</p></div></div>';
			return;
		}
		echo '<p>Lets customers sign up and log in with Google or Apple. They still fill in their mobile and address before they can book.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION );

		echo '<h2>Google</h2>';
		$this->status( 'google' );
		echo '<table class="form-table" role="presentation">';
		$this->copy_box( 'Authorised redirect URI', SES_RC_Signin::return_url( 'google' ) );
		$this->text( 'google_id', 'Client ID', $k['google_id'], 'Ends in .apps.googleusercontent.com' );
		$this->text( 'google_secret', 'Client secret', $k['google_secret'], 'Google shows it once, when you create the client.', true );
		echo '</table>';

		echo '<h2>Apple</h2>';
		$this->status( 'apple' );
		echo '<table class="form-table" role="presentation">';
		$this->copy_box( 'Return URL', SES_RC_Signin::return_url( 'apple' ) );
		$this->text( 'apple_id', 'Services ID', $k['apple_id'] );
		$this->text( 'apple_team', 'Team ID', $k['apple_team'], '10 letters and numbers' );
		$this->text( 'apple_key_id', 'Key ID', $k['apple_key_id'], '10 letters and numbers' );
		$this->text( 'apple_key', 'Private key', $k['apple_key'], 'Open the .p8 file you downloaded and paste everything in it.', true );
		echo '</table>';

		submit_button( 'Save' );
		echo '<p><label><input type="checkbox" name="remove_google" value="1"> Remove the Google keys</label> &nbsp; <label><input type="checkbox" name="remove_apple" value="1"> Remove the Apple keys</label></p>';
		echo '</form></div>';
	}

	public function save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You are not allowed to do this.', 403 );
		}
		check_admin_referer( self::ACTION );
		$in = static fn( string $name ): string => isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST[ $name ] ) ) ) : '';
		$k  = SES_RC_Signin::keys();
		$no = array();

		foreach ( array( 'google_id', 'apple_id', 'apple_team', 'apple_key_id' ) as $name ) {
			$k[ $name ] = preg_replace( '/\s+/', '', $in( $name ) );
		}
		if ( '' !== $k['google_id'] && ! str_ends_with( $k['google_id'], '.apps.googleusercontent.com' ) ) {
			$no[] = 'The Google Client ID should end in .apps.googleusercontent.com.';
		}
		foreach ( array( 'apple_team' => 'Team ID', 'apple_key_id' => 'Key ID' ) as $name => $label ) {
			if ( '' !== $k[ $name ] && ! preg_match( '/^[A-Z0-9]{10}$/', $k[ $name ] ) ) {
				$no[] = 'The Apple ' . $label . ' should be 10 capital letters and numbers.';
			}
		}
		$secret = preg_replace( '/\s+/', '', $in( 'google_secret' ) );
		if ( '' !== $secret ) {
			$k['google_secret'] = SES_RC_Token::encrypt( $secret );
		}
		$pem = $in( 'apple_key' );
		if ( '' !== $pem ) {
			$parsed = openssl_pkey_get_private( $pem );
			$detail = $parsed ? openssl_pkey_get_details( $parsed ) : array();
			if ( 'prime256v1' !== ( $detail['ec']['curve_name'] ?? '' ) ) {
				$no[] = 'The Apple private key could not be read. Paste the whole .p8 file, with its BEGIN and END lines.';
			} else {
				$k['apple_key'] = SES_RC_Token::encrypt( $pem );
			}
		}
		foreach ( array( 'google', 'apple' ) as $provider ) {
			if ( isset( $_POST[ 'remove_' . $provider ] ) ) {
				foreach ( array_keys( $k ) as $name ) {
					if ( str_starts_with( $name, $provider . '_' ) ) {
						$k[ $name ] = '';
					}
				}
			}
		}
		if ( ! $no ) {
			update_option( SES_RC_Signin::OPTION, $k );
		}
		set_transient(
			'ses_rc_signin_result_' . get_current_user_id(),
			array(
				'ok'   => ! $no,
				'text' => $no ? 'Not saved. ' . implode( ' ', $no ) : 'Saved.',
			),
			60
		);
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}
}
