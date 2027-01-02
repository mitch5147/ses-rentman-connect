<?php
/**
 * Hire requests: a submitted WooCommerce order becomes a Rentman project request.
 *
 * TEST MODE (default): nothing is sent to Rentman. The exact request is saved on the
 * order (WooCommerce > Orders > the order > "Rentman request" box) for checking.
 *
 * LIVE MODE (switched on in WooCommerce > Rentman Connect): POST /projectrequests,
 * then one equipment line per item. Sent in the background with up to 3 retries.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Requests {

	const HOOK         = 'ses_rc_send_request';
	const MAX_ATTEMPTS = 3;

	const META_PAYLOAD    = '_ses_rentman_payload';
	const META_REQUEST_ID = '_ses_rentman_request_id';
	const META_STATE      = '_ses_rentman_state'; // test | sent | failed | partial.

	private SES_RC_API $api;

	public function __construct( SES_RC_API $api ) {
		$this->api = $api;
	}

	public function register(): void {
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_classic_checkout' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_order' ), 20 );
		add_action( self::HOOK, array( $this, 'send' ), 10, 2 );
		add_action( 'add_meta_boxes', array( $this, 'meta_box' ) );
	}

	public function on_classic_checkout( $order_id, $posted = array(), $order = null ): void {
		$this->on_order( $order instanceof WC_Order ? $order : wc_get_order( $order_id ) );
	}

	public function on_order( $order ): void {
		if ( ! $order instanceof WC_Order || $order->get_meta( '_ses_rc_queued' ) ) {
			return;
		}
		if ( SES_RC_Guest::awaits_card( $order ) ) {
			return; // Sent once the card is held, so a declined card never becomes a request.
		}
		$order->update_meta_data( '_ses_rc_queued', '1' );
		$order->save();

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array( 'order_id' => $order->get_id(), 'attempt' => 1 ), SES_RC_Sync::GROUP );
		} else {
			$this->send( $order->get_id(), 1 );
		}
	}

	/**
	 * Build the Rentman project request for an order.
	 *
	 * @return array{request:array,lines:array}
	 */
	public function build_payload( WC_Order $order ): array {
		$hire  = SES_RC_Shop::hire_details( $order );
		$start = $hire['start'] ?? new DateTimeImmutable( 'today', wp_timezone() );
		$end   = $hire['end'] ?? $start;
		$start = $start->setTime( 0, 0, 0 );   // Whole days, like the old AppSys export: 12:00am to 11:59:59pm.
		$end   = $end->setTime( 23, 59, 59 );

		$first   = $order->get_billing_first_name();
		$last    = $order->get_billing_last_name();
		$company = $order->get_billing_company();
		$who     = '' !== $company ? $company : trim( $first . ' ' . $last );

		$lines  = array();
		$total  = 0.0; // Ex GST: Rentman's "Proposed price" on the request.
		$days   = (int) $start->diff( $end )->days + 1;
		$remark = array_merge( array( 'Website hire request #' . $order->get_order_number() ), SES_RC_Delivery::remark( $order ) );

		foreach ( $order->get_items() as $item ) {
			/** @var WC_Order_Item_Product $item */
			$product    = $item->get_product();
			$rentman_id = $product ? (int) $product->get_meta( SES_RC_Sync::META_ID ) : 0;
			$on_request = $product && 'request' === SES_RC_Shop::mode( $product );
			$qty        = (int) $item->get_quantity();
			// Website prices include GST when that setting is on; Rentman gets the ex GST rate.
			$unit       = $product ? SES_RC_Settings::rentman_price( $product->get_regular_price() ) : 0.0;

			$remark[] = sprintf(
				'%d x %s%s%s',
				$qty,
				$item->get_name(),
				$rentman_id ? ' (Rentman #' . $rentman_id . ')' : ' (not linked to Rentman)',
				$on_request ? ' - PRICE ON REQUEST / may need training' : ''
			);

			// Rentman shows quantity_total on a request line, and prices a line as unit price x quantity x factor.
			// Without quantity_total the line showed 0, and without a factor it added nothing to the price (test 800).
			$factor = ( $product && ! $on_request ) ? SES_RC_Guest::factor( $product, $days ) : 1.0;
			if ( $on_request ) {
				$unit = 0.0;
			}
			$line = array(
				'name'           => $item->get_name(),
				'quantity'       => $qty,
				'quantity_total' => $qty,
				'unit_price'     => $unit,
				'factor'         => (string) $factor,
			);
			if ( $on_request ) {
				$line['external_remark'] = 'Price on request / may need training';
			}
			$total += $unit * $qty * $factor;
			if ( $rentman_id ) {
				$line['linked_equipment'] = '/equipment/' . $rentman_id;
			}
			$lines[] = $line;
		}

		$abn = $order->get_customer_id() ? (string) get_user_meta( $order->get_customer_id(), SES_RC_Accounts::META_ABN, true ) : '';
		if ( SES_RC_Guest::is_guest_order( $order ) ) {
			$abn      = SES_RC_Guest::abn( $order );
		}
		if ( SES_RC_Guest::pays_by_card( $order ) || SES_RC_Guest::pays_by_bank( $order ) ) {
			$remark[] = SES_RC_Guest::summary( $order );
		}
		if ( '' !== $abn ) {
			$remark[] = 'ABN: ' . $abn;
		}
		if ( '' !== $order->get_customer_note() ) {
			$remark[] = 'Customer notes: ' . $order->get_customer_note();
		}
		if ( '' !== SES_RC_Places::map_link( $order ) ) {
			$remark[] = 'Map pin: ' . SES_RC_Places::map_link( $order );
		}
		$remark[] = 'Website booking: ' . SES_RC_Staff::url( $order );

		$request = array(
			'name'                      => sprintf( '%s Webshop Project (web #%s)', $who, $order->get_order_number() ),
			'contact_name'              => $who,
			'contact_person_first_name' => $first,
			'contact_person_lastname'   => $last,
			'contact_person_email'      => $order->get_billing_email(),
			'contact_phone'             => $order->get_billing_phone(),
			'location_name'             => '' !== $hire['name'] ? $hire['name'] : $hire['address'],
			'usageperiod_start'         => $start->format( DATE_ATOM ),
			'usageperiod_end'           => $end->format( DATE_ATOM ),
			'planperiod_start'          => $start->format( DATE_ATOM ),
			'planperiod_end'            => $end->format( DATE_ATOM ),
			'language'                  => 'en',
			'remark'                    => implode( "\n", $remark ),
			'linked_contact'            => null,
			'external_reference'        => (int) $order->get_id(),
			'price'                     => round( $total, 2 ),
		) + SES_RC_Places::rentman_address( $order, $hire['address'] );

		return array(
			'request' => $request,
			'lines'   => $lines,
		);
	}

	public function send( $order_id, $attempt = 1 ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order || $order->get_meta( self::META_REQUEST_ID ) ) {
			return; // Already sent: never create duplicates.
		}

		$payload = $this->build_payload( $order );
		$order->update_meta_data( self::META_PAYLOAD, wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );

		if ( ! SES_RC_Settings::live() ) {
			$order->update_meta_data( self::META_STATE, 'test' );
			$order->add_order_note( 'Hire request received. TEST MODE: not sent to Rentman. The request that would be sent is in the "Rentman request" box.' );
			$this->put_on_hold( $order );
			$order->save();
			$this->email( $order, 'Test hire request saved (not sent to Rentman)' );
			return;
		}

		$created = $this->api->post( '/projectrequests', $payload['request'] );

		if ( is_wp_error( $created ) ) {
			$order->add_order_note( sprintf( 'Rentman request failed (attempt %d of %d): %s', $attempt, self::MAX_ATTEMPTS, $created->get_error_message() ) );
			if ( $attempt < self::MAX_ATTEMPTS && function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + 15 * MINUTE_IN_SECONDS * $attempt, self::HOOK, array( 'order_id' => $order->get_id(), 'attempt' => $attempt + 1 ), SES_RC_Sync::GROUP );
			} else {
				$order->update_meta_data( self::META_STATE, 'failed' );
				$this->email( $order, 'ACTION NEEDED: hire request could not be sent to Rentman' );
			}
			$this->put_on_hold( $order );
			$order->save();
			return;
		}

		$request_id = (int) ( $created['data']['id'] ?? 0 );
		$order->update_meta_data( self::META_REQUEST_ID, (string) $request_id );

		$failed_lines = array();
		foreach ( $payload['lines'] as $line ) {
			usleep( 200000 );
			$result = $this->api->post( '/projectrequests/' . $request_id . '/projectrequestequipment', $line );
			if ( is_wp_error( $result ) ) {
				$failed_lines[] = $line['name'] . ': ' . $result->get_error_message();
			}
		}

		// Read the lines back, so a line Rentman accepted but didn't keep is noticed.
		$saved = $this->api->get_one( '/projectrequests/' . $request_id );
		$back  = $this->api->get( '/projectrequests/' . $request_id . '/projectrequestequipment' );
		if ( ! is_wp_error( $back ) ) {
			$got = array();
			foreach ( (array) ( $back['data'] ?? array() ) as $row ) {
				$got[] = sprintf( '%s x %s', $row['quantity_total'] ?? ( $row['quantity'] ?? '?' ), $row['name'] ?? '?' );
			}
			$price = ( ! is_wp_error( $saved ) && isset( $saved['price'] ) ) ? ' Proposed price in Rentman: $' . number_format( (float) $saved['price'], 2 ) . ' ex GST.' : '';
			$order->add_order_note( 'Rentman has ' . count( $got ) . ' of ' . count( $payload['lines'] ) . ' equipment lines: ' . implode( '; ', $got ) . '.' . $price );
			if ( count( $got ) < count( $payload['lines'] ) && ! $failed_lines ) {
				$failed_lines[] = sprintf( 'Rentman kept %d of %d lines', count( $got ), count( $payload['lines'] ) );
			}
		}

		if ( $failed_lines ) {
			$order->update_meta_data( self::META_STATE, 'partial' );
			$order->add_order_note( 'Sent to Rentman as project request #' . $request_id . ', but some equipment lines failed (all items are listed in the request remark): ' . implode( '; ', $failed_lines ) );
		} else {
			$order->update_meta_data( self::META_STATE, 'sent' );
			$order->add_order_note( 'Sent to Rentman as project request #' . $request_id . '.' );
		}
		$this->put_on_hold( $order );
		$order->save();
		$this->email( $order, 'New website hire request' . ( $failed_lines ? ' (check equipment lines)' : '' ) );
	}

	/** A card payment decides the status of its own order; the rest wait on hold. */
	private function put_on_hold( WC_Order $order ): void {
		if ( SES_RC_Guest::pays_by_bank( $order ) && $order->has_status( 'processing' ) ) {
			return; // Confirmed before the request went out.
		}
		if ( ! SES_RC_Guest::payment_sets_status( $order ) && ! $order->has_status( array( 'cancelled', 'refunded', 'completed' ) ) ) {
			$order->update_status( 'on-hold' );
		}
	}

	private function email( WC_Order $order, string $subject ): void {
		$lines = array( SES_RC_Guest::is_guest_order( $order ) ? 'Guest booking, no account.' : 'This customer has an account.' );
		$auto  = SES_RC_Watch::enabled() && SES_RC_Settings::live();
		if ( SES_RC_Guest::pays_by_bank( $order ) ) {
			$lines[] = 'They chose bank transfer, so no card is held.';
			$lines[] = 'NEXT STEP: open this request in Rentman and make it a project. Check the gear is free and the price is right, then set the status to Confirmed. Then make the invoice in Rentman and email it, with our bank details on it. If you can\'t do the job, set it to Cancelled.';
		} elseif ( SES_RC_Guest::pays_by_card( $order ) ) {
			$lines[] = $auto
				? 'NEXT STEP: open this request in Rentman and make it a project. Check the gear is free and the price is right, then set the status to Confirmed. The website then charges the Rentman total to the card, or emails a pay link if it\'s more than the amount held. If you can\'t do the job, set it to Cancelled.'
				: 'NEXT STEP: check availability and price in Rentman, then open the booking and press Confirm or Decline. If the price changed, edit it on the order first.';
		}
		if ( 'delivery' === SES_RC_Delivery::how( $order ) ) {
			$price = SES_RC_Delivery::price( $order );
			$add   = $auto ? 'under Transport in the Rentman project before you set it to Confirmed.' : 'to the booking before you confirm.';
			if ( $price > 0 ) {
				$lines[0] .= ' They want delivery, and ' . html_entity_decode( wp_strip_all_tags( wc_price( $price ) ), ENT_QUOTES, 'UTF-8' ) . ' for it is in the total.' . ( $auto ? ' Add it ' . $add : '' );
			} else {
				// A card booking gets a pay link when delivery makes it dearer. A bank transfer has nothing to stop it.
				$lines[0] .= ' They want delivery. ' . ( SES_RC_Guest::pays_by_card( $order ) ? 'Add the price ' . $add : 'Tell them the price and get their OK, then add it ' . $add );
			}
		}
		SES_RC_Email::team( $subject, $lines, $order );
	}

	/** Team emails about an order: pressing Reply writes to the customer, not back to our own inbox. */
	public static function reply_to_customer( WC_Order $order ): array {
		$email = sanitize_email( $order->get_billing_email() );
		return is_email( $email ) ? array( 'Reply-To: ' . $email ) : array();
	}

	/* ---------- Order screen box ---------- */

	public function meta_box(): void {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box( 'ses-rc-request', 'Rentman request', array( $this, 'render_box' ), $screen, 'side' );
		}
	}

	public function render_box( $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID ?? 0 );
		if ( ! $order ) {
			return;
		}
		$state = (string) $order->get_meta( self::META_STATE );
		$id    = (string) $order->get_meta( self::META_REQUEST_ID );
		$labels = array(
			'test'    => 'Test mode: not sent',
			'sent'    => 'Sent to Rentman',
			'partial' => 'Sent, some lines failed',
			'failed'  => 'Failed: not in Rentman',
		);
		echo '<p><strong>' . esc_html( $labels[ $state ] ?? 'Not processed yet' ) . '</strong>';
		if ( '' !== $id ) {
			echo '<br>Rentman project request #' . esc_html( $id );
		}
		echo '</p>';
		$payload = (string) $order->get_meta( self::META_PAYLOAD );
		if ( '' !== $payload ) {
			echo '<details><summary>Request data</summary><pre style="white-space:pre-wrap;font-size:11px;max-height:300px;overflow:auto;">' . esc_html( $payload ) . '</pre></details>';
		}
	}
}
