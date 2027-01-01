<?php
/**
 * Accounts: a customer signs up, with all their details, before sending a hire request.
 *
 * - Visitors who open the checkout are sent to the account page, then straight back once
 *   they have signed up or logged in. WooCommerce keeps their hire list through this.
 * - The sign-up form asks for name, mobile, address and (optional) company and ABN, and
 *   saves them as the customer's billing details, so checkout is already filled in.
 *
 * Needs "Allow customers to create an account on the My account page" switched on in
 * WooCommerce > Settings > Accounts & Privacy. While that is off, visitors are not sent
 * away from checkout, because they would have no way to sign up.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Accounts {

	const META_ABN = 'ses_abn';
	const NEXT     = 'ses_next';

	public function register(): void {
		if ( 'yes' !== get_option( 'woocommerce_enable_myaccount_registration' ) ) {
			return;
		}

		// No account, no hire request. Also covers requests sent straight to the checkout API.
		add_filter( 'woocommerce_checkout_registration_required', '__return_true', 20 );
		add_filter( 'woocommerce_checkout_registration_enabled', '__return_false', 20 );
		add_action( 'template_redirect', array( $this, 'send_visitor_to_sign_up' ), 5 );
		add_filter( 'woocommerce_registration_redirect', array( $this, 'after_sign_in' ), 20 );
		add_filter( 'woocommerce_login_redirect', array( $this, 'after_sign_in' ), 20 );

		// Sign-up form.
		add_action( 'woocommerce_before_customer_login_form', array( $this, 'intro' ) );
		add_action( 'woocommerce_register_form_start', array( $this, 'person_fields' ) );
		add_action( 'woocommerce_register_form', array( $this, 'business_and_address_fields' ), 5 );
		add_filter( 'woocommerce_process_registration_errors', array( $this, 'validate' ) );
		add_filter( 'woocommerce_new_customer_data', array( $this, 'name_account' ) );
		add_action( 'woocommerce_created_customer', array( $this, 'save' ) );
		add_filter( 'woocommerce_add_success', array( $this, 'success_text' ) );

		// ABN on the user's screen in wp-admin.
		add_filter( 'woocommerce_customer_meta_fields', array( $this, 'admin_field' ) );
	}

	/* ---------- Checkout gate ---------- */

	public function send_visitor_to_sign_up(): void {
		if ( is_user_logged_in() || ! is_checkout() || is_wc_endpoint_url() || WC()->cart->is_empty() ) {
			return;
		}
		nocache_headers();
		wp_safe_redirect( add_query_arg( self::NEXT, 'checkout', wc_get_page_permalink( 'myaccount' ) ) );
		exit;
	}

	private function is_booking(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification -- only picks a page and wording.
		return 'checkout' === sanitize_key( wp_unslash( $_GET[ self::NEXT ] ?? '' ) ) && WC()->cart && ! WC()->cart->is_empty();
	}

	public function after_sign_in( $url ) {
		return $this->is_booking() ? wc_get_checkout_url() : $url;
	}

	/* ---------- Sign-up form ---------- */

	/** Field name => [ label, required, input args ]. Names match WooCommerce's customer meta keys. */
	private static function fields(): array {
		return array(
			'billing_first_name' => array( 'First name', true, array( 'class' => array( 'form-row-first' ), 'autocomplete' => 'given-name' ) ),
			'billing_last_name'  => array( 'Last name', true, array( 'class' => array( 'form-row-last' ), 'autocomplete' => 'family-name' ) ),
			'billing_phone'      => array( 'Mobile', true, array( 'type' => 'tel', 'autocomplete' => 'tel' ) ),
			'billing_company'    => array( 'Company', false, array( 'autocomplete' => 'organization' ) ),
			self::META_ABN       => array( 'ABN', false, array( 'custom_attributes' => array( 'inputmode' => 'numeric' ) ) ),
			'billing_address_1'  => array( 'Street address', true, array( 'autocomplete' => 'address-line1' ) ),
			'billing_city'       => array( 'Suburb', true, array( 'autocomplete' => 'address-level2' ) ),
			'billing_state'      => array( 'State', true, array( 'class' => array( 'form-row-first' ), 'type' => 'select', 'autocomplete' => 'address-level1', 'default' => 'NSW' ) ),
			'billing_postcode'   => array( 'Postcode', true, array( 'class' => array( 'form-row-last' ), 'autocomplete' => 'postal-code', 'custom_attributes' => array( 'inputmode' => 'numeric' ) ) ),
		);
	}

	private static function posted( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce checks the sign-up nonce before it uses anything.
		$value = $_POST[ $name ] ?? '';
		return is_string( $value ) ? trim( sanitize_text_field( wp_unslash( $value ) ) ) : '';
	}

	private static function show( array $names ): void {
		$fields = self::fields();
		foreach ( $names as $name ) {
			[ $label, $required, $args ] = $fields[ $name ];
			if ( 'billing_state' === $name ) {
				$args['options'] = WC()->countries->get_states( 'AU' );
			}
			$value = self::posted( $name );
			woocommerce_form_field(
				$name,
				$args + array(
					'id'       => 'reg_' . $name,
					'label'    => $label,
					'required' => $required,
					'class'    => array( 'form-row-wide' ),
				),
				'' === $value ? null : $value
			);
		}
	}

	public function intro(): void {
		$text = $this->is_booking() ? 'Create an account to book. Your hire list is saved and you will come straight back to it.' : 'Create an account to book hire gear.';
		echo '<div class="woocommerce-info">' . esc_html( $text ) . ' Already have one? <a href="#username">Log in</a>.</div>';
		// New customers first; WooCommerce puts the log-in form first.
		echo '<style>
			#customer_login{display:flex;flex-wrap:wrap;gap:40px;align-items:flex-start}
			#customer_login::before,#customer_login::after{display:none}
			#customer_login>.u-column1,#customer_login>.u-column2{float:none;width:auto;max-width:none;flex:1 1 280px;min-width:0}
			#customer_login>.u-column2{order:-1;flex:1.6 1 320px}
			#customer_login .register h3{clear:both;margin:0;padding:16px 0 8px;font-size:1.1em}
			#customer_login .register .woocommerce-privacy-policy-text{clear:both;padding-top:12px;font-size:.9em}
		</style>';
	}

	public function person_fields(): void {
		self::show( array( 'billing_first_name', 'billing_last_name', 'billing_phone' ) );
	}

	public function business_and_address_fields(): void {
		echo '<h3>Hiring for a business?</h3>';
		self::show( array( 'billing_company', self::META_ABN ) );
		echo '<h3>Your address</h3>';
		self::show( array( 'billing_address_1', 'billing_city', 'billing_state', 'billing_postcode' ) );
	}

	public function validate( WP_Error $errors ): WP_Error {
		foreach ( self::fields() as $name => $field ) {
			if ( $field[1] && '' === self::posted( $name ) ) {
				$errors->add( 'ses_' . $name, sprintf( 'Please enter your %s.', strtolower( $field[0] ) ) );
			}
		}
		$phone = self::posted( 'billing_phone' );
		if ( '' !== $phone && ( ! WC_Validation::is_phone( $phone ) || strlen( preg_replace( '/\D/', '', $phone ) ) < 8 ) ) {
			$errors->add( 'ses_phone', 'Please check your mobile number.' );
		}
		$postcode = self::posted( 'billing_postcode' );
		if ( '' !== $postcode && ! preg_match( '/^\d{4}$/', $postcode ) ) {
			$errors->add( 'ses_postcode', 'Please enter a 4 digit postcode.' );
		}
		$state = self::posted( 'billing_state' );
		if ( '' !== $state && ! isset( WC()->countries->get_states( 'AU' )[ $state ] ) ) {
			$errors->add( 'ses_state', 'Please choose your state.' );
		}
		$abn = self::posted( self::META_ABN );
		if ( '' !== $abn && ! self::is_abn( $abn ) ) {
			$errors->add( 'ses_abn', 'Please check your ABN. It should be 11 digits.' );
		}
		return $errors;
	}

	/** The ABN check-digit rule published by the Australian Business Register. */
	public static function is_abn( string $abn ): bool {
		$digits = preg_replace( '/\s/', '', $abn );
		if ( ! preg_match( '/^[1-9]\d{10}$/', $digits ) ) {
			return false;
		}
		$sum = 0;
		foreach ( array( 10, 1, 3, 5, 7, 9, 11, 13, 15, 17, 19 ) as $i => $weight ) {
			$sum += $weight * ( (int) $digits[ $i ] - ( 0 === $i ? 1 : 0 ) );
		}
		return 0 === $sum % 89;
	}

	/** True only while WooCommerce is handling our sign-up form, not for accounts made another way. */
	private static function is_sign_up(): bool {
		$nonce = self::posted( 'woocommerce-register-nonce' );
		return isset( $_POST['register'] ) && '' !== $nonce && wp_verify_nonce( $nonce, 'woocommerce-register' );
	}

	public function name_account( $data ) {
		if ( self::is_sign_up() ) {
			$data['first_name']   = self::posted( 'billing_first_name' );
			$data['last_name']    = self::posted( 'billing_last_name' );
			$data['display_name'] = trim( $data['first_name'] . ' ' . $data['last_name'] );
		}
		return $data;
	}

	public function save( $customer_id ): void {
		if ( ! self::is_sign_up() ) {
			return;
		}
		$customer = new WC_Customer( $customer_id );
		foreach ( array_keys( self::fields() ) as $name ) {
			if ( self::META_ABN === $name ) {
				$customer->update_meta_data( self::META_ABN, preg_replace( '/\D/', '', self::posted( $name ) ) );
			} else {
				$customer->{'set_' . $name}( self::posted( $name ) );
			}
		}
		$customer->set_billing_country( 'AU' );
		$customer->set_billing_email( $customer->get_email() );
		$customer->save();
	}

	/** WooCommerce says log-in details were emailed, which isn't so when that email is off. */
	public function success_text( $message ) {
		if ( ! self::is_sign_up() ) {
			return $message;
		}
		return $this->is_booking() ? 'Your account is ready. Now tell us about your event.' : 'Your account is ready.';
	}

	public function admin_field( $fields ) {
		$fields['billing']['fields'][ self::META_ABN ] = array(
			'label'       => 'ABN',
			'description' => '',
		);
		return $fields;
	}
}
