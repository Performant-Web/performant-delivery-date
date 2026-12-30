<?php
/**
 * Rules: the moment, the choice, the lead time and the offered dates (SPEC F2, F4).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use DateTimeImmutable;
use Performant\DeliveryDate\Calendar;
use Performant\DeliveryDate\Limits;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Settings;
use WP_UnitTestCase;

/**
 * Covers Rules.
 */
class RulesTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( 'perfdd_settings' );
		Rules::reset();
	}

	public function tear_down() {
		remove_all_filters( 'perfdd_now' );
		remove_all_filters( 'perfdd_item_lead_days' );
		update_option( 'timezone_string', '' );
		Rules::reset();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		parent::tear_down();
	}

	private function need_woo() {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_load_cart' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		wc_load_cart();
	}

	private function product( bool $virtual = false ) {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Thing' );
		$p->set_regular_price( '5' );
		$p->set_virtual( $virtual );
		$p->save();
		return $p;
	}

	public function test_item_lead_filter_longest_wins_and_is_clamped() {
		$this->need_woo();
		Settings::save( array( 'delivery_lead' => '2' ) );
		$a = $this->product();
		$b = $this->product();
		WC()->cart->add_to_cart( $a->get_id() );
		WC()->cart->add_to_cart( $b->get_id() );
		$items = Rules::items_needing( WC()->cart );
		$this->assertCount( 2, $items );

		$answer = 5;
		add_filter(
			'perfdd_item_lead_days',
			static function ( $days, $product ) use ( &$answer, $a ) {
				return $product->get_id() === $a->get_id() ? $answer : $days;
			},
			10,
			2
		);
		$this->assertSame( 5, Rules::cart_lead( 'delivery', $items ) );
		$answer = 99;
		$this->assertSame( 60, Rules::cart_lead( 'delivery', $items ) );
		$answer = -3;
		$this->assertSame( 2, Rules::cart_lead( 'delivery', $items ) );
	}

	public function test_now_is_store_time_ignores_bad_values_and_is_kept() {
		update_option( 'timezone_string', 'America/Toronto' );
		add_filter(
			'perfdd_now',
			static fn() => new DateTimeImmutable( '2027-03-02T00:30:00Z' )
		);
		$this->assertSame( '2027-03-01 19:30', Rules::now()->format( 'Y-m-d H:i' ) );

		remove_all_filters( 'perfdd_now' );
		Rules::reset();
		add_filter( 'perfdd_now', static fn() => '2027-01-01' );
		$this->assertInstanceOf( DateTimeImmutable::class, Rules::now() );

		remove_all_filters( 'perfdd_now' );
		Rules::reset();
		$first = Rules::now();
		add_filter( 'perfdd_now', static fn() => new DateTimeImmutable( '2030-06-01T00:00:00Z' ) );
		$this->assertSame( $first, Rules::now() );
		Rules::reset();
		$this->assertSame( '2030', Rules::now()->format( 'Y' ) );
	}

	public function test_choice_and_asking() {
		$this->assertSame( 'pickup', Rules::choice_for( array( 'local_pickup:2' ) ) );
		$this->assertSame( 'pickup', Rules::choice_for( array( 'pickup_location:0' ) ) );
		$this->assertSame( 'delivery', Rules::choice_for( array( 'flat_rate:1' ) ) );
		$this->assertSame( 'delivery', Rules::choice_for( array() ) );

		$expected = array(
			'off'      => array( false, false ),
			'delivery' => array( true, false ),
			'pickup'   => array( false, true ),
			'both'     => array( true, true ),
		);
		foreach ( $expected as $ask => $want ) {
			Settings::save( array( 'ask' => $ask ) );
			$this->assertSame( $want[0], Rules::asks_for( 'delivery' ), $ask );
			$this->assertSame( $want[1], Rules::asks_for( 'pickup' ), $ask );
		}
	}

	public function test_delivery_only_does_not_ask_for_pickup() {
		$this->need_woo();
		Settings::save( array( 'ask' => 'delivery' ) );
		WC()->cart->add_to_cart( $this->product()->get_id() );
		$this->assertFalse( Rules::needs_date( WC()->cart, 'pickup' ) );
		$this->assertTrue( Rules::needs_date( WC()->cart, 'delivery' ) );
	}

	public function test_both_with_pickup_uses_pickup_label_and_lead() {
		$this->need_woo();
		Settings::save(
			array(
				'ask'         => 'both',
				'pickup_lead' => '3',
			)
		);
		WC()->cart->add_to_cart( $this->product()->get_id() );
		$result = Rules::for_cart( WC()->cart, array( 'local_pickup:1' ) );
		$this->assertTrue( $result['ask'] );
		$this->assertSame( 'pickup', $result['choice'] );
		$this->assertSame( 'Pickup date', $result['label'] );
		$this->assertSame( 3, $result['lead'] );
		$this->assertNotNull( $result['offered'] );
	}

	public function test_virtual_cart_with_delivery_does_not_ask() {
		$this->need_woo();
		Settings::save( array( 'ask' => 'both' ) );
		WC()->cart->add_to_cart( $this->product( true )->get_id() );
		$result = Rules::for_cart( WC()->cart, array( 'flat_rate:1' ) );
		$this->assertFalse( $result['ask'] );
		$this->assertNull( $result['offered'] );
	}

	public function test_for_cart_twice_reads_the_moment_once() {
		$this->need_woo();
		Settings::save( array( 'ask' => 'both' ) );
		WC()->cart->add_to_cart( $this->product()->get_id() );
		$calls = 0;
		add_filter(
			'perfdd_now',
			static function ( $now ) use ( &$calls ) {
				++$calls;
				return $now;
			}
		);
		Rules::for_cart( WC()->cart, array( 'flat_rate:1' ) );
		Rules::for_cart( WC()->cart, array( 'flat_rate:1' ) );
		$this->assertSame( 1, $calls );
	}

	/**
	 * Delivery and pickup open Monday to Saturday on the lab clock (Tuesday 2027-03-02, 10:00 UTC).
	 *
	 * @param array<string,mixed> $extra Settings to override.
	 */
	private function limit_settings( array $extra = array() ) {
		update_option( 'timezone_string', 'UTC' );
		add_filter(
			'perfdd_now',
			static function () {
				return new DateTimeImmutable( '2027-03-02 10:00:00', wp_timezone() );
			}
		);
		Settings::save(
			array_merge(
				array(
					'ask'           => 'both',
					'delivery_days' => array( 1, 2, 3, 4, 5, 6 ),
					'pickup_days'   => array( 1, 2, 3, 4, 5, 6 ),
					'delivery_lead' => '1',
					'pickup_lead'   => '1',
					'max_days'      => '14',
				),
				$extra
			)
		);
		Rules::reset();
	}

	/**
	 * Store counts for a date.
	 *
	 * @param string      $choice 'delivery' or 'pickup'.
	 * @param string      $ymd    The date.
	 * @param string|null $slot   The window.
	 * @param int         $times  How many orders.
	 */
	private function take( string $choice, string $ymd, ?string $slot, int $times ) {
		$counts = (array) get_option( 'perfdd_counts', Limits::empty_counts() );
		for ( $i = 0; $i < $times; $i++ ) {
			$counts = Limits::add( $counts, $choice, $ymd, $slot, 1 );
		}
		update_option( 'perfdd_counts', $counts, false );
	}

	public function test_a_full_date_moves_to_full_and_pickup_is_unaffected() {
		$this->need_woo();
		$this->limit_settings( array( 'delivery_limit' => '2' ) );
		$this->take( 'delivery', '2027-03-05', null, 2 );
		$this->take( 'pickup', '2027-03-05', null, 2 );
		WC()->cart->add_to_cart( $this->product()->get_id() );

		$delivery = Rules::for_cart( WC()->cart, array( 'flat_rate:1' ) )['offered'];
		$this->assertNotContains( '2027-03-05', $delivery['dates'] );
		$this->assertSame( array( '2027-03-05' ), $delivery['full'] );
		$this->assertContains( '2027-03-04', $delivery['dates'] );

		$pickup = Rules::for_cart( WC()->cart, array( 'local_pickup:2' ) )['offered'];
		$this->assertContains( '2027-03-05', $pickup['dates'] );
		$this->assertSame( array(), $pickup['full'] );
	}

	public function test_every_date_full_gives_no_date() {
		$this->need_woo();
		$this->limit_settings( array( 'delivery_limit' => '1' ) );
		$all = Rules::for_cart( WC()->cart, array( 'flat_rate:1' ) );
		WC()->cart->add_to_cart( $this->product()->get_id() );
		$dates = Rules::for_cart( WC()->cart, array( 'flat_rate:1' ) )['offered']['dates'];
		foreach ( $dates as $ymd ) {
			$this->take( 'delivery', $ymd, null, 1 );
		}
		$offered = Rules::for_cart( WC()->cart, array( 'flat_rate:1' ) )['offered'];
		$this->assertSame( 'no_date', $offered['status'] );
		$this->assertSame( array(), $offered['dates'] );
		$this->assertSame( $dates, $offered['full'] );
	}

	public function test_a_full_window_is_left_out_on_its_date_only() {
		$this->need_woo();
		$this->limit_settings(
			array(
				'ask_slot'       => 'optional',
				'delivery_slots' => "09:00-12:00 1\n13:00-16:00",
			)
		);
		$this->take( 'delivery', '2027-03-05', '09:00-12:00', 1 );
		$this->assertSame( array( '13:00-16:00' ), Rules::windows( 'delivery', '2027-03-05' ) );
		$this->assertSame( array( '09:00-12:00', '13:00-16:00' ), Rules::windows( 'delivery', '2027-03-04' ) );
	}

	public function test_date_with_every_window_full_is_full_only_when_a_time_is_required() {
		$this->need_woo();
		$this->limit_settings(
			array(
				'ask_slot'       => 'required',
				'delivery_slots' => '09:00-12:00 1',
			)
		);
		$this->take( 'delivery', '2027-03-05', '09:00-12:00', 1 );
		WC()->cart->add_to_cart( $this->product()->get_id() );
		$offered = Rules::for_cart( WC()->cart, array( 'flat_rate:1' ) )['offered'];
		$this->assertSame( array( '2027-03-05' ), $offered['full'] );
		$this->assertNotContains( '2027-03-05', $offered['dates'] );

		$this->limit_settings( array( 'ask_slot' => 'optional' ) );
		$offered = Rules::for_cart( WC()->cart, array( 'flat_rate:1' ) )['offered'];
		$this->assertContains( '2027-03-05', $offered['dates'] );
		$this->assertSame( array(), $offered['full'] );
	}

	/** The check moment: Tuesday 2027-03-02, 10:00, in store time. */
	private function check_moment(): DateTimeImmutable {
		return new DateTimeImmutable( '2027-03-02 10:00:00', wp_timezone() );
	}

	public function test_explain_leaves_a_full_date_out_and_lists_it() {
		$this->limit_settings( array( 'delivery_limit' => '2' ) );
		$this->take( 'delivery', '2027-03-03', null, 2 );
		$r = Rules::explain( 'delivery', 1, $this->check_moment() );
		$this->assertNotContains( '2027-03-03', $r['dates'] );
		$this->assertSame(
			array(
				array(
					'date'  => '2027-03-03',
					'taken' => 2,
					'limit' => 2,
				),
			),
			$r['full']
		);
		$this->assertSame( '2027-03-04', $r['earliest'] );
		$this->assertSame( '2027-03-04', $r['first'][0] );
	}

	public function test_explain_with_no_limit_lists_nothing_full() {
		$this->limit_settings();
		$this->take( 'delivery', '2027-03-03', null, 5 );
		$r = Rules::explain( 'delivery', 1, $this->check_moment() );
		$this->assertSame( array(), $r['full'] );
		$this->assertSame( '2027-03-03', $r['earliest'] );
	}

	public function test_explain_with_every_date_full_is_no_date_with_no_earliest() {
		$this->limit_settings( array( 'delivery_limit' => '1' ) );
		$all = Rules::explain( 'delivery', 1, $this->check_moment() )['dates'];
		$this->assertNotEmpty( $all );
		foreach ( Calendar::explain( $this->check_moment(), wp_timezone(), Rules::calendar_rules( 'delivery', 1 ) )['dates'] as $ymd ) {
			$this->take( 'delivery', $ymd, null, 1 );
		}
		$r = Rules::explain( 'delivery', 1, $this->check_moment() );
		$this->assertSame( 'no_date', $r['status'] );
		$this->assertNull( $r['earliest'] );
		$this->assertSame( array(), $r['first'] );
	}

	public function test_explain_names_a_date_full_by_its_windows_only_when_a_time_is_required() {
		$this->limit_settings(
			array(
				'ask_slot'       => 'required',
				'delivery_slots' => "09:00-12:00 1\n13:00-16:00 1",
				'delivery_limit' => null,
			)
		);
		$this->take( 'delivery', '2027-03-03', '09:00-12:00', 1 );
		$this->take( 'delivery', '2027-03-03', '13:00-16:00', 1 );
		$r = Rules::explain( 'delivery', 1, $this->check_moment() );
		$this->assertSame(
			array(
				array(
					'date'  => '2027-03-03',
					'taken' => 2,
					'limit' => null,
				),
			),
			$r['full']
		);
		$this->assertSame( '2027-03-04', $r['earliest'] );
	}
}
