<?php
/**
 * The look of every email the website sends, to customers and to our team: logo, black title band, company footer.
 *
 * It replaces WooCommerce's own email header and footer, so the shop's own emails (new account,
 * lost password, orders) match. booking() adds the booking summary for our guest emails.
 * Email programs ignore most CSS, so this is tables with inline styles on purpose.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Email {

	const INK   = '#231F20';
	const PINK  = '#E60979';
	const GREEN = '#0BA14B';
	const FONT  = "font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;";

	/** Small label above the title, and the booking number. Set only while one of our emails is built. */
	private static array $band = array();

	/** True while a team email is built, so it gets its own footer. */
	private static bool $team = false;

	/** Staff member whose button press is running, named in the team email. */
	public static string $by = '';

	public function register(): void {
		add_action(
			'woocommerce_email',
			static function ( $mailer ): void {
				remove_action( 'woocommerce_email_header', array( $mailer, 'email_header' ) );
				remove_action( 'woocommerce_email_footer', array( $mailer, 'email_footer' ) );
				add_action( 'woocommerce_email_header', array( self::class, 'header' ) );
				add_action( 'woocommerce_email_footer', array( self::class, 'footer' ) );
			}
		);
		add_filter( 'woocommerce_email_styles', array( $this, 'styles' ), 20 );
	}

	/** WooCommerce's own emails use its colours inside the body; these win because they come last. */
	public function styles( $css ) {
		return $css . '@media screen and (max-width:600px){#body_content_inner{font-size:16px!important}}body{background-color:#F3F1F2;padding:0}a,.link{color:' . self::PINK . '}#body_content_inner h2,#body_content_inner h3{color:' . self::INK . '}#body_content_inner p{color:#3d383a}';
	}

	/**
	 * Send one email in this look.
	 *
	 * @param string $badge  Small label above the title, such as "Confirmed".
	 * @param string $number Booking number, or ''.
	 */
	public static function send( string $to, string $subject, string $title, string $html, string $badge = '', string $number = '' ): bool {
		$mailer     = WC()->mailer();
		self::$band = array( $badge, $number );
		$message    = $mailer->wrap_message( $title, $html );
		self::$band = array();
		return (bool) $mailer->send( $to, $subject, $message, "Content-Type: text/html\r\nReply-To: " . SES_RC_Settings::notify_email() . "\r\n" );
	}

	/**
	 * Email our own team, with everything needed to find the right job. Pressing Reply writes to the customer.
	 *
	 * @param string[] $lines   One that starts with "NEXT STEP:" is put in a box.
	 * @param string   $to      Empty = the address for hire requests.
	 */
	public static function team( string $subject, array $lines, ?WC_Order $order = null, string $to = '' ): bool {
		$title = $subject;
		$badge = 'For staff';
		foreach ( array( 'ACTION NEEDED: ' => 'Action needed', 'CHECK: ' => 'Please check' ) as $start => $label ) {
			if ( str_starts_with( $subject, $start ) ) {
				$title = ucfirst( substr( $subject, strlen( $start ) ) );
				$badge = $label;
			}
		}
		$html = '';
		foreach ( $lines as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$next  = str_starts_with( $line, 'NEXT STEP: ' );
			$text  = nl2br( make_clickable( esc_html( $next ? ucfirst( substr( $line, 11 ) ) : $line ) ) );
			$html .= $next
				? '<div style="margin:0 0 18px;padding:14px 16px;background-color:#FDF1C9;color:' . self::INK . '"><strong>Next step</strong><br>' . $text . '</div>'
				: '<p style="margin:0 0 14px">' . $text . '</p>';
		}

		$headers = array( 'Content-Type: text/html' );
		if ( $order ) {
			$order = wc_get_order( $order->get_id() ) ?: $order; // Money may have moved since the caller loaded it.
			if ( (int) $order->get_meta( SES_RC_Watch::META_PROJECT ) > 0 && '' === SES_RC_Job_Info::number( $order ) ) {
				( new SES_RC_Job_Info( new SES_RC_API() ) )->refresh( $order );
			}
			$job      = SES_RC_Job_Info::number( $order );
			$subject .= ' #' . $order->get_order_number() . ( '' !== $job ? ' (Rentman project ' . $job . ')' : '' );
			$html    .= self::button( SES_RC_Staff::url( $order ), 'Open this booking' ) . self::job( $order )
				. self::booking( $order, SES_RC_Guest::sums( $order ), (float) $order->get_total() > 0 );
			$headers  = array_merge( $headers, SES_RC_Requests::reply_to_customer( $order ) );
		}

		$mailer     = WC()->mailer();
		self::$band = array( $badge, $order ? $order->get_order_number() : '' );
		self::$team = true;
		$message    = $mailer->wrap_message( $title, $html );
		self::$team = false;
		self::$band = array();
		return (bool) $mailer->send( '' !== $to ? $to : SES_RC_Settings::notify_email(), '[Website] ' . $subject, $message, implode( "\r\n", $headers ) . "\r\n" );
	}

	/** Which job and whose it is, for team emails. */
	private static function job( WC_Order $order ): string {
		$info    = SES_RC_Job_Info::get( $order );
		$request = (string) $order->get_meta( SES_RC_Requests::META_REQUEST_ID );
		$link    = static fn( string $to, string $text ): string => '' === $text ? '' : '<a href="' . esc_url( $to . $text ) . '" style="color:' . self::PINK . '">' . esc_html( $text ) . '</a>';
		$project = '' !== $info['number'] ? esc_html( $info['number'] ) : ( '' !== $request ? 'Not made yet (request ' . esc_html( $request ) . ')' : 'Not in Rentman yet' );
		if ( '' === $info['number'] && (int) $order->get_meta( SES_RC_Watch::META_PROJECT ) > 0 ) {
			$project = 'Made, but Rentman didn\'t give its number. Open the booking to see it.';
		}
		$rows = array(
			'Rentman project' => $project,
			'Project name'    => esc_html( $info['name'] ),
			'Invoice'         => esc_html( (string) SES_RC_Job_Info::invoices( $order ) ),
			'Website booking' => esc_html( $order->get_order_number() ),
			'Customer'        => esc_html( trim( $order->get_formatted_billing_full_name() ) ),
			'Company'         => esc_html( $order->get_billing_company() ),
			'Phone'           => $link( 'tel:', $order->get_billing_phone() ),
			'Email'           => $link( 'mailto:', $order->get_billing_email() ),
			'Done by'         => esc_html( self::$by ),
		);
		$html = '';
		foreach ( array_filter( $rows, 'strlen' ) as $label => $value ) {
			$line  = '' === $html ? '' : 'border-top:1px solid #E4E0E2;';
			$html .= '<tr><td width="36%" valign="top" style="' . $line . 'padding:10px 8px 10px 18px;font-size:15px;line-height:22px;color:#6b6468">' . $label . '</td><td valign="top" style="' . $line . 'padding:10px 18px 10px 8px;font-size:16px;line-height:22px;font-weight:bold;color:' . self::INK . '">' . $value . '</td></tr>';
		}
		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #E4E0E2;border-collapse:separate;margin:0 0 18px">' . $html . '</table>';
	}

	/* ---------- Top and bottom ---------- */

	public static function header( $title ): void {
		list( $badge, $number ) = self::$band + array( '', '' );
		$stripe = '';
		foreach ( array( '#36C7C5', '#36918D', '#F1DF3E', self::PINK ) as $colour ) {
			$stripe .= '<td width="25%" height="6" bgcolor="' . $colour . '" style="background-color:' . $colour . ';height:6px;line-height:6px;font-size:0;padding:0">&nbsp;</td>';
		}
		echo '<!DOCTYPE html><html lang="en"><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light"><title>' . esc_html( $title ) . '</title></head>'
			. '<body bgcolor="#F3F1F2" style="margin:0;padding:0;background-color:#F3F1F2">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#F3F1F2" style="background-color:#F3F1F2"><tr><td align="center" style="padding:24px 10px">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="max-width:600px;background-color:#ffffff">'
			. '<tr><td style="padding:0"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>' . $stripe . '</tr></table></td></tr>' // phpcs:ignore WordPress.Security.EscapeOutput -- fixed colours.
			. '<tr><td style="padding:22px 28px 20px"><a href="' . esc_url( home_url( '/' ) ) . '" style="text-decoration:none"><img src="' . esc_url( plugins_url( 'assets/email-logo.png', SES_RC_DIR . 'ses-rentman-connect.php' ) ) . '" width="240" alt="Sydney Event Services" style="display:block;width:240px;max-width:100%;height:auto;border:0;margin:0;font-size:20px;font-weight:bold;color:' . esc_attr( self::INK ) . '"></a></td></tr>'
			. '<tr><td bgcolor="' . esc_attr( self::INK ) . '" style="background-color:' . esc_attr( self::INK ) . ';padding:26px 28px;' . esc_attr( self::FONT ) . '">';
		if ( '' !== $badge || '' !== $number ) {
			echo '<div style="font-size:14px;line-height:20px;color:#ffffff;margin:0 0 10px">'
				. ( '' !== $badge ? '<span style="display:inline-block;background-color:#ffffff;color:' . esc_attr( self::INK ) . ';font-weight:bold;padding:3px 10px;border-radius:12px;margin-right:10px">' . esc_html( $badge ) . '</span>' : '' )
				. ( '' !== $number ? 'Booking #' . esc_html( $number ) : '' ) . '</div>';
		}
		echo '<h1 style="margin:0;padding:0;font-size:28px;line-height:34px;font-weight:bold;letter-spacing:0;text-align:left;text-shadow:none;color:#ffffff;background-color:' . esc_attr( self::INK ) . ';' . esc_attr( self::FONT ) . '">' . esc_html( $title ) . '</h1></td></tr>'
			. '<tr><td id="body_content" style="padding:0"><div id="body_content_inner" style="padding:26px 28px 30px;font-size:16px;line-height:24px;text-align:left;color:#3d383a;' . esc_attr( self::FONT ) . '">';
	}

	public static function footer(): void {
		if ( self::$team ) {
			echo '</div></td></tr><tr><td bgcolor="' . esc_attr( self::INK ) . '" style="background-color:' . esc_attr( self::INK ) . ';padding:20px 28px;font-size:14px;line-height:22px;color:#ffffff;' . esc_attr( self::FONT ) . '">'
				. ( ! empty( self::$band[1] ) ? '<strong style="color:#ffffff">Replying to this email writes to the customer.</strong><br>' : '' )
				. '<span style="color:#cfcacc">Sent to our team by the website.</span></td></tr></table></td></tr></table></body></html>';
			return;
		}
		$email = SES_RC_Settings::notify_email();
		$link  = 'color:#ffffff;text-decoration:underline';
		echo '</div></td></tr>'
			. '<tr><td bgcolor="' . esc_attr( self::INK ) . '" style="background-color:' . esc_attr( self::INK ) . ';padding:24px 28px;font-size:14px;line-height:22px;color:#ffffff;' . esc_attr( self::FONT ) . '">'
			. '<strong style="font-size:16px;color:#ffffff">Questions? We\'re happy to help.</strong><br>'
			. 'Reply to this email or call <a href="tel:+61285932889" style="' . esc_attr( $link ) . '">(02) 8593 2889</a><br><br>'
			. '<span style="color:#cfcacc">Sydney Event Services Pty Ltd<br>ABN 19 628 920 712</span><br>'
			. '<a href="mailto:' . esc_attr( $email ) . '" style="' . esc_attr( $link ) . '">' . esc_html( $email ) . '</a> &nbsp;|&nbsp; '
			. '<a href="' . esc_url( home_url( '/' ) ) . '" style="' . esc_attr( $link ) . '">' . esc_html( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . '</a>'
			. '</td></tr></table></td></tr></table></body></html>';
	}

	/* ---------- Parts for our own emails ---------- */

	/** @param string[] $lines */
	public static function text( string $first_name, array $lines ): string {
		$html = '<p style="margin:0 0 14px">Hi ' . esc_html( '' !== $first_name ? $first_name : 'there' ) . ',</p>';
		foreach ( $lines as $line ) {
			$html .= '<p style="margin:0 0 14px">' . esc_html( $line ) . '</p>';
		}
		return $html;
	}

	public static function button( string $url, string $label ): string {
		return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:6px 0 22px"><tr><td bgcolor="' . self::GREEN . '" style="background-color:' . self::GREEN . ';border-radius:6px;padding:0"><a href="' . esc_url( $url ) . '" style="display:inline-block;padding:14px 32px;font-size:18px;line-height:24px;font-weight:bold;color:#ffffff;text-decoration:none;' . self::FONT . '">' . esc_html( $label ) . '</a></td></tr></table>';
	}

	/** Where the booking is up to. $done = how many of the three steps are finished. */
	public static function steps( int $done ): string {
		$html = '';
		foreach ( array( 'Booking received', 'Gear confirmed', 'Your event' ) as $i => $label ) {
			$colour = $i < $done ? self::GREEN : '#D9D5D7';
			$html  .= '<td width="33%" valign="top" style="padding:0 ' . ( $i < 2 ? '6px' : '0' ) . ' 0 0"><div style="height:6px;line-height:6px;font-size:0;background-color:' . $colour . '">&nbsp;</div><div style="padding-top:8px;font-size:14px;line-height:18px;color:' . ( $i < $done ? self::INK . ';font-weight:bold' : '#6b6468' ) . '">' . ( $i < $done ? '&#10003; ' : '' ) . esc_html( $label ) . '</div></td>';
		}
		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0 26px"><tr>' . $html . '</tr></table>';
	}

	/**
	 * Dates, address, gear and money.
	 *
	 * @param array $sums label => amount, under the gear. The last one is shown big.
	 */
	public static function booking( WC_Order $order, array $sums, bool $prices ): string {
		$hire = SES_RC_Shop::hire_details( $order );
		$map  = SES_RC_Places::map_link( $order );
		$line = 'border-top:1px solid #E4E0E2;';
		$tag  = 'font-size:13px;line-height:18px;color:#6b6468;';
		$html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #E4E0E2;border-collapse:separate">';

		if ( $hire['start'] && $hire['end'] ) {
			$days = (int) $hire['start']->diff( $hire['end'] )->days + 1;
			$day  = static fn( string $label, $date ): string => '<td width="50%" valign="top" style="padding:16px 18px"><div style="' . $tag . '">' . $label . '</div><div style="font-size:18px;line-height:24px;font-weight:bold;color:' . self::INK . '">' . esc_html( $date->format( 'D j M Y' ) ) . '</div></td>';
			$html .= '<tr><td style="padding:0"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>' . $day( 'Hire starts', $hire['start'] ) . $day( 'Hire ends (' . $days . ( 1 === $days ? ' day)' : ' days)' ), $hire['end'] ) . '</tr></table></td></tr>';
		}
		if ( '' !== $hire['venue'] ) {
			$where = esc_html( $hire['address'] );
			$html .= '<tr><td style="' . $line . 'padding:16px 18px"><div style="' . $tag . '">Event address</div><div style="font-size:16px;line-height:24px;color:' . self::INK . '">'
				. ( '' !== $hire['name'] ? '<strong>' . esc_html( $hire['name'] ) . '</strong>' . ( '' !== $where ? '<br>' : '' ) : '' ) . $where . '</div>'
				. ( '' !== $map ? '<div><a href="' . esc_url( $map ) . '" style="font-size:15px;color:' . self::PINK . '">See the pin on the map</a></div>' : '' ) . '</td></tr>';
		}

		$rows   = '';
		$photos = array();
		foreach ( $order->get_items() as $id => $item ) {
			$product       = $item->get_product();
			$photos[ $id ] = $product && $product->get_image_id() ? (string) wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_gallery_thumbnail' ) : '';
		}
		$pictures = (bool) array_filter( $photos ); // No empty gap when nothing has a photo.
		foreach ( $order->get_items() as $id => $item ) {
			$price   = ! $prices ? '' : ( (float) $item->get_total() > 0 ? self::money( $item->get_total() ) : 'Included' );
			$rows   .= '<tr>' . ( ! $pictures ? '' : '<td width="64" valign="middle" style="padding:12px 0 12px 18px">' . ( $photos[ $id ] ? '<img src="' . esc_url( $photos[ $id ] ) . '" width="64" height="64" alt="" style="display:block;width:64px;height:64px;border:0;margin:0">' : '&nbsp;' ) . '</td>' )
				. '<td valign="middle" style="padding:12px 14px 12px ' . ( $pictures ? '14px' : '18px' ) . ';font-size:16px;line-height:22px;color:' . self::INK . '"><strong>' . esc_html( $item->get_name() ) . '</strong><br><span style="' . $tag . '">Quantity: ' . esc_html( $item->get_quantity() ) . '</span></td>'
				. '<td valign="middle" align="right" style="padding:12px 18px 12px 0;font-size:16px;line-height:22px;white-space:nowrap;color:' . self::INK . '">' . esc_html( $price ) . '</td></tr>';
		}
		if ( $prices ) {
			foreach ( $order->get_fees() as $fee ) {
				$rows .= '<tr><td' . ( $pictures ? ' colspan="2"' : '' ) . ' style="padding:8px 14px 8px 18px;font-size:16px;color:' . self::INK . '">' . esc_html( $fee->get_name() ) . '</td><td align="right" style="padding:8px 18px 8px 0;font-size:16px;white-space:nowrap;color:' . self::INK . '">' . esc_html( self::money( $fee->get_total() ) ) . '</td></tr>';
			}
		}
		$html .= '<tr><td style="' . $line . 'padding:4px 0"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $rows . '</table></td></tr>';

		if ( $sums ) {
			$rows = '';
			$last = array_key_last( $sums );
			foreach ( $sums as $label => $amount ) {
				$style = $label === $last ? 'font-size:20px;line-height:28px;font-weight:bold;color:' . self::INK : 'font-size:15px;line-height:22px;color:#3d383a';
				$rows .= '<tr><td style="padding:3px 0;' . $style . '">' . esc_html( $label ) . '</td><td align="right" style="padding:3px 0;white-space:nowrap;' . $style . '">' . esc_html( self::money( $amount ) ) . '</td></tr>';
			}
			$html .= '<tr><td bgcolor="#F8F6F7" style="' . $line . 'background-color:#F8F6F7;padding:14px 18px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $rows . '</table></td></tr>';
		}
		return $html . '</table>';
	}

	public static function small( string $html ): string {
		return '<p style="margin:14px 0 0;font-size:14px;line-height:21px;color:#6b6468">' . $html . '</p>';
	}

	private static function money( $amount ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount ) ), ENT_QUOTES, 'UTF-8' );
	}
}
