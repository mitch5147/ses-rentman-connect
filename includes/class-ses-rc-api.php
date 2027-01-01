<?php
/**
 * Small client for the Rentman public API.
 *
 * - Token comes from SES_RC_Token (wp-config.php constant, or the encrypted settings value).
 * - Uses cursor paging (offset paging is being removed by Rentman).
 * - Stays well under Rentman's limits (10 requests/second, 50,000/day).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_API {

	const BASE_URL   = 'https://api.rentman.net';
	const PAGE_LIMIT = 1500; // Rentman's maximum page size.
	const MAX_PAGES  = 20;   // Safety stop: 30,000 records.

	/**
	 * Is a token configured? Never returns the token itself.
	 */
	public function has_token(): bool {
		return '' !== SES_RC_Token::get();
	}

	/**
	 * GET a Rentman path (e.g. "/equipment?limit=10") or a full next_page_url.
	 *
	 * @return array|WP_Error Decoded JSON body.
	 */
	public function get( string $path_or_url, int $timeout = 30 ) {
		return $this->request( 'GET', $path_or_url, null, $timeout );
	}

	/**
	 * POST JSON to a Rentman path.
	 *
	 * @return array|WP_Error Decoded JSON body.
	 */
	public function post( string $path, array $data ) {
		return $this->request( 'POST', $path, $data );
	}

	/**
	 * GET one record, e.g. get_one( '/equipment/12' ). Returns the record's data.
	 *
	 * @return array|WP_Error
	 */
	public function get_one( string $path, int $timeout = 30 ) {
		$body = $this->get( $path, $timeout );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		return is_array( $body['data'] ?? null ) ? $body['data'] : array();
	}

	/**
	 * @return array|WP_Error
	 */
	private function request( string $method, string $path_or_url, ?array $data = null, int $timeout = 30 ) {
		if ( ! $this->has_token() ) {
			return new WP_Error( 'ses_rc_no_token', 'No Rentman token found. Paste one on WooCommerce > Rentman Connect.' );
		}

		$url = str_starts_with( $path_or_url, 'http' ) ? $path_or_url : self::BASE_URL . $path_or_url;

		// Only ever send the token to Rentman.
		if ( 'api.rentman.net' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
			return new WP_Error( 'ses_rc_bad_host', 'Refused to call a non-Rentman address.' );
		}

		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array(
				'Authorization' => 'Bearer ' . SES_RC_Token::get(),
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $data ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $data );
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 ) {
			$message = is_array( $body ) && isset( $body['message'] ) ? (string) $body['message'] : 'No details returned.';
			if ( is_array( $body ) && isset( $body['errors'] ) ) {
				$message .= ' ' . wp_json_encode( $body['errors'] );
			}
			return new WP_Error( 'ses_rc_http_' . $code, sprintf( 'Rentman returned HTTP %d: %s', $code, $message ) );
		}

		if ( ! is_array( $body ) ) {
			return new WP_Error( 'ses_rc_bad_json', 'Rentman returned something that was not JSON.' );
		}

		return $body;
	}

	/**
	 * Fetch every record of a collection using cursor paging, sorted by id.
	 *
	 * @param string $collection e.g. "equipment".
	 * @param array  $fields     Fields to request (keeps responses small). Empty = all.
	 * @return array|WP_Error List of records.
	 */
	public function get_all( string $collection, array $fields = array() ) {
		$query = array(
			'limit' => self::PAGE_LIMIT,
			'sort'  => '+id',
		);
		if ( $fields ) {
			$query['fields'] = implode( ',', $fields );
		}

		$next    = '/' . $collection . '?' . http_build_query( $query );
		$records = array();
		$pages   = 0;

		while ( $next && $pages < self::MAX_PAGES ) {
			$body = $this->get( $next );
			if ( is_wp_error( $body ) ) {
				return $body;
			}

			$records = array_merge( $records, $body['data'] ?? array() );
			$next    = $body['next_page_url'] ?? null;
			++$pages;

			if ( $next ) {
				usleep( 200000 ); // 5 requests/second at most.
			}
		}

		return $records;
	}

	/**
	 * Turn a Rentman reference like "/equipment/12" into 12.
	 */
	public static function ref_id( $ref ): int {
		if ( is_int( $ref ) ) {
			return $ref;
		}
		if ( is_string( $ref ) && preg_match( '~/(\d+)$~', $ref, $m ) ) {
			return (int) $m[1];
		}
		return 0;
	}
}
