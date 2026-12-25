<?php
/**
 * Uninstall: removes our options, transients and order meta on every site, unless that site's
 * "Keep data" is ticked (SPEC §14). The cleanup is Lifecycle::uninstall().
 *
 * @package Performant\DeliveryDate
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// The plugin never ran on PHP older than 8.0, and its code can't parse there: leave the data in place.
if ( version_compare( PHP_VERSION, '8.0', '<' ) ) {
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\DeliveryDate\Autoloader::register( __DIR__ . '/src' );
Performant\DeliveryDate\Lifecycle::uninstall();
