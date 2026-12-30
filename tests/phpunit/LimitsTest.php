<?php
/**
 * Limits: the count arithmetic and the full test for a date and a window (SPEC F11).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use DateTimeImmutable;
use Performant\DeliveryDate\Limits;
use PHPUnit\Framework\TestCase;

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- the counts shapes are written on one line so each case reads as one value.
/**
 * Covers Limits without WordPress loaded.
 */
class LimitsTest extends TestCase {

	public function test_empty_counts_is_readable() {
		$this->assertSame( array( 'v' => 1, 'delivery' => array(), 'pickup' => array() ), Limits::empty_counts() );
		$this->assertTrue( Limits::readable( Limits::empty_counts() ) );
	}

	public function test_two_adds_on_a_date_give_two_and_the_full_test() {
		$counts = Limits::add( Limits::empty_counts(), 'delivery', '2027-03-05', null, 1 );
		$counts = Limits::add( $counts, 'delivery', '2027-03-05', null, 1 );
		$this->assertSame( 2, $counts['delivery']['2027-03-05']['date'] );
		$this->assertTrue( Limits::date_full( $counts, 'delivery', '2027-03-05', 2 ) );
		$this->assertFalse( Limits::date_full( $counts, 'delivery', '2027-03-05', 3 ) );
		$this->assertFalse( Limits::date_full( $counts, 'delivery', '2027-03-05', null ) );
	}

	public function test_window_limit_applies_only_to_that_window_and_date() {
		$counts = Limits::add( Limits::empty_counts(), 'delivery', '2027-03-05', '09:00-12:00', 1 );
		$this->assertTrue( Limits::slot_full( $counts, 'delivery', '2027-03-05', '09:00-12:00', 1 ) );
		$this->assertFalse( Limits::slot_full( $counts, 'delivery', '2027-03-05', '13:00-16:00', 1 ) );
		$this->assertFalse( Limits::slot_full( $counts, 'delivery', '2027-03-06', '09:00-12:00', 1 ) );
		$this->assertFalse( Limits::slot_full( $counts, 'delivery', '2027-03-05', '09:00-12:00', null ) );
	}

	public function test_minus_one_on_zero_stays_absent() {
		$counts = Limits::add( Limits::empty_counts(), 'delivery', '2027-03-05', '09:00-12:00', -1 );
		$this->assertSame( Limits::empty_counts(), $counts );
	}

	public function test_an_entry_that_reaches_zero_is_removed() {
		$counts = Limits::add( Limits::empty_counts(), 'delivery', '2027-03-05', '09:00-12:00', 1 );
		$counts = Limits::add( $counts, 'delivery', '2027-03-05', '09:00-12:00', -1 );
		$this->assertSame( Limits::empty_counts(), $counts );
	}

	public function test_move_takes_one_from_the_old_place_and_adds_one_to_the_new() {
		$counts = Limits::add( Limits::empty_counts(), 'delivery', '2027-03-05', '09:00-12:00', 1 );
		$moved  = Limits::move( $counts, 'delivery', '2027-03-05', '09:00-12:00', '2027-03-06', '13:00-16:00' );
		$this->assertSame( array( '2027-03-06' => array( 'date' => 1, 'slots' => array( '13:00-16:00' => 1 ) ) ), $moved['delivery'] );
	}

	public function test_move_with_no_old_place_only_adds() {
		$added = Limits::move( Limits::empty_counts(), 'pickup', null, null, '2027-03-06', null );
		$this->assertSame( array( '2027-03-06' => array( 'date' => 1, 'slots' => array() ) ), $added['pickup'] );
	}

	public function test_prune_drops_dates_before_today_and_keeps_today() {
		$counts = Limits::add( Limits::empty_counts(), 'delivery', '2027-03-04', null, 1 );
		$counts = Limits::add( $counts, 'delivery', '2027-03-05', null, 1 );
		$this->assertSame( array( '2027-03-05' ), array_keys( Limits::prune( $counts, '2027-03-05' )['delivery'] ) );
	}

	public function test_prune_keeps_the_1830_earliest_dates() {
		$counts = Limits::empty_counts();
		$start  = new DateTimeImmutable( '2027-03-05' );
		for ( $i = 0; $i < 1900; $i++ ) {
			$counts = Limits::add( $counts, 'delivery', $start->modify( "+$i days" )->format( 'Y-m-d' ), null, 1 );
		}
		$keys = array_keys( Limits::prune( $counts, '2027-03-05' )['delivery'] );
		$this->assertCount( 1830, $keys );
		$this->assertSame( '2027-03-05', $keys[0] );
		$this->assertSame( $start->modify( '+1829 days' )->format( 'Y-m-d' ), $keys[1829] );
	}

