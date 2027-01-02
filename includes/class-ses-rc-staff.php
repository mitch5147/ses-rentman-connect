<?php
/**
 * Staff bookings page: /staff-bookings/ on the website.
 *
 * One simple list for the team: what needs doing, then what hires are coming up. Staff do the
 * real work in Rentman; this page shows where each booking is and has the few buttons Rentman
 * can't have (pay link, refund, send again).
 *
 * People with the "Booking staff" role can only see this page, not the rest of WordPress.
 * Shop managers and administrators can use it too. Every press is written on the booking
 * with the person's name. Money buttons always ask "are you sure?" and show the amount.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Staff {

	const SLUG    = 'staff-bookings';
	const ROLE    = 'ses_booking_staff';
	const CAP     = 'ses_bookings';
	const JOB_URL = 'ses_rc_job_url'; // Address of a Rentman job, with JOB-NUMBER where its number goes.

	const HOLD_WARNING = 2 * DAY_IN_SECONDS;
	const MAX_ORDERS   = 500;

	private SES_RC_Guest $guest;
	private SES_RC_Job_Info $job_info;

	public function __construct( SES_RC_Guest $guest, SES_RC_Job_Info $job_info ) {
		$this->guest    = $guest;
		$this->job_info = $job_info;
	}

	public function register(): void {
		add_action( 'init', array( $this, 'add_role' ) );
		add_action( 'template_redirect', array( $this, 'page' ), 0 );
		add_filter( 'login_redirect', array( $this, 'after_login' ), 20, 3 );
		add_filter( 'woocommerce_login_redirect', array( $this, 'after_shop_login' ), 30, 2 );
	}

	public function add_role(): void {
		if ( ! get_role( self::ROLE ) ) {
			add_role( self::ROLE, 'Booking staff', array( 'read' => true, self::CAP => true ) );
		}
	}

	public static function allowed(): bool {
		return current_user_can( self::CAP ) || current_user_can( 'manage_woocommerce' );
	}

	/** Staff land on their bookings, unless they were on their way somewhere else. */
	public function after_login( $url, $asked, $user ) {
		$going = '' !== (string) $asked && untrailingslashit( (string) $asked ) !== untrailingslashit( admin_url() );
		return $user instanceof WP_User && in_array( self::ROLE, $user->roles, true ) && ! $going ? self::url() : $url;
	}

	public function after_shop_login( $url, $user ) {
		return $user instanceof WP_User && in_array( self::ROLE, $user->roles, true ) ? self::url() : $url;
	}

	/** Address of the page, or of one booking on it. */
	public static function url( ?WC_Order $order = null, array $args = array() ): string {
		if ( $order ) {
			$args = array( 'booking' => $order->get_id() ) + $args;
		}
		return add_query_arg( $args, home_url( '/' . self::SLUG . '/' ) );
	}

	/* ---------- Rentman links ---------- */

	/** Someone pastes the address of any job; its number becomes JOB-NUMBER (braces would not survive saving). Empty when it isn't a Rentman address. */
	public static function clean_job_url( string $url ): string {
		$url  = esc_url_raw( trim( $url ), array( 'https' ) );
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( ! preg_match( '~(^|\.)(rentmanapp\.com|rentman\.(io|net|nl|eu|com))$~', $host ) ) {
			return '';
		}
		return (string) preg_replace( '~(projects?\b[^0-9]*?)\d+~i', '$1JOB-NUMBER', $url, 1 );
	}

	/** Straight to the job once there is one, else to Rentman itself. Empty until an address is saved. */
	public static function rentman_url( WC_Order $order ): string {
		$pattern = (string) get_option( self::JOB_URL, '' );
		if ( '' === $pattern ) {
			return '';
		}
		$job = (int) $order->get_meta( SES_RC_Watch::META_PROJECT );
		return $job && str_contains( $pattern, 'JOB-NUMBER' )
			? str_replace( 'JOB-NUMBER', (string) $job, $pattern )
			: 'https://' . wp_parse_url( $pattern, PHP_URL_HOST ) . '/';
	}

	/* ---------- Where a booking is up to ---------- */

	/** A real booking: not an abandoned checkout, and not the small extra order behind a pay link. */
	private static function is_booking( $order ): bool {
		return $order instanceof WC_Order && ! $order instanceof WC_Order_Refund
			&& ! $order->get_meta( SES_RC_Guest::META_EXTRA_FOR )
			&& ( $order->get_meta( '_ses_rc_queued' ) || $order->get_meta( SES_RC_Requests::META_REQUEST_ID ) );
	}

	/** @return WC_Order[] */
	public static function bookings(): array {
		$orders = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => array( 'pending', 'failed', 'on-hold', 'processing', 'completed', 'cancelled', 'refunded' ),
				'date_created' => '>' . ( time() - 400 * DAY_IN_SECONDS ),
				'limit'        => self::MAX_ORDERS,
				'orderby'      => 'date',
				'order'        => 'DESC',
			)
		);
		return array_values( array_filter( $orders, array( self::class, 'is_booking' ) ) );
	}

	private static function money( $amount ): string {
		$amount = (float) $amount;
		return '$' . number_format( $amount, abs( $amount - round( $amount ) ) < 0.005 ? 0 : 2 );
	}

	/** Everything the page shows about one booking, worked out in one place. */
	public static function look( WC_Order $order ): array {
		$hire   = SES_RC_Shop::hire_details( $order );
		$card   = SES_RC_Guest::pays_by_card( $order );
		$state  = (string) $order->get_meta( SES_RC_Watch::META_STATE );
		$sent   = (string) $order->get_meta( SES_RC_Requests::META_STATE );
		$paid   = $card && $order->is_paid();
		$closed = $order->has_status( array( 'cancelled', 'refunded' ) );
		$link   = 'yes' === $order->get_meta( SES_RC_Guest::META_PAY_READY );
		$until  = (int) $order->get_meta( SES_RC_Guest::META_HOLD_END );
		$owed   = $card && 'cancelled' !== $state ? SES_RC_Guest::difference( $order ) : 0.0; // Once cancelled, there is one refund to decide.
		$given  = SES_RC_Guest::cancel_refund( $order ) ?? (float) $order->get_total_refunded();
		$decide = $paid && 'cancelled' === $state && null === SES_RC_Guest::cancel_refund( $order ) && (float) $order->get_total_refunded() <= 0 && SES_RC_Guest::refundable( $order ) > 0;
		$extra  = $owed > 0 ? SES_RC_Guest::unpaid_extra( $order ) : null;
		$yes    = 'confirmed' === $state || $link || $order->has_status( array( 'processing', 'completed' ) );
		$wait   = $card && ! $paid && ! $closed && ! $link; // Nobody has charged the customer or sent them a link.
		$total  = self::money( $order->get_total() );

		if ( $closed || 'cancelled' === $state ) {
			$booking = array( 'gry', 'Cancelled' );
		} elseif ( 'failed' === $sent ) {
			$booking = array( 'red', 'Not sent' );
		} elseif ( 'queued' === $sent ) {
			$booking = array( 'gry', 'Sending' );
		} else {
			$booking = $yes ? array( 'grn', 'Confirmed' ) : array( 'blu', 'To check' );
		}

		$money = $order->get_meta( SES_RC_My_Details::META_MONEY );
		$short = $card ? 0.0 : round( (float) $order->get_total() - (float) ( $money[2] ?? 0 ), 2 ); // Not in our bank yet, as far as staff told us.
		if ( ! $card && ! $closed && 'cancelled' !== $state && $yes ) {
			$payment = $short <= 0 ? array( 'grn', 'Money received' ) : array( 'amb', $money ? self::money( $short ) . ' more to come' : 'Money not in yet' );
		} elseif ( ! $card ) {
			$payment = array( 'gry', SES_RC_Guest::pays_by_bank( $order ) ? 'Bank transfer' : 'On account' );
		} elseif ( $closed ) {
			$payment = array( 'gry', $given > 0 ? self::money( $given ) . ' refunded' : 'Nothing to pay' );
		} elseif ( $decide ) {
			$payment = array( 'amb', 'Refund to decide' );
		} elseif ( $paid && 'cancelled' === $state ) {
			$payment = array( 'gry', $given > 0 ? self::money( $given ) . ' refunded' : 'No refund' );
		} elseif ( $owed > 0 ) {
			$payment = $extra ? array( 'gry', self::money( $owed ) . ' link sent' ) : array( 'amb', self::money( $owed ) . ' to collect' );
		} elseif ( $owed < 0 ) {
			$payment = array( 'amb', self::money( -$owed ) . ' to refund' );
		} elseif ( $paid ) {
			$payment = array( 'grn', 'Paid' );
		} elseif ( $link ) {
			$payment = array( 'amb', 'Pay link not paid' );
		} elseif ( $until ) {
			$payment = $until > time() ? array( 'gry', 'Card held' ) : array( 'amb', 'Hold ran out' );
		} else {
			$payment = array( 'gry', 'Not paid yet' );
		}

		// The one thing to do next, most urgent first. Lower "rank" is shown higher.
		$todo = null;
		$over = $hire['end'] && $hire['end'] < new DateTimeImmutable( 'today', wp_timezone() );
		$need = static function ( int $rank, string $colour, string $label, string $text, string $do = '' ) use ( &$todo ): void {
			$todo = $todo ?? compact( 'rank', 'colour', 'label', 'text', 'do' );
		};
		if ( 'failed' === $sent && ! $closed ) {
			$need( 1, 'red', 'Not in Rentman', 'The booking didn\'t send.', 'resend' );
		}
		if ( $decide && ! $closed ) {
			$need( 3, 'red', 'Cancelled after paying', 'They paid ' . self::money( SES_RC_Guest::refundable( $order ) ) . '. Choose how much goes back.', 'giveback' );
		}
		if ( $wait && $until && ! $over ) {
			if ( $until <= time() ) {
				$need( 0, 'red', 'Card hold ran out', 'You can still take it: the customer gets a pay link when it\'s confirmed.', 'rentman' );
			} elseif ( $until - time() < self::HOLD_WARNING ) {
				$need( 0, 'red', 'Card hold ends ' . self::day( $until ), sprintf( '%s held until %s.', self::money( $order->get_meta( SES_RC_Guest::META_HOLD_SUM ) ), wp_date( 'D g:ia', $until ) ), 'confirmed' === $state ? 'confirm' : 'rentman' );
			}
		}
		if ( $wait && in_array( $state, array( 'confirmed', 'skipped' ), true ) ) {
			$need( 2, 'red', 'Not charged', 'The job is going ahead in Rentman, but the customer hasn\'t paid.', 'confirm' );
		}
		// Reasons the gear must stay here. Shown on the booking from the start, and at the top of the list when the hire is close.
		$today = new DateTimeImmutable( 'today', wp_timezone() );
		$stop  = array();
		if ( ! $closed && 'cancelled' !== $state && ! $over && ! $order->get_meta( SES_RC_My_Details::META_BACK ) ) {
			if ( ! $yes ) {
				$stop['booking'] = 'The booking isn\'t confirmed.';
			}
			if ( $card && ! $paid ) {
				$stop['pay'] = 'The customer hasn\'t paid.';
			} elseif ( $owed > 0 ) {
				$stop['pay'] = self::money( $owed ) . ' is still to be paid.';
			} elseif ( $short > 0 ) {
				$stop['pay'] = $money ? 'Another ' . self::money( $short ) . ' has to arrive in our bank.' : 'Nobody has marked the money as received.';
			}
			if ( ! $order->get_meta( SES_RC_My_Details::META_ID ) ) {
				$stop['id'] = 'Nobody has checked their ID.';
			}
			if ( $order->get_meta( SES_RC_My_Details::META_FLAG ) ) {
				$stop['flag'] = 'There\'s a dispute or police report on it.';
			}
		}
		$days = $hire['start'] ? (int) $today->diff( $hire['start'] )->format( '%r%a' ) : 99;
		// ID is checked when they collect, so on its own it only shows on the day.
		$hold = $yes && $stop && ( $days <= 0 || ( $days <= 1 && array_diff_key( $stop, array( 'id' => 1 ) ) ) );
		if ( $hold ) {
			$need( 1, 'red', 'Don\'t hand over', implode( ' ', $stop ), isset( $stop['pay'] ) ? ( $short > 0 ? 'money' : ( $owed > 0 ? 'extra' : 'confirm' ) ) : ( isset( $stop['id'] ) ? 'idcheck' : '' ) );
		}
		if ( 'zero' === $state && ! $closed ) {
			$need( 2, 'amb', 'No price in Rentman', 'The job is confirmed but its total is $0.', 'rentman' );
		}
		if ( $owed > 0 && ! $extra && 'cancelled' !== $state ) {
			$need( 4, 'amb', $payment[1], 'The booking changed after paying.', 'extra' );
		}
		if ( $owed < 0 && 'cancelled' !== $state ) {
			$need( 4, 'amb', $payment[1], 'The booking changed after paying.', 'refund' );
		}
		if ( 'partial' === $sent && ! $yes && ! $closed && 'cancelled' !== $state ) {
			$need( 5, 'amb', 'Check the gear', 'Some gear didn\'t reach Rentman.', 'rentman' );
		}
		if ( 'queued' !== $sent && ! $yes && ! $closed && ! $over && '' === $state && ! $order->get_meta( SES_RC_Watch::META_PROJECT ) ) {
			$need( 6, 'blu', 'New booking', $total . '.', 'rentman' );
		}
		if ( SES_RC_Invoice_Check::applies( $order ) ) {
			$invoice = SES_RC_Invoice_Check::state( $order );
			if ( 'none' === $invoice ) {
				$need( 7, 'amb', 'Invoice needed', 'Confirmed, but there\'s no invoice in Rentman yet.', 'invoice' );
			} elseif ( 'draft' === $invoice ) {
				$need( 7, 'amb', 'Invoice is a draft', 'Finish the invoice in Rentman.', 'invoice' );
			}
		}

		return array(
			'order'   => $order,
			'who'     => '' !== $order->get_billing_company() ? $order->get_billing_company() : trim( $order->get_formatted_billing_full_name() ),
			'start'   => $hire['start'],
			'end'     => $hire['end'],
			'venue'   => $hire['venue'],
			'guest'   => SES_RC_Guest::is_guest_order( $order ),
			'closed'  => $closed || 'cancelled' === $state,
			'over'    => $over,
			'booking' => $booking,
			'payment' => $payment,
			'owed'    => $owed,
			'extra'   => (bool) $extra,
			'open'    => $card && ! $paid && ! $closed,
			'link'    => $link,
			'charge'  => $order->has_status( 'on-hold' ) && $until > time() && (float) $order->get_total() <= (float) $order->get_meta( SES_RC_Guest::META_HOLD_SUM ),
			'todo'    => $todo,
			'stop'    => $stop,
			'hold'    => $hold,
			'money'   => ! $card && $yes && ! $closed && 'cancelled' !== $state ? $short : 0.0,
		);
	}

	/** The first thing on a booking: may the gear leave? */
	private static function handover( array $b ): string {
		if ( $b['closed'] || $b['over'] || $b['order']->get_meta( SES_RC_My_Details::META_BACK ) ) {
			return '';
		}
		return $b['stop']
			? '<div class="say red" role="status"><b>Don\'t hand over the gear yet.</b><ul><li>' . implode( '</li><li>', array_map( 'esc_html', $b['stop'] ) ) . '</li></ul></div>'
			: '<p class="say grn" role="status"><b>OK to hand over.</b> It\'s confirmed, paid for, and their ID is checked.</p>';
	}

	private static function day( int $time ): string {
		$days = (int) ( new DateTimeImmutable( 'today', wp_timezone() ) )->diff( ( new DateTimeImmutable( '@' . $time ) )->setTimezone( wp_timezone() )->setTime( 0, 0 ) )->days;
		return array( 'today', 'tomorrow' )[ $days ] ?? wp_date( 'l', $time );
	}

	private static function dates( array $b ): string {
		if ( ! $b['start'] ) {
			return 'No date';
		}
		$from = wp_date( 'D j M', $b['start']->getTimestamp() );
		return $b['end'] && $b['end'] > $b['start'] ? $from . ' to ' . wp_date( 'D j M', $b['end']->getTimestamp() ) : $from;
	}

	private static function gear( WC_Order $order ): string {
		$list = array();
		foreach ( $order->get_items() as $item ) {
			$list[] = ( $item->get_quantity() > 1 ? $item->get_quantity() . ' x ' : '' ) . $item->get_name();
		}
		$more = count( $list ) - 3;
		return implode( ', ', array_slice( $list, 0, 3 ) ) . ( $more > 0 ? ' and ' . $more . ' more' : '' );
	}

	/* ---------- Numbers to match a booking with Rentman ---------- */

	/** Under a booking in the list. */
	private static function ids( array $b ): string {
		$order   = $b['order'];
		$number  = SES_RC_Job_Info::number( $order );
		$request = (string) $order->get_meta( SES_RC_Requests::META_REQUEST_ID );
		$out     = array();
		if ( '' !== $number ) {
			$out[]    = 'Rentman project <b>' . esc_html( $number ) . '</b>';
			$invoices = SES_RC_Job_Info::invoices( $order );
			if ( null !== $invoices ) {
				$out[] = '' !== $invoices ? 'Invoice <b>' . esc_html( $invoices ) . '</b>' : 'No invoice yet';
			}
		} elseif ( '' !== $request ) {
			$out[] = 'Rentman request <b>' . esc_html( $request ) . '</b>';
		}
		$out[] = 'Website booking <b>' . esc_html( $order->get_order_number() ) . '</b>';
		if ( '' !== $b['venue'] ) {
			$out[] = esc_html( $b['venue'] );
		}
		return '<span class="ids">' . implode( ' · ', $out ) . '</span>';
	}

	/** On the "are you sure?" box, so staff can see it is the right one before money moves. */
	private static function check( array $b ): string {
		$info = SES_RC_Job_Info::get( $b['order'] );
		$rows = array(
			'Rentman project' => $info['number'],
			'Project name'    => $info['name'],
			'Invoice'         => (string) SES_RC_Job_Info::invoices( $b['order'] ),
			'Website booking' => $b['order']->get_order_number(),
			'Hire date'       => self::dates( $b ),
		);
		$html = '';
		foreach ( array_filter( $rows, 'strlen' ) as $label => $value ) {
			$html .= '<div class="l"><span>' . esc_html( $label ) . '</span><b class="v">' . esc_html( $value ) . '</b></div>';
		}
		return '<div class="chk">' . $html . '</div>';
	}

	/** At the top of one booking. */
	private static function numbers( array $b ): string {
		$order    = $b['order'];
		$info     = SES_RC_Job_Info::get( $order );
		$has_job  = (int) $order->get_meta( SES_RC_Watch::META_PROJECT ) > 0;
		$request  = (string) $order->get_meta( SES_RC_Requests::META_REQUEST_ID );
		$invoices = SES_RC_Job_Info::invoices( $order );
		$waiting  = 'Couldn\'t reach Rentman';
		$rows     = array();
		if ( $has_job ) {
			$rows['Rentman project'] = '' !== $info['number'] ? $info['number'] : $waiting;
			if ( '' !== $info['name'] ) {
				$rows['Project name'] = $info['name'];
			}
			if ( null === $invoices ) {
				$rows['Invoice'] = 'Needs a new Rentman key';
			} else {
				$rows['Invoice'] = '' !== $invoices ? $invoices : ( '' !== $info['number'] ? 'None yet' : $waiting );
			}
		} elseif ( '' !== $request ) {
			$rows['Rentman project'] = 'Not seen yet';
			$rows['Rentman request'] = $request;
		}
		$rows['Website booking'] = $order->get_order_number();
		if ( $order->get_date_created() ) {
			$rows['Booked on'] = wp_date( 'D j M Y, g:ia', $order->get_date_created()->getTimestamp() );
		}
		if ( '' !== SES_RC_Source::of_order( $order ) ) {
			$rows[ SES_RC_Source::LABEL ] = SES_RC_Source::of_order( $order );
		}
		$html = '';
		foreach ( $rows as $label => $value ) {
			$html .= '<div class="l"><span>' . esc_html( $label ) . '</span><b class="v">' . esc_html( $value ) . '</b></div>';
		}
		if ( $has_job && ! $info['ok'] && '' !== $info['number'] ) {
			$html .= '<p class="s">Rentman didn\'t answer just now, so the project and invoice may be out of date.</p>';
		}
		return '<div class="c">' . $html . '</div>';
	}

	/* ---------- Buttons ---------- */

	/**
	 * What a button will do to this booking right now, or null when it doesn't apply.
	 * "sum" is the amount shown when asking; it must still be the same when they say yes.
	 */
	private static function step( string $do, array $b, ?float $amount = null ): ?array {
		$order = $b['order'];
		$total = self::money( $order->get_total() );
		switch ( $do ) {
			case 'refund':
				return $b['owed'] < 0 ? array(
					'button' => 'Refund ' . self::money( -$b['owed'] ),
					'ask'    => 'Refund ' . self::money( -$b['owed'] ) . ' to ' . $b['who'] . '?',
					'text'   => 'It goes back to the card they paid with. You can\'t undo this.',
					'sum'    => -$b['owed'],
					'done'   => self::money( -$b['owed'] ) . ' refunded.',
				) : null;
			case 'giveback':
				if ( ! $b['todo'] || 'giveback' !== $b['todo']['do'] ) {
					return null;
				}
				$most = SES_RC_Guest::refundable( $order );
				$step = array(
					'button' => 'Refund',
					'ask'    => 'How much goes back to ' . $b['who'] . '?',
					'text'   => 'They paid ' . self::money( $most ) . '. Lower it to keep a cancellation fee, or type 0 to keep it all.',
					'sum'    => $most,
					'most'   => $most, // Has a box to type in.
					'done'   => '',
				);
				if ( null === $amount || $amount < 0 || $amount > $most ) {
					return $step;
				}
				$keep = self::money( $most - $amount );
				return array(
					'button' => $amount > 0 ? 'Refund ' . self::money( $amount ) : 'Keep it all',
					'ask'    => $amount > 0 ? 'Refund ' . self::money( $amount ) . ' to ' . $b['who'] . '?' : 'Give ' . $b['who'] . ' no refund?',
					'text'   => $amount > 0 ? ( $amount < $most ? 'We keep ' . $keep . '. ' : 'They get everything back. ' ) . 'The refund goes to the card they paid with, and we email them. You can\'t undo this.' : 'We keep ' . $keep . ', and email them that the booking is cancelled.',
					'sum'    => $most,
					'amount' => $amount,
					'done'   => $amount > 0 ? self::money( $amount ) . ' refunded.' : 'Closed with no refund.',
				);
			case 'extra':
				return $b['owed'] > 0 ? array(
					'button' => $b['extra'] ? 'Email the link again' : 'Send ' . self::money( $b['owed'] ) . ' pay link',
					'ask'    => 'Ask ' . $b['who'] . ' to pay ' . self::money( $b['owed'] ) . '?',
					'text'   => 'We email them a link to pay by card.',
					'sum'    => $b['owed'],
					'done'   => 'Pay link for ' . self::money( $b['owed'] ) . ' sent.',
				) : null;
			case 'confirm':
				if ( ! $b['open'] ) {
					return null;
				}
				return array(
					'button' => $b['link'] ? 'Email the link again' : ( $b['charge'] ? 'Confirm and charge ' . $total : 'Confirm and send ' . $total . ' pay link' ),
					'ask'    => $b['charge'] && ! $b['link'] ? 'Charge ' . $total . ' to ' . $b['who'] . '?' : 'Ask ' . $b['who'] . ' to pay ' . $total . '?',
					'text'   => $b['charge'] && ! $b['link'] ? 'This confirms the booking and charges their card now.' : 'This confirms the booking and emails them a link to pay by card.',
					'sum'    => (float) $order->get_total(),
					'done'   => $b['charge'] && ! $b['link'] ? 'Confirmed, and ' . $total . ' charged.' : 'Pay link for ' . $total . ' sent.',
				);
			case 'decline':
				return $b['open'] ? array(
					'button' => 'Decline',
					'ask'    => 'Decline ' . $b['who'] . '\'s booking?',
					'text'   => 'Any card hold is let go, and we email them to say sorry. This doesn\'t cancel the job in Rentman.',
					'sum'    => 0.0,
					'done'   => 'Booking declined.',
				) : null;
			case 'resend':
				return 'failed' === $order->get_meta( SES_RC_Requests::META_STATE ) && ! $b['closed'] ? array(
					'button' => 'Send it again',
					'ask'    => 'Send ' . $b['who'] . '\'s booking to Rentman again?',
					'text'   => 'Have a quick look in Rentman first, in case it did arrive.',
					'sum'    => 0.0,
					'done'   => 'Sending to Rentman. Give it a minute.',
				) : null;
		}
		return self::desk_step( $do, $b );
	}

	/** Things that happen at the desk, which Rentman doesn't tell us and the "My details" page needs. */
	private static function desk_step( string $do, array $b ): ?array {
		$order   = $b['order'];
		$erased  = (bool) $order->get_meta( SES_RC_My_Details::META_ERASED );
		$flagged = (bool) $order->get_meta( SES_RC_My_Details::META_FLAG );
		$back    = (bool) $order->get_meta( SES_RC_My_Details::META_BACK );
		$started = $b['start'] && $b['start'] <= new DateTimeImmutable( 'today', wp_timezone() );
		$settled = ! $b['open'] && abs( $b['owed'] ) < 0.01;
		$steps   = array(
			'money'   => $b['money'] > 0 ? array( 'Mark money received', 'Is ' . self::money( $order->get_total() ) . ' from ' . $b['who'] . ' in our bank account?', 'Look in the bank account itself. A receipt or screenshot from the customer can be faked. Press yes too if accounts has agreed in writing they can pay later.', 'Marked as received.' ) : null,
			'idcheck' => ! $b['closed'] && ! $back && ! $order->get_meta( SES_RC_My_Details::META_ID ) ? array( 'Record ID check', 'Do the face, the name and the card match?', 'Look at their photo ID and, if they paid by card, that card. The names must match the booking. If anything doesn\'t match, go back and keep the gear. Give both back to them. Don\'t copy them, photograph them or write down any numbers.', 'ID check recorded.' ) : null,
			'back'    => ! $b['closed'] && ! $back && $started && $settled ? array( 'Mark gear back and paid', 'Is all of ' . $b['who'] . '\'s gear back and paid for?', 'After this, the customer can delete their details.', 'Marked as back and paid.' ) : null,
			'flag'    => ! $flagged && ! $erased ? array( 'Mark a dispute or police report', 'Mark a dispute or police report on this booking?', 'The customer can\'t delete their details until someone clears it. They see "we still need to sort something out with you", not the reason.', 'Marked. Their details can\'t be deleted for now.' ) : null,
			'unflag'  => $flagged ? array( 'Clear the dispute or report', 'Is this all sorted?', 'After this, the customer can delete their details once the gear is back and paid for.', 'Cleared.' ) : null,
			'forget'  => $b['guest'] && ! $erased && '' === SES_RC_My_Details::wait_reason( $order ) ? array( 'Delete this guest\'s details', 'Delete ' . $b['who'] . '\'s details?', 'Do this only when the guest asks. It covers every guest booking with the same email, and you can\'t undo it. Name, gear and payments stay.', 'Details deleted. Accounts has been emailed to clear them in Rentman.' ) : null,
		);
		$step    = $steps[ $do ] ?? null;
		return $step ? array( 'button' => $step[0], 'ask' => $step[1], 'text' => $step[2], 'sum' => 'money' === $do ? (float) $order->get_total() : 0.0, 'done' => $step[3] ) : null;
	}

	/** "Sam, 15 Jan 2027, 9:10am" */
	private static function stamp( WC_Order $order, string $key ): string {
		$stamp = $order->get_meta( $key );
		return is_array( $stamp ) ? $stamp[0] . ', ' . wp_date( 'j M Y, g:ia', (int) $stamp[1] ) : '';
	}

	/** A typed amount such as "150", "$150.50" or "1,200". Null when it isn't one. */
	private static function typed( $value ): ?float {
		$value = str_replace( array( '$', ',', ' ' ), '', sanitize_text_field( wp_unslash( is_string( $value ) ? $value : '' ) ) );
		return preg_match( '/^\d{1,7}(\.\d{1,2})?$/', $value ) ? (float) $value : null;
	}

	private function run( string $do, WC_Order $order, ?float $amount = null ): string {
		switch ( $do ) {
			case 'giveback':
				return null === $amount ? 'Type how much to refund first.' : $this->guest->refund_cancelled( $order, $amount );
			case 'refund':
				return $this->guest->refund_difference( $order );
			case 'extra':
				return $this->guest->send_extra_link( $order );
			case 'confirm':
				return $this->guest->confirm( $order );
			case 'decline':
				return $this->guest->decline( $order );
			case 'resend':
				if ( ! SES_RC_Settings::live() ) {
					return 'Sending to Rentman is switched off on this website.';
				}
				$order->update_meta_data( SES_RC_Requests::META_STATE, 'queued' );
				$order->save();
				// "unique": two presses can't queue it twice.
				as_enqueue_async_action( SES_RC_Requests::HOOK, array( 'order_id' => $order->get_id(), 'attempt' => 1 ), SES_RC_Sync::GROUP, true );
				return '';
		}
		$keys = array( 'idcheck' => SES_RC_My_Details::META_ID, 'back' => SES_RC_My_Details::META_BACK, 'flag' => SES_RC_My_Details::META_FLAG );
		if ( isset( $keys[ $do ] ) ) {
			$order->update_meta_data( $keys[ $do ], array( wp_get_current_user()->display_name, time() ) );
			$order->save();
			return '';
		}
		if ( 'money' === $do ) {
			$order->update_meta_data( SES_RC_My_Details::META_MONEY, array( wp_get_current_user()->display_name, time(), (float) $order->get_total() ) );
			$order->save();
			return '';
		}
		if ( 'unflag' === $do ) {
			$order->delete_meta_data( SES_RC_My_Details::META_FLAG );
			$order->save();
			return '';
		}
		if ( 'forget' === $do ) {
			return SES_RC_My_Details::delete_guest( $order );
		}
		return 'That button doesn\'t exist.';
	}

	private function press( WC_Order $order ): void {
		$do   = sanitize_key( wp_unslash( $_POST['do'] ?? '' ) );
		$sum  = (float) sanitize_text_field( wp_unslash( $_POST['sum'] ?? '' ) );
		$amount = self::typed( $_POST['amount'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- cleaned in typed().
		$good = false;
		$text = 'That took too long, so nothing was done. Please try again.';
		if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), 'ses_staff_' . $do . '_' . $order->get_id() ) ) {
			$step = self::step( $do, self::look( $order ), $amount );
			if ( ! $step || isset( $step['most'] ) || abs( $step['sum'] - $sum ) > 0.001 ) {
				$text = 'This booking changed while you were looking, so nothing was done. Check it and try again.';
			} else {
				$who = wp_get_current_user()->display_name;
				// Written first, so there is a record even if something breaks half way.
				$order->add_order_note( $who . ' pressed "' . $step['button'] . '" on the staff page.' );
				SES_RC_Email::$by = $who;
				$problem = $this->run( $do, wc_get_order( $order->get_id() ), $amount );
				$good    = '' === $problem;
				$text    = $good ? $step['done'] : $problem;
				if ( ! $good ) {
					$order->add_order_note( 'That didn\'t work: ' . $problem );
				}
			}
		}
		set_transient( 'ses_staff_msg_' . get_current_user_id(), array( $good, $text ), 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url( $order ) );
		exit;
	}

	/* ---------- The page ---------- */

	public function page(): void {
		$path = (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ), PHP_URL_PATH );
		$base = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		if ( untrailingslashit( $path ) !== untrailingslashit( $base ) . '/' . self::SLUG ) {
			return;
		}
		// Customer details: never kept by a cache, a search engine or another website's frame.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		status_header( 200 );
		nocache_headers();
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Frame-Options: DENY' );
		header( 'Referrer-Policy: same-origin' );
		header( 'Content-Type: text/html; charset=utf-8' );

		if ( ! is_user_logged_in() ) {
			$this->show( 'Staff sign in', '<div class="sign"><h1>Staff sign in</h1>' . wp_login_form( array( 'echo' => false, 'redirect' => home_url( add_query_arg( array() ) ), 'label_username' => 'Email or username' ) ) . '<p><a href="' . esc_url( wp_lostpassword_url( self::url() ) ) . '">Forgot your password?</a></p></div>' );
		}
		if ( ! self::allowed() ) {
			status_header( 403 );
			$this->show( 'Staff only', '<div class="sign"><h1>This page is for staff</h1><p>Your login can\'t see bookings. Ask Mitch to add you.</p></div>' );
		}

		// phpcs:disable WordPress.Security.NonceVerification -- only picks what to show; presses are checked in press().
		$id = absint( $_GET['booking'] ?? 0 );
		if ( $id ) {
			$order = wc_get_order( $id );
			if ( ! self::is_booking( $order ) ) {
				$this->show( 'Not found', '<p class="back"><a href="' . esc_url( self::url() ) . '">All bookings</a></p><h1>We can\'t find that booking</h1>' );
			}
			if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
				$this->press( $order );
			}
			$this->show_booking( $order, sanitize_key( wp_unslash( $_GET['ask'] ?? '' ) ) );
		}
		$this->show_list( isset( $_GET['past'] ) );
		// phpcs:enable
	}

	private static function pill( array $p ): string {
		return '<span class="p ' . esc_attr( $p[0] ) . '">' . esc_html( $p[1] ) . '</span>';
	}

	private static function rentman_button( WC_Order $order, string $label ): string {
		$url = self::rentman_url( $order );
		return '' === $url ? '' : '<a class="btn" target="_blank" rel="noopener noreferrer" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
	}

	private function show_list( bool $past ): void {
		$orders = self::bookings();
		$this->job_info->for_list( $orders );
		$all  = array_map( array( self::class, 'look' ), $orders );
		$todo = array_filter( $all, static fn( $b ) => null !== $b['todo'] );
		$when = static fn( $b ) => $b['start'] ? $b['start']->getTimestamp() : 0;
		usort( $todo, static fn( $a, $b ) => array( $a['todo']['rank'], $when( $a ) ) <=> array( $b['todo']['rank'], $when( $b ) ) );
		$list = array_filter( $all, static fn( $b ) => $past ? $b['over'] || $b['closed'] : ! $b['over'] && ! $b['closed'] );
		usort( $list, static fn( $a, $b ) => $past ? $when( $b ) <=> $when( $a ) : $when( $a ) <=> $when( $b ) );

		$html = '';
		if ( ! $past ) {
			$html .= '<h2>Needs doing <small>' . count( $todo ) . '</small></h2>';
			$html .= $todo ? '<div class="box">' : '<div class="box none">All done. Nothing needs you right now.</div>';
			foreach ( $todo as $b ) {
				$t      = $b['todo'];
				$step   = self::step( $t['do'], $b );
				$button = $step
					? '<a class="btn go" href="' . esc_url( self::url( $b['order'], array( 'ask' => $t['do'] ) ) ) . '">' . esc_html( $step['button'] ) . '</a>'
					: ( in_array( $t['do'], array( 'rentman', 'invoice' ), true ) ? self::rentman_button( $b['order'], 'invoice' === $t['do'] ? 'Open in Rentman' : 'Check in Rentman' ) : '' );
				$html  .= '<div class="r n"><div>' . self::pill( array( $t['colour'], $t['label'] ) ) . '</div><div class="w"><a class="name" href="' . esc_url( self::url( $b['order'] ) ) . '">' . esc_html( $b['who'] ) . '</a><div class="s">'
					. esc_html( self::gear( $b['order'] ) . ', ' . self::dates( $b ) . '. ' . $t['text'] ) . '</div>' . self::ids( $b ) . '</div><div>' . $button . '</div></div>';
			}
			$html .= $todo ? '</div>' : '';
		}

		$html .= '<h2>' . ( $past ? 'Past and cancelled' : 'Coming up' ) . '</h2>';
		if ( ! $list ) {
			$html .= '<div class="box none">' . ( $past ? 'Nothing here yet.' : 'No hires coming up.' ) . '</div>';
		} else {
			$html .= '<div class="box"><div class="r u hd"><span>Hire date</span><span>Customer</span><span>Gear</span><span class="m">Total</span><span>Booking</span><span>Payment</span></div>';
			foreach ( $list as $b ) {
				$html .= '<a class="r u" href="' . esc_url( self::url( $b['order'] ) ) . '"><b>' . esc_html( self::dates( $b ) ) . '</b><span class="name">' . esc_html( $b['who'] ) . '</span><span class="s">' . esc_html( self::gear( $b['order'] ) )
					. '</span><span class="m">' . esc_html( self::money( $b['order']->get_total() ) ) . '</span><span>' . self::pill( $b['hold'] ? array( 'red', 'Don\'t hand over' ) : $b['booking'] ) . '</span><span class="pay">' . self::pill( $b['payment'] ) . '</span>' . self::ids( $b ) . '</a>';
			}
			$html .= '</div>';
		}
		$html .= '<p class="back"><a href="' . esc_url( $past ? self::url() : self::url( null, array( 'past' => 1 ) ) ) . '">' . ( $past ? 'Back to what\'s coming up' : 'See past and cancelled hires' ) . '</a></p>';
		$this->show( 'Bookings', $html );
	}

	/** Pickup or delivery, when, and who to call on the day. */
	private static function delivery( WC_Order $order ): string {
		if ( '' === SES_RC_Delivery::how( $order ) ) {
			return '';
		}
		list( $name, $phone ) = SES_RC_Delivery::contact( $order );
		return '<p class="s"><b>' . esc_html( SES_RC_Delivery::choice( $order ) ) . '</b>' . esc_html( '' !== SES_RC_Delivery::access( $order ) ? ' · ' . SES_RC_Delivery::access( $order ) : '' )
			. ( '' !== $name ? ' · On the day: ' . esc_html( $name ) . ' <a href="' . esc_url( 'tel:' . preg_replace( '/[^\d+]/', '', $phone ), array( 'tel' ) ) . '">' . esc_html( $phone ) . '</a>' : '' ) . '</p>';
	}

	private function show_booking( WC_Order $order, string $ask ): void {
		if ( SES_RC_Job_Info::stale( $order ) ) {
			$this->job_info->refresh( $order );
		}
		$b    = self::look( $order );
		$html = '<p class="back"><a href="' . esc_url( self::url() ) . '">All bookings</a></p><div class="one"><h1>' . esc_html( $b['who'] ) . '</h1><p class="s">'
			. esc_html( implode( ', ', array_filter( array( self::dates( $b ), $b['venue'] ) ) ) ) . ( '' !== SES_RC_Places::map_link( $order ) ? ' · <a href="' . esc_url( SES_RC_Places::map_link( $order ) ) . '" target="_blank" rel="noopener">Open map pin</a>' : '' ) . '</p>' . self::delivery( $order ) . '<p class="pills">' . self::pill( $b['booking'] ) . ' ' . self::pill( $b['payment'] ) . '</p>' . self::handover( $b );
		if ( $b['todo'] && ! in_array( $b['todo']['label'], array( 'New booking', 'Don\'t hand over' ), true ) ) {
			$html .= '<p class="say ' . esc_attr( $b['todo']['colour'] ) . '"><b>' . esc_html( $b['todo']['label'] ) . '.</b> ' . esc_html( $b['todo']['text'] ) . '</p>';
		}

		$html .= self::numbers( $b ) . '<div class="c">';
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			$qty   = $item->get_quantity() > 1 ? $item->get_quantity() . ' x ' : '';
			$html .= '<div class="l"><span>' . esc_html( $qty . $item->get_name() ) . '</span><b>' . esc_html( self::money( (float) $item->get_total() + (float) $item->get_total_tax() ) ) . '</b></div>';
		}
		$html .= '<div class="l"><b>Total</b><b>' . esc_html( self::money( $order->get_total() ) ) . '</b></div>';
		$gst   = SES_RC_Shop::gst( $order->get_total() );
		$html .= $gst > 0 ? '<div class="l"><span>GST (10%), included</span><span>' . esc_html( self::money( $gst ) ) . '</span></div>' : '';
		$html .= '' !== SES_RC_Terms::agreed( $order ) ? '<div class="l"><span>' . esc_html( SES_RC_Terms::agreed( $order ) ) . '</span></div>' : '';
		if ( abs( $b['owed'] ) >= 0.01 ) {
			$html .= '<div class="l"><span>Paid</span><b>' . esc_html( self::money( (float) $order->get_total() - $b['owed'] ) ) . '</b></div>';
			$html .= '<div class="l"><b>' . ( $b['owed'] > 0 ? 'To collect' : 'To refund' ) . '</b>' . self::pill( array( 'amb', self::money( abs( $b['owed'] ) ) ) ) . '</div>';
		}
		foreach ( array( 'resend', 'giveback', 'refund', 'extra' ) as $do ) {
			$html .= $this->ask_button( $do, $b, true );
		}
		if ( $b['todo'] && 'confirm' === $b['todo']['do'] ) {
			$html .= $this->ask_button( 'confirm', $b, true );
		}
		$html .= self::rentman_button( $order, 'Open in Rentman' ) . '</div>';

		if ( $b['open'] ) {
			$html .= '<details class="c"><summary>Finish it here instead</summary><p class="s">You normally confirm or cancel in Rentman. Use these only if Rentman can\'t.</p>'
				. $this->ask_button( 'confirm', $b, false ) . $this->ask_button( 'decline', $b, false ) . '</details>';
		}

		$phone = $order->get_billing_phone();
		$email = $order->get_billing_email();
		$html .= '<div class="c"><div class="l"><b>' . esc_html( trim( $order->get_formatted_billing_full_name() ) ) . '</b></div>'
			. ( '' !== $phone ? '<div class="l"><a href="' . esc_url( 'tel:' . preg_replace( '/[^\d+]/', '', $phone ), array( 'tel' ) ) . '">' . esc_html( $phone ) . '</a></div>' : '' )
			. ( '' !== $email ? '<div class="l"><a href="' . esc_url( 'mailto:' . $email, array( 'mailto' ) ) . '">' . esc_html( $email ) . '</a></div>' : '' )
			. ( '' !== $order->get_customer_note() ? '<div class="l"><span>' . nl2br( esc_html( $order->get_customer_note() ) ) . '</span></div>' : '' ) . '</div>';

		$desk = '';
		foreach ( array( 'Money received' => SES_RC_My_Details::META_MONEY, 'ID checked' => SES_RC_My_Details::META_ID, 'Gear back and paid' => SES_RC_My_Details::META_BACK, 'Dispute or police report' => SES_RC_My_Details::META_FLAG ) as $label => $key ) {
			$stamp = self::stamp( $order, $key );
			$desk .= '' !== $stamp ? '<div class="l"><span>' . esc_html( $label ) . '</span><span class="s">' . esc_html( $stamp ) . '</span></div>' : '';
		}
		foreach ( array( 'money', 'idcheck', 'back', 'unflag', 'flag', 'forget' ) as $do ) {
			$desk .= $this->ask_button( $do, $b, false );
		}
		$html .= '' !== $desk ? '<h2>At the desk</h2><div class="c">' . $desk . '</div>' : '';

		// Older notes have Rentman's internal id, which nobody can find in Rentman.
		$old   = 'Rentman job #' . (int) $order->get_meta( SES_RC_Watch::META_PROJECT ) . ' ';
		$new   = 'Rentman job #' . SES_RC_Watch::job_number( $order ) . ' ';
		$html .= '<h2>What happened</h2><div class="c">';
		foreach ( wc_get_order_notes( array( 'order_id' => $order->get_id(), 'limit' => 30 ) ) as $note ) {
			$html .= '<div class="l h"><span>' . esc_html( str_replace( $old, $new, html_entity_decode( wp_strip_all_tags( $note->content ), ENT_QUOTES, 'UTF-8' ) ) ) . '</span><div class="s">' . esc_html( wp_date( 'D j M, g:ia', $note->date_created->getTimestamp() ) ) . '</div></div>';
		}
		$html .= '<div class="l h"><span>' . ( $b['guest'] ? 'Booked as a guest' : 'Booked with an account' ) . '</span><div class="s">' . esc_html( $order->get_date_created() ? wp_date( 'D j M, g:ia', $order->get_date_created()->getTimestamp() ) : '' ) . '</div></div></div>';
		if ( current_user_can( 'edit_shop_orders' ) ) {
			$html .= '<p class="back"><a href="' . esc_url( $order->get_edit_order_url() ) . '">Open the full order (managers)</a></p>';
		}
		$html .= '</div>';

		// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- only what to show; cleaned in typed().
		$typed = isset( $_GET['amount'] ) ? self::typed( $_GET['amount'] ) : null;
		$step  = '' !== $ask ? self::step( $ask, $b, $typed ) : null;
		if ( $step && isset( $step['most'] ) ) {
			$wrong = isset( $_GET['amount'] ); // phpcs:ignore WordPress.Security.NonceVerification
			$html .= '<div class="veil"></div><form class="sure" method="get" action="' . esc_url( self::url() ) . '" role="dialog" aria-labelledby="sure"><h1 id="sure">' . esc_html( $step['ask'] ) . '</h1>' . self::check( $b ) . '<p class="s" id="hint">' . esc_html( $step['text'] ) . '</p>'
				. ( $wrong ? '<p class="say red" role="alert">Type an amount from $0 to ' . esc_html( self::money( $step['most'] ) ) . '.</p>' : '' )
				. '<input type="hidden" name="booking" value="' . esc_attr( (string) $order->get_id() ) . '"><input type="hidden" name="ask" value="' . esc_attr( $ask ) . '">'
				. '<label class="sum">$<input name="amount" type="text" inputmode="decimal" autocomplete="off" aria-label="Amount to refund" aria-describedby="hint" value="' . esc_attr( number_format( $step['most'], 2, '.', '' ) ) . '"></label>'
				. '<button class="btn go" type="submit">Next</button><a class="btn" href="' . esc_url( self::url( $order ) ) . '">Go back</a></form>';
		} elseif ( $step ) {
			$html .= '<div class="veil"></div><form class="sure" method="post" action="' . esc_url( self::url( $order ) ) . '" onsubmit="this.querySelector(\'button\').disabled=true" role="dialog" aria-labelledby="sure"><h1 id="sure">' . esc_html( $step['ask'] ) . '</h1>' . self::check( $b ) . '<p class="s">' . esc_html( $step['text'] )
				. '</p><p class="s">Your name, ' . esc_html( wp_get_current_user()->display_name ) . ', is saved on the booking.</p>'
				. wp_nonce_field( 'ses_staff_' . $ask . '_' . $order->get_id(), '_wpnonce', false, false )
				. '<input type="hidden" name="do" value="' . esc_attr( $ask ) . '"><input type="hidden" name="sum" value="' . esc_attr( (string) $step['sum'] ) . '">'
				. ( isset( $step['amount'] ) ? '<input type="hidden" name="amount" value="' . esc_attr( number_format( $step['amount'], 2, '.', '' ) ) . '">' : '' )
				. '<button class="btn go" type="submit">Yes, ' . esc_html( lcfirst( $step['button'] ) ) . '</button><a class="btn" href="' . esc_url( self::url( $order ) ) . '">Go back</a></form>';
		}
		$this->show( $b['who'], $html );
	}

	private function ask_button( string $do, array $b, bool $main ): string {
		$step = self::step( $do, $b );
		return $step ? '<a class="btn' . ( $main ? ' go' : '' ) . '" href="' . esc_url( self::url( $b['order'], array( 'ask' => $do ) ) ) . '">' . esc_html( $step['button'] ) . '</a>' : '';
	}

	/** Prints the page and stops. $html is already escaped. */
	private function show( string $title, string $html ): void {
		$staff = is_user_logged_in() && self::allowed();
		$note  = $staff ? get_transient( 'ses_staff_msg_' . get_current_user_id() ) : false;
		$icon  = get_site_icon_url( 96 );
		if ( $note ) {
			delete_transient( 'ses_staff_msg_' . get_current_user_id() );
		}
		?>
<!doctype html>
<html lang="en-AU">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo esc_html( $title ); ?></title>
<?php if ( $icon ) : ?>
<link rel="icon" href="<?php echo esc_url( $icon ); ?>">
<?php endif; ?>
<style><?php echo self::CSS; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed text below. ?></style>
</head>
<body>
<header class="top"><a href="<?php echo esc_url( self::url() ); ?>"><?php echo $icon ? '<img alt="" src="' . esc_url( $icon ) . '">' : ''; ?>Bookings</a>
		<?php if ( is_user_logged_in() ) : ?>
<span><?php echo esc_html( wp_get_current_user()->display_name ); ?> &nbsp;·&nbsp; <a href="<?php echo esc_url( wp_logout_url( self::url() ) ); ?>">Sign out</a></span>
		<?php endif; ?>
</header>
<main>
		<?php
		if ( $note ) {
			echo '<p class="say ' . ( $note[0] ? 'grn' : 'red' ) . '" role="status">' . esc_html( $note[1] ) . '</p>';
		}
		if ( $staff && ! SES_RC_Settings::live() ) {
			echo '<p class="say amb"><b>Test mode.</b> Bookings are not being sent to Rentman.</p>';
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped above.
		?>
</main>
</body>
</html>
		<?php
		exit;
	}

	const CSS = '*{box-sizing:border-box;margin:0}body{font:16px/1.4 Inter,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:#26272b;background:#f6f7f9}
a{color:#231f20}b,h1,h2{font-weight:600}a:focus-visible,button:focus-visible,summary:focus-visible{outline:3px solid #0ba14b;outline-offset:2px}
.top{background:#231f20;color:#fff;display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px max(32px,calc(50vw - 588px));font-size:15px}.top a{color:#fff;text-decoration:none}.top>a{display:flex;align-items:center;gap:12px;font-size:18px;font-weight:600}.top img{width:36px;height:36px;background:#fff;border-radius:8px}
main{max-width:1240px;margin:0 auto;padding:28px 32px 48px}h1{font-size:26px;line-height:1.25}h2{font-size:22px;margin-bottom:14px}h2 small{font-weight:400;font-size:16px;color:#62656d;margin-left:8px}
.box,.c{background:#fff;border:1px solid #dcdfe5;border-radius:12px}.box{overflow:hidden;margin-bottom:32px}.none{padding:22px 20px;color:#62656d}
.r{display:grid;align-items:center;gap:20px;padding:15px 20px;border-top:1px solid #e9ebef;color:inherit;text-decoration:none}.r:first-child{border:0}.n{grid-template-columns:212px minmax(0,1fr) 232px}.u{grid-template-columns:150px minmax(0,1.1fr) minmax(0,1.5fr) 76px 120px 150px}a.u:hover{background:#fdf5f9}.u{gap:8px 20px}.ids{grid-column:1/-1;display:block;color:#62656d;font-size:14px;overflow-wrap:anywhere}.ids b,.r .ids b{color:#26272b;font-weight:600}.n .ids{margin-top:4px}.v{text-align:right}.chk{background:#f6f7f9;border-radius:10px;padding:4px 14px;margin:14px 0;font-size:15px}.chk .l{padding:7px 0}
.name{font-weight:600;color:inherit;text-decoration:none;overflow-wrap:anywhere}a.name:hover{text-decoration:underline}.s{color:#62656d;font-size:14.5px}.m{text-align:right;font-weight:600}.hd{color:#62656d;font-size:14px;padding-top:10px;padding-bottom:10px;background:#fafbfc}.hd .m{font-weight:400}
.p{display:inline-block;padding:4px 11px;border-radius:99px;font-size:14px;font-weight:600;white-space:nowrap}.red{background:#fde4e1;color:#a11d12}.amb{background:#fff0cc;color:#7a4a00}.blu{background:#fde7f1;color:#231f20}.grn{background:#dcf5e5;color:#05662d}.gry{background:#eceef1;color:#4a4d55}
.btn{display:block;width:100%;text-align:center;border-radius:8px;padding:10px 12px;font-family:inherit;font-size:15px;font-weight:600;line-height:1.4;border:1.5px solid #231f20;color:#231f20;background:#fff;text-decoration:none;cursor:pointer}.go{background:#231f20;color:#fff}.btn:disabled{opacity:.5}
.say{border-radius:10px;padding:12px 16px;margin:0 0 20px}.say ul{margin:6px 0 0;padding-left:20px}.back{margin:0 0 16px}.one{max-width:640px}.pills{margin:12px 0 18px}.c{padding:10px 18px;margin-bottom:16px}.c .btn{margin:12px 0}.one h2{margin-top:28px}
.l{display:flex;justify-content:space-between;gap:16px;align-items:center;padding:10px 0;border-top:1px solid #e9ebef;overflow-wrap:anywhere}.l:first-child{border:0}.h{display:block}summary{cursor:pointer;font-weight:600;padding:6px 0;color:#231f20}
.veil{position:fixed;inset:0;background:#15161ab0}.sure{position:fixed;left:50%;top:50%;transform:translate(-50%,-50%);width:min(440px,calc(100vw - 32px));background:#fff;border-radius:16px;padding:26px 24px}.sure .s{font-size:16px;margin:10px 0}.sure .btn{padding:14px;margin-top:10px}.sum{display:flex;align-items:center;gap:8px;font-size:24px;font-weight:600;margin:16px 0 8px}.sum input{width:100%;font:inherit;padding:8px 12px;border:1.5px solid #8a8d96;border-radius:8px}.sum input:focus-visible{outline:3px solid #0ba14b;outline-offset:2px}
.sign{max-width:400px;margin:24px auto;background:#fff;border:1px solid #dcdfe5;border-radius:12px;padding:26px 24px}.sign p{margin-top:16px}.sign label{display:block}.sign input[type=text],.sign input[type=password]{width:100%;font:inherit;padding:10px 12px;border:1px solid #8a8d96;border-radius:8px;margin-top:4px}.sign input[type=submit]{width:100%;font-family:inherit;font-size:16px;font-weight:600;line-height:1.4;padding:12px;border:0;border-radius:8px;background:#231f20;color:#fff;cursor:pointer}
@media(max-width:860px){.top{padding:12px 16px}main{padding:18px 16px 40px}h2{font-size:20px;margin-bottom:10px}.hd{display:none}.box{background:none;border:0;border-radius:0;overflow:visible}.box.none{background:#fff;border:1px solid #dcdfe5;border-radius:12px}
.r,.r:first-child{background:#fff;border:1px solid #dcdfe5;border-radius:12px;padding:14px;margin-bottom:10px;gap:8px}.n{grid-template-columns:1fr}.u{grid-template-columns:1fr auto}.u .name{grid-row:1;grid-column:1}.u .m{grid-row:1;grid-column:2}.u>b{grid-row:2;grid-column:1/-1;font-weight:400}.u .s{grid-column:1/-1}.u .pay{text-align:right}.u .ids b{font-weight:600}
.sure{top:auto;bottom:0;left:0;transform:none;width:100%;border-radius:20px 20px 0 0;padding-bottom:30px}}';
}
