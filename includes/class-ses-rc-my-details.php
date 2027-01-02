<?php
/**
 * "My details" in the customer's account: see, change, keep or delete what we have saved.
 *
 * Deleting closes the account and takes the customer's contact details off their bookings.
 * Two limits, agreed with the owner:
 * - It waits while a booking is open, gear is out, money is owed, or staff have marked a
 *   dispute or police report. We can't see gear coming back, so a booking counts as open until
 *   staff press "Mark gear back and paid" on the staff page (or it is completed or cancelled).
 * - Name, business, gear, dates, payments and the hire terms agreed to stay on the booking,
 *   because a company has to keep those records for 7 years.
 *
 * Rentman has its own copy, which this can't reach, so the team is emailed to clear it there.
 * Guests have no account: they ask by email, and staff press the button on the booking.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_My_Details {

	const ENDPOINT = 'my-details';
	const RULES    = 'ses_rc_my_details_rules'; // Set once WordPress knows the new address.

	const META_BACK    = '_ses_gear_back';  // array( who, when ). Gear returned and paid for.
	const META_FLAG    = '_ses_dispute';    // array( who, when ). Dispute or police report.
	const META_ID      = '_ses_id_checked'; // array( who, when ). Never anything from the ID itself.
	const META_MONEY   = '_ses_money_in';   // array( who, when, booking total then ). Bank transfer arrived, or accounts gave credit.
	const META_ERASED  = '_ses_erased';     // Unix time the contact details came off this booking.
	const USER_KEEP    = 'ses_keep_details';    // Unix time they chose "Keep".
	const USER_REMOVED = 'ses_removed_details'; // They took details off on purpose, so don't ask until they book.

	/** What "Remove" clears: group => user meta keys. */
	const GROUPS = array(
		'mobile'   => array( 'billing_phone', 'shipping_phone' ),
		'address'  => array( 'billing_address_1', 'billing_address_2', 'billing_city', 'billing_state', 'billing_postcode', 'shipping_first_name', 'shipping_last_name', 'shipping_company', 'shipping_address_1', 'shipping_address_2', 'shipping_city', 'shipping_state', 'shipping_postcode' ),
		'business' => array( 'billing_company', SES_RC_Accounts::META_ABN ),
		'google'   => array( '_ses_signin_google' ),
		'apple'    => array( '_ses_signin_apple' ),
	);

	public function register(): void {
		if ( 'yes' !== get_option( 'woocommerce_enable_myaccount_registration' ) ) {
			return;
		}
		add_filter( 'woocommerce_get_query_vars', static fn( $vars ) => $vars + array( self::ENDPOINT => self::ENDPOINT ) );
		add_action( 'init', array( $this, 'learn_address' ), 99 );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', static fn() => self::view() === 'delete' ? 'Delete my details' : 'My details' );
		add_action( 'template_redirect', array( $this, 'handle' ), 3 );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( $this, 'page' ) );
	}

	public function learn_address(): void {
		if ( get_option( self::RULES ) !== self::ENDPOINT ) {
			flush_rewrite_rules( false );
			update_option( self::RULES, self::ENDPOINT );
		}
	}

	public static function url( string $view = '' ): string {
		$url = wc_get_account_endpoint_url( self::ENDPOINT );
		return '' === $view ? $url : add_query_arg( 'view', $view, $url );
	}

	private static function view(): string {
		// phpcs:ignore WordPress.Security.NonceVerification -- only picks what to show.
		return sanitize_key( wp_unslash( $_GET['view'] ?? '' ) );
	}

	/** People who work here can't close their own login this way. */
	private static function is_staff( int $user_id ): bool {
		return user_can( $user_id, 'edit_posts' ) || user_can( $user_id, 'manage_woocommerce' ) || user_can( $user_id, SES_RC_Staff::CAP );
	}

	/* ---------- When deleting has to wait ---------- */

	/** @return WC_Order[] Every order of a customer, or of a guest by email. */
	private static function orders_of( int $user_id, string $guest_email = '' ): array {
		$args = array( 'type' => 'shop_order', 'limit' => -1, 'status' => array_merge( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ) ); // A half-finished checkout has their address too.
		if ( $user_id ) {
			return wc_get_orders( $args + array( 'customer_id' => $user_id ) );
		}
		return '' === $guest_email ? array() : array_values(
			array_filter(
				wc_get_orders( $args + array( 'billing_email' => $guest_email ) ),
				static fn( $order ) => ! $order->get_customer_id()
			)
		);
	}

	/** Why this booking stops a delete, in words for the customer, or ''. */
	public static function wait_reason( WC_Order $order ): string {
		$number = $order->get_order_number();
		if ( $order->get_meta( self::META_FLAG ) ) {
			return 'We still need to sort something out with you on booking ' . $number . '. Please call us.';
		}
		if ( SES_RC_Guest::pays_by_card( $order ) && abs( SES_RC_Guest::difference( $order ) ) >= 0.01 ) {
			return 'Booking ' . $number . ' still has money to settle. The details can be deleted once that\'s done.';
		}
		if ( $order->has_status( array( 'cancelled', 'refunded', 'failed', 'completed', 'checkout-draft' ) ) || $order->get_meta( self::META_BACK ) || null !== SES_RC_Guest::cancel_refund( $order ) ) {
			return '';
		}
		$hire = SES_RC_Shop::hire_details( $order );
		if ( $hire['end'] && $hire['end'] < new DateTimeImmutable( 'today', wp_timezone() ) ) {
			return 'We haven\'t marked booking ' . $number . ' as returned and paid for yet. If you\'ve brought the gear back and paid, call us and we\'ll fix it.';
		}
		return 'Booking ' . $number . ' is still open. The details can be deleted once the gear is back and paid for.';
	}

	/** @param WC_Order[] $orders */
	private static function wait_reasons( array $orders ): array {
		return array_values( array_filter( array_map( array( self::class, 'wait_reason' ), $orders ) ) );
	}

	/* ---------- Taking details off ---------- */

	/** Keeps what a company must keep. Everything that reaches the person, or says where they live or held their event, goes. */
	private static function clean_order( WC_Order $order, string $abn ): void {
		$hide = array_filter( array( $order->get_billing_email(), $order->get_billing_phone(), $order->get_shipping_phone() ) );
		do_action( 'woocommerce_privacy_before_remove_order_personal_data', $order ); // Clears WooCommerce's own customer report.

		if ( '' !== $abn && '' === SES_RC_Guest::abn( $order ) ) {
			$order->update_meta_data( '_wc_other/' . SES_RC_Guest::FIELD_ABN, $abn ); // It was only on the account.
		}
		foreach ( array( 'address_1', 'address_2', 'city', 'state', 'postcode', 'phone' ) as $part ) {
			$order->{'set_billing_' . $part}( '' );
			$order->{'set_shipping_' . $part}( '' );
		}
		foreach ( array( 'first_name', 'last_name', 'company' ) as $part ) {
			$order->{'set_shipping_' . $part}( '' );
		}
		$order->set_billing_email( '' );
		$order->set_customer_note( '' );
		$order->set_customer_ip_address( '' );
		$order->set_customer_user_agent( '' );
		$order->set_customer_id( 0 );
		foreach ( array( '_ses_venue', '_ses_venue_address', '_wc_other/' . SES_RC_Shop::FIELD_VENUE, '_wc_other/' . SES_RC_Shop::FIELD_ADDRESS, '_wc_other/' . SES_RC_Delivery::FIELD_NAME, '_wc_other/' . SES_RC_Delivery::FIELD_PHONE, SES_RC_Places::META_PIN, SES_RC_Requests::META_PAYLOAD, '_billing_address_index', '_shipping_address_index', '_wc_order_attribution_user_agent' ) as $key ) {
			$order->delete_meta_data( $key );
		}
		$order->update_meta_data( self::META_ERASED, time() );
		$order->save();
		do_action( 'woocommerce_privacy_remove_order_personal_data', $order );

		foreach ( $hide ? wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) : array() as $note ) {
			$text = str_ireplace( $hide, '(removed)', $note->content );
			if ( $text !== $note->content ) {
				wp_update_comment( array( 'comment_ID' => $note->id, 'comment_content' => $text ) );
			}
		}
		$order->add_order_note( 'The customer asked us to delete their details. Contact and event details were removed. Name, gear, dates and payments stay for our company records.' );
	}

	/** Rentman is cleared by hand, so nothing is deleted until the team has been told. */
	private static function tell_team( string $name, string $email, array $orders ): bool {
		$lines = array(
			$name . ' (' . $email . ') asked us to delete their details. The website has done its part.',
			'',
			'This is a job for accounts:',
			'1. Ask the customer\'s account manager to approve it. Change nothing in Rentman before they do.',
			'2. In Rentman, find the customer and remove their phone, email and address. Leave their name, jobs and invoices.',
			'3. Email them to say it\'s done.',
			'4. Delete this email.',
		);
		$jobs  = array();
		foreach ( $orders as $order ) {
			$request = (string) $order->get_meta( SES_RC_Requests::META_REQUEST_ID );
			$job     = SES_RC_Watch::job_number( $order );
			if ( '' !== $request || '' !== $job ) {
				$jobs[] = 'Website booking ' . $order->get_order_number() . ( '' !== $request ? ', Rentman request ' . $request : '' ) . ( '' !== $job ? ', Rentman job ' . $job : '' );
			}
		}
		if ( $jobs ) {
			$lines = array_merge( $lines, array( '', 'Their bookings:' ), $jobs );
		}
		// We never checked that an account's email is really theirs, so earlier guest bookings are left for a person to decide.
		$guest = array_filter( $orders && ! $orders[0]->get_customer_id() ? array() : self::orders_of( 0, $email ), array( 'SES_RC_Guest', 'is_guest_order' ) );
		if ( $guest ) {
			$lines = array_merge( $lines, array( '', 'They may also have booked as a guest with this email. If it\'s the same person, press "Delete this guest\'s details" here:', SES_RC_Staff::url( reset( $guest ) ) ) );
		}
		return SES_RC_Email::team( 'ACTION NEEDED: clear a customer\'s details in Rentman', $lines, null, SES_RC_Settings::accounts_email() );
	}

	private static function tell_customer( string $first_name, string $email ): void {
		$lines = array(
			'We\'ve deleted your contact details from our website. If you had an account, it\'s closed.',
			'We keep your name, what you hired and your payments for 7 years, because companies have to.',
			'Our team will also clear your details from our booking system, and email you when that\'s done.',
		);
		SES_RC_Email::send( $email, 'Your details have been deleted', 'Your details have been deleted', SES_RC_Email::text( $first_name, $lines ) );
	}

	/** @return string What went wrong, or ''. */
	private static function delete_customer( int $user_id ): string {
		$user = get_userdata( $user_id );
		if ( ! $user || self::is_staff( $user_id ) ) {
			return 'This is a staff login, so it can\'t be deleted here.';
		}
		$orders = self::orders_of( $user_id );
		$wait   = self::wait_reasons( $orders );
		if ( $wait ) {
			return $wait[0];
		}
		$customer = new WC_Customer( $user_id );
		$first    = $customer->get_billing_first_name() ?: $user->first_name;
		$name     = trim( $first . ' ' . ( $customer->get_billing_last_name() ?: $user->last_name ) );
		$email    = $customer->get_billing_email() ?: $user->user_email;
		$abn      = (string) $customer->get_meta( SES_RC_Accounts::META_ABN );
		if ( ! self::tell_team( $name ?: 'A customer', $email, $orders ) ) {
			return 'Sorry, something went wrong and nothing was deleted. Please call us and we\'ll do it for you.';
		}
		foreach ( $orders as $order ) {
			self::clean_order( $order, $abn );
		}
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}
		if ( WC()->session ) {
			WC()->session->destroy_session();
		}
		WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		wp_clear_auth_cookie();
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $user_id );
		self::tell_customer( $first, $email );
		return '';
	}

	/** Staff press this on a guest's booking. Covers every guest booking made with the same email. */
	public static function delete_guest( WC_Order $order ): string {
		$email  = $order->get_billing_email();
		$orders = self::orders_of( 0, $email );
		$wait   = self::wait_reasons( $orders );
		if ( '' === $email || $wait ) {
			return $wait[0] ?? 'This guest\'s details are already deleted.';
		}
		$first = $order->get_billing_first_name();
		if ( ! self::tell_team( trim( $order->get_formatted_billing_full_name() ), $email, $orders ) ) {
			return 'The email about Rentman didn\'t send, so nothing was deleted. Try again.';
		}
		foreach ( $orders as $one ) {
			self::clean_order( $one, '' );
		}
		self::tell_customer( $first, $email );
		return '';
	}

	/* ---------- Buttons on the page ---------- */

	public function handle(): void {
		$do = isset( $_POST['ses_my_details'] ) ? sanitize_key( wp_unslash( $_POST['ses_my_details'] ) ) : '';
		if ( '' === $do || ! is_user_logged_in() ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ses_my_details_nonce'] ?? '' ) ), 'ses_my_details' ) ) {
			wc_add_notice( 'That took too long, so nothing was changed. Please try again.', 'error' );
		} elseif ( 'keep' === $do ) {
			update_user_meta( $user_id, self::USER_KEEP, time() );
			wc_add_notice( 'Your details are saved for next time.' );
		} elseif ( isset( self::GROUPS[ $do ] ) ) {
			foreach ( self::GROUPS[ $do ] as $key ) {
				delete_user_meta( $user_id, $key );
			}
			if ( in_array( $do, array( 'mobile', 'address' ), true ) ) {
				update_user_meta( $user_id, self::USER_REMOVED, time() );
			}
			$signin = in_array( $do, array( 'google', 'apple' ), true );
			wc_add_notice( $signin ? ucfirst( $do ) . ' sign-in is removed. Next time, log in with your email and password. If you don\'t have a password, press "Lost your password?" on the log-in page.' : 'Removed.' );
		} elseif ( 'delete' === $do ) {
			$problem = self::delete_customer( $user_id );
			if ( '' === $problem ) {
				nocache_headers();
				wp_safe_redirect( add_query_arg( 'ses_deleted', '1', wc_get_page_permalink( 'myaccount' ) ) );
				exit;
			}
			wc_add_notice( $problem, 'error' );
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/* ---------- The page ---------- */

	public function page(): void {
		$view = self::view();
		if ( 'change' === $view ) {
			SES_RC_Accounts::change_form();
			return;
		}
		if ( 'delete' === $view ) {
			$this->delete_page();
			return;
		}
		$user     = wp_get_current_user();
		$customer = new WC_Customer( $user->ID );
		$abn      = (string) $customer->get_meta( SES_RC_Accounts::META_ABN );
		$change   = '<a href="' . esc_url( self::url( 'change' ) ) . '">Change<span class="screen-reader-text"> my %s</span></a>';
		$address  = array_filter( array( $customer->get_billing_address_1(), trim( $customer->get_billing_city() . ' ' . $customer->get_billing_state() . ' ' . $customer->get_billing_postcode() ) ) );
		$rows     = array(
			array( 'Name', trim( ( $customer->get_billing_first_name() ?: $user->first_name ) . ' ' . ( $customer->get_billing_last_name() ?: $user->last_name ) ), $change, '' ),
			array( 'Email', $user->user_email, '<a href="' . esc_url( wc_get_account_endpoint_url( 'edit-account' ) ) . '">Change<span class="screen-reader-text"> my %s</span></a>', '' ),
			array( 'Mobile', $customer->get_billing_phone(), $change, 'mobile' ),
			array( 'Address', $customer->get_billing_address_1() ? implode( ', ', $address ) : '', $change, 'address' ),
			array( 'Business', trim( $customer->get_billing_company() . ( $abn ? ' (ABN ' . $abn . ')' : '' ) ), $change, 'business' ),
		);
		if ( $customer->get_billing_email() && strtolower( $customer->get_billing_email() ) !== strtolower( $user->user_email ) ) {
			array_splice( $rows, 2, 0, array( array( 'Quotes go to', $customer->get_billing_email(), '<a href="' . esc_url( wc_get_account_endpoint_url( 'edit-address/billing' ) ) . '">Change<span class="screen-reader-text"> where my %s</span></a>', '' ) ) );
		}
		foreach ( array( 'google' => 'Google', 'apple' => 'Apple' ) as $key => $label ) {
			if ( get_user_meta( $user->ID, '_ses_signin_' . $key, true ) ) {
				$rows[] = array( 'Sign-in', $label, '', $key );
			}
		}

		echo '<p class="ses-lead">This is what we have saved for you. It\'s your choice what stays.</p>';
		echo '<form method="post" class="ses-mine">';
		wp_nonce_field( 'ses_my_details', 'ses_my_details_nonce' );
		foreach ( $rows as $row ) {
			$empty = '' === $row[1];
			echo '<div class="ses-row"><span>' . esc_html( $row[0] ) . '</span><b>' . ( $empty ? '<i>Not saved</i>' : esc_html( $row[1] ) ) . '</b><span class="ses-do">';
			echo sprintf( $empty ? str_replace( '>Change<', '>Add<', $row[2] ) : $row[2], esc_html( strtolower( $row[0] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
			if ( '' !== $row[3] && ! $empty ) {
				echo '<button type="submit" name="ses_my_details" value="' . esc_attr( $row[3] ) . '">Remove<span class="screen-reader-text"> my ' . esc_html( strtolower( $row[0] ) ) . '</span></button>';
			}
			echo '</span></div>';
		}
		$kept = (int) get_user_meta( $user->ID, self::USER_KEEP, true );
		echo '<h2>Keep or delete?</h2><div class="ses-choice"><div><h3>Keep my details</h3><p>Next time you book, the form is filled in for you.</p>';
		echo $kept ? '<p class="ses-kept">You chose this on ' . esc_html( wp_date( 'j M Y', $kept ) ) . '.</p>' : '<button type="submit" class="ses-pill" name="ses_my_details" value="keep">Keep them</button>';
		echo '</div><div><h3>Delete my details</h3><p>We close your account and remove what we can.</p><a class="ses-pill" href="' . esc_url( self::url( 'delete' ) ) . '">Delete them</a></div></div></form>';
	}

	private function delete_page(): void {
		$user_id = get_current_user_id();
		$back    = '<a class="ses-pill" href="' . esc_url( self::url() ) . '">Go back</a>';
		$wait    = self::is_staff( $user_id ) ? array( 'This is a staff login, so it can\'t be deleted here.' ) : self::wait_reasons( self::orders_of( $user_id ) );
		if ( $wait ) {
			echo '<div class="ses-wait"><h2>You can\'t delete these yet</h2><p>' . implode( '</p><p>', array_map( 'esc_html', $wait ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped.
			SES_RC_Account_Home::phone_line( 'Questions?' );
			echo '<p class="ses-end">' . $back . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
			return;
		}
		echo '<p class="ses-lead">This closes your account. It can\'t be undone.</p><div class="ses-two ses-what"><div><h2>We delete</h2><ul class="ses-goes">
			<li>Your account and how you sign in</li><li>Your mobile, email and address</li><li>Your saved cart</li><li>Your notes and event addresses on past bookings</li></ul></div>
			<div><h2>We keep for 7 years</h2><ul class="ses-stays"><li>Your name, and your business name and ABN</li><li>What you hired, when, and what you paid</li><li>The hire terms you agreed to</li></ul>
			<p>Companies have to keep these records. We don\'t use them for anything else.</p></div></div>
			<p>Our team also clears your details from our booking system, and emails you when it\'s done.</p>';
		echo '<form method="post" class="ses-end">';
		wp_nonce_field( 'ses_my_details', 'ses_my_details_nonce' );
		echo '<button type="submit" class="ses-pill ses-dark" name="ses_my_details" value="delete">Delete my details</button> ' . $back . '</form>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
	}
}
