<?php
/**
 * "Continue with Google" and "Continue with Apple" on the account page.
 *
 * Standard OpenID Connect code flow, no outside library or add-on:
 *   1. /wc-api/ses_signin/?provider=google remembers a one-time state and nonce, tied to this
 *      browser by a cookie, and sends the visitor to Google or Apple.
 *   2. They come back to /wc-api/ses_google/ or /wc-api/ses_apple/ with a one-time code.
 *   3. This server swaps the code for the identity token directly with Google or Apple over
 *      HTTPS, and checks who issued it, for which site, its expiry and the nonce.
 *
 * Accounts are matched on the provider's permanent user ID, never on email alone. If the email
 * already has an account here, its owner logs in with the password once to link the two, because
 * this site does not verify email addresses at sign-up. Staff accounts can't use it at all.
 *
 * A provider's button only shows once its keys are saved (WooCommerce > Customer sign-in).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Signin {

	const OPTION      = 'ses_rc_signin';
	const COOKIE      = 'ses_signin';
	const LINK_COOKIE = 'ses_signin_link';
	const LIFETIME    = 600;

	const PROVIDERS = array(
		'google' => array(
			'label'     => 'Google',
			'authorize' => 'https://accounts.google.com/o/oauth2/v2/auth',
			'token'     => 'https://oauth2.googleapis.com/token',
			'issuers'   => array( 'https://accounts.google.com', 'accounts.google.com' ),
			'scope'     => 'openid email profile',
		),
		'apple'  => array(
			'label'     => 'Apple',
			'authorize' => 'https://appleid.apple.com/auth/authorize',
			'token'     => 'https://appleid.apple.com/auth/token',
			'issuers'   => array( 'https://appleid.apple.com' ),
			'scope'     => 'name email',
		),
	);

	public function register(): void {
		if ( ! self::ready( 'google' ) && ! self::ready( 'apple' ) ) {
			return;
		}
		add_action( 'woocommerce_api_ses_signin', array( $this, 'start' ) );
		add_action( 'woocommerce_api_ses_google', array( $this, 'google_return' ) );
		add_action( 'woocommerce_api_ses_apple', array( $this, 'apple_return' ) );
		add_action( 'woocommerce_before_customer_login_form', array( $this, 'buttons' ), 20 );
		add_action( 'wp_login', array( $this, 'finish_link' ), 10, 2 );
	}

	/* ---------- Keys ---------- */

	public static function keys(): array {
		$saved = get_option( self::OPTION, array() );
		return array_merge(
			array_fill_keys( array( 'google_id', 'google_secret', 'apple_id', 'apple_team', 'apple_key_id', 'apple_key' ), '' ),
			is_array( $saved ) ? $saved : array()
		);
	}

	public static function ready( string $provider ): bool {
		$k = self::keys();
		if ( 'yes' !== get_option( 'woocommerce_enable_myaccount_registration' ) ) {
			return false;
		}
		return 'google' === $provider
			? '' !== $k['google_id'] && '' !== $k['google_secret']
			: '' !== $k['apple_id'] && '' !== $k['apple_team'] && '' !== $k['apple_key_id'] && '' !== $k['apple_key'];
	}

	/** The address to paste into Google's or Apple's settings. */
	public static function return_url( string $provider ): string {
		return WC()->api_request_url( 'ses_' . $provider );
	}

	/* ---------- Buttons ---------- */

	public function buttons(): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- only picks a fixed message.
		$error    = sanitize_key( wp_unslash( $_GET['ses_signin'] ?? '' ) );
		$messages = array(
			'cancelled' => 'Sign-in was cancelled. You can try again, or use your email and a password.',
			'failed'    => 'That sign-in did not work. Please try again, or use your email and a password.',
			'email'     => 'We need your email address to make an account. Please try again and choose to share it, or sign up below.',
			'link'      => 'You already have an account with that email. Log in with your password once and we will link the two for next time.',
			'staff'     => 'Staff accounts need to log in with a password.',
		);
		if ( isset( $messages[ $error ] ) ) {
			echo '<div class="' . ( 'link' === $error ? 'woocommerce-info' : 'woocommerce-error' ) . '" role="alert">' . esc_html( $messages[ $error ] ) . '</div>';
		}

		$icons = array(
			'google' => '<svg width="20" height="20" viewBox="0 0 48 48" aria-hidden="true"><path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/><path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/><path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/><path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/></svg>',
			'apple'  => '<svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M12.152 6.896c-.948 0-2.415-1.078-3.96-1.04-2.04.027-3.91 1.183-4.961 3.014-2.117 3.675-.546 9.103 1.519 12.09 1.013 1.454 2.208 3.09 3.792 3.039 1.52-.065 2.09-.987 3.935-.987 1.831 0 2.35.987 3.96.948 1.637-.026 2.676-1.48 3.676-2.948 1.156-1.688 1.636-3.325 1.662-3.415-.039-.013-3.182-1.221-3.22-4.857-.026-3.04 2.48-4.494 2.597-4.559-1.429-2.09-3.623-2.324-4.39-2.376-2-.156-3.675 1.09-4.61 1.09zM15.53 3.83c.843-1.012 1.4-2.427 1.245-3.83-1.207.052-2.662.805-3.532 1.818-.78.896-1.454 2.338-1.273 3.714 1.338.104 2.715-.688 3.559-1.701"/></svg>',
		);
		echo '<div class="ses-signin">';
		foreach ( self::PROVIDERS as $provider => $info ) {
			if ( ! self::ready( $provider ) ) {
				continue;
			}
			$url = add_query_arg(
				array_filter(
					array(
						'provider' => $provider,
						'next'     => SES_RC_Accounts::is_booking() ? 'checkout' : '',
					)
				),
				self::return_url( 'signin' )
			);
			echo '<a class="ses-signin-' . esc_attr( $provider ) . '" rel="nofollow" href="' . esc_url( $url ) . '">' . $icons[ $provider ] . '<span>Continue with ' . esc_html( $info['label'] ) . '</span></a>'; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed SVG above.
		}
		echo '</div><p class="ses-signin-or"><span>or use your email</span></p>';
		echo '<style>
			.ses-signin{display:flex;flex-wrap:wrap;gap:12px;margin:0 0 20px}
			.ses-signin a{flex:1 1 240px;display:flex;align-items:center;justify-content:center;gap:10px;min-height:48px;padding:0 16px;border-radius:6px;font-weight:600;text-decoration:none;border:1px solid #747775;background:#fff;color:#1f1f1f}
			.ses-signin a.ses-signin-apple{background:#000;border-color:#000;color:#fff}
			.ses-signin a:hover{opacity:.88}
			.ses-signin-or{display:flex;align-items:center;gap:14px;margin:0 0 20px;color:#555}
			.ses-signin-or::before,.ses-signin-or::after{content:"";flex:1;border-top:1px solid #ddd}
		</style>';
	}

	/* ---------- Step 1: off to Google or Apple ---------- */

	public function start(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- starts a sign-in; the state below protects the way back.
		$provider = sanitize_key( wp_unslash( $_GET['provider'] ?? '' ) );
		$next     = 'checkout' === sanitize_key( wp_unslash( $_GET['next'] ?? '' ) ) ? 'checkout' : '';
		// phpcs:enable
		if ( ! isset( self::PROVIDERS[ $provider ] ) || ! self::ready( $provider ) || is_user_logged_in() ) {
			$this->leave( $next );
		}
		$keys  = self::keys();
		$state = bin2hex( random_bytes( 20 ) );
		$nonce = bin2hex( random_bytes( 20 ) );
		$tie   = bin2hex( random_bytes( 20 ) );
		set_transient( self::slot( $state ), compact( 'provider', 'nonce', 'next' ) + array( 'tie' => hash( 'sha256', $tie ) ), self::LIFETIME );
		self::cookie( self::COOKIE, $tie );

		$args = array(
			'client_id'     => $keys[ $provider . '_id' ],
			'redirect_uri'  => self::return_url( $provider ),
			'response_type' => 'code',
			'scope'         => self::PROVIDERS[ $provider ]['scope'],
			'state'         => $state,
			'nonce'         => $nonce,
		);
		if ( 'apple' === $provider ) {
			$args['response_mode'] = 'form_post'; // Apple insists on this when asking for name or email.
		} else {
			$args['prompt'] = 'select_account';
		}
		nocache_headers();
		wp_redirect( self::PROVIDERS[ $provider ]['authorize'] . '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 ) ); // phpcs:ignore WordPress.Security.SafeRedirect -- fixed addresses above.
		exit;
	}

	/* ---------- Step 2: and back ---------- */

	public function google_return(): void {
		$this->finish( 'google', self::query( 'state' ), self::query( 'code' ), self::query( 'error' ), array() );
	}

	/**
	 * Apple posts its answer from its own site, and browsers hold back our cookies on that kind of
	 * request. So keep the answer for a moment and reload this address as a normal visit.
	 */
	public function apple_return(): void {
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			// phpcs:disable WordPress.Security.NonceVerification -- checked against the saved state.
			$state = isset( $_POST['state'] ) && is_string( $_POST['state'] ) ? sanitize_text_field( wp_unslash( $_POST['state'] ) ) : '';
			$saved = '' !== $state ? get_transient( self::slot( $state ) ) : false;
			if ( ! is_array( $saved ) || 'apple' !== $saved['provider'] || isset( $saved['answer'] ) ) {
				$this->leave( '', 'failed' );
			}
			$user            = isset( $_POST['user'] ) && is_string( $_POST['user'] ) ? json_decode( wp_unslash( $_POST['user'] ), true ) : array();
			$saved['answer'] = array(
				'code'  => isset( $_POST['code'] ) && is_string( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '',
				'error' => isset( $_POST['error'] ) && is_string( $_POST['error'] ) ? sanitize_text_field( wp_unslash( $_POST['error'] ) ) : '',
				'first' => is_string( $user['name']['firstName'] ?? null ) ? sanitize_text_field( $user['name']['firstName'] ) : '',
				'last'  => is_string( $user['name']['lastName'] ?? null ) ? sanitize_text_field( $user['name']['lastName'] ) : '',
			);
			// phpcs:enable
			set_transient( self::slot( $state ), $saved, self::LIFETIME );
			nocache_headers();
			wp_safe_redirect( add_query_arg( 'state', rawurlencode( $state ), self::return_url( 'apple' ) ), 303 );
			exit;
		}
		$state  = self::query( 'state' );
		$saved  = '' !== $state ? get_transient( self::slot( $state ) ) : false;
		$answer = is_array( $saved ) ? ( $saved['answer'] ?? array() ) : array();
		$this->finish( 'apple', $state, $answer['code'] ?? '', $answer['error'] ?? '', $answer );
	}

	private function finish( string $provider, string $state, string $code, string $error, array $answer ): void {
		$saved = '' !== $state ? get_transient( self::slot( $state ) ) : false;
		$tie   = isset( $_COOKIE[ self::COOKIE ] ) && is_string( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		if ( ! is_array( $saved ) || $provider !== $saved['provider'] || '' === $tie || ! hash_equals( $saved['tie'], hash( 'sha256', $tie ) ) ) {
			$this->leave( '', 'failed' ); // Too old, used already, or started in another browser.
		}
		delete_transient( self::slot( $state ) );
		self::cookie( self::COOKIE, '' );
		$next = $saved['next'];

		if ( '' !== $error || '' === $code ) {
			// WordPress removes "error" from the address before we see it, so no code at all means Google's Cancel.
			$this->leave( $next, in_array( $error, array( '', 'access_denied', 'user_cancelled_authorize' ), true ) ? 'cancelled' : 'failed' );
		}
		$claims = $this->claims( $provider, $code, $saved['nonce'] );
		if ( is_wp_error( $claims ) ) {
			wc_get_logger()->warning( self::PROVIDERS[ $provider ]['label'] . ' sign-in failed: ' . $claims->get_error_message(), array( 'source' => 'ses-signin' ) );
			$this->leave( $next, 'failed' );
		}

		$meta  = self::meta_key( $provider );
		$users = get_users(
			array(
				'meta_key'   => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => $claims['sub'], // phpcs:ignore WordPress.DB.SlowDBQuery
				'number'     => 1,
			)
		);
		$user  = $users[0] ?? null;

		if ( ! $user ) {
			$email = sanitize_email( is_string( $claims['email'] ?? null ) ? $claims['email'] : '' );
			if ( '' === $email || ! filter_var( $claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN ) ) {
				$this->leave( $next, 'email' );
			}
			$existing = get_user_by( 'email', $email );
			if ( $existing ) {
				if ( self::is_staff( $existing ) ) {
					$this->leave( $next, 'staff' );
				}
				$ticket = bin2hex( random_bytes( 20 ) );
				set_transient(
					self::slot( $ticket ),
					array(
						'link' => $existing->ID,
						'meta' => $meta,
						'sub'  => $claims['sub'],
					),
					self::LIFETIME
				);
				self::cookie( self::LINK_COOKIE, $ticket );
				$this->leave( $next, 'link' );
			}
			$first = $answer['first'] ?? '';
			$last  = $answer['last'] ?? '';
			if ( 'google' === $provider ) {
				$first = sanitize_text_field( is_string( $claims['given_name'] ?? null ) ? $claims['given_name'] : '' );
				$last  = sanitize_text_field( is_string( $claims['family_name'] ?? null ) ? $claims['family_name'] : '' );
			}
			$id = wc_create_new_customer(
				$email,
				'',
				wp_generate_password( 32, true, true ),
				array_filter(
					array(
						'first_name'   => $first,
						'last_name'    => $last,
						'display_name' => trim( $first . ' ' . $last ),
					)
				)
			);
			if ( is_wp_error( $id ) ) {
				wc_get_logger()->warning( 'Could not create the account: ' . $id->get_error_code(), array( 'source' => 'ses-signin' ) );
				$this->leave( $next, 'failed' );
			}
			update_user_meta( $id, $meta, $claims['sub'] );
			$user = get_user_by( 'id', $id );
		}

		if ( self::is_staff( $user ) ) {
			$this->leave( $next, 'staff' );
		}
		wc_set_customer_auth_cookie( $user->ID );
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own hook.
		$this->leave( $next );
	}

	/** Swaps the one-time code for the identity token and checks it. */
	private function claims( string $provider, string $code, string $nonce ) {
		$keys   = self::keys();
		$secret = 'google' === $provider ? SES_RC_Token::decrypt( $keys['google_secret'] ) : self::apple_secret( $keys );
		if ( '' === $secret ) {
			return new WP_Error( 'ses_keys', 'the saved key could not be read. Paste it again in WooCommerce > Customer sign-in.' );
		}
		$reply = wp_remote_post(
			self::PROVIDERS[ $provider ]['token'],
			array(
				'timeout'     => 15,
				'redirection' => 0,
				'body'        => array(
					'grant_type'    => 'authorization_code',
					'code'          => $code,
					'client_id'     => $keys[ $provider . '_id' ],
					'client_secret' => $secret,
					'redirect_uri'  => self::return_url( $provider ),
				),
			)
		);
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}
		$body = json_decode( wp_remote_retrieve_body( $reply ), true );
		if ( 200 !== wp_remote_retrieve_response_code( $reply ) || ! is_string( $body['id_token'] ?? null ) ) {
			return new WP_Error( 'ses_token', 'HTTP ' . wp_remote_retrieve_response_code( $reply ) . ' ' . sanitize_text_field( is_string( $body['error'] ?? null ) ? $body['error'] : '' ) );
		}
		// The token came straight from the provider over HTTPS in answer to our own secret, so its
		// signature needs no separate check (OpenID Connect Core 3.1.3.7, and Google's guide).
		$parts  = explode( '.', $body['id_token'] );
		$claims = 3 === count( $parts ) ? json_decode( (string) base64_decode( strtr( $parts[1], '-_', '+/' ) ), true ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( ! is_array( $claims )
			|| ! in_array( $claims['iss'] ?? '', self::PROVIDERS[ $provider ]['issuers'], true )
			|| ( $claims['aud'] ?? '' ) !== $keys[ $provider . '_id' ]
			|| (int) ( $claims['exp'] ?? 0 ) < time() - 60
			|| ! is_string( $claims['nonce'] ?? null ) || ! hash_equals( $nonce, $claims['nonce'] )
			|| ! is_string( $claims['sub'] ?? null ) || '' === $claims['sub'] ) {
			return new WP_Error( 'ses_claims', 'the identity token did not pass its checks.' );
		}
		return $claims;
	}

	/** Apple's "client secret" is a short-lived note signed with the downloaded .p8 key. */
	public static function apple_secret( array $keys ): string {
		$pem = SES_RC_Token::decrypt( $keys['apple_key'] );
		$key = '' !== $pem ? openssl_pkey_get_private( $pem ) : false;
		if ( ! $key ) {
			return '';
		}
		$b64  = static fn( string $s ): string => rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$head = array(
			'alg' => 'ES256',
			'kid' => $keys['apple_key_id'],
		);
		$body = array(
			'iss' => $keys['apple_team'],
			'iat' => time(),
			'exp' => time() + 300,
			'aud' => 'https://appleid.apple.com',
			'sub' => $keys['apple_id'],
		);
		$text = $b64( wp_json_encode( $head ) ) . '.' . $b64( wp_json_encode( $body, JSON_UNESCAPED_SLASHES ) );
		if ( ! openssl_sign( $text, $der, $key, OPENSSL_ALGO_SHA256 ) ) {
			return '';
		}
		// OpenSSL wraps the two numbers of the signature (DER); the token wants them bare, 32 bytes each.
		$r_len = ord( $der[3] );
		$r     = substr( $der, 4, $r_len );
		$s     = substr( $der, 6 + $r_len );
		$raw   = str_pad( ltrim( $r, "\0" ), 32, "\0", STR_PAD_LEFT ) . str_pad( ltrim( $s, "\0" ), 32, "\0", STR_PAD_LEFT );
		return $text . '.' . $b64( $raw );
	}

	/* ---------- Linking to an account that already exists ---------- */

	/** The owner has just logged in with their password: link the Google or Apple sign-in they tried. */
	public function finish_link( $login, $user = null ): void {
		$ticket = isset( $_COOKIE[ self::LINK_COOKIE ] ) && is_string( $_COOKIE[ self::LINK_COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::LINK_COOKIE ] ) ) : '';
		if ( '' === $ticket || ! $user instanceof WP_User ) {
			return;
		}
		$saved = get_transient( self::slot( $ticket ) );
		delete_transient( self::slot( $ticket ) );
		self::cookie( self::LINK_COOKIE, '' );
		if ( is_array( $saved ) && (int) ( $saved['link'] ?? 0 ) === $user->ID && ! self::is_staff( $user ) ) {
			update_user_meta( $user->ID, $saved['meta'], $saved['sub'] );
		}
	}

	/* ---------- Helpers ---------- */

	private static function meta_key( string $provider ): string {
		return '_ses_signin_' . $provider;
	}

	private static function is_staff( WP_User $user ): bool {
		return user_can( $user, 'edit_posts' ) || user_can( $user, 'manage_woocommerce' ) || user_can( $user, SES_RC_Staff::CAP );
	}

	private static function slot( string $secret ): string {
		return 'ses_signin_' . hash( 'sha256', $secret );
	}

	private static function query( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification -- checked against the saved state.
		$value = $_GET[ $name ] ?? '';
		return is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
	}

	private static function cookie( string $name, string $value ): void {
		setcookie(
			$name,
			$value,
			array(
				'expires'  => '' === $value ? time() - DAY_IN_SECONDS : time() + self::LIFETIME,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/** Back to the account page, or to checkout once signed in. */
	private function leave( string $next, string $error = '' ): void {
		$url = wc_get_page_permalink( 'myaccount' );
		if ( '' === $error && 'checkout' === $next && is_user_logged_in() ) {
			$url = wc_get_checkout_url(); // Checkout itself asks for any missing details.
		} else {
			$args = array_filter(
				array(
					SES_RC_Accounts::NEXT => $next,
					'ses_signin'          => $error,
				)
			);
			$url  = $args ? add_query_arg( $args, $url ) : $url;
		}
		nocache_headers();
		wp_safe_redirect( $url );
		exit;
	}
}
