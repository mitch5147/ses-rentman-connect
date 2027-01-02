<?php
/**
 * Replaces WooCommerce's checkout/thankyou.php for hire bookings. See SES_RC_Thanks.
 *
 * @var WC_Order $order
 */

defined( 'ABSPATH' ) || exit;

SES_RC_Thanks::render( $order );
