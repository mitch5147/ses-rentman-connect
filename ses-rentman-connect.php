<?php
/**
 * Plugin Name:       SES Rentman Connect
 * Description:       Connects the Sydney Event Services shop to Rentman: product sync into WooCommerce and hire requests into Rentman (test mode by default).
 * Version:           0.36.0
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Author:            Sydney Event Services
 * License:           GPL-2.0-or-later
 * Text Domain:       ses-rentman-connect
 * WC requires at least: 8.9
 *
 * The Rentman API token is pasted on WooCommerce > Rentman Connect and stored encrypted.
 * It is never shown again. Alternatively define it in wp-config.php, which then wins:
 *     define( 'SES_RENTMAN_TOKEN', 'your-token-here' );
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SES_RC_VERSION', '0.36.0' );
define( 'SES_RC_DIR', plugin_dir_path( __FILE__ ) );

require_once SES_RC_DIR . 'includes/class-ses-rc-settings.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-token.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-api.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-words.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-sync.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-shop.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-email.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-accounts.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-account-home.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-my-details.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-signin.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-signin-admin.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-requests.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-guest.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-guard.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-thanks.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-wallets.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-places.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-delivery.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-terms.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-watch.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-job-info.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-invoice-check.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-staff.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-stats.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-source.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-shop-pages.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-ai.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-old-links.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-admin.php';
require_once SES_RC_DIR . 'includes/class-ses-rc-updater.php';

// GitHub repository that publishes releases ("owner/name"). Empty = no update checks.
if ( ! defined( 'SES_RC_UPDATE_REPO' ) ) {
	define( 'SES_RC_UPDATE_REPO', 'mitch5147/ses-rentman-connect' );
}

// Declare compatibility with WooCommerce's order storage and block checkout.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		$api  = new SES_RC_API();
		$sync = null;

		if ( class_exists( 'WooCommerce' ) ) {
			$sync = new SES_RC_Sync( $api );
			$sync->register();
			( new SES_RC_Words() )->register();
			( new SES_RC_Shop() )->register();
			( new SES_RC_Email() )->register();
			( new SES_RC_Accounts() )->register();
			( new SES_RC_Account_Home() )->register();
			( new SES_RC_My_Details() )->register();
			( new SES_RC_Signin() )->register();
			$requests = new SES_RC_Requests( $api );
			$requests->register();
			$guest = new SES_RC_Guest( $requests );
			$guest->register();
			( new SES_RC_Guard() )->register();
			$job_info = new SES_RC_Job_Info( $api );
			$job_info->register();
			( new SES_RC_Invoice_Check( $job_info ) )->register();
			( new SES_RC_Staff( $guest, $job_info ) )->register();
			( new SES_RC_Thanks() )->register();
			( new SES_RC_Wallets() )->register();
			( new SES_RC_Places() )->register();
			( new SES_RC_Delivery() )->register();
			( new SES_RC_Terms() )->register();
			( new SES_RC_Watch( $api ) )->register();
			( new SES_RC_Stats() )->register();
			( new SES_RC_Source() )->register();
			( new SES_RC_Shop_Pages() )->register();
			( new SES_RC_Ai() )->register();
		}

		( new SES_RC_Old_Links() )->register();

		if ( is_admin() ) {
			( new SES_RC_Admin( $api, $sync ) )->register();
			( new SES_RC_Signin_Admin() )->register();
		}

		( new SES_RC_Updater( (string) SES_RC_UPDATE_REPO, __FILE__ ) )->register();
	}
);

register_deactivation_hook( __FILE__, array( 'SES_RC_Sync', 'unschedule' ) );