	public function test_prune_counts_a_date_on_both_choices_once() {
		$counts = Limits::empty_counts();
		$start  = new DateTimeImmutable( '2027-03-05' );
		for ( $i = 0; $i < 1200; $i++ ) {
			$counts = Limits::add( $counts, 'delivery', $start->modify( "+$i days" )->format( 'Y-m-d' ), null, 1 );
		}
		for ( $i = 1000; $i < 2000; $i++ ) {
			$counts = Limits::add( $counts, 'pickup', $start->modify( "+$i days" )->format( 'Y-m-d' ), null, 1 );
		}
		$pruned = Limits::prune( $counts, '2027-03-05' );
		$this->assertCount( 1830, array_keys( $pruned['delivery'] + $pruned['pickup'] ) );
		$this->assertCount( 1200, $pruned['delivery'] );
		$this->assertCount( 830, $pruned['pickup'] );
		$this->assertSame( $start->modify( '+1829 days' )->format( 'Y-m-d' ), array_key_last( $pruned['pickup'] ) );
	}

	public function test_readable_rejects_bad_shapes() {
		$this->assertFalse( Limits::readable( 'x' ) );
		$good = Limits::add( Limits::empty_counts(), 'delivery', '2027-03-05', null, 1 );
		$this->assertTrue( Limits::readable( $good ) );
		unset( $good['v'] );
		$this->assertFalse( Limits::readable( $good ) );
		$this->assertFalse( Limits::readable( array( 'v' => 1, 'delivery' => array( '2027-02-30' => array( 'date' => 1, 'slots' => array() ) ), 'pickup' => array() ) ) );
		$this->assertFalse( Limits::readable( array( 'v' => 1, 'delivery' => array( '2027-03-05' => array( 'date' => -1, 'slots' => array() ) ), 'pickup' => array() ) ) );
	}

	public function test_any_is_false_for_defaults_and_true_for_each_limit() {
		$defaults = array(
			'delivery_limit' => '',
			'pickup_limit'   => '',
			'delivery_slots' => array(),
			'pickup_slots'   => array(),
		);
		$this->assertFalse( Limits::any( $defaults ) );
		$this->assertTrue( Limits::any( array_replace( $defaults, array( 'delivery_limit' => 1 ) ) ) );
		$this->assertTrue( Limits::any( array_replace( $defaults, array( 'pickup_limit' => 1 ) ) ) );
		$this->assertTrue( Limits::any( array_replace( $defaults, array( 'pickup_slots' => array( array( 'from' => '09:00', 'to' => '12:00', 'days' => array(), 'limit' => 5 ) ) ) ) ) );
	}

	public function test_open_slots_leaves_out_full_windows_and_the_smaller_limit_applies() {
		$counts = Limits::add( Limits::empty_counts(), 'delivery', '2027-03-05', '09:00-12:00', 1 );
		$counts = Limits::add( $counts, 'delivery', '2027-03-05', '13:00-16:00', 1 );
		$slots  = array(
			array( 'from' => '09:00', 'to' => '12:00', 'days' => array(), 'limit' => 1 ),
			array( 'from' => '13:00', 'to' => '16:00', 'days' => array(), 'limit' => 5 ),
			array( 'from' => '13:00', 'to' => '16:00', 'days' => array(), 'limit' => 1 ),
			array( 'from' => '17:00', 'to' => '18:00', 'days' => array() ),
			array( 'from' => '18:00', 'to' => '19:00', 'days' => array(), 'limit' => 2 ),
		);
		$this->assertSame( array( '17:00-18:00', '18:00-19:00' ), Limits::open_slots( $counts, 'delivery', '2027-03-05', $slots ) );
	}

	public function test_open_slots_treats_a_zero_or_empty_limit_as_no_limit() {
		$counts = Limits::add( Limits::empty_counts(), 'delivery', '2027-03-05', '09:00-12:00', 1 );
		$counts = Limits::add( $counts, 'delivery', '2027-03-05', '09:00-12:00', 1 );
		$counts = Limits::add( $counts, 'delivery', '2027-03-05', '09:00-12:00', 1 );
		$counts = Limits::add( $counts, 'delivery', '2027-03-05', '09:00-12:00', 1 );
		$counts = Limits::add( $counts, 'delivery', '2027-03-05', '09:00-12:00', 1 );
		$zero   = array( array( 'from' => '09:00', 'to' => '12:00', 'days' => array(), 'limit' => 0 ) );
		$empty  = array( array( 'from' => '09:00', 'to' => '12:00', 'days' => array(), 'limit' => '' ) );
		$this->assertSame( array( '09:00-12:00' ), Limits::open_slots( $counts, 'delivery', '2027-03-05', $zero ) );
		$this->assertSame( array( '09:00-12:00' ), Limits::open_slots( $counts, 'delivery', '2027-03-05', $empty ) );
	}

	public function test_open_slots_still_leaves_out_a_window_at_limit_one() {
		$counts = Limits::add( Limits::empty_counts(), 'delivery', '2027-03-05', '09:00-12:00', 1 );
		$slots  = array( array( 'from' => '09:00', 'to' => '12:00', 'days' => array(), 'limit' => 1 ) );
		$this->assertSame( array(), Limits::open_slots( $counts, 'delivery', '2027-03-05', $slots ) );
	}

	public function test_source_is_pure() {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Limits.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		foreach ( array( 'apply_filters', 'get_option', 'wp_', '__(' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $src );
		}
	}
}
