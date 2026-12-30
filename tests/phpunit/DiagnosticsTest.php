<?php
/**
 * Diagnostics: the block has the versions, settings and status, and no shopper data (SPEC F8).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use Performant\DeliveryDate\Admin\Screen;
use Performant\DeliveryDate\ClosedDates;
use Performant\DeliveryDate\Diagnostics;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Settings;
use Performant\DeliveryDate\Status;
use WP_UnitTestCase;

/**
 * Covers Diagnostics.
 */
class DiagnosticsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( ClosedDates::OPTION );
		delete_option( 'perfdd_status' );
		Rules::reset();
	}

	public function tear_down() {
		delete_option( 'perfdd_status' );
		delete_option( ClosedDates::OPTION );
		Rules::reset();
		parent::tear_down();
	}

	public function test_text_has_versions_settings_and_status(): void {
		update_option( Settings::OPTION, array( 'ask' => 'both' ) );
		update_option(
			ClosedDates::OPTION,
			array(
				array(
					'from'   => '2030-01-01',
					'to'     => '',
					'yearly' => true,
				),
			)
		);
		$text = Diagnostics::text();
		$this->assertStringContainsString( 'WordPress: ' . get_bloginfo( 'version' ), $text );
		$this->assertStringContainsString( 'PHP: ' . PHP_VERSION, $text );
		$this->assertStringContainsString( 'WooCommerce: ' . WC_VERSION, $text );
		$this->assertStringContainsString( 'Plugin version: ' . PERFDD_VERSION, $text );
		$this->assertStringContainsString( 'Time zone: ' . wp_timezone_string(), $text );
		foreach ( array_keys( Settings::all() ) as $key ) {
			$this->assertStringContainsString( 'Setting ' . $key . ':', $text );
		}
		$this->assertStringContainsString( 'Closed dates (entries): 1', $text );
		foreach ( Status::lines() as $line ) {
			$this->assertStringContainsString( $line['text'], $text );
		}
	}

	public function test_text_has_the_limit_rows_and_no_order_data(): void {
		update_option(
			Settings::OPTION,
			array(
				'ask'            => 'both',
				'delivery_limit' => 8,
				'delivery_slots' => array(
					array(
						'from'  => '09:00',
						'to'    => '12:00',
						'days'  => array( 1, 2 ),
						'limit' => 5,
					),
				),
			)
		);
		update_option(
			'perfdd_counts',
			array(
				'v'        => 1,
				'delivery' => array(
					'2027-03-05' => array(
						'date'  => 3,
						'slots' => array(),
					),
				),
				'pickup'   => array(),
			)
		);
		update_option(
			'perfdd_status',
			array(
				'counts_rebuilt' => Rules::now()->format( 'Y-m-d' ),
				'missing'        => array(
					array(
						'order'  => 98765,
						'reason' => 'lock_busy',
						'at'     => Rules::now()->format( 'Y-m-d' ),
					),
				),
			)
		);
		$text = Diagnostics::text();
		$this->assertStringContainsString( 'Setting delivery_limit: 8', $text );
		$this->assertStringContainsString( 'Setting pickup_limit: none', $text );
		$this->assertStringContainsString( '09:00-12:00 Mon,Tue 5', $text );
		$this->assertStringContainsString( 'Order counts (dates): 1', $text );
		$this->assertStringContainsString( 'Order counts rebuilt: ' . Rules::now()->format( 'Y-m-d' ), $text );
		$this->assertStringContainsString( 'Orders without the limit check, 30 days: lock_busy: 1', $text );
		$this->assertStringNotContainsString( '98765', $text );
		$this->assertStringNotContainsString( '2027-03-05', $text );
		delete_option( 'perfdd_counts' );
		delete_option( 'perfdd_status' );
		$text = Diagnostics::text();
		$this->assertStringContainsString( 'Order counts (dates): 0', $text );
		$this->assertStringContainsString( 'Order counts rebuilt: never', $text );
	}

	public function test_text_has_no_shopper_data(): void {
		$order = wc_create_order();
		$order->set_billing_email( 'shopper@example.com' );
		$order->set_billing_last_name( 'Quixley' );
		$order->update_meta_data( '_perfdd_date', '2027-03-02' );
		$order->save();
		update_option(
			'perfdd_status',
			array(
				'missing' => array(
					array(
						'order'  => $order->get_id(),
						'reason' => 'no_date',
						'at'     => Rules::now()->format( 'Y-m-d' ),
					),
					array(
						'order'  => $order->get_id() + 1,
						'reason' => 'slot_not_loaded',
						'at'     => Rules::now()->format( 'Y-m-d' ),
					),
				),
			)
		);
		$text = Diagnostics::text();
		$this->assertStringNotContainsString( 'shopper@example.com', $text );
		$this->assertStringNotContainsString( 'Quixley', $text );
		$this->assertStringNotContainsString( '#' . $order->get_id(), $text );
		$this->assertStringContainsString( 'no_date: 1', $text );
		$this->assertStringContainsString( 'not_loaded: 0', $text );
		$this->assertStringContainsString( 'Orders without a time, 30 days: slot_not_loaded: 1', $text );
	}

	public function test_site_health_section_matches_fields(): void {
		add_filter( 'debug_information', array( Diagnostics::class, 'site_health' ) );
		$info    = apply_filters( 'debug_information', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook.
		$section = $info['performant-delivery-date'];
		$this->assertSame( 'Performant Delivery Date', $section['label'] );
		$expected = array();
		foreach ( Diagnostics::fields() as $n => $field ) {
			$expected[ 'perfdd_' . $n ] = array(
				'label' => $field['label'],
				'value' => $field['value'],
			);
		}
		$this->assertSame( $expected, $section['fields'] );
		$this->assertArrayNotHasKey( 'private', $section );
	}

	public function test_home_url_is_scheme_and_host_only(): void {
		$filter = static fn() => 'https://shop.example.com/store/en';
		add_filter( 'home_url', $filter );
		$text   = Diagnostics::text();
		remove_filter( 'home_url', $filter );
		$this->assertStringContainsString( "Home URL: https://shop.example.com\n", $text );
		$this->assertStringNotContainsString( '/store', $text );
	}

	public function test_enqueue_only_on_our_screen(): void {
		Screen::$hook = 'woocommerce_page_perfdd';
		foreach ( array( 'index.php', 'edit.php' ) as $hook ) {
			Diagnostics::enqueue( $hook );
			$this->assertFalse( wp_script_is( 'perfdd-admin-diagnostics', 'enqueued' ) );
		}
		Diagnostics::enqueue( 'woocommerce_page_perfdd' );
		$this->assertTrue( wp_script_is( 'perfdd-admin-diagnostics', 'enqueued' ) );
		wp_dequeue_script( 'perfdd-admin-diagnostics' );
		Screen::$hook = '';
	}
}
