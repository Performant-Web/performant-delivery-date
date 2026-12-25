<?php
/**
 * Constants PHPStan can't see (defined by WordPress at runtime).
 *
 * @package Performant\DeliveryDate
 */

define( 'WP_UNINSTALL_PLUGIN', 'performant-delivery-date-for-woocommerce/performant-delivery-date-for-woocommerce.php' );

/*
 * The few WooCommerce classes and methods Rules uses, for PHPStan only (never loaded at runtime).
 */
if ( ! class_exists( 'WC_Product' ) ) {
	// phpcs:disable
	class WC_Product {
		public function needs_shipping(): bool {
			return true;
		}
	}
	class WC_Cart {
		/** @return array<string,array<string,mixed>> */
		public function get_cart(): array {
			return array();
		}
		public function is_empty(): bool {
			return true;
		}
	}
	// phpcs:enable
}
