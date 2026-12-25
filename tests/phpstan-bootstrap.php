<?php
/**
 * Constants PHPStan can't see (defined by WordPress at runtime).
 *
 * @package Performant\DeliveryDate
 */

// phpcs:disable
namespace {
define( 'WP_UNINSTALL_PLUGIN', 'performant-delivery-date-for-woocommerce/performant-delivery-date-for-woocommerce.php' );

/*
 * The few WooCommerce classes and methods Rules uses, for PHPStan only (never loaded at runtime).
 */
if ( ! class_exists( 'WC_Product' ) ) {
	class WC_Product {
		public function needs_shipping(): bool {
			return true;
		}
	}
	class WC_Order {
		public function get_id(): int {
			return 0;
		}
		/** @param mixed $value */
		public function update_meta_data( string $key, $value ): void {}
		public function add_order_note( string $note ): int {
			return 0;
		}
		public function save(): int {
			return 0;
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
}

	/**
	 * @param array<string,mixed> $options
	 * @return \WP_Error|void
	 */
	function woocommerce_register_additional_checkout_field( $options ) {}

	/**
	 * @param array<string,mixed> $args
	 * @return void
	 */
	function woocommerce_store_api_register_endpoint_data( $args ) {}
}

/*
 * The WooCommerce Blocks classes Checkout\Blocks uses, for PHPStan only.
 */
namespace Automattic\WooCommerce\Blocks\Domain\Services {
	class CheckoutFields {
		/** @return array<string,array<string,mixed>> */
		public function get_additional_fields() {
			return array();
		}
		/** @param array<string,mixed>|string $field */
		public function is_conditional_field( $field ): bool {
			return false;
		}
	}
}

namespace Automattic\WooCommerce\Blocks {
	class Package {
		public static function container(): Container {
			return new Container();
		}
	}
	class Container {
		/** @return \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields */
		public function get( string $id ) {
			return new Domain\Services\CheckoutFields();
		}
	}
}

namespace Automattic\WooCommerce\StoreApi\Schemas\V1 {
	class CartSchema {
		const IDENTIFIER = 'cart';
	}
}
