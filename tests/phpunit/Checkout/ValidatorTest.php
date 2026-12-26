<?php
/**
 * Validator: the server's check of the chosen date (SPEC F5).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests\Checkout;

use DateTimeImmutable;
use Performant\DeliveryDate\Checkout\Validator;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Settings;
use WP_UnitTestCase;

/**
 * Covers Validator.
 */
class ValidatorTest extends WP_UnitTestCase {

	/** Tuesday 2027-03-02, 10:00 store time. */
	private const NOW = '2027-03-02 10:00:00';

	public function set_up() {
		parent::set_up();
		delete_option( 'perfdd_settings' );
		update_option( 'timezone_string', 'UTC' );
		$this->clock( self::NOW );
		Validator::reset();
	}

	public function tear_down() {
		remove_all_filters( 'perfdd_now' );
		update_option( 'timezone_string', '' );
		Rules::reset();
		Validator::reset();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		parent::tear_down();
	}

	private function clock( string $time ) {
		remove_all_filters( 'perfdd_now' );
		Rules::reset();
		add_filter(
			'perfdd_now',
			static function () use ( $time ) {
				return new DateTimeImmutable( $time, wp_timezone() );
			}
		);
	}

	private function need_woo() {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_load_cart' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		wc_load_cart();
	}

	private function cart( bool $virtual = false ) {
		$this->need_woo();
		$p = new \WC_Product_Simple();
		$p->set_name( 'Thing' );
		$p->set_regular_price( '5' );
		$p->set_virtual( $virtual );
		$p->save();
		WC()->cart->add_to_cart( $p->get_id() );
		return WC()->cart;
	}

	/**
	 * Delivery asked, lead 1, every day but Sunday open: earliest is Wed 2027-03-03.
	 *
	 * @param array<string,mixed> $extra Settings to override.
	 */
	private function settings( array $extra = array() ) {
		Settings::save(
			array_merge(
				array(
					'ask'           => 'both',
					'delivery_days' => array( 1, 2, 3, 4, 5, 6 ),
					'pickup_days'   => array( 1, 2, 3, 4, 5, 6 ),
					'delivery_lead' => '1',
					'max_days'      => '14',
				),
				$extra
			)
		);
	}

	private function run_check( $posted, bool $present = true, bool $pickup = false ): array {
		return Validator::for_request( $posted, $present, $this->cart(), array( $pickup ? 'local_pickup:1' : 'flat_rate:1' ) );
	}

	public function test_before_earliest_is_refused() {
		$this->settings();
		$v = $this->run_check( '2027-03-02' );
		$this->assertSame( 'refused', $v['status'] );
		$this->assertNull( $v['date'] );
		$this->assertSame( 'That date is no longer available. Please choose another date.', $v['message'] );
		$this->assertSame( $v, Validator::last() );
	}

	public function test_closed_sunday_after_latest_and_first_offered() {
		$this->settings();
		$this->assertSame( 'refused', $this->run_check( '2027-03-07' )['status'] );
		$this->assertSame( 'refused', $this->run_check( '2027-03-30' )['status'] );
		$v = $this->run_check( '2027-03-03' );
		$this->assertSame( 'ok', $v['status'] );
		$this->assertSame( '2027-03-03', $v['date'] );
		$this->assertNull( $v['message'] );
	}

	public function test_no_open_day_is_no_date() {
		$this->settings(
			array(
				'required'      => '1',
				'delivery_lead' => '5',
				'max_days'      => '1',
			)
		);
		$v = $this->run_check( '' );
		$this->assertSame( 'no_date', $v['status'] );
		$this->assertNull( $v['message'] );
	}

	public function test_missing_field_cases() {
		$this->settings( array( 'required' => '1' ) );
		$v = $this->run_check( null, false );
		$this->assertSame( 'not_loaded', $v['status'] );
		$this->assertNull( $v['message'] );

		$v = $this->run_check( '' );
		$this->assertSame( 'required', $v['status'] );
		$this->assertSame( 'Please choose a delivery date.', $v['message'] );

		$v = $this->run_check( '', true, true );
		$this->assertSame( 'required', $v['status'] );
		$this->assertSame( 'Please choose a pickup date.', $v['message'] );

		Settings::save( array_merge( Settings::all(), array( 'required' => '' ) ) );
		$v = $this->run_check( '' );
		$this->assertSame( 'ok', $v['status'] );
		$this->assertNull( $v['date'] );
	}

	public function test_a_later_moment_refuses_a_date_that_is_now_too_early() {
		$this->settings( array( 'cutoff' => '14:00' ) );
		$this->clock( '2027-03-02 13:59:00' );
		$this->assertSame( 'ok', $this->run_check( '2027-03-03' )['status'] );
		$this->clock( '2027-03-02 14:01:00' );
		$this->assertSame( 'refused', $this->run_check( '2027-03-03' )['status'] );
		$this->assertSame( 'ok', $this->run_check( '2027-03-04' )['status'] );
	}

	public function test_malformed_values_are_missing() {
		$this->settings( array( 'required' => '1' ) );
		foreach ( array( '2027-02-30', 'abc', array( '2027-03-04' ), ' 2027-03-04' ) as $bad ) {
			$this->assertSame( 'required', $this->run_check( $bad )['status'], wp_json_encode( $bad ) );
		}
	}

