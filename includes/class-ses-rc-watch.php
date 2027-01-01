<?php
/**
 * Follows each website booking's Rentman job, so Mitch manages bookings in Rentman only.
 *
 * - Rentman's webhook (signed, see Public API Webhooks) asks for a check straight away;
 *   a check also runs every 15 minutes, because webhooks carry only ids and can be late or doubled.
 * - Request declined, or every part of the job Cancelled  -> ses_rc_rentman_cancelled, once.
 * - Job set to a "confirmed" status                       -> the order's lines are rewritten to match
 *   the job (gear, crew, transport, other costs, total + GST), then ses_rc_rentman_confirmed, once.
 * - Gear or price changed after that                      -> lines rewritten again, ses_rc_rentman_changed,
 *   and an email to the team with the difference and a link to the order. Nothing is charged or refunded here.
 * - Job jumps past Confirmed (e.g. to Complete) first     -> email only, nothing is charged.
 *
 * Card payments for guest orders are handled by SES_RC_Guest through those hooks. Account orders
 * (no card) only have their status and lines updated here.
 *
 * Off until "Follow Rentman jobs" is ticked. Needs a token with Projects (read) and Project equipment (read).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Watch {

	const HOOK_CHECK      = 'ses_rc_watch_check';
	const INTERVAL        = 15 * MINUTE_IN_SECONDS;
	const MAX_PER_RUN     = 20;
	const WEBHOOK_OPTION  = 'ses_rc_webhook_token'; // Encrypted like the API token.
	const STATUSES_OPTION = 'ses_rc_statuses';      // array( 'at' => time, 'names' => id => name ).
	const HOOK_LAST       = 'ses_rc_webhook_last';  // array( 'at' => time, 'ok' => bool, 'type' => itemType, 'event' => eventType ).
	const LAST_OPTION     = 'ses_rc_watch_last';    // array( 'at' => time, 'checked' => n, 'error' => '' ).

	// Order meta.
	// Rentman's screen and its API use different names: what people see => what the API can send for it.
	const SAME_STATUS = array(
		'cancelled'   => array( 'canceled' ),
		'canceled'    => array( 'cancelled' ),
		'in progress' => array( 'prepped', 'on location', 'returned' ),
		'complete'    => array( 'completed', 'rounded' ),
	);

	const META_PROJECT = '_ses_rc_project_id';
	const META_STATE   = '_ses_rc_rm_state';   // "" waiting | confirmed | cancelled | skipped | zero.
	const META_HASH    = '_ses_rc_rm_hash';    // Fingerprint of the job's lines and totals when last matched.
	const META_TOTAL   = '_ses_rc_rm_total';   // Order total (inc GST) when last matched.
	const META_SEEN    = '_ses_rc_rm_status';  // Last status name seen, for the order note.

	private SES_RC_API $api;

	public function __construct( SES_RC_API $api ) {
		$this->api = $api;
	}

	public static function enabled(): bool {
		return 1 === (int) SES_RC_Settings::get( 'watch_rentman' );
	}

	public function register(): void {
		add_action( self::HOOK_CHECK, array( $this, 'check' ) );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_action( 'init', array( $this, 'schedule' ) );
	}

	/** The 15-minute check runs only while the setting is on. */
	public function schedule(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		$has = as_has_scheduled_action( self::HOOK_CHECK, array(), SES_RC_Sync::GROUP );
		if ( self::enabled() && ! $has ) {
			as_schedule_recurring_action( time() + MINUTE_IN_SECONDS, self::INTERVAL, self::HOOK_CHECK, array(), SES_RC_Sync::GROUP );
		} elseif ( ! self::enabled() && $has ) {
			as_unschedule_all_actions( self::HOOK_CHECK, array(), SES_RC_Sync::GROUP );
		}
	}

	/* ---------- Webhook ---------- */

	public static function webhook_url(): string {
		return rest_url( 'ses-rc/v1/rentman' );
	}

	public static function webhook_token(): string {
		return SES_RC_Token::decrypt( get_option( self::WEBHOOK_OPTION, '' ) );
	}

	public function routes(): void {
		register_rest_route(
			'ses-rc/v1',
			'/rentman',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'webhook' ),
				'permission_callback' => '__return_true', // Checked by the signature below.
			)
		);
	}

	/** Rentman signs the raw body: header "Digest: sha512=<hex>", HMAC keyed with the webhook token. */
	public static function signature_ok( string $body, string $digest, string $token ): bool {
		if ( '' === $token || ! preg_match( '/^(sha256|sha512)=([a-f0-9]+)$/i', trim( $digest ), $m ) ) {
			return false;
		}
		return hash_equals( hash_hmac( strtolower( $m[1] ), $body, $token ), strtolower( $m[2] ) );
	}

	public function webhook( WP_REST_Request $request ) {
		$ok   = self::signature_ok( (string) $request->get_body(), (string) $request->get_header( 'digest' ), self::webhook_token() );
		$data = json_decode( (string) $request->get_body(), true );
		// Remember the last call, so the settings page can show the webhook is arriving (and whether it is signed right).
		update_option(
			self::HOOK_LAST,
			array(
				'at'    => time(),
				'ok'    => $ok,
				'type'  => $ok && is_array( $data ) ? sanitize_text_field( (string) ( $data['itemType'] ?? '' ) ) : '',
				'event' => $ok && is_array( $data ) ? sanitize_text_field( (string) ( $data['eventType'] ?? '' ) ) : '',
			),
			false
		);
		if ( ! $ok ) {
			return new WP_REST_Response( array( 'ok' => false ), 401 );
		}
		if ( ! self::enabled() ) {
			return new WP_REST_Response( array( 'ok' => true, 'ignored' => 'off' ), 200 );
		}
		$types = array( 'Project', 'Subproject', 'ProjectRequest', 'ProjectEquipment', 'ProjectEquipmentGroup', 'ProjectCost', 'Status' );
		if ( is_array( $data ) && in_array( (string) ( $data['itemType'] ?? '' ), $types, true ) && function_exists( 'as_enqueue_async_action' ) ) {
			// One check covers every open booking, so never queue more than one.
			if ( ! as_has_scheduled_action( self::HOOK_CHECK, array( 'source' => 'webhook' ), SES_RC_Sync::GROUP ) ) {
				as_enqueue_async_action( self::HOOK_CHECK, array( 'source' => 'webhook' ), SES_RC_Sync::GROUP );
			}
		}
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/* ---------- The check ---------- */

	public function check( $source = '' ): void {
		if ( ! self::enabled() ) {
			return;
		}
		if ( get_transient( 'ses_rc_watch_lock' ) ) {
			return; // Another check is running.
		}
		set_transient( 'ses_rc_watch_lock', 1, 5 * MINUTE_IN_SECONDS );

		$checked = 0;
		$error   = '';
		$orders  = wc_get_orders(
			array(
				'limit'        => 100,
				'status'       => array( 'pending', 'on-hold', 'processing' ),
				'date_created' => '>' . ( time() - 365 * DAY_IN_SECONDS ),
				'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'key'     => SES_RC_Requests::META_REQUEST_ID,
						'compare' => 'EXISTS',
					),
				),
				'orderby'      => 'date',
				'order'        => 'ASC',
			)
		);
		foreach ( $orders as $order ) {
			if ( $checked >= self::MAX_PER_RUN ) {
				break;
			}
			if ( $order->get_meta( '_ses_extra_for' ) || in_array( (string) $order->get_meta( self::META_STATE ), array( 'cancelled', 'skipped' ), true ) ) {
				continue;
			}
			$result = $this->check_order( $order );
			++$checked;
			if ( is_wp_error( $result ) ) {
				$error = sprintf( 'Order #%s: %s', $order->get_order_number(), $result->get_error_message() );
				if ( str_contains( $result->get_error_code(), 'http_401' ) || str_contains( $result->get_error_code(), 'http_403' ) ) {
					break; // The token can't read projects: no point asking again for every order.
				}
			}
			usleep( 300000 );
		}

		update_option(
			self::LAST_OPTION,
			array(
				'at'      => time(),
				'checked' => $checked,
				'error'   => $error,
			),
			false
		);
		delete_transient( 'ses_rc_watch_lock' );
	}

	/** The number people see in Rentman. Falls back to Rentman's internal id until it has been looked up. */
	public static function job_number( WC_Order $order ): string {
		$number = SES_RC_Job_Info::number( $order );
		return '' !== $number ? $number : (string) $order->get_meta( self::META_PROJECT );
	}

	/** @return true|WP_Error */
	public function check_order( WC_Order $order ) {
		$project_id = (int) $order->get_meta( self::META_PROJECT );
		$state      = (string) $order->get_meta( self::META_STATE );

		if ( ! $project_id ) {
			$req = $this->api->get_one( '/projectrequests/' . (int) $order->get_meta( SES_RC_Requests::META_REQUEST_ID ) );
			if ( is_wp_error( $req ) ) {
				return $req;
			}
			if ( 'declined' === ( $req['status'] ?? '' ) ) {
				$this->cancelled( $order, 'The request was declined in Rentman.' );
				return true;
			}
			$project_id = SES_RC_API::ref_id( $req['linked_project'] ?? null );
			if ( ! $project_id ) {
				return true; // Not made into a job yet.
			}
			$order->update_meta_data( self::META_PROJECT, (string) $project_id );
			$order->save();
			( new SES_RC_Job_Info( $this->api ) )->refresh( $order ); // For the number people see in Rentman.
			$order->add_order_note( 'Rentman job #' . self::job_number( $order ) . ' was made from this request.' );
		}

		$job = $this->read_job( $project_id );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		if ( (string) $order->get_meta( self::META_SEEN ) !== $job['status'] ) {
			$order->update_meta_data( self::META_SEEN, $job['status'] );
			$order->add_order_note( 'Rentman job #' . self::job_number( $order ) . ' is now: ' . $job['status'] . '.' );
			$order->save();
		}

		switch ( $job['stage'] ) {
			case 'cancelled':
				$this->cancelled( $order, 'The job was set to ' . $job['status'] . ' in Rentman.' );
				break;

			case 'confirmed':
			case 'later':
				if ( 'confirmed' === $state ) {
					$this->maybe_changed( $order, $job );
				} elseif ( 'later' === $job['stage'] && '' === $state ) {
					$order->update_meta_data( self::META_STATE, 'skipped' );
					$order->save();
					$this->email( $order, 'CHECK: Rentman job went past Confirmed - nothing charged', array( 'The Rentman job was set to "' . $job['status'] . '" without being Confirmed first, so the website has not charged or confirmed anything.', 'Please finish this booking by hand on the order.' ) );
				} elseif ( '' === $state || 'zero' === $state ) {
					$this->confirmed( $order, $job );
				}
				break;
		}
		return true;
	}

	/**
	 * Reads what the website needs from a Rentman job.
	 *
	 * @return array|WP_Error stage (waiting|confirmed|later|cancelled), status (name), total_ex, lines, extras, hash.
	 */
	public function read_job( int $project_id ) {
		$subs = $this->api->get( '/projects/' . $project_id . '/subprojects?fields=id,status,project_total_price' );
		if ( is_wp_error( $subs ) ) {
			return $subs;
		}
		$names = $this->status_names();
		if ( is_wp_error( $names ) ) {
			return $names;
		}

		$stages = array();
		$shown  = array();
		foreach ( (array) ( $subs['data'] ?? array() ) as $sub ) {
			$name     = $names[ SES_RC_API::ref_id( $sub['status'] ?? null ) ] ?? '';
			$stages[] = self::stage_of( $name );
			$shown[]  = $name;
		}
		$live  = array_values( array_filter( $stages, static fn( $s ) => 'cancelled' !== $s ) );
		$stage = 'waiting';
		if ( $stages && ! $live ) {
			$stage = 'cancelled';
		} elseif ( $live && ! array_diff( $live, array( 'confirmed', 'later' ) ) ) {
			$stage = in_array( 'confirmed', $live, true ) ? 'confirmed' : 'later';
		}

		$fields  = 'project_total_price,project_crew_price,project_transport_price,project_other_price,project_services_price,project_insurance_price';
		$project = $this->api->get_one( '/projects/' . $project_id . '?fields=' . $fields );
		if ( is_wp_error( $project ) ) {
			return $project;
		}

		$rows = $this->api->get_all( 'projects/' . $project_id . '/projectequipment', array( 'id', 'name', 'equipment', 'parent', 'quantity_total', 'unit_price', 'discount', 'factor', 'is_option', 'order' ) );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$lines = array();
		foreach ( $rows as $row ) {
			if ( ! empty( $row['parent'] ) || ! empty( $row['is_option'] ) ) {
				continue; // Parts inside a kit, and optional extras the client hasn't taken.
			}
			$qty      = (int) ( $row['quantity_total'] ?? 0 );
			$discount = (float) ( $row['discount'] ?? 0 );
			$discount = $discount > 1 ? $discount / 100 : $discount; // Rentman gives a fraction; be safe with percents.
			$factor   = (float) str_replace( ',', '.', (string) ( $row['factor'] ?? '1' ) );
			if ( $qty <= 0 ) {
				continue;
			}
			$lines[] = array(
				'equipment' => SES_RC_API::ref_id( $row['equipment'] ?? null ),
				'name'      => trim( (string) ( $row['name'] ?? '' ) ),
				'qty'       => $qty,
				'ex'        => round( (float) ( $row['unit_price'] ?? 0 ) * $qty * ( $factor > 0 ? $factor : 1 ) * ( 1 - $discount ), 2 ),
			);
		}

		$extras = array_filter(
			array(
				'Crew'                => (float) ( $project['project_crew_price'] ?? 0 ),
				'Transport/delivery'  => (float) ( $project['project_transport_price'] ?? 0 ),
				'Other costs'         => (float) ( $project['project_other_price'] ?? 0 ) + (float) ( $project['project_services_price'] ?? 0 ),
				'Insurance'           => (float) ( $project['project_insurance_price'] ?? 0 ),
			),
			static fn( $v ) => abs( $v ) >= 0.005
		);

		$total_ex = round( (float) ( $project['project_total_price'] ?? 0 ), 2 );

		return array(
			'stage'    => $stage,
			'status'   => implode( ', ', array_unique( array_filter( $shown ) ) ) ?: 'unknown',
			'total_ex' => $total_ex,
			'lines'    => $lines,
			'extras'   => $extras,
			'hash'     => md5( wp_json_encode( array( $lines, $extras, $total_ex ) ) ),
		);
	}

	/** Status names from Rentman, kept for a day. @return array|WP_Error id => name */
	private function status_names() {
		$cached = get_option( self::STATUSES_OPTION );
		if ( is_array( $cached ) && ( $cached['at'] ?? 0 ) > time() - DAY_IN_SECONDS && ! empty( $cached['names'] ) ) {
			return $cached['names'];
		}
		$list = $this->api->get_all( 'statuses', array( 'id', 'name' ) );
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		$names = array();
		foreach ( $list as $row ) {
			$names[ (int) $row['id'] ] = trim( (string) ( $row['name'] ?? '' ) );
		}
		update_option( self::STATUSES_OPTION, array( 'at' => time(), 'names' => $names ), false );
		return $names;
	}

	/** Which of the website's stages a Rentman status name belongs to, from the settings. */
	public static function stage_of( string $name ): string {
		$name = strtolower( trim( $name ) );
		foreach ( array( 'confirmed' => 'confirm_statuses', 'later' => 'later_statuses', 'cancelled' => 'cancel_statuses' ) as $stage => $key ) {
			$list = array_map( static fn( $n ) => strtolower( trim( $n ) ), explode( ',', (string) SES_RC_Settings::get( $key ) ) );
			foreach ( self::SAME_STATUS as $shown => $sent ) {
				if ( in_array( $shown, $list, true ) ) {
					$list = array_merge( $list, $sent );
				}
			}
			if ( '' !== $name && in_array( $name, $list, true ) ) {
				return $stage;
			}
		}
		return 'waiting';
	}

	/* ---------- What happens ---------- */

	private function confirmed( WC_Order $order, array $job ): void {
		if ( $job['total_ex'] <= 0 ) {
			if ( 'zero' !== $order->get_meta( self::META_STATE ) ) {
				$order->update_meta_data( self::META_STATE, 'zero' );
				$order->save();
				$this->email( $order, 'CHECK: Rentman job confirmed with a $0 total', array( 'The job is Confirmed in Rentman but its total is $0, so the website has not charged or confirmed anything.', 'Add the prices in Rentman and the website will pick it up on the next check.' ) );
			}
			return;
		}

		$old = (float) $order->get_total();
		$this->match_lines( $order, $job );
		$order->update_meta_data( self::META_STATE, 'confirmed' );
		$order->update_meta_data( self::META_HASH, $job['hash'] );
		$order->update_meta_data( self::META_TOTAL, (string) $order->get_total() );
		$order->add_order_note( sprintf( 'Confirmed in Rentman. Order now matches the job: %s (was %s).', wc_price( $order->get_total() ), wc_price( $old ) ) );
		$order->save();

		if ( SES_RC_Guest::is_guest_order( $order ) && ( $order->is_paid() || $order->get_date_paid() ) ) {
			// Already paid (e.g. confirmed by hand on the website first): never "confirm" again, only report a change.
			if ( abs( (float) $order->get_total() - $old ) >= 0.01 ) {
				do_action( 'ses_rc_rentman_changed', $order, $old, (float) $order->get_total() );
			}
			return;
		}

		if ( ! SES_RC_Guest::is_guest_order( $order ) ) {
			$order->update_status( 'processing', 'Confirmed in Rentman.' );
			$this->email( $order, 'Booking confirmed from Rentman', array( 'The Rentman job is Confirmed. The website order now matches it and is marked Processing.' ) );
		}

		do_action( 'ses_rc_rentman_confirmed', $order, (float) $order->get_total(), (int) $order->get_meta( self::META_PROJECT ) );
	}

	private function maybe_changed( WC_Order $order, array $job ): void {
		if ( $job['hash'] === (string) $order->get_meta( self::META_HASH ) ) {
			return;
		}
		$old_total = (float) $order->get_meta( self::META_TOTAL );
		$old_lines = $this->line_summary( $order );
		$this->match_lines( $order, $job );
		$new_total = (float) $order->get_total();
		$diff      = round( $new_total - $old_total, 2 );

		$order->update_meta_data( self::META_HASH, $job['hash'] );
		$order->update_meta_data( self::META_TOTAL, (string) $new_total );
		$order->add_order_note( sprintf( 'Changed in Rentman after confirming. Total %s → %s (%s%s).', wc_price( $old_total ), wc_price( $new_total ), $diff >= 0 ? '+' : '-', wc_price( abs( $diff ) ) ) );
		$order->save();

		$what = array(
			sprintf( 'The Rentman job was changed after it was confirmed. New total: $%s (was $%s, difference %s$%s inc GST).', number_format( $new_total, 2 ), number_format( $old_total, 2 ), $diff >= 0 ? '+' : '-', number_format( abs( $diff ), 2 ) ),
			'',
			'Before:',
			$old_lines,
			'',
			'Now:',
			$this->line_summary( $order ),
		);
		if ( SES_RC_Guest::is_guest_order( $order ) && abs( $diff ) >= 0.01 ) {
			$what[] = '';
			$what[] = 'Nothing has been charged or refunded. Open the order to ' . ( $diff > 0 ? 'send the customer a pay link for the extra.' : 'refund the difference.' );
		}
		$this->email( $order, 'Booking changed in Rentman', $what );

		do_action( 'ses_rc_rentman_changed', $order, $old_total, $new_total );
	}

	private function cancelled( WC_Order $order, string $why ): void {
		if ( 'cancelled' === $order->get_meta( self::META_STATE ) ) {
			return;
		}
		$was = (string) $order->get_meta( self::META_STATE );
		$order->update_meta_data( self::META_STATE, 'cancelled' );
		$order->add_order_note( $why );
		$order->save();

		if ( ! SES_RC_Guest::is_guest_order( $order ) ) {
			$order->update_status( 'cancelled', $why );
			$this->email( $order, 'Booking cancelled from Rentman', array( $why, 'confirmed' === $was ? 'It had already been confirmed: check whether anything needs refunding. The website never refunds by itself.' : 'It had not been confirmed yet.' ) );
		} // Guest orders: SES_RC_Guest does the card, the status and the emails.

		do_action( 'ses_rc_rentman_cancelled', $order, $why );
	}

	/**
	 * Rewrites the order's lines to match the job: equipment, then crew/transport/other as fees,
	 * then an adjustment so the order total is exactly the job total (+ GST when that setting is on).
	 */
	public function match_lines( WC_Order $order, array $job ): void {
		foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $item_id => $item ) {
			$order->remove_item( $item_id );
		}
		$gst = static fn( float $ex ): float => round( SES_RC_Settings::add_gst() ? $ex * 1.1 : $ex, 2 );
		$sum = 0.0;

		foreach ( $job['lines'] as $line ) {
			$amount  = $gst( $line['ex'] );
			$product = $line['equipment'] ? self::product_for( $line['equipment'] ) : null;
			$item    = new WC_Order_Item_Product();
			if ( $product ) {
				$item->set_product( $product );
			}
			$item->set_name( $product ? $product->get_name() : $line['name'] );
			$item->set_quantity( $line['qty'] );
			$item->set_subtotal( $amount );
			$item->set_total( $amount );
			$order->add_item( $item );
			$sum += $amount;
		}
		foreach ( $job['extras'] as $label => $ex ) {
			$sum += $this->add_fee( $order, $label, $gst( $ex ) );
		}

		$target = $gst( $job['total_ex'] );
		$adjust = round( $target - $sum, 2 );
		if ( abs( $adjust ) >= 0.01 ) {
			$this->add_fee( $order, $adjust < 0 ? 'Discount' : 'Adjustment (to match Rentman)', $adjust );
		}
		$order->calculate_totals( false );
	}

	private function add_fee( WC_Order $order, string $name, float $amount ): float {
		$fee = new WC_Order_Item_Fee();
		$fee->set_name( $name );
		$fee->set_tax_status( 'none' );
		$fee->set_amount( (string) $amount );
		$fee->set_total( (string) $amount );
		$order->add_item( $fee );
		return $amount;
	}

	private static function product_for( int $rentman_id ): ?WC_Product {
		$ids = wc_get_products(
			array(
				'limit'      => 1,
				'status'     => array( 'publish', 'private', 'draft' ),
				'return'     => 'ids',
				'meta_key'   => SES_RC_Sync::META_ID, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => (string) $rentman_id, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		return $ids ? wc_get_product( (int) $ids[0] ) : null;
	}

	private function line_summary( WC_Order $order ): string {
		$out = array();
		foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $item ) {
			$qty   = $item instanceof WC_Order_Item_Product ? $item->get_quantity() . ' x ' : '';
			$out[] = sprintf( '  %s%s  $%s', $qty, $item->get_name(), number_format( (float) $item->get_total(), 2 ) );
		}
		return implode( "\n", $out );
	}

	private function email( WC_Order $order, string $subject, array $lines ): void {
		$body = array_merge(
			$lines,
			array(
				'',
				'Order #' . $order->get_order_number() . ': ' . $order->get_formatted_billing_full_name() . ' ' . $order->get_billing_company(),
				'Rentman job: #' . self::job_number( $order ),
				'Open the booking: ' . SES_RC_Staff::url( $order ),
			)
		);
		$headers = array();
		if ( is_email( $order->get_billing_email() ) ) {
			$headers[] = 'Reply-To: ' . $order->get_formatted_billing_full_name() . ' <' . $order->get_billing_email() . '>';
		}
		wp_mail( SES_RC_Settings::notify_email(), '[Website] ' . $subject . ' #' . $order->get_order_number(), implode( "\n", $body ), $headers );
	}
}
