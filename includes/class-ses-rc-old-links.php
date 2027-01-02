<?php
/**
 * Sends addresses from the old website (AppSys shop and Divi pages, until January 2027) to their closest new page,
 * so Google results, bookmarks and links on other sites keep working. Targets are paths, never full addresses,
 * so they work on whichever domain the site runs.
 *
 * Products that kept their address need no line here. A page made later at an old address always wins.
 */

defined( 'ABSPATH' ) || exit;

class SES_RC_Old_Links {

	/** Old path => new path, without the slashes at the ends. '' is the homepage. */
	const PAGES = array(
		'about-sydney-event-services'                              => 'our-work',
		'contact-sydney-event-services'                            => 'contact',
		'annabelle-team-card'                                      => 'contact',
		'mia-team-card'                                            => 'contact',
		'mitch-team-card'                                          => 'contact',
		'zac-team-card'                                            => 'contact',
		'terms-and-conditions-sydney-event-services'               => 'hire-terms',
		'wpms-html-sitemap'                                        => '',

		'event-production-services'                                => 'production',
		'production-services'                                      => 'production',
		'production-services/conference-technology-services'       => 'production',
		'production-services/event-lighting-and-sound'             => 'production',
		'production-services/live-streaming-services'              => 'production',
		'production-services/location-filming-recording-support'   => 'production',
		'production-services/photography-and-drone-services'       => 'production',
		'production-services/video-production-services'            => 'production',
		'production-services/virtual-and-hybrid-events-services'   => 'production',
		'production-services/studio-filming-and-recording-support' => 'studios',
		'studio-production-services'                               => 'studios',
		'studio-hire'                                              => 'studios',
		'hire-mobile-stage-truck'                                  => 'mobile-stage',

		'equipment-hire-services'                                  => 'shop',
		'event-equipment-hire'                                     => 'shop',
		'studio-equipment-hire'                                    => 'shop',
		'av-equipment-hire'                                        => 'shop',
		'studio-packages'                                          => 'product-category/lighting-hire/studio-packages',
		'hire-wireless-microphones-and-iems'                       => 'product-category/microphones-dis/wireless-microphone-iem',
		'av-equipment-hire/hire-camera-equipment'                  => 'product-category/camera-hire',
		'av-equipment-hire/camera-equipment-for-hire'              => 'product-category/camera-hire',
		'av-equipment-hire/camera-equipment-for-hire/camera-kits-for-hire' => 'product-category/camera-hire/camera-kits',
		'av-equipment-hire/camera-equipment-for-hire/cinema-camera-hire' => 'product-category/camera-hire/film-cameras',
		'av-equipment-hire/camera-equipment-for-hire/eng-camera-hire' => 'product-category/camera-hire/broadcast-cameras',
		'av-equipment-hire/camera-equipment-for-hire/still-photographic-camera-hire' => 'product-category/camera-hire/stills-cameras',

		// Two listings of one Rentman item, and the sale items, which the new site doesn't have: to the hire version.
		'product/rode-videomic-pro-on-camera-microphone-2'         => 'product/rode-videomic-pro-on-camera-microphone',
		'product/shop-astera-titan-8-tubes-kit'                    => 'product/astera-titan-tube-8-tubes-kit-fp1-set',
		'product/shop-astera-hydrapanel-kit-of-4'                  => 'product/astera-hydrapanel-x4-case-fp6-set-4',
		'product/shop-astera-pixelbrick-kit'                       => 'product/astera-pixelbrick-8x-pack-kit-pb15-set',
		'product/nashua-357b-gaffer-tape-48mm-x-40m-black'         => 'shop',

		'product-tag/events'                                       => 'shop',
		'product-tag/hire'                                         => 'shop',
		'product-tag/poa'                                          => 'shop',
		'product-tag/studio'                                       => 'shop',
		'product-tag/studios'                                      => 'shop',
	);

