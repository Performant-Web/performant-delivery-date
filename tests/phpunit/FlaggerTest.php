<?php
/**
 * Flagger: orders whose date is no longer open (SPEC F7).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use DateTimeImmutable;
use Performant\DeliveryDate\ClosedDates;
use Performant\DeliveryDate\Flagger;
use Performant\DeliveryDate\Order\Display;
use Performant\DeliveryDate\Rules;
use WC_Order;
use WP_UnitTestCase;

/**
 * Covers Flagger.
 */
class FlaggerTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		delete_option( ClosedDates::OPTION );
		add_filter( 'perfdd_now', static fn() => new DateTimeImmutable( '2027-03-01 10:00', wp_timezone() ) );
		Rules::reset();
	}

	public function tear_down() {
		remove_all_filters( 'perfdd_now' );
		Rules::reset();
		delete_option( 'woocommerce_custom_orders_table_enabled' );
		delete_option( ClosedDates::OPTION );
		parent::tear_down();
	}

	/**
	 * The two storages.
	 *
	 * @return array<string,array{string}>
	 */
	public function storages(): array {
		return array(
			'HPOS'  => array( 'yes' ),
			'posts' => array( 'no' ),
		);
	}

	/**
	 * Make an order.
	 *
	 * @param string $hpos   Whether HPOS is on.
	 * @param string $status Order status.
	 * @param string $date   The _perfdd_date.
	 */
	private function order( string $hpos, string $status, string $date ): WC_Order {
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos );
		$order = wc_create_order();
		$order->set_status( $status );
		$order->update_meta_data( '_perfdd_date', $date );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * A date closed later is flagged and left alone.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_a_date_closed_later_is_flagged_and_left_alone( string $hpos ) {
		$order = $this->order( $hpos, 'processing', '2027-03-05' );
		$this->assertFalse( Flagger::is_flagged( $order ) );
		$this->assertSame( 0, Flagger::find()['count'] );

		update_option(
			ClosedDates::OPTION,
			array(
				array(
					'from'   => '2027-03-05',
					'to'     => '2027-03-05',
					'yearly' => false,
				),
			)
		);
		$this->assertTrue( Flagger::is_flagged( $order ) );
		$found = Flagger::find();
		$this->assertSame( 1, $found['count'] );
		$this->assertSame( $order->get_id(), $found['orders'][0]->get_id() );
		$this->assertSame( '2027-03-05', wc_get_order( $order->get_id() )->get_meta( '_perfdd_date' ) );
	}

	/**
	 * Past dates flag only Processing and On hold.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_past_is_flagged_only_for_processing_and_on_hold( string $hpos ) {
		$past      = $this->order( $hpos, 'processing', '2027-02-27' );
		$done      = $this->order( $hpos, 'completed', '2027-02-27' );
		$open_hold = $this->order( $hpos, 'on-hold', '2027-03-10' );
		$this->assertTrue( Flagger::is_flagged( $past ) );
		$this->assertFalse( Flagger::is_flagged( $done ) );
		$this->assertFalse( Flagger::is_flagged( $open_hold ) );
		$this->assertSame( 1, Flagger::find()['count'] );
	}

	/**
	 * Count all, list twenty.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_find_counts_all_and_returns_twenty_by_date_then_id( string $hpos ) {
		$ids = array();
		for ( $i = 0; $i < 25; $i++ ) {
			$day   = sprintf( '2027-02-%02d', 1 + ( $i % 5 ) );
			$ids[] = array( $day, $this->order( $hpos, 'processing', $day )->get_id() );
		}
		sort( $ids );
		$found = Flagger::find();
		$this->assertSame( 25, $found['count'] );
		$this->assertCount( 20, $found['orders'] );
		$this->assertSame( array_column( array_slice( $ids, 0, 20 ), 1 ), array_map( static fn( $o ) => $o->get_id(), $found['orders'] ) );
	}

	public function test_the_column_cell_shows_the_flag_only_when_flagged() {
		$flagged = $this->order( 'no', 'processing', '2027-02-27' );
		$fine    = $this->order( 'no', 'processing', '2027-03-10' );
		ob_start();
		Display::render_hpos_cell( 'perfdd_date', $flagged );
		$this->assertStringContainsString( 'Date no longer open', (string) ob_get_clean() );
		ob_start();
		Display::render_hpos_cell( 'perfdd_date', $fine );
		$this->assertStringNotContainsString( 'Date no longer open', (string) ob_get_clean() );
	}
}
