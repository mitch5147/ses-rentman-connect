<?php
/**
 * How the customer's account area looks and where it points them next.
 *
 * - The account home says what to do next: finish a saved cart, or pick gear, or ask us.
 * - The details page (class-ses-rc-accounts.php) is shown as one step on the way to a booking.
 * - Tabs run across the top in plain words. Downloads and saved cards are left out, because
 *   hire customers have neither.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Account_Home {

	/** Shop categories shown as photo tiles. Ones that don't exist or have no photo are skipped. */
	const TILES = array(
		'pa-kits'            => 'Clear sound for speeches and parties',
		'battery-lights'     => 'No power point needed',
		'party-stage-lights' => 'Colour for dance floors and stages',
	);

	/** Media library name of the event photo on the account pages. Without it they are plain. */
	const PHOTO = 'ses-speed-stage-lights';

	const STATUS = array(
		'pending'    => 'Waiting for payment',
		'failed'     => 'Payment didn\'t go through',
		'on-hold'    => 'We\'re checking it',
		'processing' => 'Confirmed',
		'completed'  => 'Finished',
		'cancelled'  => 'Cancelled',
		'refunded'   => 'Refunded',
	);

	public function register(): void {
		if ( 'yes' !== get_option( 'woocommerce_enable_myaccount_registration' ) ) {
			return;
		}
		add_filter( 'woocommerce_account_menu_items', array( $this, 'tabs' ), 20 );
		add_filter( 'wp_nav_menu_objects', array( $this, 'menu_log_out' ), 20, 2 );
		add_filter( 'render_block_woocommerce/checkout', array( $this, 'signed_in_as' ), 20 ); // Above the card note.
		add_filter( 'woocommerce_endpoint_orders_title', static fn() => 'My bookings' );
		add_filter( 'woocommerce_endpoint_view-order_title', static fn() => 'Your booking' );
		add_filter( 'woocommerce_endpoint_edit-address_title', static fn() => 'Address' );
		add_filter( 'woocommerce_endpoint_edit-account_title', static fn() => 'Email and password' );
		add_action( 'woocommerce_account_content', array( $this, 'heading' ), 1 );
		add_filter( 'woocommerce_account_orders_columns', array( $this, 'booking_columns' ) );
		add_action( 'woocommerce_my_account_my_orders_column_ses-hire', static fn( $order ) => print( esc_html( self::when( $order ) ) ) );
		add_action( 'woocommerce_my_account_my_orders_column_order-status', static fn( $order ) => print( esc_html( self::status( $order ) ) ) );
		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'booking_actions' ), 20 );
		add_filter( 'body_class', array( $this, 'body_class' ) );
		add_action( 'woocommerce_before_account_navigation', array( $this, 'style' ) );
		add_action( 'woocommerce_account_content', array( $this, 'home' ), 7 ); // After the details form had its turn.
	}

	private static function on_details_page(): bool {
		return is_user_logged_in() && is_account_page() && ! is_wc_endpoint_url() && SES_RC_Accounts::asks_for_details( get_current_user_id() );
	}

	public function body_class( $classes ) {
		if ( is_user_logged_in() && is_account_page() ) {
			$classes[] = 'ses-account';
			if ( self::on_details_page() ) {
				$classes[] = 'ses-account-details';
			}
		}
		return $classes;
	}

	public function tabs( $items ) {
		unset( $items['downloads'], $items['payment-methods'], $items['edit-address'] );
		$at    = (int) array_search( 'orders', array_keys( $items ), true ) + 1;
		$items = array_slice( $items, 0, $at, true ) + array( SES_RC_My_Details::ENDPOINT => 'My details' ) + array_slice( $items, $at, null, true );
		$names = array(
			'dashboard'       => 'Home',
			'orders'          => 'My bookings',
			'edit-account'    => 'Password',
			'customer-logout' => 'Log out',
		);
		foreach ( $names as $key => $name ) {
			if ( isset( $items[ $key ] ) ) {
				$items[ $key ] = $name;
			}
		}
		return $items;
	}

	/**
	 * "Log out" in the site's menu, for people who are signed in: its own line in the phone menu, and
	 * under "My account" on a computer, where the row of links is already full.
	 */
	public function menu_log_out( $items, $args ) {
		$where = $args->theme_location ?? '';
		if ( ! is_user_logged_in() || ! in_array( $where, array( 'primary', 'mobile' ), true ) ) {
			return $items;
		}
		$page = wc_get_page_id( 'myaccount' );
		foreach ( $items as $i => $item ) {
			if ( 'page' !== $item->object || (int) $item->object_id !== $page ) {
				continue;
			}
			$out                   = clone $item;
			$out->ID               = 0;
			$out->db_id            = PHP_INT_MAX; // Not a saved menu item, so it can't be another one's parent.
			$out->title            = 'Log out';
			$out->url              = wc_logout_url();
			$out->object           = 'custom';
			$out->type             = 'custom';
			$out->object_id        = 0;
			$out->current          = false;
			$out->classes          = array( 'menu-item', 'ses-log-out' );
			$out->menu_item_parent = $item->menu_item_parent;
			if ( 'primary' === $where && ! $item->menu_item_parent ) {
				$item->classes[]       = 'menu-item-has-children';
				$out->menu_item_parent = (string) $item->db_id;
			}
			array_splice( $items, (int) array_search( $i, array_keys( $items ), true ) + 1, 0, array( $out ) );
			break;
		}
		return $items;
	}

	/** At checkout: whose account this is, and the way out of it. */
	public function signed_in_as( $html ) {
		if ( ! is_user_logged_in() || ! WC()->cart || WC()->cart->is_empty() ) {
			return $html;
		}
		return sprintf(
			'<p class="ses-signed-in" style="margin:0 0 18px;overflow-wrap:anywhere">Signed in as <strong>%s</strong>. Not you? <a href="%s" style="display:inline-block;padding:8px 0">Log out</a></p>',
			esc_html( wp_get_current_user()->user_email ),
			esc_url( wc_logout_url() )
		) . $html;
	}

	/** The theme's "My account" banner is hidden, so each tab gets its own heading. */
	public function heading(): void {
		$endpoint = is_wc_endpoint_url() ? WC()->query->get_current_endpoint() : '';
		$title    = $endpoint ? WC()->query->get_endpoint_title( $endpoint ) : '';
		if ( $title ) {
			echo '<h1>' . esc_html( $title ) . '</h1>';
		}
	}

	/** The bookings table: when the hire is matters more than when it was sent. */
	public function booking_columns( $columns ) {
		return array(
			'order-number'  => 'Booking',
			'ses-hire'      => 'Hire dates',
			'order-status'  => 'Status',
			'order-date'    => 'Sent',
			'order-actions' => $columns['order-actions'] ?? 'Actions',
		);
	}

	/** The gear is already booked in Rentman by the time there is something to pay, so cancelling goes through us. */
	public function booking_actions( $actions ) {
		unset( $actions['cancel'] );
		return $actions;
	}

	/** An extra payment has no dates of its own. */
	private static function when( WC_Order $order ): string {
		$for = $order->get_meta( SES_RC_Guest::META_EXTRA_FOR );
		return $for ? 'Extra for booking #' . $for : ( self::hire_dates( $order ) ?: 'Not set' );
	}

	private static function hire_dates( WC_Order $order ): string {
		$hire = SES_RC_Shop::hire_details( $order );
		if ( ! $hire['start'] ) {
			return '';
		}
		$dates = wp_date( 'j M Y', $hire['start']->getTimestamp() );
		return $hire['end'] && $hire['end'] > $hire['start'] ? $dates . ' to ' . wp_date( 'j M Y', $hire['end']->getTimestamp() ) : $dates;
	}

	private static function status( WC_Order $order ): string {
		return self::STATUS[ $order->get_status() ] ?? wc_get_order_status_name( $order->get_status() );
	}

	private static function photo(): string {
		$photo = get_page_by_path( self::PHOTO, OBJECT, 'attachment' );
		return $photo ? wp_get_attachment_image( $photo->ID, 'large', false, array( 'alt' => '', 'class' => 'ses-photo' ) ) : '';
	}

	/* ---------- Details page ---------- */

	public static function details_intro( string $first_name, bool $booking ): void {
		$steps = $booking
			? array( 'Cart saved', 'Your details', 'Dates and venue' )
			: array( 'Signed in', 'Your details', 'Pick your gear' );
		echo '<ol class="ses-steps">';
		foreach ( $steps as $i => $step ) {
			printf(
				'<li class="%s"%s><span aria-hidden="true">%s</span>%s</li>',
				0 === $i ? 'done' : ( 1 === $i ? 'now' : 'next' ),
				1 === $i ? ' aria-current="step"' : '',
				0 === $i ? '&#10003;' : (int) ( $i + 1 ),
				esc_html( $step ) . ( 0 === $i ? '<span class="screen-reader-text"> (done)</span>' : '' ) // phpcs:ignore WordPress.Security.EscapeOutput -- fixed markup.
			);
		}
		echo '</ol>';
		echo '<h1>' . esc_html( '' !== $first_name ? 'Nearly there, ' . $first_name : 'Nearly there' ) . '</h1>';
		echo '<p class="ses-lead">' . esc_html(
			$booking
				? 'Tell us who the booking is for. Your cart is saved, and next you add your dates and venue.'
				: 'Tell us who you are once, and we\'ll fill it in for every booking. Next, you pick your gear.'
		) . '</p>';
	}

	/** Beside the form: what the details are for, and a person to ring. */
	public static function details_aside(): void {
		echo '<aside class="ses-aside">' . self::photo() . '<div><h2>Why we ask</h2><ul>
			<li><strong>Mobile</strong>So we can reach you about your booking.</li>
			<li><strong>Address</strong>So your quote and invoice are made out correctly.</li>
			<li><strong>Company and ABN</strong>Only if a business is hiring. Skip them if it\'s just you.</li>
			</ul><p>You don\'t pay anything on this page.</p>';
		self::phone_line( 'Stuck?' );
		echo '</div></aside>';
	}

	/* ---------- Account home ---------- */

	public function home(): void {
		if ( is_wc_endpoint_url() || self::on_details_page() ) {
			return;
		}
		// Replaces WooCommerce's "From your account dashboard you can..." text.
		remove_action( 'woocommerce_account_content', 'woocommerce_account_content' );

		$user   = wp_get_current_user();
		$count  = WC()->cart ? WC()->cart->get_cart_contents_count() : 0;
		$orders = wc_get_orders(
			array(
				'customer_id' => $user->ID,
				'limit'       => 3,
				'type'        => 'shop_order',
				'status'      => array_keys( self::STATUS ),
			)
		);
		$shop   = wc_get_page_permalink( 'shop' );

		echo '<section class="ses-hello">' . self::photo() . '<div><h1>' . esc_html( '' !== $user->first_name ? 'Hi ' . $user->first_name : 'Hi there' ) . '</h1>';
		if ( $count ) {
			printf(
				'<p>%s in your cart, ready to send. Add your dates and venue and we\'ll check it for you.</p><p class="ses-go"><a class="button" href="%s">Finish my booking</a> <a class="ses-second" href="%s">Change my cart</a> <a class="ses-second" href="%s">Add more gear</a></p>',
				esc_html( sprintf( _n( '%d item is', '%d items are', $count, 'ses-rentman-connect' ), $count ) ),
				esc_url( wc_get_checkout_url() ),
				esc_url( wc_get_cart_url() ),
				esc_url( $shop )
			);
		} else {
			printf(
				'<p>%s</p><p class="ses-go"><a class="button" href="%s">Browse hire gear</a>%s</p>',
				$orders ? 'What do you need for your next event?' : 'Your account is ready. Pick some gear to start your first booking.',
				esc_url( $shop ),
				$orders ? ' <a class="ses-second" href="' . esc_url( wc_get_account_endpoint_url( 'orders' ) ) . '">See my bookings</a>' : ''
			);
		}
		echo '</div></section>';

		if ( $orders ) {
			$this->bookings( $orders );
		}
		$this->tiles( $shop );
		if ( ! $orders ) {
			$this->how_it_works();
		}
		$this->details( $user->ID );
	}

	private function bookings( array $orders ): void {
		echo '<section><h2>Your latest bookings</h2><ul class="ses-bookings">';
		foreach ( $orders as $order ) {
			$when  = self::hire_dates( $order );
			$venue = SES_RC_Shop::hire_details( $order )['venue'];
			printf(
				'<li><a href="%s"><strong>%s</strong><span>%s</span><em class="is-%s">%s</em></a></li>',
				esc_url( $order->get_view_order_url() ),
				esc_html( $when ?: 'Booking ' . $order->get_order_number() ),
				esc_html( implode( ' · ', array_filter( array( $venue, $when ? 'Booking ' . $order->get_order_number() : '' ) ) ) ),
				esc_attr( $order->get_status() ),
				esc_html( self::status( $order ) )
			);
		}
		echo '</ul></section>';
	}

	private function tiles( string $shop ): void {
		$html = '';
		foreach ( self::TILES as $slug => $text ) {
			$term = get_term_by( 'slug', $slug, 'product_cat' );
			$img  = $term ? self::picture( $term ) : 0;
			if ( $img ) {
				$html .= sprintf(
					'<a href="%s">%s<span class="ses-cap"><strong>%s</strong>%s</span></a>',
					esc_url( get_term_link( $term ) ),
					wp_get_attachment_image( $img, 'medium_large', false, array( 'alt' => '' ) ),
					esc_html( $term->name ),
					esc_html( $text )
				);
			}
		}
		if ( $html ) {
			echo '<section><h2>Popular for events</h2><div class="ses-big">' . $html . '</div><p class="ses-all"><a href="' . esc_url( $shop ) . '">See all hire gear</a></p></section>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
		}
	}

	/** The category's own photo, or else its first product's. */
	private static function picture( WP_Term $term ): int {
		$img = (int) get_term_meta( $term->term_id, 'thumbnail_id', true );
		if ( $img ) {
			return $img;
		}
		$products = wc_get_products(
			array(
				'category' => array( $term->slug ),
				'status'   => 'publish',
				'orderby'  => 'menu_order',
				'order'    => 'ASC',
				'limit'    => 1,
			)
		);
		return $products ? (int) $products[0]->get_image_id() : 0;
	}

	private function how_it_works(): void {
		$last = SES_RC_Guest::stripe_ready()
			? '<strong>We check it and confirm</strong>Then we charge your card. Usually within a few hours on business days.'
			: '<strong>We check it and send a quote</strong>Usually within a few hours on business days.';
		echo '<section><h2>How booking works</h2><ol class="ses-how">
			<li><strong>Pick your gear</strong>Add what you need to your cart.</li>
			<li><strong>Send your dates and venue</strong>We only charge you once we confirm your gear.</li>
			<li>' . $last . '</li>
			</ol></section>'; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed text above.
	}

	private function details( int $user_id ): void {
		$customer = new WC_Customer( $user_id );
		$abn      = (string) $customer->get_meta( SES_RC_Accounts::META_ABN );
		$rows     = array(
			'Name'    => trim( $customer->get_billing_first_name() . ' ' . $customer->get_billing_last_name() ),
			'Mobile'  => $customer->get_billing_phone(),
			'Email'   => $customer->get_billing_email() ?: $customer->get_email(),
			'Company' => $customer->get_billing_company() . ( $abn ? ' (ABN ' . $abn . ')' : '' ),
			'Address' => trim( $customer->get_billing_address_1() . ', ' . $customer->get_billing_city() . ' ' . $customer->get_billing_state() . ' ' . $customer->get_billing_postcode(), ' ,' ),
		);
		echo '<section class="ses-foot"><div><h2>Your details</h2><dl>';
		foreach ( array_filter( array_map( 'trim', $rows ) ) as $label => $value ) {
			echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
		}
		echo '</dl><p><a href="' . esc_url( SES_RC_My_Details::url() ) . '">Change, keep or delete my details</a></p></div>';
		echo '<div class="ses-help"><h2>Not sure what you need?</h2><p>Tell us about your event and we\'ll suggest the right gear.</p>';
		self::phone_line( '' );
		echo '</div></section>';
	}

	public static function phone_line( string $lead ): void {
		echo '<p class="ses-phone">' . esc_html( $lead ? $lead . ' ' : '' ) . 'Call <a href="tel:+61285932889">(02) 8593 2889</a> or email <a href="mailto:sales@sydneyeventservices.com.au">sales@sydneyeventservices.com.au</a></p>';
	}

	/* ---------- Look ---------- */

	public function style(): void {
		echo '<style>' . file_get_contents( SES_RC_DIR . 'assets/account.css' ) . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput, WordPress.WP.AlternativeFunctions -- our own file.
	}
}