	/** The same for shop categories, without "product-category/" in front of the old one. Matched by the items in them. */
	const CATEGORIES = array(
		'camera-hire/broadcast'                                => 'product-category/camera-hire/broadcast-cameras',
		'camera-hire/cinema'                                   => 'product-category/camera-hire/film-cameras',
		'camera-hire/still-photography'                        => 'product-category/camera-hire/stills-cameras',

		'lighting-hire/chauvet'                                => 'product-category/lighting-hire/blinders-strobes',
		'lighting-hire/flame'                                  => 'product-category/lighting-hire/led-effects',
		'lighting-hire/hmi'                                    => 'product-category/lighting-hire/hmi-daylight',
		'lighting-hire/lighting-controller'                    => 'product-category/lighting-hire/lighting-control-signal-distribution',
		'lighting-hire/moving-led'                             => 'product-category/lighting-hire/moving-heads',

		'portable-power-battery-hire'                          => 'product-category/cables/power-distribution',
		'portable-power-battery-hire/generators'               => 'product-category/cables/power-distribution/generators',
		'portable-power-battery-hire/power-distribution'       => 'product-category/cables/power-distribution/power-distribution-power-distribution',

		'rigging'                                              => 'product-category/staging-draping-hire/truss-pipe-accessories',
		'rigging/truss'                                        => 'product-category/staging-draping-hire/truss-pipe-accessories',
		'staging-draping-hire/staging'                         => 'product-category/staging-draping-hire/staging-legs',

		'sound-hire'                                           => 'product-category/audio-hire',
		'sound-hire/audio-kits'                                => 'product-category/audio-hire/audio-kits',
		'sound-hire/audio-mixers-i-o'                          => 'product-category/audio-hire/audio-mixers-i-o',
		'sound-hire/audio-recording-playback'                  => 'product-category/audio-hire/audio-recording-playback',
		'sound-hire/communication-hire'                        => 'product-category/audio-hire/communication-hire',
		'sound-hire/dj-equipment'                              => 'product-category/dj-equipment',
		'sound-hire/speaker-stand'                             => 'product-category/audio-hire/mic-speaker-stands',
		'sound-hire/speakers'                                  => 'product-category/audio-hire/speakers-amplifiers',
		'sound-hire/speakers/active-speakers'                  => 'product-category/audio-hire/speakers-amplifiers/active-speakers',
		'sound-hire/speakers/active-speakers/bose'             => 'product-category/audio-hire/speakers-amplifiers/active-speakers/bose',
		'sound-hire/speakers/active-speakers/electro-voice'    => 'product-category/audio-hire/speakers-amplifiers/active-speakers/electro-voice',
		'sound-hire/speakers/passive-speakers'                 => 'product-category/audio-hire/speakers-amplifiers/passive-speakers-amps',
		'sound-hire/speakers/passive-speakers/l-acoustics'     => 'product-category/audio-hire/speakers-amplifiers/passive-speakers-amps/l-acoustics',
		'sound-hire/microphones'                               => 'product-category/microphones-dis',
		'sound-hire/microphones/condenser'                     => 'product-category/microphones-dis/condenser',
		'sound-hire/microphones/dis'                           => 'product-category/microphones-dis/dis',
		'sound-hire/microphones/dynamic'                       => 'product-category/microphones-dis/dynamic',
		'sound-hire/microphones/goosenecks'                    => 'product-category/microphones-dis/goosenecks',
		'sound-hire/microphones/headsets'                      => 'product-category/microphones-dis/headsets',
		'sound-hire/microphones/laveliers-lapels'              => 'product-category/microphones-dis/laveliers-lapels',
		'sound-hire/microphones/shotguns-booms-camera-mics'    => 'product-category/microphones-dis/shotguns-booms-camera-mics',
		'sound-hire/wireless-microphone'                       => 'product-category/microphones-dis/wireless-microphone-iem',
		'sound-hire/wireless-microphone/in-ear-monitor'        => 'product-category/microphones-dis/wireless-microphone-iem/shure-iems',
		'sound-hire/wireless-microphone/rode-wireless'         => 'product-category/microphones-dis/wireless-microphone-iem/rode-wireless',
		'sound-hire/wireless-microphone/shure-wireless'        => 'product-category/microphones-dis/wireless-microphone-iem/shure-wireless-mics',

		'vision-hire/projectors'                               => 'product-category/vision-hire/projectors-lenses',
		'vision-hire/signal-converter'                         => 'product-category/vision-hire/signal-conversion-distribution',
		'vision-hire/tv-screen'                                => 'product-category/vision-hire/tvs-monitors-stands',
		'vision-hire/video-capture-card'                       => 'product-category/vision-hire/playback-record',
		'vision-hire/vision-switchers'                         => 'product-category/vision-hire/vision-switchers-mixers',

		// Goods for sale, and the catch-all category.
		'shop'                                                 => 'shop',
		'shop/consumables'                                     => 'shop',
		'shop/consumables/tape'                                => 'shop',
		'shop/lighting'                                        => 'product-category/lighting-hire/astera',
		'shop/lighting/buy-astera'                             => 'product-category/lighting-hire/astera',
		'uncategorised'                                        => 'shop',
	);

	public function register(): void {
		add_action( 'template_redirect', array( $this, 'redirect' ), 1 ); // Before WordPress guesses a similar address.
	}

	/** The new path for an old one, or null when there is nothing to send on. Later pages of a list go to its start. */
	public static function target( string $path ): ?string {
		$path = strtolower( trim( rawurldecode( $path ), '/' ) );
		$path = (string) preg_replace( '#/(?:page/\d+|feed)$#', '', $path );
		if ( str_starts_with( $path, 'product-category/' ) ) {
			return self::CATEGORIES[ substr( $path, strlen( 'product-category/' ) ) ] ?? null;
		}
		return self::PAGES[ $path ] ?? null;
	}

	public function redirect(): void {
		if ( is_singular() || is_front_page() || ! in_array( $_SERVER['REQUEST_METHOD'] ?? 'GET', array( 'GET', 'HEAD' ), true ) ) {
			return;
		}
		$parts = explode( '?', (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), 2 ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only looked up in the lists above; the query is cleaned by wp_safe_redirect().
		$home  = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		$path  = ltrim( $parts[0], '/' );
		if ( '' !== $home && str_starts_with( $path, $home . '/' ) ) {
			$path = substr( $path, strlen( $home ) + 1 );
		}
		$target = self::target( $path );
		if ( null === $target ) {
			return;
		}
		$url = home_url( user_trailingslashit( '/' . $target ) );
		if ( isset( $parts[1] ) && '' !== $parts[1] ) {
			$url .= '?' . $parts[1]; // Keeps ad and newsletter tracking.
		}
		if ( wp_safe_redirect( $url, 301, 'SES old links' ) ) {
			exit;
		}
	}
}
