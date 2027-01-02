<?php
/**
 * The shop pages people browse before they book: how hiring works under each item's button, tidy Google
 * descriptions, and how long LiteSpeed Cache may keep a page.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Shop_Pages {

	const FORM_BLOCK = 'themeisle-blocks/form';

	/** What a visitor sees of an item. Each sync saves every item, but only a change to one of these clears the stored pages. */
	const SEEN = array( 'name', 'slug', 'status', 'description', 'short_description', 'regular_price', 'sale_price', 'price', 'image_id', 'gallery_image_ids', 'catalog_visibility', 'stock_status', 'menu_order', 'category_ids' );

	public function register(): void {
		add_action( 'woocommerce_single_product_summary', array( $this, 'how_hiring_works' ), 35 ); // Under the button, above the SKU.
		add_filter( 'rank_math/frontend/description', array( $this, 'space_lines' ), 99 ); // After Rank Math's own shop step.

		// No payment buttons on item pages, so they don't need Stripe's script.
		add_filter( 'wc_stripe_load_scripts_on_product_page_when_prbs_disabled', '__return_false' );

		add_action( 'template_redirect', array( $this, 'keep_for_a_week' ), 20 );
		add_filter( 'render_block_' . self::FORM_BLOCK, array( $this, 'keep_form_page_short' ) );
		add_action( 'woocommerce_product_object_updated_props', array( $this, 'item_changed' ), 10, 2 );
		add_action( 'updated_post_meta', array( $this, 'pricing_changed' ), 10, 3 );
		add_action( 'added_post_meta', array( $this, 'pricing_changed' ), 10, 3 );
	}

	/* ---------- How hiring works ---------- */

	public function how_hiring_works(): void {
		global $product;
		if ( ! $product instanceof WC_Product || ! $product->is_purchasable() ) {
			return;
		}
		if ( 'request' === SES_RC_Shop::mode( $product ) ) {
			$steps = array(
				'Add it to your cart, then pick your dates at checkout.',
				'There\'s nothing to pay yet. We confirm the price, then email you a link to pay.',
			);
		} else {
			$steps = array(
				'Add it to your cart, then pick your dates at checkout.',
				SES_RC_Guest::stripe_ready()
					? 'We check your gear is free before we charge your card.'
					: 'We check your gear is free, then confirm your booking.',
			);
		}
		$steps[] = 'Pick it up from Marrickville, or ask for delivery at checkout.';

		echo '<div class="ses-how" style="border:1px solid #d9d9e2;border-radius:4px;padding:16px 20px;margin:0 0 24px;font-size:16px;line-height:1.5">'
			. '<strong>How hiring works</strong><ol style="margin:8px 0 12px;padding-left:20px">';
		foreach ( $steps as $step ) {
			echo '<li>' . esc_html( $step ) . '</li>';
		}
		$answers = get_page_by_path( 'hire-questions' );
		echo '</ol>';
		if ( $answers && 'publish' === $answers->post_status ) {
			echo '<a href="' . esc_url( get_permalink( $answers ) ) . '">Prices, delivery and cancelling: your questions answered</a><br>';
		}
		echo 'Not sure it suits your event? Call <a href="tel:+61285932889">(02)&nbsp;8593&nbsp;2889</a>.</div>';
	}

	/** Two lines of an item's short description run together in Google's text: "200 people.Model: ZLX". */
	public function space_lines( $text ) {
		return is_string( $text ) ? preg_replace( '#(</p>|<br\s*/?>)(?=\S)#i', '$1 ', $text ) : $text;
	}

	/* ---------- Stored pages ---------- */

	/** Building a page takes seconds and our pages rarely change, so a page is kept for a week. Saving a page clears it anyway. */
	public function keep_for_a_week(): void {
		if ( is_page() || is_front_page() || is_shop() || is_product() || is_product_taxonomy() ) {
			do_action( 'litespeed_control_set_ttl', WEEK_IN_SECONDS, 'SES page' );
		}
	}

	/** The contact form carries a security code that runs out after 12 to 24 hours. */
	public function keep_form_page_short( $html ) {
		do_action( 'litespeed_control_set_ttl', 8 * HOUR_IN_SECONDS, 'SES form' );
		return $html;
	}

	/** LiteSpeed misses a price change from Rentman, because WooCommerce saves it without WordPress's own save event. */
	public function item_changed( $product, $props ): void {
		if ( array_intersect( self::SEEN, (array) $props ) ) {
			self::clear();
		}
	}

	public function pricing_changed( $meta_id, $post_id, $key ): void {
		if ( in_array( $key, array( SES_RC_Sync::META_MODE_OVERRIDE, SES_RC_Sync::META_MODE_RENTMAN ), true ) ) {
			self::clear();
		}
	}

	/** Everything, because an item also shows as a card on other items' and shop pages. Once per request. */
	private static function clear(): void {
		static $done = false;
		if ( ! $done ) {
			$done = true;
			do_action( 'litespeed_purge_all', 'SES item changed' );
		}
	}
}
