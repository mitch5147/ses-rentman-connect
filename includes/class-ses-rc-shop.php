<?php
/**
 * Shop behaviour: the cart sends a hire request instead of a purchase.
 *
 * - "Show price" items show the day rate; "Price on request" items hide it.
 * - No payment step: checkout becomes "Send hire request".
 * - Checkout asks for hire start date, end date and venue (block and classic checkout).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Shop {

	const FIELD_START = 'ses/hire-start';
	const FIELD_END   = 'ses/hire-end';
	const FIELD_VENUE = 'ses/venue';         // Venue name, optional.
	const FIELD_ADDRESS = 'ses/venue-address';

	public function register(): void {
		// Prices and buttons.
		add_filter( 'woocommerce_get_price_html', array( $this, 'price_html' ), 20, 2 );
		add_filter( 'woocommerce_product_single_add_to_cart_text', array( $this, 'button_text' ), 20, 2 );
		add_filter( 'woocommerce_product_add_to_cart_text', array( $this, 'button_text' ), 20, 2 );
		add_filter( 'woocommerce_cart_item_price', array( $this, 'cart_item_price' ), 20, 2 );
		add_filter( 'woocommerce_cart_item_subtotal', array( $this, 'cart_item_price' ), 20, 2 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'zero_request_items' ), 20 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'on_request_line' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'cart_script' ), 20 );
		add_filter( 'woocommerce_order_formatted_line_subtotal', array( $this, 'order_line_price' ), 20, 2 );
		add_filter( 'woocommerce_get_formatted_order_total', array( $this, 'order_total' ), 20, 2 );
		add_filter( 'woocommerce_get_order_item_totals', array( $this, 'order_gst' ), 20, 2 );
		add_filter( 'render_block_data', array( $this, 'hire_heading' ) );

		// Request wording.
		// Whether a card is needed (guests only) is decided in class-ses-rc-guest.php.
		add_filter( 'woocommerce_order_button_text', static fn() => 'Send hire request' );
		add_action( 'woocommerce_before_cart', array( $this, 'notice' ) );
		add_action( 'woocommerce_before_checkout_form', array( $this, 'notice' ) );

		// Hire dates and venue: block checkout.
		add_action( 'woocommerce_init', array( $this, 'register_block_fields' ) );
		add_action( 'woocommerce_validate_additional_field', array( $this, 'validate_block_field' ), 10, 3 );
		add_action( 'woocommerce_blocks_validate_location_order_fields', array( $this, 'validate_block_dates' ), 10, 2 );

		// Hire dates and venue: classic checkout.
		add_action( 'woocommerce_after_order_notes', array( $this, 'classic_fields' ) );
		add_action( 'woocommerce_checkout_process', array( $this, 'classic_validate' ) );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'classic_save' ), 10, 2 );

		// Product edit screen: manual pricing mode.
		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'product_field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'product_save' ) );
	}

	/* ---------- Pricing mode ---------- */

	public static function mode( $product ): string {
		if ( ! $product instanceof WC_Product ) {
			return 'show';
		}
		$override = (string) $product->get_meta( SES_RC_Sync::META_MODE_OVERRIDE );
		if ( in_array( $override, array( 'show', 'request' ), true ) ) {
			return $override;
		}
		$rentman = (string) $product->get_meta( SES_RC_Sync::META_MODE_RENTMAN );
		if ( 'request' === $rentman || (float) $product->get_regular_price() <= 0 ) {
			return 'request'; // Also never show a $0 day rate.
		}
		return 'show';
	}

	public function price_html( $html, $product ) {
		if ( 'request' === self::mode( $product ) ) {
			return '<span class="ses-price-on-request">Price on request</span>';
		}
		if ( '' === (string) $html ) {
			return $html;
		}
		return $html . ' <span class="ses-per-day">per day</span>';
	}

	public function button_text( $text, $product = null ) {
		if ( $product instanceof WC_Product && 'request' === self::mode( $product ) ) {
			return 'Request a price';
		}
		return 'Add to cart';
	}

	public function cart_item_price( $html, $cart_item ) {
		$product = $cart_item['data'] ?? null;
		return 'request' === self::mode( $product ) ? 'Price on request' : $html;
	}

	public function zero_request_items( $cart ): void {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		foreach ( $cart->get_cart() as $item ) {
			if ( 'request' === self::mode( $item['data'] ) ) {
				$item['data']->set_price( 0 );
			}
		}
	}

	/** The block cart and checkout can't swap a price for words, so the words go under the item and cart.js hides the $0.00. */
	public function on_request_line( $data, $item ) {
		if ( 'request' === self::mode( $item['data'] ?? null ) ) {
			$data[] = array(
				'key'   => 'Price',
				'value' => 'On request',
			);
		}
		return $data;
	}

	public function cart_script(): void {
		if ( ! is_cart() && ( ! is_checkout() || is_wc_endpoint_url() ) ) {
			return;
		}
		wp_enqueue_script( 'ses-rc-cart', plugins_url( 'assets/cart.js', SES_RC_DIR . 'ses-rentman-connect.php' ), array( 'wp-api-fetch', 'wp-data', 'wp-element', 'wp-plugins', 'wc-blocks-checkout', 'wc-blocks-data-store', 'wc-blocks-registry' ), SES_RC_VERSION, true );
		wp_add_inline_script( 'ses-rc-cart', 'window.sesRcCart=' . wp_json_encode( array( 'gst' => SES_RC_Settings::add_gst(), 'terms' => SES_RC_Terms::page() ? get_permalink( SES_RC_Terms::page() ) : '' ) ) . ';', 'before' );
		wp_register_style( 'ses-rc-cart', false, array(), SES_RC_VERSION );
		wp_enqueue_style( 'ses-rc-cart' );
		wp_add_inline_style(
			'ses-rc-cart',
			'.ses-gst{display:flex;justify-content:space-between;gap:12px;box-sizing:border-box;width:100%;padding:0 16px 12px!important}.wc-block-cart .ses-gst{padding:0!important}'
			. 'input[type=date]{cursor:pointer}'
			. '.ses-has-x{position:relative}.ses-has-x input{padding-right:44px!important}.ses-has-x input[type=date]{padding-right:14px!important}'
			. '.ses-x{position:absolute;z-index:2;top:50%;right:8px;width:32px;height:32px;margin:0;padding:0;transform:translateY(-50%);border:0;border-radius:50%;background:#eceef2!important;color:#333!important;font-size:22px;line-height:30px;text-align:center;cursor:pointer;box-shadow:none}'
			. '.ses-x:hover{background:#d9dce3!important}.ses-x[hidden]{display:none}.ses-x-date{right:52px}'
			. '.wc-block-cart .wc-block-cart-item__remove-link{display:inline-flex!important;width:auto!important;height:auto!important;align-items:center;gap:5px;padding:4px 9px!important;border:1px solid #b32d2e!important;border-radius:4px;color:#b32d2e!important;background:#fff!important;font-size:14px!important;line-height:1.3!important;text-decoration:none!important}'
			. '.wc-block-cart .wc-block-cart-item__remove-link::after{content:"Remove"}.wc-block-cart .wc-block-cart-item__remove-link svg{flex:none;fill:currentColor;width:20px;height:20px}'
			. '.ses-clear-list{display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin:16px 0}.ses-clear-list button{padding:9px 14px;border-radius:4px;border:1px solid #888;background:#fff!important;color:#222!important;font-size:15px;cursor:pointer;box-shadow:none}.ses-clear-list .ses-clear-yes{background:#b32d2e!important;border-color:#b32d2e;color:#fff!important}'
			. '.ses-delivery-note{box-sizing:border-box;width:100%;flex:0 0 100%;margin-top:12px;padding:12px 16px;background:#fdf1c9;border-left:4px solid #e3cb6b;color:#231F20}.ses-delivery-note[hidden]{display:none}.ses-delivery-priced{background:#eef8f1;border-color:#0BA14B}'
			. '.wc-block-checkout .wc-block-components-checkbox:has(input[id$=ses-terms]){margin-top:16px}'
			. '.ses-terms-link{display:inline-block;margin:4px 0 0 36px;font-size:15px!important;color:#231F20;text-decoration:underline}'
			. '.ses-on-request .wc-block-components-product-price,.ses-on-request .wc-block-cart-item__total,.ses-on-request .wc-block-components-order-summary-item__total-price,'
			. '.wc-block-components-order-summary-item.ses-on-request>.screen-reader-text,'
			. '.ses-all-on-request .wc-block-components-totals-item__value,'
			. '.ses-all-on-request .wc-block-components-totals-wrapper:has(>.wc-block-components-totals-item:not(.wc-block-components-totals-footer-item)){display:none!important}'
		);
	}

	/** Prices on the website include GST, so this only says how much of an amount is GST. Nothing is added. */
	public static function gst( $amount ): float {
		return SES_RC_Settings::add_gst() ? round( (float) $amount / 11, 2 ) : 0.0;
	}

	/** GST on its own line in emails, order pages and the "order received" page. */
	public function order_gst( $rows, $order ) {
		$gst = self::gst( (float) $order->get_total() - (float) $order->get_total_refunded() );
		if ( $gst > 0 ) {
			$rows['ses_gst'] = array(
				'type'  => 'ses_gst',
				'label' => 'GST (10%), included in total:',
				'value' => wc_price( $gst, array( 'currency' => $order->get_currency() ) ),
			);
		}
		return $rows;
	}

	public function hire_heading( $block ) {
		if ( 'woocommerce/checkout-additional-information-block' === ( $block['blockName'] ?? '' ) ) {
			$block['attrs']['title'] = 'Your event';
		}
		return $block;
	}

	/** Emails and order pages: no $0.00 for gear we haven't priced yet. */
	public function order_line_price( $html, $item ) {
		return $item instanceof WC_Order_Item_Product && (float) $item->get_total() <= 0 && 'request' === self::mode( $item->get_product() ) ? 'Price on request' : $html;
	}

	public function order_total( $html, $order ) {
		if ( is_admin() || (float) $order->get_total() > 0 ) {
			return $html;
		}
		foreach ( $order->get_items() as $item ) {
			if ( 'request' === self::mode( $item->get_product() ) ) {
				return 'To be confirmed';
			}
		}
		return $html;
	}

	public function notice(): void {
		echo '<div class="woocommerce-info ses-hire-notice">Prices shown are day rates and a guide only. Send your request and our team will confirm availability and send a quote, usually within a few hours on business days. No payment is taken now.</div>';
	}

	/* ---------- Checkout fields ---------- */

	public function register_block_fields(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		// 'date' gives the browser's own calendar and saves YYYY-MM-DD. Old bookings have DD/MM/YYYY; parse_date() reads both.
		$fields = array(
			self::FIELD_START   => array( 'Hire start date', 'date', true ),
			self::FIELD_END     => array( 'Hire end date', 'date', true ),
			self::FIELD_VENUE   => array( 'Venue name', 'text', false ),
			self::FIELD_ADDRESS => array( 'Event address (street and suburb)', 'text', true ),
		);
		foreach ( $fields as $id => list( $label, $type, $required ) ) {
			$field = array(
				'id'       => $id,
				'label'    => $label,
				'location' => 'order',
				'type'     => $type,
				'required' => $required,
			);
			if ( 'date' === $type && ! is_admin() && ! SES_RC_Guest::is_pay_page() ) {
				$field['min'] = 'P0D'; // Today.
			}
			woocommerce_register_additional_checkout_field( $field );
		}
	}

	public function validate_block_field( WP_Error $errors, $key, $value ): void {
		if ( in_array( $key, array( self::FIELD_START, self::FIELD_END ), true ) && null === self::parse_date( (string) $value ) ) {
			$errors->add( 'ses_bad_date', 'Please pick your hire dates.' );
		}
		if ( self::FIELD_ADDRESS === $key && '' !== trim( (string) $value ) && strlen( trim( (string) $value ) ) < 5 ) {
			$errors->add( 'ses_bad_address', 'Please enter the street and suburb of your event.' );
		}
	}

	public function validate_block_dates( WP_Error $errors, $fields ): void {
		$start = self::parse_date( (string) ( $fields[ self::FIELD_START ] ?? '' ) );
		$end   = self::parse_date( (string) ( $fields[ self::FIELD_END ] ?? '' ) );
		if ( $start && $start < new DateTimeImmutable( 'today', wp_timezone() ) && ! SES_RC_Guest::is_pay_page() ) {
			$errors->add( 'ses_past_date', 'The hire start date has already passed.' );
		}
		if ( $start && $end && $end < $start ) {
			$errors->add( 'ses_date_order', 'The hire end date must be on or after the start date.' );
		}
	}

	public function classic_fields( $checkout ): void {
		echo '<div class="ses-hire-fields"><h3>Hire details</h3>';
		woocommerce_form_field(
			'ses_hire_start',
			array(
				'type'     => 'date',
				'label'    => 'Hire start date',
				'required' => true,
			),
			$checkout->get_value( 'ses_hire_start' )
		);
		woocommerce_form_field(
			'ses_hire_end',
			array(
				'type'     => 'date',
				'label'    => 'Hire end date',
				'required' => true,
			),
			$checkout->get_value( 'ses_hire_end' )
		);
		woocommerce_form_field(
			'ses_venue',
			array(
				'type'     => 'text',
				'label'    => 'Event venue or suburb',
				'required' => true,
			),
			$checkout->get_value( 'ses_venue' )
		);
		echo '</div>';
	}

	public function classic_validate(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- WooCommerce verifies the checkout nonce.
		$start = self::parse_date( sanitize_text_field( wp_unslash( $_POST['ses_hire_start'] ?? '' ) ) );
		$end   = self::parse_date( sanitize_text_field( wp_unslash( $_POST['ses_hire_end'] ?? '' ) ) );
		$venue = sanitize_text_field( wp_unslash( $_POST['ses_venue'] ?? '' ) );
		// phpcs:enable
		if ( ! $start || ! $end ) {
			wc_add_notice( 'Please enter your hire start and end dates.', 'error' );
		} elseif ( $end < $start ) {
			wc_add_notice( 'The hire end date must be on or after the start date.', 'error' );
		}
		if ( '' === $venue ) {
			wc_add_notice( 'Please enter the event venue or suburb.', 'error' );
		}
	}

	public function classic_save( WC_Order $order, $data ): void {
		// phpcs:disable WordPress.Security.NonceVerification -- WooCommerce verifies the checkout nonce.
		foreach ( array( 'ses_hire_start', 'ses_hire_end', 'ses_venue' ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				$order->update_meta_data( '_' . $key, sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) );
			}
		}
		// phpcs:enable
	}

	/**
	 * Hire details from an order, whichever checkout collected them.
	 *
	 * @return array{start:?DateTimeImmutable,end:?DateTimeImmutable,venue:string,name:string,address:string} venue is name and address in one line.
	 */
	public static function hire_details( WC_Order $order ): array {
		$get = static function ( string $classic, string $block ) use ( $order ): string {
			$value = (string) $order->get_meta( '_' . $classic );
			if ( '' === $value ) {
				$value = (string) $order->get_meta( '_wc_other/' . $block );
			}
			return trim( $value );
		};
		$name    = $get( 'ses_venue', self::FIELD_VENUE );
		$address = $get( 'ses_venue_address', self::FIELD_ADDRESS );
		return array(
			'start'   => self::parse_date( $get( 'ses_hire_start', self::FIELD_START ) ),
			'end'     => self::parse_date( $get( 'ses_hire_end', self::FIELD_END ) ),
			'venue'   => implode( ', ', array_filter( array( $name, $address ) ) ),
			'name'    => $name,
			'address' => $address,
		);
	}

	/** Accepts DD/MM/YYYY, D/M/YYYY, DD-MM-YYYY or YYYY-MM-DD. */
	public static function parse_date( string $value ): ?DateTimeImmutable {
		$value = trim( $value );
		$tz    = wp_timezone();
		if ( preg_match( '~^(\d{4})-(\d{1,2})-(\d{1,2})$~', $value, $m ) ) {
			[ , $y, $mo, $d ] = $m;
		} elseif ( preg_match( '~^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$~', $value, $m ) ) {
			[ , $d, $mo, $y ] = $m;
		} else {
			return null;
		}
		if ( ! checkdate( (int) $mo, (int) $d, (int) $y ) ) {
			return null;
		}
		return new DateTimeImmutable( sprintf( '%04d-%02d-%02d 00:00:00', $y, $mo, $d ), $tz );
	}

	/* ---------- Product edit screen ---------- */

	public function product_field(): void {
		global $product_object;
		$rentman_id = $product_object instanceof WC_Product ? (string) $product_object->get_meta( SES_RC_Sync::META_ID ) : '';
		$from_rm    = $product_object instanceof WC_Product ? (string) $product_object->get_meta( SES_RC_Sync::META_MODE_RENTMAN ) : '';

		echo '<div class="options_group">';
		woocommerce_wp_select(
			array(
				'id'          => SES_RC_Sync::META_MODE_OVERRIDE,
				'value'       => $product_object instanceof WC_Product ? (string) $product_object->get_meta( SES_RC_Sync::META_MODE_OVERRIDE ) : '',
				'label'       => 'Website pricing',
				'options'     => array(
					''        => 'Use Rentman setting' . ( '' !== $from_rm ? ' (currently: ' . ( 'request' === $from_rm ? 'price on request' : 'show price' ) . ')' : '' ),
					'show'    => 'Always show price',
					'request' => 'Always price on request',
				),
				'desc_tip'    => true,
				'description' => 'Price on request hides the price and shows a "Request a price" button, e.g. for gear that needs training.',
			)
		);
		woocommerce_wp_checkbox(
			array(
				'id'          => SES_RC_Sync::META_KEEP,
				'value'       => $product_object instanceof WC_Product ? (string) $product_object->get_meta( SES_RC_Sync::META_KEEP ) : '',
				'label'       => 'Keep website content',
				'description' => 'Rentman sync leaves this product\'s name, category, descriptions, SEO text and photo alone (only the price updates).',
			)
		);
		if ( '' !== $rentman_id ) {
			echo '<p class="form-field"><label>Rentman ID</label><span>' . esc_html( $rentman_id ) . ' (synced from Rentman: price updates on each sync; name, category, descriptions, SEO text and photo too unless "Keep website content" is ticked)</span></p>';
		}
		echo '</div>';
	}

	public function product_save( WC_Product $product ): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verifies the product nonce.
		$value = sanitize_key( wp_unslash( $_POST[ SES_RC_Sync::META_MODE_OVERRIDE ] ?? '' ) );
		$product->update_meta_data( SES_RC_Sync::META_MODE_OVERRIDE, in_array( $value, array( 'show', 'request' ), true ) ? $value : '' );
		// phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verifies the product nonce.
		$product->update_meta_data( SES_RC_Sync::META_KEEP, isset( $_POST[ SES_RC_Sync::META_KEEP ] ) ? 'yes' : 'no' );
	}
}
