<?php
/**
 * Smoke test: the plugin bootstraps inside WordPress.
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use Performant\DeliveryDate\Plugin;
use WP_UnitTestCase;

/**
 * Covers the bootstrap file.
 */
class PluginLoadsTest extends WP_UnitTestCase {

	public function test_constants_are_defined() {
		$this->assertTrue( defined( 'PERFDD_VERSION' ) );
		$this->assertTrue( defined( 'PERFDD_FILE' ) );
		$this->assertTrue( defined( 'PERFDD_DIR' ) );
		$this->assertFileExists( PERFDD_FILE );
	}

	public function test_version_constant_matches_the_header_and_the_readme() {
		$data = get_plugin_data( PERFDD_FILE, false, false );
		$this->assertSame( $data['Version'], PERFDD_VERSION );
		$this->assertStringContainsString( 'Stable tag: ' . PERFDD_VERSION . "\n", (string) file_get_contents( PERFDD_DIR . '/readme.txt' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
	}

	public function test_classes_autoload() {
		$this->assertTrue( class_exists( Plugin::class ) );
	}

	public function test_boot_runs_once() {
		// Without WooCommerce, boot() stops before perfdd_loaded by design (Lifecycle::ready()).
		if ( ! defined( 'WC_VERSION' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		Plugin::boot();
		$this->assertSame( 1, did_action( 'perfdd_loaded' ) );
	}
}
