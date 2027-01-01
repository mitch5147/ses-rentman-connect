<?php
/**
 * The hire terms tick box at checkout. The page is WooCommerce's own "Terms and conditions" page setting:
 * no page, or a page that isn't published, means no box. The server checks the tick, so wallets can't skip it.
 */

defined( 'ABSPATH' ) || exit;

class SES_RC_Terms {

	const FIELD = 'ses/terms';
	const META  = '_ses_terms'; // What was agreed to: when, which page, and when that page was last changed.
	const LABEL = 'I agree to the hire terms, including the cancellation fees and late return charges.';

	public function register(): void {
		add_action( 'woocommerce_init', array( $this, 'add_field' ), 30 ); // Last, so it sits under the other boxes.
		add_action( 'template_redirect', array( $this, 'untick' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'remember' ), 5 );
		add_filter( 'render_block_data', array( $this, 'policy_line' ) );
	}

	/** The published terms page, or null. */
	public static function page(): ?WP_Post {
		$id   = (int) get_option( 'woocommerce_terms_page_id' );
		$page = $id > 0 ? get_post( $id ) : null;
		return $page && 'publish' === $page->post_status ? $page : null;
	}

	public function add_field(): void {
		// Pay links are for bookings that are already made.
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) || ! self::page() || SES_RC_Guest::is_pay_page() ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'            => self::FIELD,
				'label'         => self::LABEL,
				'location'      => 'order',
				'type'          => 'checkbox',
				'required'      => true,
				'error_message' => 'Please tick the box to agree to the hire terms before you book.',
			)
		);
	}

	/** Everyone ticks it themselves, every time: WooCommerce would bring back the last tick. */
	public function untick(): void {
		if ( is_checkout() && ! is_wc_endpoint_url() && WC()->customer && '' !== (string) WC()->customer->get_meta( '_wc_other/' . self::FIELD ) ) {
			WC()->customer->delete_meta_data( '_wc_other/' . self::FIELD );
			WC()->customer->save();
		}
	}

	public function remember( $order ): void {
		$page = self::page();
		if ( ! $page || '1' !== (string) $order->get_meta( '_wc_other/' . self::FIELD ) ) {
			return;
		}
		$order->update_meta_data(
			self::META,
			array(
				'at'      => time(),
				'page'    => $page->ID,
				'changed' => $page->post_modified_gmt,
				'version' => self::version( $page ),
			)
		);
		$order->save();
	}

	/** The version the page gives itself, such as "Test version 1, 2 January 2027". */
	private static function version( WP_Post $page ): string {
		return preg_match( '/(?:test\s+)?version\s+\d[^\n.]{0,60}/i', wp_strip_all_tags( str_replace( '<', "\n<", $page->post_content ) ), $found ) ? trim( html_entity_decode( $found[0] ) ) : '';
	}

	/** "Agreed to the hire terms on ..." or ''. */
	public static function agreed( $order ): string {
		$agreed = $order->get_meta( self::META );
		if ( ! is_array( $agreed ) || empty( $agreed['at'] ) ) {
			return '';
		}
		return 'Agreed to the hire terms ' . wp_date( 'j M Y, g:ia', (int) $agreed['at'] ) . ' (' . ( '' !== (string) ( $agreed['version'] ?? '' ) ? $agreed['version'] : 'terms last changed ' . get_date_from_gmt( (string) $agreed['changed'], 'j M Y' ) ) . ')';
	}

	/** The tick box covers the terms, so WooCommerce's "By proceeding you agree" line only needs the privacy policy. */
	public function policy_line( $block ) {
		$name = $block['blockName'] ?? '';
		if ( ! self::page() || ! in_array( $name, array( 'woocommerce/checkout-actions-block', 'woocommerce/checkout-terms-block' ), true ) ) {
			return $block;
		}
		$privacy = get_privacy_policy_url();
		if ( '' === $privacy ) {
			$block['attrs']['showTerms'] = false;
			return $block;
		}
		$text = 'We look after your details as set out in our <a href="' . esc_url( $privacy ) . '" target="_blank">Privacy Policy</a>.';

		$block['attrs'][ 'woocommerce/checkout-terms-block' === $name ? 'text' : 'termsText' ] = $text;
		return $block;
	}
}
