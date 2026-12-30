<?php
/**
 * Cli: wp performant-dd check (SPEC F8).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use Performant\DeliveryDate\ClosedDates;
use Performant\DeliveryDate\Cli;
use Performant\DeliveryDate\Limits;
use Performant\DeliveryDate\Settings;
use WP_UnitTestCase;

/**
 * Covers Cli::lines().
 */
class CliTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( ClosedDates::OPTION );
		update_option( 'timezone_string', 'America/Toronto' );
	}

	public function tear_down() {
		delete_option( 'timezone_string' );
		parent::tear_down();
	}

	/**
	 * Named arguments for lines().
	 *
	 * @param string $lead   Lead time.
	 * @param string $at     Moment.
	 * @param string $choice Choice.
	 * @return array<string,string>
	 */
	private function args( string $lead, string $at, string $choice = 'delivery' ): array {
		return compact( 'choice', 'lead', 'at' );
	}

	private function day( string $ymd ): string {
		$ts = (int) ( new \DateTimeImmutable( $ymd . ' 12:00:00', new \DateTimeZone( 'UTC' ) ) )->format( 'U' );
		return wp_date( 'l', $ts, new \DateTimeZone( 'UTC' ) ) . ', ' . wp_date( Settings::date_format(), $ts, new \DateTimeZone( 'UTC' ) );
	}

	public function test_earliest_date_and_next_four_open_days() {
		$r = Cli::lines( $this->args( '3', '2027-03-01 10:00' ) );
		$this->assertTrue( $r['ok'] );
		$this->assertContains( 'Earliest date: ' . $this->day( '2027-03-04' ), $r['lines'] );
		$at = array_search( 'Next offered dates:', $r['lines'], true );
		$this->assertSame(
			array_map( fn( $d ) => '- ' . $this->day( $d ), array( '2027-03-04', '2027-03-05', '2027-03-08', '2027-03-09', '2027-03-10' ) ),
			array_slice( $r['lines'], $at + 1, 5 )
		);
	}

	public function test_passed_cutoff_names_day_zero() {
		update_option( Settings::OPTION, array( 'cutoff' => '14:00' ) );
		$r = Cli::lines( $this->args( '1', '2027-03-01 15:00' ) );
		$this->assertContains( 'The cut-off (14:00) had passed, so counting starts on ' . $this->day( '2027-03-02' ) . '.', $r['lines'] );
	}

	public function test_no_open_weekday_is_an_answer() {
		update_option(
			ClosedDates::OPTION,
			array(
				array(
					'from'   => '2027-03-01',
					'to'     => '2027-12-31',
					'yearly' => false,
				),
			)
		);
		$r = Cli::lines( $this->args( '1', '2027-03-01 10:00' ) );
		$this->assertTrue( $r['ok'] );
		$this->assertStringContainsString( 'No date can be offered between', implode( "\n", $r['lines'] ) );
	}

	public function test_bad_input_is_refused() {
		$cases = array(
			array( array( 'lead' => '61' ), 'Enter a lead time from 0 to 60 business days.' ),
			array( array( 'choice' => 'pickupp' ), 'Choose delivery or pickup.' ),
			array( array( 'at' => 'tomorrow' ), 'Enter a date and time.' ),
		);
		foreach ( $cases as $case ) {
			$r = Cli::lines( $case[0] );
			$this->assertFalse( $r['ok'] );
			$this->assertSame( $case[1], $r['lines'][0] );
		}
	}

	public function test_records_nothing() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$count = fn() => array( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta}" ) );
		// phpcs:enable
		Cli::lines( $this->args( '1', '2027-03-01 10:00' ) );
		$before = $count();
		Cli::lines( $this->args( '2', '2027-03-01 10:00', 'pickup' ) );
		$this->assertSame( $before, $count() );
	}

	/**
	 * Save the ask setting and delivery windows.
	 *
	 * @param string                         $ask      ask_slot value.
	 * @param array<int,array<string,mixed>> $delivery Delivery windows.
	 */
	private function save_windows( string $ask, array $delivery ): void {
		update_option(
			Settings::OPTION,
			array(
				'ask_slot'       => $ask,
				'delivery_slots' => $delivery,
			)
		);
	}

	public function test_windows_offered_and_started_on_the_earliest_date() {
		$this->save_windows(
			'optional',
			array(
				array(
					'from' => '09:00',
					'to'   => '12:00',
					'days' => array(),
				),
				array(
					'from' => '13:00',
					'to'   => '16:00',
					'days' => array(),
				),
			)
		);
		$before = get_option( Settings::OPTION );
		$r      = Cli::lines( $this->args( '0', '2027-03-01 10:00' ) );
		$this->assertTrue( $r['ok'] );
		$this->assertContains( 'Time windows on ' . $this->day( '2027-03-01' ) . ': 13:00-16:00', $r['lines'] );
		$this->assertContains( '09:00-12:00 has started', $r['lines'] );
		$this->assertSame( $before, get_option( Settings::OPTION ), 'Check a date must not change the settings.' );
	}

	public function test_window_empty_states() {
		$this->save_windows( 'optional', array() );
		$r = Cli::lines( $this->args( '0', '2027-03-01 10:00' ) );
		$this->assertContains( 'Time windows on ' . $this->day( '2027-03-01' ) . ': none set.', $r['lines'] );

		$this->save_windows(
			'optional',
			array(
				array(
					'from' => '09:00',
					'to'   => '12:00',
					'days' => array( 2 ),
				),
			)
		);
		$r = Cli::lines( $this->args( '0', '2027-03-01 10:00' ) );
		$this->assertContains( 'Time windows on ' . $this->day( '2027-03-01' ) . ': none on this day.', $r['lines'] );
	}

	public function test_no_window_line_when_windows_are_off() {
		$this->save_windows(
			'off',
			array(
				array(
					'from' => '13:00',
					'to'   => '16:00',
					'days' => array(),
				),
			)
		);
		$r = Cli::lines( $this->args( '0', '2027-03-01 10:00' ) );
		$this->assertStringNotContainsString( 'Time windows', implode( "\n", $r['lines'] ) );
	}

	/**
	 * Count orders on a delivery date, or a window of it.
	 *
	 * @param string      $ymd   The date.
	 * @param string|null $slot  The window, or null for the date.
	 * @param int         $times How many orders.
	 */
	private function take_delivery( string $ymd, ?string $slot, int $times ): void {
		$counts = (array) get_option( 'perfdd_counts', Limits::empty_counts() );
		for ( $i = 0; $i < $times; $i++ ) {
			$counts = Limits::add( $counts, 'delivery', $ymd, $slot, 1 );
		}
		update_option( 'perfdd_counts', $counts, false );
	}

	public function test_full_date_and_full_window_are_named_and_counts_are_unchanged() {
		update_option(
			Settings::OPTION,
			array(
				'ask_slot'       => 'optional',
				'delivery_limit' => '2',
				'delivery_slots' => array(
					array(
						'from'  => '09:00',
						'to'    => '12:00',
						'days'  => array(),
						'limit' => '1',
					),
				),
			)
		);
		$this->take_delivery( '2027-03-01', null, 2 );
		$this->take_delivery( '2027-03-01', '09:00-12:00', 0 );
		$counts = get_option( 'perfdd_counts' );
		$r      = Cli::lines( $this->args( '0', '2027-03-01 08:00' ) );
		$this->assertTrue( $r['ok'] );
		$this->assertContains( 'Full: ' . $this->day( '2027-03-01' ) . ' (2 of 2 orders)', $r['lines'] );
		$this->assertContains( 'Earliest date: ' . $this->day( '2027-03-02' ), $r['lines'] );
		$this->assertSame( $counts, get_option( 'perfdd_counts' ), 'Check a date must not change the counts.' );
	}

	public function test_full_window_reads_is_full_on_the_earliest_date() {
		update_option(
			Settings::OPTION,
			array(
				'ask_slot'       => 'optional',
				'delivery_slots' => array(
					array(
						'from'  => '09:00',
						'to'    => '12:00',
						'days'  => array(),
						'limit' => '1',
					),
					array(
						'from' => '13:00',
						'to'   => '16:00',
						'days' => array(),
					),
				),
			)
		);
		$this->take_delivery( '2027-03-01', '09:00-12:00', 1 );
		$r = Cli::lines( $this->args( '0', '2027-03-01 08:00' ) );
		$this->assertContains( 'Time windows on ' . $this->day( '2027-03-01' ) . ': 13:00-16:00', $r['lines'] );
		$this->assertContains( '09:00-12:00 is full (1 of 1 orders)', $r['lines'] );
	}
}
