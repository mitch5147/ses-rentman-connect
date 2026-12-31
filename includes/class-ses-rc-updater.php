<?php
/**
 * Updates from GitHub releases, through WordPress's normal plugin updates.
 *
 * - Off until a repository is set (SES_RC_UPDATE_REPO below, or the same constant in wp-config.php).
 * - Reads only the public "latest release" of that repository. No token, nothing sent from the site.
 * - Only installs a package from that repository's own release downloads.
 * - Whether it installs by itself is WordPress's per-plugin "Enable auto-updates" switch on the
 *   Plugins screen: on for the test site, off on the live site (update by hand after testing).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Updater {

	const ASSET     = 'ses-rentman-connect.zip';
	const CACHE_KEY = 'ses_rc_update_info';

	private string $repo;
	private string $basename;

	public function __construct( string $repo, string $plugin_file ) {
		$this->repo     = $repo;
		$this->basename = plugin_basename( $plugin_file );
	}

	public function register(): void {
		if ( ! preg_match( '~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~', $this->repo ) ) {
			return; // Not set up: no update checks at all.
		}
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject' ) );
		add_filter( 'plugins_api', array( $this, 'details' ), 20, 3 );
		add_action( 'upgrader_process_complete', static fn() => delete_site_transient( self::CACHE_KEY ) );
	}

	/**
	 * Latest release info, cached for 6 hours.
	 *
	 * @return array{version:string,package:string,notes:string,url:string}|null
	 */
	public function latest(): ?array {
		$cached = get_site_transient( self::CACHE_KEY );
		if ( is_array( $cached ) ) {
			return $cached['version'] ? $cached : null;
		}

		$info     = array(
			'version' => '',
			'package' => '',
			'notes'   => '',
			'url'     => '',
		);
		$response = wp_remote_get(
			'https://api.github.com/repos/' . $this->repo . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => array( 'Accept' => 'application/vnd.github+json' ),
			)
		);

		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$release = json_decode( wp_remote_retrieve_body( $response ), true );
			$version = ltrim( (string) ( $release['tag_name'] ?? '' ), 'vV' );
			$prefix  = 'https://github.com/' . $this->repo . '/releases/download/';
			foreach ( (array) ( $release['assets'] ?? array() ) as $asset ) {
				$url = (string) ( $asset['browser_download_url'] ?? '' );
				if ( self::ASSET === ( $asset['name'] ?? '' ) && str_starts_with( $url, $prefix ) ) {
					$info['package'] = $url;
				}
			}
			if ( preg_match( '/^\d+\.\d+\.\d+$/', $version ) && '' !== $info['package'] && empty( $release['draft'] ) && empty( $release['prerelease'] ) ) {
				$info['version'] = $version;
				$info['notes']   = (string) ( $release['body'] ?? '' );
				$info['url']     = (string) ( $release['html_url'] ?? '' );
			}
		}

		// Cache failures too (shorter), so a GitHub outage never slows the admin.
		set_site_transient( self::CACHE_KEY, $info, $info['version'] ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
		return $info['version'] ? $info : null;
	}

	public function inject( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}
		$latest = $this->latest();
		$item   = (object) array(
			'id'          => $this->basename,
			'slug'        => dirname( $this->basename ),
			'plugin'      => $this->basename,
			'new_version' => $latest['version'] ?? SES_RC_VERSION,
			'url'         => $latest['url'] ?? '',
			'package'     => $latest['package'] ?? '',
		);
		if ( $latest && version_compare( $latest['version'], SES_RC_VERSION, '>' ) ) {
			$transient->response[ $this->basename ] = $item;
		} else {
			// Listed as up to date, so WordPress shows the auto-update switch for it.
			$transient->no_update[ $this->basename ] = $item;
		}
		return $transient;
	}

	public function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || dirname( $this->basename ) !== ( $args->slug ?? '' ) ) {
			return $result;
		}
		$latest = $this->latest();
		return (object) array(
			'name'          => 'SES Rentman Connect',
			'slug'          => dirname( $this->basename ),
			'version'       => $latest['version'] ?? SES_RC_VERSION,
			'download_link' => $latest['package'] ?? '',
			'sections'      => array(
				'changelog' => nl2br( esc_html( $latest['notes'] ?? '' ) ),
			),
		);
	}
}
