<?php
/**
 * Settings: the perfdd_settings option (SPEC F1).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use Performant\DeliveryDate\Settings;
use WP_UnitTestCase;

/**
 * Covers Settings.
 */
class SettingsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( 'perfdd_settings' );
	}

	public function test_defaults_and_fresh_site() {
		$d = Settings::defaults();
		$this->assertSame( 'off', $d['ask'] );
		$this->assertSame( array( 1, 2, 3, 4, 5 ), $d['delivery_days'] );
		$this->assertSame( 1, $d['delivery_lead'] );
		$this->assertSame( 0, $d['pickup_lead'] );
		$this->assertSame( 60, $d['max_days'] );
		$this->assertTrue( $d['preselect'] );
		$this->assertFalse( $d['keep_data'] );
		$this->assertFalse( Settings::has_saved() );
		$this->assertSame( 'off', Settings::get( 'ask' ) );
		$this->assertNull( Settings::get( 'nope' ) );
	}

	public function test_label_defaults_then_saved_label() {
		$this->assertSame( 'Delivery date', Settings::label( 'delivery' ) );
		$this->assertSame( 'Pickup date', Settings::label( 'pickup' ) );
		Settings::save( array( 'label' => 'When?' ) );
		$this->assertSame( 'When?', Settings::label( 'delivery' ) );
		$this->assertSame( 'When?', Settings::label( 'pickup' ) );
		$this->assertTrue( Settings::has_saved() );
	}

	public function test_no_weekday_keeps_earlier_days_and_saves_the_rest() {
		Settings::save( array( 'delivery_days' => array( '2', '4' ) ) );
		$errors = Settings::save(
			array(
				'delivery_days' => array(),
				'max_days'      => '30',
			)
		);
		$this->assertSame( array( 'delivery_days' => 'Pick at least one open weekday.' ), array_intersect_key( $errors, array( 'delivery_days' => 1 ) ) );
		$this->assertSame( array( 2, 4 ), Settings::get( 'delivery_days' ) );
		$this->assertSame( 30, Settings::get( 'max_days' ) );
	}

	/**
	 * Each refusal in the table is reported under its key.
	 *
	 * @dataProvider refused
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 */
	public function test_refusals( $key, $value ) {
		$errors = Settings::validate( array( $key => $value ) )['errors'];
		$this->assertArrayHasKey( $key, $errors );
	}

	public function refused() {
		return array(
			array( 'ask', 'sometimes' ),
			array( 'delivery_lead', '3.5' ),
			array( 'delivery_lead', '-1' ),
			array( 'pickup_lead', '61' ),
			array( 'cutoff', '14:10' ),
			array( 'cutoff', '24:00' ),
			array( 'max_days', '0' ),
			array( 'max_days', '121' ),
			array( 'label', str_repeat( 'a', 101 ) ),
			array( 'help', str_repeat( 'a', 101 ) ),
			array( 'delivery_days', array( '0', '8' ) ),
		);
	}

	public function test_accepted_values() {
		$input = array(
			'cutoff' => '23:45',
			'label'  => str_repeat( 'é', 100 ),
		);
		$this->assertSame( array( 'cutoff', 'label' ), array_values( array_intersect( array( 'cutoff', 'label' ), array_keys( Settings::validate( $input )['clean'] ) ) ) );
		$this->assertArrayNotHasKey( 'cutoff', Settings::validate( array( 'cutoff' => '' ) )['errors'] );
		$this->assertSame( array( 'ask' => 'both' ), array_intersect_key( Settings::validate( array( 'ask' => 'both' ) )['clean'], array( 'ask' => 1 ) ) );
	}

	public function test_notes_fallback_defaults_off_and_saves_from_the_form() {
		$this->assertFalse( Settings::defaults()['notes_fallback'] );
		$this->assertFalse( Settings::get( 'notes_fallback' ) );
		Settings::save( array( 'notes_fallback' => '1' ) );
		$this->assertTrue( Settings::get( 'notes_fallback' ) );
		Settings::save( array() );
		$this->assertFalse( Settings::get( 'notes_fallback' ), 'An unticked box is not posted and saves as off.' );
	}

	public function test_not_autoloaded_and_one_query() {
		Settings::save( array( 'ask' => 'both' ) );
		$this->assertArrayNotHasKey( 'perfdd_settings', wp_load_alloptions( true ) );
		wp_cache_flush();
		wp_load_alloptions(); // Every request loads the autoloaded options anyway.
		global $wpdb;
		$before = $wpdb->num_queries;
		Settings::all();
		get_option( 'perfdd_closed_dates' );
		$this->assertSame( 1, $wpdb->num_queries - $before );
	}

	public function test_bad_stored_value_reads_as_default() {
		update_option(
			'perfdd_settings',
			array(
				'delivery_lead' => 'abc',
				'ask'           => 'both',
				'extra'         => 1,
			),
			false
		);
		$all = Settings::all();
		$this->assertSame( 1, $all['delivery_lead'] );
		$this->assertSame( 'both', $all['ask'] );
		$this->assertArrayNotHasKey( 'extra', $all );
	}

	public function test_slot_defaults_and_v01_option() {
		$d = Settings::defaults();
		$this->assertSame( 'off', $d['ask_slot'] );
		$this->assertSame( array(), $d['delivery_slots'] );
		$this->assertSame( array(), $d['pickup_slots'] );
		update_option( 'perfdd_settings', array( 'max_days' => 30 ) );
		$this->assertSame( 'off', Settings::get( 'ask_slot' ) );
		$this->assertSame( array(), Settings::get( 'delivery_slots' ) );
	}

	public function test_unreadable_stored_slots_read_as_none() {
		update_option(
			'perfdd_settings',
			array(
				'delivery_slots' => 'nonsense',
				'pickup_slots'   => array( array( 'from' => '09:00' ) ),
			)
		);
		$this->assertSame( array(), Settings::get( 'delivery_slots' ) );
		$this->assertSame( array(), Settings::get( 'pickup_slots' ) );
	}

	public function test_slots_save_and_bad_line_keeps_earlier_list() {
		$errors = Settings::save(
			array(
				'ask_slot'       => 'optional',
				'delivery_days'  => array( '1', '2', '3', '4', '5' ),
				'pickup_days'    => array( '1' ),
				'delivery_slots' => "09:00-12:00 Mon,Tue\n13:00-16:00",
			)
		);
		$this->assertSame( array(), $errors );
		$this->assertSame( 'optional', Settings::get( 'ask_slot' ) );
		$saved = Settings::get( 'delivery_slots' );
		$this->assertCount( 2, $saved );
		$this->assertSame( array( 1, 2 ), $saved[0]['days'] );

		$errors = Settings::save( array( 'delivery_slots' => "08:00-09:00\n12:00-09:00" ) );
		$this->assertSame( 'Line 2: the start must be before the end.', $errors['delivery_slots'] );
		$this->assertSame( $saved, Settings::get( 'delivery_slots' ) );
	}

	public function test_sunday_slot_is_accepted_when_the_same_save_opens_sunday() {
		$errors = Settings::save( array( 'delivery_slots' => '09:00-12:00 Sun' ) );
		$this->assertSame( 'Line 1: Sunday is closed for delivery.', $errors['delivery_slots'] );
		$errors = Settings::save(
			array(
				'delivery_days'  => array( '1', '7' ),
				'pickup_days'    => array( '1' ),
				'delivery_slots' => '09:00-12:00 Sun',
			)
		);
		$this->assertSame( array(), $errors );
		$this->assertSame( array( 7 ), Settings::get( 'delivery_slots' )[0]['days'] );
	}

	public function test_bad_ask_slot_is_refused() {
		$errors = Settings::save( array( 'ask_slot' => 'maybe' ) );
		$this->assertArrayHasKey( 'ask_slot', $errors );
		$this->assertSame( 'off', Settings::get( 'ask_slot' ) );
	}

	public function test_limits_default_to_null_and_a_v02_option_reads_null() {
		$this->assertNull( Settings::get( 'delivery_limit' ) );
		$this->assertNull( Settings::get( 'pickup_limit' ) );
		update_option( Settings::OPTION, array( 'ask' => 'both' ) );
		$this->assertNull( Settings::get( 'delivery_limit' ) );
		update_option( Settings::OPTION, array( 'delivery_limit' => 0 ) );
		$this->assertNull( Settings::get( 'delivery_limit' ) );
	}

	public function test_limits_save_clear_and_refuse_bad_values() {
		$days = array(
			'delivery_days' => array( '1' ),
			'pickup_days'   => array( '1' ),
		);
		$this->assertSame( array(), Settings::save( $days + array( 'delivery_limit' => '5' ) ) );
		$this->assertSame( 5, Settings::get( 'delivery_limit' ) );
		foreach ( array( '0', '10000', '2.5', '-1', 'abc' ) as $bad ) {
			$errors = Settings::save( $days + array( 'delivery_limit' => $bad ) );
			$this->assertSame( 'Enter a whole number from 1 to 9999, or leave it empty.', $errors['delivery_limit'], $bad );
			$this->assertSame( 5, Settings::get( 'delivery_limit' ), $bad );
		}
		$this->assertSame( array(), Settings::save( $days + array( 'delivery_limit' => ' ' ) ) );
		$this->assertNull( Settings::get( 'delivery_limit' ) );
	}
}
