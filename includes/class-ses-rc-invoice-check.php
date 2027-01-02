<?php
/**
 * Finds website bookings that are confirmed in Rentman but have no finished invoice there.
 *
 * They show on the staff page as "Invoice needed", and accounts get one email each morning about
 * the ones older than a business day. Only reads from Rentman: staff make the invoice there.
 * Runs only while "Follow Rentman jobs" is on, because that is how we learn a job is confirmed.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Invoice_Check {

	const HOOK       = 'ses_rc_invoice_check';
	const META_SINCE = '_ses_rc_confirmed_at'; // When the job was confirmed (or first noticed as confirmed).
	const SENT       = 'ses_rc_invoice_mail';  // Day of the last email, so there is never a second one.
	const HOUR       = 8;
	const TRIES      = 4;                      // One an hour when Rentman can't be reached.
	const MAX_TIME   = 180;

	private SES_RC_Job_Info $job_info;

	public function __construct( SES_RC_Job_Info $job_info ) {
		$this->job_info = $job_info;
	}

	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'init', array( $this, 'schedule' ) );
		add_action( 'ses_rc_rentman_confirmed', array( self::class, 'since' ), 5 );
	}

	/** One run is always waiting for the next 8am, Sydney time, daylight saving included. */
	public function schedule(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		$has = as_has_scheduled_action( self::HOOK, null, SES_RC_Sync::GROUP );
		if ( SES_RC_Watch::enabled() && ! $has ) {
			$next = new DateTimeImmutable( 'today ' . self::HOUR . ':00', wp_timezone() );
			$next = $next->getTimestamp() > time() ? $next : $next->modify( '+1 day' );
			as_schedule_single_action( $next->getTimestamp(), self::HOOK, array( 'try' => 1 ), SES_RC_Sync::GROUP );
		} elseif ( ! SES_RC_Watch::enabled() && $has ) {
			as_unschedule_all_actions( self::HOOK, null, SES_RC_Sync::GROUP );
		}
	}

	/** When the job was confirmed. Saved the first time it is asked. */
	public static function since( WC_Order $order ): int {
		$at = (int) $order->get_meta( self::META_SINCE );
		if ( ! $at ) {
			$at = time();
			$order->update_meta_data( self::META_SINCE, (string) $at );
			$order->save_meta_data();
		}
		return $at;
	}

	/** Should this booking have an invoice by now? */
	public static function applies( WC_Order $order ): bool {
		return SES_RC_Watch::enabled()
			&& 'confirmed' === $order->get_meta( SES_RC_Watch::META_STATE )
			&& (int) $order->get_meta( SES_RC_Watch::META_PROJECT ) > 0
			&& ! $order->has_status( array( 'cancelled', 'refunded', 'failed' ) )
			&& (float) $order->get_total() > 0;
	}

	/** What Rentman last said: "none", "draft", "done", or "unknown" when we haven't been able to see. */
	public static function state( WC_Order $order ): string {
		$info = SES_RC_Job_Info::get( $order );
		if ( ! $info['seen'] || null === $info['invoices'] ) {
			return 'unknown';
		}
		$real = array_filter( (array) $info['invoices'], static fn( $i ) => ! $i['credit'] );
		if ( array_filter( $real, static fn( $i ) => $i['final'] ) ) {
			return 'done';
		}
		return $real ? 'draft' : 'none';
	}

	/** One full business day after it was confirmed. */
	private static function due( int $since ): bool {
		return ( new DateTimeImmutable( '@' . $since ) )->setTimezone( wp_timezone() )->modify( '+1 weekday' )->getTimestamp() <= time();
	}

	public function run( $try = 1 ): void {
		$today = wp_date( 'Y-m-d' );
		if ( ! SES_RC_Watch::enabled() || get_option( self::SENT ) === $today ) {
			return;
		}
		$start   = time();
		$missing = array();
		$unseen  = 0;
		foreach ( SES_RC_Staff::bookings() as $order ) {
			if ( ! self::applies( $order ) || ! self::due( self::since( $order ) ) || 'done' === self::state( $order ) ) {
				continue;
			}
			// Always ask Rentman again, so nobody is chased for an invoice made this morning.
			if ( time() - $start < self::MAX_TIME ) {
				$this->job_info->refresh( $order );
				usleep( 300000 );
			}
			$state = SES_RC_Job_Info::get( $order )['seen'] >= $start ? self::state( $order ) : 'unknown';
			if ( 'unknown' === $state ) {
				++$unseen;
			} elseif ( 'done' !== $state ) {
				$missing[] = self::line( $order, $state );
			}
		}

		if ( $unseen && (int) $try < self::TRIES ) {
			as_schedule_single_action( time() + HOUR_IN_SECONDS, self::HOOK, array( 'try' => (int) $try + 1 ), SES_RC_Sync::GROUP );
			return;
		}
		if ( ! $missing && ! $unseen ) {
			return;
		}

		$count = count( $missing );
		$lines = $missing;
		if ( $count ) {
			array_unshift( $lines, 'NEXT STEP: make or finish each invoice in Rentman. Once it\'s done, the booking drops off this list by itself.' );
		}
		if ( $unseen ) {
			$lines[] = sprintf( 'We couldn\'t check %s this morning, because Rentman didn\'t show us the invoices. Please look in Rentman. If this keeps happening, the website\'s Rentman key may have run out or may not include Financial documents.', 1 === $unseen ? '1 booking' : $unseen . ' bookings' );
		}
		$subject = $count
			? 'ACTION NEEDED: ' . ( 1 === $count ? '1 confirmed booking needs an invoice' : $count . ' confirmed bookings need an invoice' )
			: 'CHECK: we couldn\'t check for missing invoices';
		if ( SES_RC_Email::team( $subject, $lines, null, SES_RC_Settings::accounts_email() ) ) {
			update_option( self::SENT, $today, false );
		}
	}

	private static function line( WC_Order $order, string $state ): string {
		$who = '' !== $order->get_billing_company() ? $order->get_billing_company() : trim( $order->get_formatted_billing_full_name() );
		return $who . "\n"
			. 'Rentman project ' . SES_RC_Watch::job_number( $order ) . ', $' . number_format( (float) $order->get_total(), 2 ) . ', confirmed ' . wp_date( 'D j M', self::since( $order ) ) . "\n"
			. ( 'draft' === $state ? 'The invoice is still a draft.' : 'No invoice yet.' ) . "\n"
			. SES_RC_Staff::url( $order );
	}
}
