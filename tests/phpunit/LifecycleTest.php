<?php
/**
 * Lifecycle: the WooCommerce requirement, the notice and the feature declarations (SPEC §14).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Performant\DeliveryDate\Lifecycle;
use Performant\DeliveryDate\Limits;
use Performant\DeliveryDate\Order\Counts;
use Performant\DeliveryDate\Plugin;
use Performant\DeliveryDate\Requirements;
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

	/**
	 * WooCommerce's features controller lists the plugin as compatible with HPOS and block checkout (SPEC §14).
	 * FeaturesUtil::get_compatible_plugins_for_feature() is WooCommerce's public reader, valid after woocommerce_init.
	 */
	public function test_plugin_declares_hpos_and_block_checkout_compatibility() {
		$basename = plugin_basename( PERFDD_FILE );
		foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
			$declared = FeaturesUtil::get_compatible_plugins_for_feature( $feature );
			$this->assertContains( $basename, $declared['compatible'], "Not declared compatible with {$feature}." );
		}
	}

	/**
	 * Without WooCommerce the plugin stays inert (SPEC §14): the requirement is unmet, and with WooCommerce
	 * loaded boot wires the normal path and no notice.
	 */
	public function test_boot_takes_the_full_path_only_when_woocommerce_is_ready() {
		$this->assertNotEmpty( Requirements::woocommerce_unmet( null ) );
		$this->assertTrue( Lifecycle::ready() );
		$this->assertFalse( has_action( 'admin_notices', array( Lifecycle::class, 'render_notice' ) ) );
		$this->assertGreaterThanOrEqual( 1, did_action( 'perfdd_loaded' ) );
	}

	/**
	 * Deactivation keeps the order counts and schedules nothing: the counts go only on uninstall (SPEC §14).
	 */
	public function test_deactivation_leaves_counts_and_schedules_nothing() {
		$counts = Limits::empty_counts();
		update_option( Counts::OPTION, $counts, false );

		do_action( 'deactivate_' . plugin_basename( PERFDD_FILE ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Firing WordPress's own deactivation hook for this plugin.

		$this->assertSame( $counts, get_option( Counts::OPTION ) );
		$scheduled = array();
		foreach ( (array) _get_cron_array() as $hooks ) {
			$scheduled = array_merge( $scheduled, array_keys( $hooks ) );
		}
		$this->assertSame( array(), array_values( array_filter( $scheduled, static fn( $hook ) => str_starts_with( $hook, 'perfdd_' ) ) ) );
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

	/**
	 * The suggested privacy-policy text is on WordPress's Privacy Policy Guide after admin_init (SPEC §13, §15 question 5).
	 */
	public function test_privacy_text_is_registered_on_admin_init() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		$this->assertNotFalse( has_action( 'admin_init', array( Lifecycle::class, 'privacy_text' ) ) );

		set_current_screen( 'dashboard' ); // wp_add_privacy_policy_content() works only in wp-admin.
		remove_all_actions( 'admin_init' );
		add_action( 'admin_init', array( Lifecycle::class, 'privacy_text' ) );
		do_action( 'admin_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Firing core's hook.

		$approved = 'When you place an order and choose a delivery or pickup date, and a time window if the store asks for one, this store saves them on your order, with whether it is a delivery or a pickup. They are kept with the order for as long as the store keeps the order, and they are removed when the order is erased. No cookie or other record about you is kept for this.';
		$found    = array_filter(
			\WP_Privacy_Policy_Content::get_suggested_policy_text(),
			static function ( $entry ) {
				return 'Performant Delivery Date for WooCommerce' === $entry['plugin_name'];
			}
		);
		$this->assertCount( 1, $found );
		$this->assertStringContainsString( $approved, current( $found )['policy_text'] );
	}
}