	public function test_virtual_cart_is_not_asked_and_queries_are_bounded() {
		$this->settings();
		$v = Validator::for_request( '2027-03-03', true, $this->cart( true ), array( 'flat_rate:1' ) );
		$this->assertSame( 'not_asked', $v['status'] );

		WC()->cart->empty_cart();
		Rules::reset();
		$cart = $this->cart();
		wp_cache_flush();
		global $wpdb;
		$before = $wpdb->num_queries;
		Validator::for_request( '2027-03-03', true, $cart, array( 'flat_rate:1' ) );
		$this->assertLessThanOrEqual( 2, $wpdb->num_queries - $before );
	}

	private function run_slot( $date, $slot, bool $slot_present = true, bool $pickup = false ): array {
		return Validator::for_request( $date, null !== $date, $this->cart(), array( $pickup ? 'local_pickup:1' : 'flat_rate:1' ), $slot, $slot_present );
	}

	private function slot_settings( string $ask = 'required', array $extra = array() ) {
		$this->settings(
			array_merge(
				array(
					'ask_slot'       => $ask,
					'delivery_slots' => "09:00-12:00\n13:00-17:00",
					'pickup_slots'   => '10:00-11:00',
				),
				$extra
			)
		);
	}

	public function test_slot_not_in_list_or_started_today_is_refused() {
		$msg = 'That time is no longer available. Please choose another time.';
		$this->slot_settings( 'required', array( 'delivery_lead' => '0' ) );
		$v = $this->run_slot( '2027-03-03', '08:00-09:00' );
		$this->assertSame( $msg, $v['message'] );
		$this->assertSame( 'refused', $v['slot_status'] );
		$this->assertNull( $v['slot'] );
		$this->assertSame( 'ok', $this->run_slot( '2027-03-02', '13:00-17:00' )['slot_status'] );
		$this->assertSame( $msg, $this->run_slot( '2027-03-02', '09:00-12:00' )['message'], 'started today' );
		$this->assertSame( $msg, $this->run_slot( '2027-03-03', array( 'x' ) )['message'] );
	}

	public function test_slot_ok_carries_the_window() {
		$this->slot_settings();
		$v = $this->run_slot( '2027-03-03', '09:00-12:00' );
		$this->assertSame( array( 'ok', '09:00-12:00', null ), array( $v['slot_status'], $v['slot'], $v['message'] ) );
	}

	public function test_required_slot_missing_and_none_offered() {
		$this->slot_settings();
		$v = $this->run_slot( '2027-03-03', null );
		$this->assertSame( 'Please choose a time.', $v['message'] );
		$this->assertSame( 'missing', $v['slot_status'] );
		$this->slot_settings( 'required', array( 'delivery_slots' => '' ) );
		$v = $this->run_slot( '2027-03-03', null );
		$this->assertSame( array( 'ok', 'none', null ), array( $v['status'], $v['slot_status'], $v['message'] ) );
	}

	public function test_pickup_takes_only_pickup_windows() {
		$this->slot_settings();
		$this->assertNotNull( $this->run_slot( '2027-03-03', '09:00-12:00', true, true )['message'] );
		$v = $this->run_slot( '2027-03-03', '10:00-11:00', true, true );
		$this->assertSame( 'ok', $v['slot_status'] );
	}

	public function test_slot_without_date_or_with_slots_off_is_ignored() {
		$this->slot_settings( 'required', array( 'required' => false ) );
		$this->assertSame( 'none', $this->run_slot( '', '09:00-12:00' )['slot_status'] );
		$this->slot_settings( 'off' );
		$v = $this->run_slot( '2027-03-03', '09:00-12:00' );
		$this->assertSame( array( 'ok', 'none', null, null ), array( $v['status'], $v['slot_status'], $v['message'], $v['slot'] ) );
	}

	public function test_absent_slot_field_does_not_block() {
		$this->slot_settings();
		$v = $this->run_slot( '2027-03-03', null, false );
		$this->assertSame( array( 'not_loaded', null ), array( $v['slot_status'], $v['message'] ) );
	}

	public function test_slot_check_makes_no_queries_and_is_quick() {
		$this->slot_settings();
		$cart = $this->cart();
		Validator::for_request( '2027-03-03', true, $cart, array( 'flat_rate:1' ), '09:00-12:00', true );
		global $wpdb;
		$before = $wpdb->num_queries;
		Validator::for_request( '2027-03-03', true, $cart, array( 'flat_rate:1' ), '09:00-12:00', true );
		$this->assertSame( 0, $wpdb->num_queries - $before );

		// SPEC §10 budgets a request, not one call: average 100 calls so one slow tick on a shared runner cannot fail the test.
		$calls = 100;
		$start = microtime( true );
		for ( $i = 0; $i < $calls; $i++ ) {
			Validator::for_request( '2027-03-03', true, $cart, array( 'flat_rate:1' ), '09:00-12:00', true );
		}
		$average = ( microtime( true ) - $start ) / $calls;
		$this->assertLessThan( 0.002, $average );
	}
}
