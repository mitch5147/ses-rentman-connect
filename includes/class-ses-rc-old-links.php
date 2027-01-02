<?php
/**
 * Sends addresses from the old website (AppSys shop and Divi pages, until January 2027) to their closest new page,
 * so Google results, bookmarks and links on other sites keep working. Targets are paths, never full addresses,
 * so they work on whichever domain the site runs.
 * Missing photos and PDFs are looked up in /old-uploads/, where the old site's files are copied.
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

	/** Photos and PDFs copied from the old site, beside wp-content. Kept apart so they never replace a new file. */
	const FILES_DIR = 'old-uploads';
	const FILES_OK  = 'jpe?g|png|gif|webp|pdf';

	/** Nothing but pictures and PDFs opens from that folder, so an old PHP file left in it can't run. */
	const FILES_RULES = <<<'RULES'
# Made by SES Rentman Connect. Only pictures and PDFs may open from this folder.
Options -Indexes
<IfModule mod_rewrite.c>
RewriteEngine On
RewriteRule \.(?:php\d?|phtml|pht|phps|phar|s?html?|cgi|pl|py|sh|htaccess)(?:\.|/|$) - [F,NC,L]
RewriteRule !\.(?:jpe?g|png|gif|webp|pdf)$ - [F,NC,L]
</IfModule>
<FilesMatch "(?i)\.(?:php\d?|phtml|pht|phps|phar|s?html?|cgi|pl|py|sh)(?:\.|$)">
<IfModule mod_authz_core.c>
Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
Order allow,deny
Deny from all
</IfModule>
</FilesMatch>
<IfModule !mod_rewrite.c>
Require all denied
</IfModule>
RULES;

	/** Two files to test the folder with on any server: 0000/check.gif opens (also from wp-content/uploads), 0000/check.php is refused. */
	const FILES_CHECK = array(
		'0000/check.gif' => "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x01D\x00;",
		'0000/check.php' => "<?php echo 'NOT LOCKED';\n",
	);

	public function register(): void {
		add_action( 'init', array( $this, 'make_files_folder' ) );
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
		$file = self::old_file( $path );
		if ( null !== $file ) {
			if ( wp_safe_redirect( home_url( '/' . $file ), 301, 'SES old links' ) ) {
				exit;
			}
			return;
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

	/** Where a missing upload is among the old site's files, as an address path, or null. */
	public static function old_file( string $path ): ?string {
		$path = rawurldecode( $path );
		if ( ! preg_match( '#^wp-content/uploads/((?:\d{4}|rentman)/.+\.(?:' . self::FILES_OK . '))$#iD', $path, $found )
			|| preg_match( '#\.\.|/\.|\\\\|[\x00-\x1f]#', $found[1] ) ) {
			return null;
		}
		$dir  = realpath( ABSPATH . self::FILES_DIR );
		$file = $dir ? realpath( $dir . '/' . $found[1] ) : false;
		if ( ! $file || ! is_file( $file ) || ! str_starts_with( $file, $dir . '/' ) || ! is_file( $dir . '/.htaccess' ) ) {
			return null;
		}
		return self::FILES_DIR . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $found[1] ) ) );
	}

	/** Makes the folder with its lock in place, so the lock is there before any file is. */
	public function make_files_folder(): void {
		$dir  = ABSPATH . self::FILES_DIR;
		$made = md5( '0755' . self::FILES_RULES . implode( '', self::FILES_CHECK ) );
		if ( get_option( 'ses_rc_old_files' ) === $made && is_file( $dir . '/.htaccess' ) || get_transient( 'ses_rc_old_files_tried' ) === $made ) {
			return;
		}
		set_transient( 'ses_rc_old_files_tried', $made, HOUR_IN_SECONDS ); // A folder that can't be written isn't tried on every page.
		// phpcs:disable WordPress.WP.AlternativeFunctions
		if ( ! wp_mkdir_p( $dir . '/0000' ) || ! file_put_contents( $dir . '/.htaccess', self::FILES_RULES . "\n" ) ) {
			return;
		}
		foreach ( self::FILES_CHECK as $name => $content ) {
			file_put_contents( $dir . '/' . $name, $content );
			chmod( $dir . '/' . $name, 0644 );
		}
		chmod( $dir . '/.htaccess', 0644 );
		// wp_mkdir_p() copies the site folder's permissions, and cPanel's 0750 there keeps the web server out of new folders.
		chmod( $dir . '/0000', 0755 );
		chmod( $dir, 0755 );
		// phpcs:enable
		update_option( 'ses_rc_old_files', $made );
	}
}
