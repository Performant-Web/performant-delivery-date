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
}
