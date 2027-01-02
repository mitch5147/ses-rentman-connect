<?php
/**
 * The numbers staff see in Rentman for a website booking: project number, project name and invoices.
 *
 * Only reads from Rentman, and only for showing. Rentman's API id is not the number on screen,
 * so the project number has to be looked up. Invoices need a token with "Finance documents (read)".
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Job_Info {

	const META  = '_ses_rc_job_info'; // array( at, ok, number, name, invoices => null (not allowed) | list, seen => when invoices were last read ).
	const HOOK  = 'ses_rc_job_info';
	const FRESH = 10 * MINUTE_IN_SECONDS;
	const BATCH = 20;

	private SES_RC_API $api;

	public function __construct( SES_RC_API $api ) {
		$this->api = $api;
	}

	public function register(): void {
		add_action( self::HOOK, array( $this, 'refresh_many' ) );
	}

	public static function get( WC_Order $order ): array {
		$info = $order->get_meta( self::META );
		return ( is_array( $info ) ? $info : array() ) + array( 'at' => 0, 'ok' => false, 'number' => '', 'name' => '', 'invoices' => array(), 'seen' => 0 );
	}

	/** The project number as Rentman shows it. Empty until it has been looked up. */
	public static function number( WC_Order $order ): string {
		return (string) self::get( $order )['number'];
	}

	/** Has a Rentman job, and hasn't been looked up lately. */
	public static function stale( WC_Order $order ): bool {
		return (int) $order->get_meta( SES_RC_Watch::META_PROJECT ) > 0 && self::get( $order )['at'] < time() - self::FRESH;
	}

	/** Looks the numbers up again. When Rentman can't be reached, the old ones stay. */
	public function refresh( WC_Order $order ): bool {
		$id   = (int) $order->get_meta( SES_RC_Watch::META_PROJECT );
		$info = self::get( $order );
		if ( ! $id || ! SES_RC_Token::get() ) {
			return false;
		}
		$info['at'] = time();
		$info['ok'] = false;

		$project = $this->api->get_one( '/projects/' . $id . '?fields=id,number,name', 6 );
		if ( ! is_wp_error( $project ) && $project ) {
			$info['number'] = sanitize_text_field( (string) ( $project['number'] ?? '' ) );
			$info['name']   = sanitize_text_field( (string) ( $project['name'] ?? '' ) );

			$found = $this->api->get( '/invoices?' . http_build_query( array( 'project' => '/projects/' . $id, 'fields' => 'id,number,date,finalized,is_paid,invoicetype,project' ) ), 6 );
			if ( ! is_wp_error( $found ) ) {
				$info['ok']       = true;
				$info['seen']     = time();
				$info['invoices'] = array();
				foreach ( (array) ( $found['data'] ?? array() ) as $row ) {
					if ( SES_RC_API::ref_id( $row['project'] ?? null ) !== $id ) {
						continue; // Never show another job's invoice.
					}
					$info['invoices'][] = array(
						'number' => sanitize_text_field( (string) ( $row['number'] ?? '' ) ),
						'final'  => ! empty( $row['finalized'] ),
						'paid'   => ! empty( $row['is_paid'] ),
						'credit' => 'C' === ( $row['invoicetype'] ?? '' ),
					);
				}
			} elseif ( in_array( $found->get_error_code(), array( 'ses_rc_http_401', 'ses_rc_http_403' ), true ) ) {
				$info['ok']       = true;
				$info['invoices'] = null;
			}
		}
		$order->update_meta_data( self::META, $info );
		$order->save_meta_data();
		return $info['ok'];
	}

	/**
	 * For the list: look up a few that have never been looked up now, and leave the rest to the background.
	 *
	 * @param WC_Order[] $orders
	 */
	public function for_list( array $orders ): void {
		$stale = array_filter( $orders, array( self::class, 'stale' ) );
		$now   = 3;
		foreach ( $stale as $key => $order ) {
			if ( $now > 0 && ! self::get( $order )['at'] ) {
				$now = $this->refresh( $order ) ? $now - 1 : 0; // Rentman is slow or down: don't hold the page up.
				unset( $stale[ $key ] );
			}
		}
		if ( $stale && function_exists( 'as_enqueue_async_action' ) ) {
			$ids = array_map( static fn( $o ) => $o->get_id(), array_slice( $stale, 0, self::BATCH ) );
			if ( ! as_has_scheduled_action( self::HOOK, null, SES_RC_Sync::GROUP ) ) {
				as_enqueue_async_action( self::HOOK, array( array_values( $ids ) ), SES_RC_Sync::GROUP );
			}
		}
	}

	public function refresh_many( $ids ): void {
		foreach ( (array) $ids as $id ) {
			$order = wc_get_order( (int) $id );
			if ( $order instanceof WC_Order && self::stale( $order ) && ! $this->refresh( $order ) ) {
				return; // Try again next time someone opens the list.
			}
			usleep( 300000 ); // Well under Rentman's limit.
		}
	}

	/** "2027-014 (paid)", or null when the token can't read invoices. Empty when there is none yet. */
	public static function invoices( WC_Order $order ): ?string {
		$list = self::get( $order )['invoices'];
		if ( null === $list ) {
			return null;
		}
		return implode(
			', ',
			array_map(
				static fn( $i ) => ( $i['credit'] ? 'Credit note ' : '' ) . ( '' !== $i['number'] ? $i['number'] . ' (' . ( ! $i['final'] ? 'draft' : ( $i['paid'] ? 'paid' : 'not paid' ) ) . ')' : 'draft, no number yet' ),
				(array) $list
			)
		);
	}
}
