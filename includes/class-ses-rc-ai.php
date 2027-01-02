<?php
/**
 * Helps AI assistants (ChatGPT, Claude, Perplexity, Google's AI answers) read the site correctly:
 * who we are, what we do, what gear costs to hire, and how to reach us.
 *
 * - Structured data: corrects Rank Math's. It calls our pages articles written by "admin", and hire gear
 *   new goods for sale at the day rate.
 * - /llms.txt: adds our contact details, services, hire categories and how hiring works to WooCommerce's file.
 * - Google's text: written from the item's own facts when an item or category has none.
 *
 * Page names and descriptions are read from the pages themselves, so editing a page changes them here too.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Ai {

	const NAME    = 'Sydney Event Services';
	const LEGAL   = 'Sydney Event Services Pty Ltd';
	const ABN     = '19 628 920 712';
	const PHONE   = '+61 2 8593 2889';
	const EMAIL   = 'sales@sydneyeventservices.com.au';
	const ADDRESS = '16 Carrington Road, Marrickville NSW 2204, Australia';
	const ABOUT   = 'Event production and audio visual equipment hire in Sydney, Australia. We supply sound, lighting, vision, staging and crew for live events, hire equipment by the day, and run film and photo studios in Marrickville.';
	const SOCIAL  = array(
		'https://www.facebook.com/sydneyeventservices',
		'https://www.instagram.com/sydneyeventservices/',
		'https://www.linkedin.com/company/sydneyeventservices',
	);

	/** Service pages: address => what the service is called. */
	const SERVICES = array(
		'production'       => 'Event production',
		'mobile-stage'     => 'Mobile stage hire',
		'studios'          => 'Film and photo studio hire',
		'simulated-travel' => 'Simulated travel for film and TV',
	);

	/** Makers in our item names. An item that starts with none of these gets no brand. */
	const BRANDS = array( 'ADJ', 'AJA', 'Allen & Heath', 'Antari', 'Apple', 'Aputure', 'ARRI', 'ARX', 'Astera', 'Audio-Technica', 'Audio Technica', 'Autocue', 'AV Stumpfl', 'Avenger', 'Barco', 'Blackmagic', 'Cardellini', 'Canon', 'Chamsys', 'Chauvet', 'Chimera', 'Dana Dolly', 'Decimator', 'Dell', 'DiGiCo', 'DJPower', 'Doughty', 'DPA', 'DSAN', 'Electro-Voice', 'Elgato', 'Enttec', 'Epson', 'Event Lighting', 'Fujinon', 'FX Lion', 'Global Truss', 'Godox', 'GoPro', 'Inrico', 'Jands', 'K&M', 'Kupo', 'L-Acoustics', 'Lastolite', 'Lightform', 'Litegear', 'Lowel', 'Manfrotto', 'Matthews', 'Metabox', 'Miller', 'Nicefoto', 'Nivtec', 'Panasonic', 'Philips', 'Pioneer', 'Prolights', 'Quartzcolor', 'Radial', 'Rode', 'Roland', 'Samsung', 'Sennheiser', 'ShowPro', 'Shure', 'Sigma', 'SLR Magic', 'Tamron', 'Teradek', 'Yamaha', 'Zoom' );

	public function register(): void {
		add_filter( 'rank_math/json_ld', array( $this, 'structured_data' ), 120 ); // After Rank Math has joined its parts up (99).
		add_filter( 'rank_math/frontend/description', array( $this, 'describe' ), 100 );
		add_filter( 'woocommerce_llms_txt_agentic_section', array( $this, 'llms_txt' ) );
		add_filter( 'rest_post_dispatch', array( $this, 'shopping_answers' ), 20, 3 );
	}

	/* ---------- Structured data ---------- */

	public function structured_data( $data ) {
		if ( ! is_array( $data ) || ! $data ) {
			return $data;
		}
		$data['publisher'] = $this->business( (array) ( $data['publisher'] ?? array() ) );

		if ( is_singular( 'product' ) ) {
			foreach ( $data as $key => $part ) {
				if ( is_array( $part ) && 'Product' === ( $part['@type'] ?? '' ) ) {
					$data[ $key ] = $this->item( $part, wc_get_product( get_queried_object_id() ) );
				}
			}
		} elseif ( is_page() ) {
			$data = $this->page( $data, get_post( get_queried_object_id() ) );
		}
		return $data;
	}

	private function business( array $part ): array {
		$contact = self::page_url( 'contact' );
		$part    = array_merge(
			array(
				'@type' => array( 'LocalBusiness', 'Organization' ),
				'@id'   => home_url( '/#organization' ),
				'name'  => self::NAME,
				'url'   => home_url( '/' ),
			),
			$part,
			array(
				'legalName'    => self::LEGAL,
				'description'  => self::ABOUT,
				'telephone'    => self::PHONE,
				'email'        => self::EMAIL,
				'identifier'   => array(
					'@type'      => 'PropertyValue',
					'propertyID' => 'ABN',
					'value'      => self::ABN,
				),
				'sameAs'       => self::SOCIAL,
				'areaServed'   => self::area(),
				'contactPoint' => array_filter(
					array(
						'@type'             => 'ContactPoint',
						'contactType'       => 'sales',
						'telephone'         => self::PHONE,
						'email'             => self::EMAIL,
						'url'               => $contact,
						'areaServed'        => 'AU',
						'availableLanguage' => 'English',
					)
				),
			)
		);

		$part['address'] = $part['address'] ?? array(
			'@type'           => 'PostalAddress',
			'streetAddress'   => '16 Carrington Road',
			'addressLocality' => 'Marrickville',
			'addressRegion'   => 'NSW',
			'postalCode'      => '2204',
			'addressCountry'  => 'AU',
		);
		$part['geo']     = array(
			'@type'     => 'GeoCoordinates',
			'latitude'  => SES_RC_Delivery::DEPOT[0],
			'longitude' => SES_RC_Delivery::DEPOT[1],
		);

		$offers = array();
		foreach ( self::services() as $service ) {
			$offers[] = array(
				'@type'       => 'Offer',
				'itemOffered' => array(
					'@type' => 'Service',
					'@id'   => $service['url'] . '#service',
					'name'  => $service['name'],
					'url'   => $service['url'],
				),
			);
		}
		if ( $offers ) {
			$part['hasOfferCatalog'] = array(
				'@type'           => 'OfferCatalog',
				'name'            => 'Services',
				'itemListElement' => $offers,
			);
		}
		return $part;
	}

	/** Not an article by "admin": a service, or a plain page. */
	private function page( array $data, $post ): array {
		foreach ( $data as $key => $part ) {
			$types = (array) ( $part['@type'] ?? array() );
			if ( array_intersect( $types, array( 'Article', 'BlogPosting', 'NewsArticle' ) ) || array( 'Person' ) === $types ) {
				unset( $data[ $key ] );
			}
		}
		if ( ! $post instanceof WP_Post || ! isset( $data['WebPage'] ) ) {
			return $data;
		}
		unset( $data['WebPage']['author'] );
		$kind = array(
			'contact'                     => 'ContactPage',
			'about-sydney-event-services' => 'AboutPage',
		);
		if ( isset( $kind[ $post->post_name ] ) ) {
			$data['WebPage']['@type']      = $kind[ $post->post_name ];
			$data['WebPage']['mainEntity'] = array( '@id' => home_url( '/#organization' ) );
		}
		$services = self::services();
		if ( isset( $services[ $post->post_name ] ) ) {
			$service         = $services[ $post->post_name ];
			$data['service'] = array_filter(
				array(
					'@type'            => 'Service',
					'@id'              => $service['url'] . '#service',
					'name'             => $service['name'],
					'serviceType'      => $service['name'],
					'description'      => $service['text'],
					'url'              => $service['url'],
					'image'            => (string) get_the_post_thumbnail_url( $post, 'full' ),
					'provider'         => array( '@id' => home_url( '/#organization' ) ),
					'areaServed'       => self::area(),
					'mainEntityOfPage' => array( '@id' => $data['WebPage']['@id'] ?? $service['url'] ),
				)
			);
		}
		return $data;
	}

	/** Hire gear: its own name, its maker, and a price for each day's hire. No price at all when it's on request. */
	private function item( array $part, $product ): array {
		if ( ! $product instanceof WC_Product ) {
			return $part;
		}
		$part['name']        = self::plain( $product->get_name() );
		$part['description'] = self::item_text( $product );
		if ( isset( $part['category'] ) ) {
			$part['category'] = self::plain( $part['category'] );
		}
		$brand = self::brand( $part['name'] );
		if ( '' !== $brand && empty( $part['brand'] ) ) {
			$part['brand'] = array(
				'@type' => 'Brand',
				'name'  => $brand,
			);
		}

		if ( 'request' === SES_RC_Shop::mode( $product ) ) {
			unset( $part['offers'] );
			return $part;
		}
		if ( ! isset( $part['offers'] ) || ! is_array( $part['offers'] ) ) {
			return $part;
		}
		unset( $part['offers']['itemCondition'] ); // Rank Math says "new".
		$part['offers']['businessFunction']   = 'http://purl.org/goodrelations/v1#LeaseOut';
		$part['offers']['seller']             = array( '@id' => home_url( '/#organization' ) );
		$part['offers']['areaServed']         = self::area();
		$part['offers']['priceSpecification'] = array(
			'@type'                 => 'UnitPriceSpecification',
			'price'                 => $part['offers']['price'] ?? wc_format_decimal( $product->get_price(), 2 ),
			'priceCurrency'         => get_woocommerce_currency(),
			'unitCode'              => 'DAY',
			'unitText'              => 'day',
			'valueAddedTaxIncluded' => SES_RC_Settings::add_gst() ? 'https://schema.org/True' : 'https://schema.org/False', // Rank Math turns true into "1".
		);
		return $part;
	}

	/* ---------- Google's text, only where there is none ---------- */

	public function describe( $text ) {
		if ( is_string( $text ) && '' !== trim( wp_strip_all_tags( $text ) ) ) {
			return $text;
		}
		if ( is_singular( 'product' ) ) {
			$product = wc_get_product( get_queried_object_id() );
			return $product ? self::item_text( $product, 155 ) : $text;
		}
		if ( is_product_category() ) {
			return self::category_text( get_queried_object() );
		}
		return $text;
	}

	/** The item's own words, or a plain line from its name and price. */
	private static function item_text( WC_Product $product, int $max = 1000 ): string {
		$own = trim( self::plain( $product->get_short_description() ) . ' ' . self::plain( $product->get_description() ) );
		if ( '' !== $own ) {
			return self::cut( $own, $max );
		}
		$price = 'request' === SES_RC_Shop::mode( $product ) ? 'Price on request.' : self::money( $product->get_price() ) . ' a day' . self::gst_words() . '.';
		return self::cut( sprintf( '%s to hire in Sydney. %s Pick up from Marrickville or ask for delivery.', self::item_name( $product ), $price ), $max );
	}

	private static function category_text( $term ): string {
		if ( ! $term instanceof WP_Term ) {
			return '';
		}
		$products = wc_get_products(
			array(
				'status'   => 'publish',
				'category' => array( $term->slug ),
				'limit'    => 100,
				'orderby'  => 'menu_order',
				'order'    => 'ASC',
			)
		);
		$names  = array();
		$prices = array();
		foreach ( $products as $product ) {
			$names[] = self::item_name( $product );
			if ( 'show' === SES_RC_Shop::mode( $product ) ) {
				$prices[] = (float) $product->get_price();
			}
		}
		$text = self::plain( $term->name ) . ' to hire in Sydney';
		$text .= $prices ? ', from ' . self::money( min( $prices ) ) . ' a day' . self::gst_words() . '.' : '.';
		if ( $names ) {
			$text .= ' Includes ' . implode( ' and ', array_slice( array_unique( $names ), 0, 2 ) ) . '.';
		}
		return self::cut( $text, 155 );
	}

	/* ---------- /llms.txt ---------- */

	public function llms_txt( $section ) {
		if ( ! is_string( $section ) ) {
			return $section;
		}
		$contact = self::page_url( 'contact' );
		$lines   = array(
			self::ABOUT,
			'',
			'## Contact',
			'',
			'- Phone: ' . self::PHONE . ' (02 8593 2889 in Australia)',
			'- Email: ' . self::EMAIL,
			'- Address: ' . self::ADDRESS,
		);
		if ( $contact ) {
			$lines[] = '- [Enquiry form](' . $contact . '): send the event date, the venue or suburb, and roughly how many people are coming. We reply with a plan and a price.';
		}
		$lines[] = '- Business: ' . self::LEGAL . ', ABN ' . self::ABN;

		$lines[] = '';
		$lines[] = '## Services';
		$lines[] = '';
		foreach ( self::services() as $service ) {
			$lines[] = '- [' . $service['name'] . '](' . $service['url'] . ')' . ( '' !== $service['text'] ? ': ' . $service['text'] : '' );
		}
		foreach ( array( 'our-work', 'about-sydney-event-services' ) as $slug ) {
			$page = self::live_page( $slug );
			if ( $page ) {
				$lines[] = '- [' . self::plain( get_the_title( $page ) ) . '](' . get_permalink( $page ) . '): ' . self::plain( $page->post_excerpt );
			}
		}

		$lines[] = '';
		$lines[] = '## Equipment hire';
		$lines[] = '';
		$lines[] = '- [All equipment](' . wc_get_page_permalink( 'shop' ) . ')';
		$terms   = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'parent'     => 0,
				'hide_empty' => true,
				'exclude'    => array( (int) get_option( 'default_product_cat' ) ),
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$text    = self::plain( $term->description );
			$lines[] = '- [' . self::plain( $term->name ) . '](' . get_term_link( $term ) . ')' . ( '' !== $text ? ': ' . $text : '' );
		}

		$lines[] = '';
		$lines[] = '## How hiring works';
		$lines[] = '';
		$lines[] = '- Prices are for hire, not sale. They are in Australian dollars, for one day' . ( SES_RC_Settings::add_gst() ? ', and include GST' : '' ) . '. The total for more than one day is worked out from the hire dates at checkout.';
		$lines[] = '- Some items say "Price on request". Ask us for those.';
		$lines[] = '- Add items to the cart, then pick the hire dates and give the event address at checkout.';
		$lines[] = '- Being listed does not mean an item is free on a date. We check that before the booking is confirmed.';
		$lines[] = '- Pick up from Marrickville, or ask for delivery at checkout. Delivery costs extra.';
		$answers = self::live_page( 'hire-questions' );
		if ( $answers ) {
			$lines[] = '- [' . self::plain( get_the_title( $answers ) ) . '](' . get_permalink( $answers ) . '): ' . self::plain( $answers->post_excerpt );
		}
		$lines[] = '- Not sure what you need? Call or send an enquiry and we will suggest what suits the event.';

		return implode( "\n", $lines ) . "\n\n" . $section;
	}

	/* ---------- WooCommerce's answers to AI shopping assistants (UCP) ---------- */

	/**
	 * They only carry an amount, so $132 reads as the price to buy and a price on request reads as free.
	 * Say it's a day's hire, and leave items on request out of search results: their pages explain the price.
	 */
	public function shopping_answers( $response, $server, $request ) {
		if ( ! $response instanceof WP_REST_Response || ! $request instanceof WP_REST_Request || 0 !== strpos( $request->get_route(), '/wc/ucp/v1/catalog/' ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}
		if ( isset( $data['products'] ) && is_array( $data['products'] ) ) {
			$searching = str_ends_with( $request->get_route(), '/search' );
			$kept      = array();
			foreach ( $data['products'] as $item ) {
				$product = wc_get_product( (int) ( $item['id'] ?? 0 ) );
				if ( ! $searching || ! $product || 'request' !== SES_RC_Shop::mode( $product ) ) {
					$kept[] = self::say_hire( $item, $product );
				}
			}
			$data['products'] = $kept;
			$response->set_data( $data );
		} elseif ( isset( $data['product'] ) && is_array( $data['product'] ) ) {
			$data['product'] = self::say_hire( $data['product'], wc_get_product( (int) ( $data['product']['id'] ?? 0 ) ) );
			$response->set_data( $data );
		}
		return $response;
	}

	private static function say_hire( array $item, $product ): array {
		if ( ! $product instanceof WC_Product ) {
			return $item;
		}
		$note = 'request' === SES_RC_Shop::mode( $product )
			? 'For hire, not for sale. Price on request, it is not free: call ' . self::PHONE . '.'
			: 'For hire, not for sale. The price is for one day' . self::gst_words() . '.';
		$add  = static function ( array $part ) use ( $note ): array {
			$part['description']['plain'] = trim( $note . "\n" . ( $part['description']['plain'] ?? '' ) );
			if ( isset( $part['description']['html'] ) ) {
				$part['description']['html'] = '<p>' . esc_html( $note ) . '</p>' . $part['description']['html'];
			}
			return $part;
		};
		$item = $add( $item );
		foreach ( (array) ( $item['variants'] ?? array() ) as $i => $variant ) {
			$item['variants'][ $i ] = $add( $variant );
		}
		return $item;
	}

	/* ---------- Small helpers ---------- */

	/** @return array<string,array{name:string,url:string,text:string}> Published service pages, by address. */
	private static function services(): array {
		static $found = null;
		if ( null === $found ) {
			$found = array();
			foreach ( self::SERVICES as $slug => $name ) {
				$page = self::live_page( $slug );
				if ( $page ) {
					$found[ $slug ] = array(
						'name' => $name,
						'url'  => (string) get_permalink( $page ),
						'text' => self::plain( $page->post_excerpt ),
					);
				}
			}
		}
		return $found;
	}

	private static function live_page( string $slug ): ?WP_Post {
		$page = get_page_by_path( $slug );
		return $page instanceof WP_Post && 'publish' === $page->post_status && '' === $page->post_password ? $page : null;
	}

	private static function page_url( string $slug ): string {
		$page = self::live_page( $slug );
		return $page ? (string) get_permalink( $page ) : '';
	}

	private static function area(): array {
		return array(
			array(
				'@type' => 'City',
				'name'  => 'Sydney',
			),
			array(
				'@type' => 'Country',
				'name'  => 'Australia',
			),
		);
	}

	public static function brand( string $name ): string {
		foreach ( self::BRANDS as $brand ) {
			if ( preg_match( '/^' . preg_quote( $brand, '/' ) . '(?![\w-])/iu', $name ) ) {
				return $brand;
			}
		}
		return '';
	}

	private static function item_name( WC_Product $product ): string {
		return preg_replace( '/\s*\|\s*/', ' ', self::plain( $product->get_name() ) );
	}

	private static function money( $amount ): string {
		return '$' . preg_replace( '/\.00$/', '', number_format( (float) $amount, 2 ) );
	}

	private static function gst_words(): string {
		return SES_RC_Settings::add_gst() ? ' including GST' : '';
	}

	/** Text on one line, with a space where a tag or line ended. */
	public static function plain( $html ): string {
		$text = preg_replace( '/<[^>]+>/', ' ', strip_shortcodes( (string) $html ) );
		$text = html_entity_decode( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ), ENT_QUOTES, 'UTF-8' );
		return trim( preg_replace( '/[\s\x{00A0}]+/u', ' ', $text ) );
	}

	public static function cut( string $text, int $max ): string {
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		return rtrim( preg_replace( '/\s+\S*$/u', '', mb_substr( $text, 0, $max - 1 ) ), ' ,.;:' ) . '…';
	}
}
