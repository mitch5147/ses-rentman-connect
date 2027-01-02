<?php
/**
 * The page customers see after booking: where the booking is up to, what happens next, and the whole booking in one card.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Thanks {

	public function register(): void {
		add_filter( 'wc_get_template', array( $this, 'template' ), 10, 3 );
		add_action( 'wp_head', array( $this, 'style' ) );
		add_filter( 'document_title_parts', array( $this, 'tab_parts' ), 20 );
		add_filter( 'rank_math/frontend/title', array( $this, 'tab_title' ), 20 );
	}

	public function template( $file, $name, $args ) {
		$order = 'checkout/thankyou.php' === $name ? ( $args['order'] ?? null ) : null;
		return $order instanceof WC_Order && '' !== SES_RC_Guest::stage( $order ) ? SES_RC_DIR . 'templates/thank-you.php' : $file;
	}

	public function style(): void {
		if ( is_order_received_page() ) {
			echo '<style>' . file_get_contents( SES_RC_DIR . 'assets/thanks.css' ) . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput, WordPress.WP.AlternativeFunctions -- our own file.
		}
	}

	/** The browser tab said "Checkout". */
	public function tab_parts( $parts ) {
		if ( is_order_received_page() ) {
			$parts['title'] = 'Your booking';
		}
		return $parts;
	}

	public function tab_title( $title ) {
		return is_order_received_page() ? 'Your booking - ' . get_bloginfo( 'name' ) : $title;
	}

	/**
	 * What to say at each stage.
	 *
	 * @return array{0:int,1:string,2:string,3:array<string,string>} Steps done, heading, the money in one line, and what happens next (bold => detail).
	 */
	private static function words( WC_Order $order, string $stage ): array {
		$name  = $order->get_billing_first_name();
		$hi    = '' !== $name ? 'Thanks, ' . $name . '. ' : 'Thank you. ';
		$total = self::money( $order->get_total() );
		$event = array( 'Your event' => SES_RC_Delivery::event_line( $order ) );
		$truck = SES_RC_Delivery::unpriced( $order );
		$check = array( 'We check your gear' => 'We make sure it\'s free on your dates.' );
		switch ( $stage ) {
			case 'held':
				return array( 1, $hi . 'We have your booking.', self::money( $order->get_meta( SES_RC_Guest::META_HOLD_SUM ) ) . ' is held on your card. It has not been charged.', $check + ( $truck
					? array( 'We email you the delivery price' => 'Delivery isn\'t in the amount held. If it makes your total higher, we send a link to pay and nothing is charged before that. If we can\'t do your dates, you pay nothing.' )
					: array( 'We email you to confirm' => 'That\'s when we charge your card. If we can\'t do your dates, we release the hold and you pay nothing.' ) ) + $event );
			case 'bank':
				return array( 1, $hi . 'We have your booking.', 'You chose bank transfer, so there\'s nothing to pay right now.', $check + array( 'We email you to confirm' => ( $truck ? 'We tell you the delivery price first. ' : '' ) . 'Then we email you an invoice with our bank details. Please pay it by the date on the invoice.' ) + $event );
			case 'request':
				return array( 1, $hi . 'We have your request.', 'There\'s nothing to pay yet.', array( 'We check your gear and price' => 'We make sure it\'s free on your dates and work out the price.', ( $truck ? 'We email you the price, with delivery' : 'We email you the price' ) => 'The email has a link to pay. Paying locks in your booking.' ) + $event );
			case 'check':
				return array( 1, $hi . 'We have your booking.', 'There\'s nothing to pay right now.', $check + array( 'We email you to confirm' => 'If we can\'t do your dates, we\'ll tell you then.' ) + $event );
			case 'wait':
				return array( 1, $hi . 'We have your booking.', 'Your bank is still checking your payment.', array( 'Your bank finishes its check' => 'This can take a few minutes. You don\'t need to pay again.', 'We email you' => 'So you know your booking is in.' ) + $event );
			case 'booked':
				return array( 2, $hi . 'You\'re booked.', 'You\'ve paid. Your gear is confirmed for your dates.', $event );
			case 'bank-booked':
				return array( 2, $hi . 'You\'re booked.', 'Your gear is confirmed for your dates.', array( 'We email you an invoice' => 'It has our bank details. Please pay it by the date on the invoice.' ) + $event );
			case 'extra':
				return array( 2, $hi . 'You\'re all paid up.', 'You\'ve paid the extra ' . $total . ' for booking #' . $order->get_meta( SES_RC_Guest::META_EXTRA_FOR ) . '.', $event );
		}
		return array( 0, 'This booking is cancelled.', 'We emailed you about it. Want other dates or different gear? Call us and we\'ll sort it out.', array() );
	}

	public static function render( WC_Order $order ): void {
		$stage                          = SES_RC_Guest::stage( $order );
		[ $done, $title, $money, $next ] = self::words( $order, $stage );
		$mine                           = is_user_logged_in() && $order->get_customer_id() === get_current_user_id();

		echo '<div class="woocommerce-order ses-done">';
		do_action( 'woocommerce_before_thankyou', $order->get_id() );

		if ( $done ) {
			echo '<ol class="ses-steps">';
			foreach ( array( 'Booking received', 'Gear confirmed', 'Your event' ) as $i => $step ) {
				$class = $i < $done ? 'done' : ( $i === $done ? 'now' : 'next' );
				printf(
					'<li class="%s"%s><span aria-hidden="true">%s</span>%s</li>',
					esc_attr( $class ),
					'now' === $class ? ' aria-current="step"' : '',
					$i < $done ? '&#10003;' : (int) ( $i + 1 ),
					esc_html( $step ) . ( $i < $done ? '<span class="screen-reader-text"> (done)</span>' : '' ) // phpcs:ignore WordPress.Security.EscapeOutput -- fixed markup.
				);
			}
			echo '</ol>';
		}
		echo '<h1>' . esc_html( $title ) . '</h1><p class="ses-lead">Booking <strong>#' . esc_html( $order->get_order_number() ) . '</strong>.'
			. ( $done && 'wait' !== $stage ? ' We\'ll email the details to <strong>' . esc_html( $order->get_billing_email() ) . '</strong>.' : '' ) . '</p>';

		echo '<section class="ses-next">' . ( $next ? '<h2>What happens next</h2>' : '' ) . '<p class="ses-money">' . esc_html( $money ) . '</p>';
		if ( $next ) {
			echo '<ol>';
			foreach ( $next as $bold => $detail ) {
				echo '<li><strong>' . esc_html( $bold ) . '</strong>' . esc_html( $detail ) . '</li>';
			}
			echo '</ol>';
		}
		$shop = wc_get_page_permalink( 'shop' );
		echo '<p class="ses-go">' . ( $mine
			? '<a class="button" href="' . esc_url( $order->get_view_order_url() ) . '">See my booking</a> <a class="ses-second" href="' . esc_url( $shop ) . '">Hire more gear</a>'
			: '<a class="button" href="' . esc_url( $shop ) . '">Hire more gear</a>' ) . '</p></section>';

		echo '<div class="ses-both">';
		self::booking( $order, $stage );
		self::details( $order );
		echo '</div>';

		// Other plugins listen here. WooCommerce's own table would say it all twice.
		remove_action( 'woocommerce_thankyou', 'woocommerce_order_details_table', 10 );
		do_action( 'woocommerce_thankyou_' . $order->get_payment_method(), $order->get_id() );
		do_action( 'woocommerce_thankyou', $order->get_id() );
		echo '</div>';
	}

	/** Dates, address, gear and total. */
	private static function booking( WC_Order $order, string $stage ): void {
		$hire = SES_RC_Shop::hire_details( $order );
		$map  = SES_RC_Places::map_link( $order );
		echo '<section class="ses-card"><h2>Your booking</h2>';
		if ( $hire['start'] && $hire['end'] ) {
			$days = (int) $hire['start']->diff( $hire['end'] )->days + 1;
			echo '<div class="ses-dates"><p><span>Hire starts</span><strong>' . esc_html( $hire['start']->format( 'D j M Y' ) ) . '</strong></p><p><span>Hire ends (' . (int) $days . ( 1 === $days ? ' day' : ' days' ) . ')</span><strong>' . esc_html( $hire['end']->format( 'D j M Y' ) ) . '</strong></p></div>';
		}
		if ( '' !== $hire['venue'] ) {
			echo '<p class="ses-where"><span>Event address</span>' . ( '' !== $hire['name'] ? '<strong>' . esc_html( $hire['name'] ) . '</strong><br>' : '' ) . esc_html( $hire['address'] )
				. ( '' !== $map ? '<br><a href="' . esc_url( $map ) . '" target="_blank" rel="noopener">See the pin on the map</a>' : '' ) . '</p>';
		}
		if ( '' !== SES_RC_Delivery::choice( $order ) ) {
			list( $name, $phone ) = SES_RC_Delivery::contact( $order );
			echo '<p class="ses-where"><span>Pickup or delivery</span><strong>' . esc_html( SES_RC_Delivery::choice( $order ) ) . '</strong>' . ( '' !== SES_RC_Delivery::access( $order ) ? '<br>' . esc_html( SES_RC_Delivery::access( $order ) ) : '' )
				. ( SES_RC_Delivery::unpriced( $order ) ? '<br>Delivery price: to be confirmed' : '' )
				. ( '' !== $name ? '<br>On the day: ' . esc_html( $name . ', ' . $phone ) : '' ) . '</p>';
		}
		echo '<ul>';
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			$price   = 'request' === $stage && 'request' === SES_RC_Shop::mode( $product ) ? 'Price on request' : ( (float) $item->get_total() > 0 ? self::money( $item->get_total() ) : 'Included' );
			echo '<li>' . ( $product && $product->get_image_id() ? wp_get_attachment_image( $product->get_image_id(), 'woocommerce_gallery_thumbnail', false, array( 'alt' => '' ) ) : '<i></i>' )
				. '<span><strong>' . esc_html( $item->get_name() ) . '</strong><br>Quantity: ' . esc_html( $item->get_quantity() ) . '</span><b>' . esc_html( $price ) . '</b></li>';
		}
		foreach ( $order->get_fees() as $fee ) {
			echo '<li><i></i><span>' . esc_html( $fee->get_name() ) . '</span><b>' . esc_html( self::money( $fee->get_total() ) ) . '</b></li>';
		}
		echo '</ul>';

		$total = (float) $order->get_total();
		if ( $total > 0 ) {
			$gst   = SES_RC_Shop::gst( $total );
			$label = array( 'request' => 'Total, not counting gear priced on request', 'held' => 'Total, held on your card', 'booked' => 'Total paid', 'extra' => 'Extra paid' )[ $stage ] ?? 'Total';
			echo '<dl class="ses-sums">' . ( $gst > 0 ? '<div><dt>GST (10%), included</dt><dd>' . esc_html( self::money( $gst ) ) . '</dd></div>' : '' )
				. '<div class="ses-total"><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( self::money( $total ) ) . '</dd></div></dl>';
		}
		echo '</section>';
	}

	private static function details( WC_Order $order ): void {
		$address = $order->get_address( 'billing' );
		unset( $address['first_name'], $address['last_name'], $address['company'], $address['email'], $address['phone'] );
		$rows = array(
			'Name'    => $order->get_formatted_billing_full_name(),
			'Company' => $order->get_billing_company(),
			'ABN'     => (string) $order->get_meta( '_wc_other/' . SES_RC_Guest::FIELD_ABN ),
			'Email'   => $order->get_billing_email(),
			'Mobile'  => $order->get_billing_phone(),
			'Address' => str_replace( '<br/>', ', ', WC()->countries->get_formatted_address( $address ) ),
			'Paying'  => $order->get_payment_method_title(),
			'Sent'    => $order->get_date_created() ? $order->get_date_created()->date_i18n( 'D j M Y' ) : '',
			'Note'    => $order->get_customer_note(),
		);
		echo '<aside class="ses-side"><h2>Your details</h2><dl>';
		foreach ( array_filter( array_map( 'trim', $rows ) ) as $label => $value ) {
			echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( wp_specialchars_decode( wp_strip_all_tags( $value ), ENT_QUOTES ) ) . '</dd></div>';
		}
		echo '</dl><h3>Need to change something?</h3>';
		SES_RC_Account_Home::phone_line( '' );
		echo '</aside>';
	}

	private static function money( $amount ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount ) ), ENT_QUOTES, 'UTF-8' );
	}
}
