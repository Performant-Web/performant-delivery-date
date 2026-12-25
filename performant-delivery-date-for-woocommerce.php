<?php
/**
 * Plugin Name:       Performant Delivery Date for WooCommerce
 * Description:       Let shoppers pick a delivery or pickup date at checkout, limited by lead time, cut-off hour and closed days. Classic and block checkout.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Requires Plugins:  woocommerce
 * WC requires at least: 11.2
 * WC tested up to:     11.3
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-delivery-date-for-woocommerce
 *
 * @package Performant\DeliveryDate
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFDD_VERSION', '0.1.0' );
define( 'PERFDD_FILE', __FILE__ );
define( 'PERFDD_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\DeliveryDate\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\DeliveryDate\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\DeliveryDate\Autoloader::register( __DIR__ . '/src' );

add_action( 'plugins_loaded', array( Performant\DeliveryDate\Plugin::class, 'boot' ) );
