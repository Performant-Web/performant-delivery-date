<?php
/**
 * ClosedDates: storage, checks and expansion (SPEC F1).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use Performant\DeliveryDate\ClosedDates;
use WP_UnitTestCase;

/**
 * Covers ClosedDates.
 */
class ClosedDatesTest extends WP_UnitTestCase {

	private function row( string $from, string $to = '', bool $yearly = false ): array {
		return array(
			'from'   => $from,
			'to'     => $to,
			'yearly' => $yearly,
		);
	}

	public function test_new_year_range_every_year() {
		$this->assertSame( array(), ClosedDates::save( array( $this->row( '2027-12-24', '2028-01-02', true ) ) ) );
		$all = ClosedDates::all();
		foreach ( array( '2027-12-24', '2028-12-25', '2029-01-02' ) as $d ) {
			$this->assertTrue( ClosedDates::is_closed( $d, $all ), $d );
		}
		foreach ( array( '2028-12-23', '2029-01-03' ) as $d ) {
			$this->assertFalse( ClosedDates::is_closed( $d, $all ), $d );
		}
		$this->assertSame(
			array( '2027-12-24', '2027-12-25', '2027-12-26', '2027-12-27', '2027-12-28', '2027-12-29', '2027-12-30', '2027-12-31', '2028-01-01', '2028-01-02' ),
			ClosedDates::between( '2027-12-20', '2028-01-05', $all )
		);
	}

	public function test_range_cap_leaves_option_unchanged() {
		ClosedDates::save( array( $this->row( '2027-06-01' ) ) );
		$before = get_option( ClosedDates::OPTION );
		$errors = ClosedDates::save( array( $this->row( '2027-03-01', '2028-03-01' ) ) );
		$this->assertSame( 'A closed range can be 366 days at most.', $errors[0] );
		$this->assertSame( $before, get_option( ClosedDates::OPTION ) );
		$this->assertSame( array(), ClosedDates::save( array( $this->row( '2027-03-01', '2028-02-29' ) ) ) );
	}

	public function test_row_cap_blank_rows_and_bad_dates() {
		$rows = array();
		for ( $i = 0; $i < 100; $i++ ) {
			$rows[] = $this->row( gmdate( 'Y-m-d', strtotime( '2027-01-01 +' . $i . ' days' ) ) );
		}
		$rows[] = $this->row( '' );
		$this->assertSame( array(), ClosedDates::save( $rows ) );
		$this->assertCount( 100, ClosedDates::all() );
		$before = get_option( ClosedDates::OPTION );
		$rows[] = $this->row( '2030-01-01' );
		$errors = ClosedDates::save( $rows );
		$this->assertSame( 'You can save up to 100 closed dates.', $errors['count'] );
		$this->assertSame( $before, get_option( ClosedDates::OPTION ) );

		foreach ( array( '2027-02-30', 'abc', '2027-3-1' ) as $bad ) {
			$e = ClosedDates::save( array( $this->row( $bad ) ) );
			$this->assertSame( 'Enter the date as YYYY-MM-DD.', $e[0], $bad );
		}
		$e = ClosedDates::save( array( $this->row( '2027-05-02', '2027-05-01' ) ) );
		$this->assertSame( 'The end date must be on or after the start date.', $e[0] );
	}

	public function test_saved_list_is_ordered_and_merged() {
		ClosedDates::save(
			array(
				$this->row( '2027-05-02', '2027-05-03' ),
				$this->row( '2027-05-02' ),
				$this->row( '2027-01-01' ),
				$this->row( '2027-05-02', '2027-05-03' ),
			)
		);
		$this->assertSame(
			array(
				$this->row( '2027-01-01' ),
				$this->row( '2027-05-02' ),
				$this->row( '2027-05-02', '2027-05-03' ),
			),
			ClosedDates::all()
		);
	}

	public function test_leap_day_every_year() {
		$single = array( $this->row( '2028-02-29', '', true ) );
		$this->assertTrue( ClosedDates::is_closed( '2028-02-29', $single ) );
		$this->assertTrue( ClosedDates::is_closed( '2032-02-29', $single ) );
		$this->assertFalse( ClosedDates::is_closed( '2027-02-28', $single ) );
		$this->assertFalse( ClosedDates::is_closed( '2027-03-01', $single ) );

		$span = array( $this->row( '2028-02-29', '2028-03-02', true ) );
		$this->assertSame(
			array( '2027-02-28', '2027-03-01', '2027-03-02' ),
			ClosedDates::between( '2027-02-26', '2027-03-05', $span )
		);
		$this->assertSame(
			array( '2028-02-29', '2028-03-01', '2028-03-02' ),
			ClosedDates::between( '2028-02-26', '2028-03-05', $span )
		);
	}

	public function test_leap_day_span_ending_on_29_february_every_year() {
		$entries = array( $this->row( '2028-02-20', '2028-02-29', true ) );
		$this->assertTrue( ClosedDates::is_closed( '2027-02-28', $entries ) );
		$this->assertFalse( ClosedDates::is_closed( '2027-03-01', $entries ) );
		$this->assertTrue( ClosedDates::is_closed( '2028-02-29', $entries ) );
	}

	public function test_all_drops_malformed_stored_entries() {
		update_option(
			ClosedDates::OPTION,
			array(
				$this->row( '2027-06-01' ),
				array(
					'from'   => '2027-02-30',
					'to'     => '',
					'yearly' => false,
				),
				'junk',
			),
			false
		);
		$this->assertSame( array( $this->row( '2027-06-01' ) ), ClosedDates::all() );
	}

	public function test_option_is_not_autoloaded() {
		ClosedDates::save( array( $this->row( '2027-06-01' ) ) );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertArrayNotHasKey( ClosedDates::OPTION, wp_load_alloptions() );
	}
}
