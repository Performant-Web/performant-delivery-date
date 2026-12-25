<?php
/**
 * Lifecycle: the WooCommerce requirement, the notice and the feature declarations (SPEC §14).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use Performant\DeliveryDate\Lifecycle;
use Performant\DeliveryDate\Plugin;
use WP_UnitTestCase;

/**
 * Covers Lifecycle. Needs WooCommerce in the test site (bin/dev up with WOOCOMMERCE=on); skips without it.
 */
class LifecycleTest extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		if ( ! defined( 'WC_VERSION' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
	}

	public function test_woocommerce_version_is_read_from_wc_version() {
		$this->assertSame( WC_VERSION, Lifecycle::woocommerce_version() );
	}

	public function test_ready_when_woocommerce_is_loaded() {
		$this->assertTrue( Lifecycle::ready() );
	}

	public function test_notice_escapes_the_message_and_carries_the_marker() {
		$html = Lifecycle::notice_html( array( '<b>needs</b> WooCommerce' ) );
		$this->assertStringContainsString( 'data-perfdd-notice', $html );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( '&lt;b&gt;needs&lt;/b&gt; WooCommerce', $html );
		$this->assertStringNotContainsString( '<b>', $html );
	}

	public function test_notice_is_silent_off_the_plugins_screen() {
		set_current_screen( 'dashboard' );
		$this->expectOutputString( '' );
		Lifecycle::render_notice();
	}

	public function test_boot_writes_no_options() {
		$before = $this->perfdd_option_names();
		Plugin::boot();
		$this->assertSame( $before, $this->perfdd_option_names() );
	}

	/**
	 * Names of every option starting with perfdd_.
	 *
	 * @return string[]
	 */
	private function perfdd_option_names() {
		global $wpdb;
		// Reads the options table directly to see every perfdd_ row, including ones no API exposes; a test, so no cache.
		return $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'perfdd\\_%' ORDER BY option_name" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Constant table name and pattern.
	}
}
