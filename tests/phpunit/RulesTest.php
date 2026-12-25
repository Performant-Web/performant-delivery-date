<?php
/**
 * Rules: the moment, the choice, the lead time and the offered dates (SPEC F2, F4).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use DateTimeImmutable;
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
}
