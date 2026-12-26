<?php
/**
 * Admin\Screen: the "Check a date" section (SPEC F8).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests\Admin;

use Performant\DeliveryDate\Admin\Screen;
use Performant\DeliveryDate\ClosedDates;
use Performant\DeliveryDate\Settings;
use WP_UnitTestCase;

/**
 * Covers Screen::render_check().
 */
class ScreenCheckTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( ClosedDates::OPTION );
		update_option( 'timezone_string', 'America/Toronto' );
		update_option( 'date_format', 'Y-m-d' );
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $id );
		wp_get_current_user()->add_cap( 'manage_woocommerce' );
	}

	public function tear_down() {
		$_GET = array();
		parent::tear_down();
	}

	private function section( array $get ): string {
		$_GET = $get;
		ob_start();
		Screen::render_check();
		return (string) ob_get_clean();
	}

	public function test_result_for_a_valid_request() {
		$out = $this->section(
			array(
				'perfdd_check' => '1',
				'choice'       => 'delivery',
				'lead'         => '3',
				'at'           => '2027-03-01T10:00',
			)
		);
		$this->assertStringContainsString( 'Earliest date: Thursday', $out );
		$this->assertStringContainsString( '2027-03-04', $out );
	}

	public function test_bad_lead_shows_message_only() {
		$out = $this->section(
			array(
				'perfdd_check' => '1',
				'lead'         => '61',
				'at'           => '2027-03-01T10:00',
			)
		);
		$this->assertStringContainsString( 'Enter a lead time from 0 to 60 business days.', $out );
		$this->assertStringNotContainsString( 'Earliest date', $out );
	}

	public function test_bad_moment_shows_message() {
		$out = $this->section(
			array(
				'perfdd_check' => '1',
				'lead'         => '1',
				'at'           => 'soon',
			)
		);
		$this->assertStringContainsString( 'Enter a date and time.', $out );
	}

	public function test_no_request_shows_the_form_only() {
		$out = $this->section( array() );
		$this->assertStringContainsString( 'name="perfdd_check"', $out );
		$this->assertStringNotContainsString( 'perfdd-check-result', $out );
	}

	private function option_rows(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- counting rows is the test.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" );
	}

	public function test_records_nothing() {
		$before = $this->option_rows();
		$this->section(
			array(
				'perfdd_check' => '1',
				'lead'         => '2',
				'at'           => '2027-03-01T10:00',
			)
		);
		$this->assertSame( $before, $this->option_rows() );
	}

	/**
	 * Save the windows for delivery and the ask setting.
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

	private function check_delivery_on_monday_morning(): string {
		return $this->section(
			array(
				'perfdd_check' => '1',
				'choice'       => 'delivery',
				'lead'         => '0',
				'at'           => '2027-03-01T10:00',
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
		$out = $this->check_delivery_on_monday_morning();
		$this->assertStringContainsString( 'Time windows on Monday, 2027-03-01: 13:00-16:00', $out );
		$this->assertStringContainsString( '09:00-12:00 has started', $out );
	}

	public function test_no_windows_set_says_none_set() {
		$this->save_windows( 'optional', array() );
		$this->assertStringContainsString( 'Time windows on Monday, 2027-03-01: none set.', $this->check_delivery_on_monday_morning() );
	}

	public function test_windows_only_on_other_days_says_none_on_this_day() {
		$this->save_windows(
			'required',
			array(
				array(
					'from' => '09:00',
					'to'   => '12:00',
					'days' => array( 2 ),
				),
			)
		);
		$this->assertStringContainsString( 'Time windows on Monday, 2027-03-01: none on this day.', $this->check_delivery_on_monday_morning() );
	}

	public function test_no_slot_line_when_windows_are_off() {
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
		$this->assertStringNotContainsString( 'Time windows on', $this->check_delivery_on_monday_morning() );
	}
}
