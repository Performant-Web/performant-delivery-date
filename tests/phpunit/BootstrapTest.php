<?php
/**
 * What the PHPUnit bootstrap sets up before any test runs.
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use WP_UnitTestCase;

/**
 * The HPOS order tables are real tables, so MySQL can run WooCommerce's queries on them (they join the
 * addresses table twice, which MySQL refuses on a temporary table).
 */
class BootstrapTest extends WP_UnitTestCase {

	/**
	 * SHOW TABLES doesn't list temporary tables, so a listed table is a real one.
	 */
	public function test_hpos_tables_are_real_tables(): void {
		global $wpdb;
		if ( ! function_exists( 'wc_get_container' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		foreach ( array( 'wc_orders', 'wc_order_addresses', 'wc_orders_meta' ) as $table ) {
			$name = $wpdb->prefix . $table;
			$this->assertSame( $name, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ), "$name is a real table." ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}
}
