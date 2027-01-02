<?php
/**
 * The order-placed request stays within SPEC §10's query and time budget.
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests\Checkout;

use DateTimeImmutable;
use Performant\DeliveryDate\Checkout\Validator;
use Performant\DeliveryDate\Limits;
use Performant\DeliveryDate\Order\Counts;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Settings;
use WP_UnitTestCase;

/**
 * Counts our queries from Validator::for_request() to Counts::unlock(), with and without a limit.
 */
class OrderBudgetTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( 'perfdd_settings' );
		delete_option( 'perfdd_counts' );
		update_option( 'timezone_string', 'UTC' );
		remove_all_filters( 'perfdd_now' );
		add_filter(
			'perfdd_now',
			static function () {
				return new DateTimeImmutable( '2027-03-02 10:00:00', wp_timezone() );
			}
		);
		Rules::reset();
		Validator::reset();
	}

	public function tear_down() {
		Counts::unlock();
		delete_option( 'perfdd_counts' );
		remove_all_filters( 'perfdd_now' );
		update_option( 'timezone_string', '' );
		Rules::reset();
		Validator::reset();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		parent::tear_down();
	}

	private function cart() {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_load_cart' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		wc_load_cart();
		$p = new \WC_Product_Simple();
		$p->set_name( 'Thing' );
		$p->set_regular_price( '5' );
		$p->save();
		WC()->cart->add_to_cart( $p->get_id() );
		return WC()->cart;
	}

	/**
	 * Run our part of the order-placed request and return the queries it made.
	 *
	 * @param array<string,mixed> $extra Settings to add.
	 * @param string|null         $slot  The window chosen, or null.
	 */
	private function queries( array $extra, ?string $slot = null ): int {
		Settings::save(
			array_merge(
				array(
					'ask'           => 'both',
					'delivery_days' => array( 1, 2, 3, 4, 5, 6 ),
					'delivery_lead' => '1',
					'max_days'      => '14',
				),
				$extra
			)
		);
		$cart  = $this->cart();
		$order = wc_create_order();
		$order->update_meta_data( '_perfdd_choice', 'delivery' );
		$order->update_meta_data( '_perfdd_date', '2027-03-03' );
		if ( null !== $slot ) {
			$order->update_meta_data( '_perfdd_slot', $slot );
		}
		$order->save();
		Rules::reset();
		wp_cache_flush();
		global $wpdb;
		$before = $wpdb->num_queries;
		$v      = Validator::for_request( '2027-03-03', true, $cart, array( 'flat_rate:1' ), $slot, null !== $slot );
		Counts::place( $order, true );
		Counts::unlock();
		$used = $wpdb->num_queries - $before;
		$this->assertSame( 'ok', $v['status'] );
		return $used;
	}

	public function test_date_limit_applying_costs_at_most_6_queries() {
		$n = $this->queries( array( 'delivery_limit' => '5' ) );
		$this->assertLessThanOrEqual( 6, $n, "SPEC §10: at most 6 extra queries with a limit; used $n." );
	}

	public function test_no_limit_costs_at_most_2_queries() {
		$n = $this->queries( array() );
		$this->assertLessThanOrEqual( 2, $n, "SPEC §10: at most 2 queries with no limit; used $n." );
	}

	public function test_window_limit_applying_costs_at_most_6_queries() {
		$n = $this->queries(
			array(
				'ask_slot'       => 'optional',
				'delivery_slots' => "09:00-12:00 5\n13:00-17:00",
			),
			'09:00-12:00'
		);
		$this->assertLessThanOrEqual( 6, $n, "SPEC §10: at most 6 extra queries with a window limit; used $n." );
	}

	public function test_count_check_takes_at_most_2_ms() {
		$counts = Limits::add( Limits::empty_counts(), 'delivery', '2027-03-03', '09:00-12:00', 3 );
		$slots  = array(
			array(
				'from'  => '09:00',
				'to'    => '12:00',
				'limit' => 5,
			),
		);
		$times  = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$t = hrtime( true );
			Limits::date_full( $counts, 'delivery', '2027-03-03', 5 );
			Limits::open_slots( $counts, 'delivery', '2027-03-03', $slots );
			$times[] = ( hrtime( true ) - $t ) / 1e6;
		}
		sort( $times );
		$this->assertLessThanOrEqual( 2.0, $times[2], 'SPEC §10: the count check takes at most 2 ms of our code.' );
	}
}
