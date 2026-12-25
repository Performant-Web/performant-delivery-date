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
if ( ! class_exists( 'WP_CLI' ) ) {
	class WP_CLI {
		/** @param callable|array<int,string> $callable */
		public static function add_command( string $name, $callable ): void {}
		public static function line( string $message ): void {}
		public static function error( string $message ): void {}
	}
}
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
		/** @return mixed */
		public function get_meta( string $key ) {
			return '';
		}
		public function add_order_note( string $note ): int {
			return 0;
		}
		public function get_customer_note(): string {
			return '';
		}
		public function set_customer_note( string $note ): void {}
		/**
		 * @return array<int,object>
		 */
		public function get_items( string $type = 'line_item' ): array {
			return array();
		}
		public function save(): int {
			return 0;
		}
		public function get_status(): string {
			return '';
		}
		public function get_order_number(): string {
			return '';
		}
		public function get_edit_order_url(): string {
			return '';
		}
	}
	class WC_Order_Item_Shipping {
		public function get_method_id(): string {
			return '';
		}
	}
	class WC_Admin_Meta_Boxes {
		public static function add_error( string $text ): void {}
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
	 * @param array<string,mixed> $args Query args.
	 * @return object
	 */
	function wc_get_orders( array $args ) {
		return (object) array();
	}
	function wc_get_order_status_name( string $status ): string {
		return '';
	}
	function wc_get_order( int $id ): ?WC_Order {
		return null;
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

namespace Automattic\WooCommerce\Internal\DataStores\Orders {
	class OrdersTableDataStore {
		public static function get_orders_table_name(): string {
			return '';
		}
		public static function get_meta_table_name(): string {
			return '';
		}
	}
}

namespace Automattic\WooCommerce\Utilities {
	class OrderUtil {
		public static function custom_orders_table_usage_is_enabled(): bool {
			return false;
		}
	}
}
