<?php
/**
 * Classic: the date field in the classic checkout (SPEC F3, F4, F5).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests\Checkout;

use DateTimeImmutable;
use Performant\DeliveryDate\Checkout\Classic;
use Performant\DeliveryDate\Checkout\Validator;
use Performant\DeliveryDate\Limits;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Settings;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Checkout\Classic.
 */
class ClassicTest extends WP_UnitTestCase {

	/** Tuesday 2027-03-02, 10:00 store time. */
	private const NOW = '2027-03-02 10:00:00';

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_load_cart' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		wc_load_cart();
		delete_option( 'perfdd_settings' );
		update_option( 'timezone_string', 'UTC' );
		update_option( 'date_format', 'j F Y' );
		add_filter(
			'perfdd_now',
			static function () {
				return new DateTimeImmutable( self::NOW, wp_timezone() );
			}
		);
		Rules::reset();
		Validator::reset();
		Classic::reset();
		$this->choose( 'flat_rate:1' );
	}

	public function tear_down() {
		remove_all_filters( 'perfdd_now' );
		remove_all_filters( 'perfdd_item_lead_days' );
		update_option( 'timezone_string', '' );
		unset( $_POST['post_data'], $_POST['perfdd_date'], $_POST['perfdd_slot'] );
		Rules::reset();
		Validator::reset();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		parent::tear_down();
	}

	private function choose( string $rate ) {
		WC()->session->set( 'chosen_shipping_methods', array( $rate ) );
		Rules::reset();
	}

	private function product( bool $virtual = false ) {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Thing' );
		$p->set_regular_price( '5' );
		$p->set_virtual( $virtual );
		$p->save();
		WC()->cart->add_to_cart( $p->get_id() );
		return $p;
	}

	/**
	 * Every weekday but Sunday open, delivery lead 1: the first date is Wed 2027-03-03.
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
					'pickup_lead'   => '0',
					'max_days'      => '14',
					'preselect'     => '1',
				),
				$extra
			)
		);
	}

	private function rendered(): string {
		ob_start();
		Classic::render();
		return (string) ob_get_clean();
	}

	/**
	 * The option values, in order.
	 *
	 * @param string $html The row.
	 * @return string[]
	 */
	private function values( string $html ): array {
		preg_match_all( '/<option value="([^"]*)"/', $html, $m );
		return $m[1];
	}

	private function selected_value( string $html ): ?string {
		return preg_match( '/<option value="([^"]*)" selected=\'selected\'/', $html, $m ) ? $m[1] : null;
	}

	private function prompt(): string {
		ob_start();
		do_action( 'woocommerce_checkout_after_order_review' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
		return (string) ob_get_clean();
	}

	public function test_notes_prompt_when_the_row_was_not_printed() {
		$this->settings( array( 'notes_fallback' => '1' ) );
		$this->product();
		$this->assertSame( '<p class="perfdd-notes-fallback">Please type the delivery date you want in the order notes.</p>', $this->prompt() );
	}

	public function test_notes_prompt_says_pickup_for_pickup() {
		$this->settings( array( 'notes_fallback' => '1' ) );
		$this->product();
		$this->choose( 'local_pickup:1' );
		$this->assertStringContainsString( 'Please type the pickup date you want', $this->prompt() );
	}

	public function test_no_notes_prompt_when_the_row_printed_or_setting_off() {
		$this->settings( array( 'notes_fallback' => '1' ) );
		$this->product();
		$this->assertStringContainsString( 'perfdd-date', $this->rendered() );
		$this->assertSame( '', $this->prompt(), 'The row printed: no prompt.' );

		Classic::reset();
		$this->settings();
		$this->assertSame( '', $this->prompt(), 'Setting off: no prompt.' );
	}

	public function test_no_notes_prompt_when_the_cart_needs_no_date() {
		$this->settings( array( 'notes_fallback' => '1' ) );
		$this->product( true );
		$this->assertSame( '', $this->prompt() );
	}

	public function test_physical_cart_shows_delivery_date_with_first_date_selected() {
		$this->settings();
		$this->product();
		$html = $this->rendered();
		$this->assertStringContainsString( '<label for="perfdd_date">Delivery date</label>', $html );
		$this->assertStringContainsString( '<tr class="perfdd-date">', $html );
		$this->assertSame( '2027-03-03', $this->selected_value( $html ) );
		$this->assertSame( array( '', '2027-03-03' ), array_slice( $this->values( $html ), 0, 2 ) );
		$this->assertStringContainsString( 'Wednesday, 3 March 2027', $html );
		$this->assertStringNotContainsString( '2027-03-02', $html );
		$this->assertStringNotContainsString( '2027-03-07', $html, 'A closed Sunday is never offered.' );
	}

	public function test_required_has_mark_and_no_empty_option_and_help_is_described() {
		$this->settings(
			array(
				'required' => '1',
				'help'     => 'We deliver in the morning.',
			)
		);
		$this->product();
		$html = $this->rendered();
		$this->assertStringContainsString( '<abbr class="required"', $html );
		$this->assertSame( '2027-03-03', $this->values( $html )[0] );
		$this->assertStringContainsString( 'aria-describedby="perfdd_date_help"', $html );
		$this->assertStringContainsString( '<p class="description" id="perfdd_date_help">We deliver in the morning.</p>', $html );
	}

	public function test_virtual_cart_and_uncovered_choice_print_nothing() {
		$this->settings();
		$this->product( true );
		$this->assertSame( '', $this->rendered() );

		WC()->cart->empty_cart();
		$this->settings( array( 'ask' => 'delivery' ) );
		$this->product();
		$this->choose( 'local_pickup:1' );
		$this->assertSame( '', $this->rendered() );
	}

	public function test_pickup_shows_pickup_label_and_pickup_days() {
		$this->settings( array( 'pickup_days' => array( 2, 4 ) ) );
		$this->product();
		$this->choose( 'local_pickup:1' );
		$html = $this->rendered();
		$this->assertStringContainsString( '>Pickup date</label>', $html );
		$dates = array_values( array_filter( $this->values( $html ) ) );
		$this->assertSame( '2027-03-02', $dates[0], 'Pickup lead 0: today, a Tuesday.' );
		foreach ( $dates as $ymd ) {
			$this->assertContains( (int) gmdate( 'N', strtotime( $ymd ) ), array( 2, 4 ) );
		}
	}

	public function test_longest_item_lead_sets_the_first_date() {
		$this->settings();
		$a = $this->product();
		$b = $this->product();
		add_filter(
			'perfdd_item_lead_days',
			static function ( $days, $product ) use ( $a, $b ) {
				return $product->get_id() === $a->get_id() ? 2 : ( $product->get_id() === $b->get_id() ? 5 : $days );
			},
			10,
			2
		);
		$html = $this->rendered();
		$this->assertSame( '2027-03-08', $this->selected_value( $html ), 'Fifth open day after Tue 2 March, Sunday closed.' );
		$this->assertSame( '2027-03-08', $this->values( $html )[1] );
	}

	public function test_update_order_review_keeps_an_offered_choice_only() {
		$this->settings();
		$this->product();
		$_POST['post_data'] = 'billing_first_name=A&perfdd_date=2027-03-05';
		$this->assertSame( '2027-03-05', $this->selected_value( $this->rendered() ) );

		$_POST['post_data'] = 'billing_first_name=A&perfdd_date=2027-03-07';
		$this->assertSame( '2027-03-03', $this->selected_value( $this->rendered() ) );

		$_POST['post_data'] = 'perfdd_date=2027-03-05&perfdd_date_for=delivery';
		$this->assertSame( '2027-03-05', $this->selected_value( $this->rendered() ) );
		$this->choose( 'local_pickup:1' );
		$this->assertSame( '2027-03-02', $this->selected_value( $this->rendered() ), 'A delivery choice is not carried to pickup.' );
	}

	public function test_no_date_shows_text_and_no_select() {
		$this->settings(
			array(
				'delivery_lead' => '5',
				'max_days'      => '1',
			)
		);
		$this->product();
		$html = $this->rendered();
		$this->assertStringNotContainsString( '<select', $html );
		$this->assertStringContainsString( 'No delivery date can be offered right now. You can still place your order.', $html );
	}

	public function test_closed_sunday_posted_is_refused_and_refreshes_totals() {
		$this->settings();
		$this->product();
		WC()->session->set( 'refresh_totals', false );
		$_POST['perfdd_date'] = '2027-03-07';
		$errors               = new WP_Error();
		Classic::validate( array(), $errors );
		$this->assertSame( 'That date is no longer available. Please choose another date.', $errors->get_error_message( 'perfdd_date' ) );
		$this->assertTrue( WC()->session->get( 'refresh_totals' ) );
	}

	public function test_absent_field_adds_no_error() {
		$this->settings( array( 'required' => '1' ) );
		$this->product();
		unset( $_POST['perfdd_date'] );
		$errors = new WP_Error();
		Classic::validate( array(), $errors );
		$this->assertFalse( $errors->has_errors() );
		$this->assertSame( 'not_loaded', Validator::last()['status'] );
	}

	public function test_render_costs_at_most_one_query_and_enqueues_nothing() {
		global $wpdb;
		$this->settings();
		$this->product();
		wp_cache_delete( 'perfdd_settings', 'options' );
		wp_cache_delete( 'perfdd_closed_dates', 'options' );
		Rules::reset();
		$before = $wpdb->num_queries;
		$html   = $this->rendered();
		$this->assertLessThanOrEqual( 1, $wpdb->num_queries - $before );
		$this->assertStringContainsString( '<select', $html );

		$ours = static function ( $handles ) {
			return array_filter(
				(array) $handles,
				static function ( $h ) {
					return 0 === strpos( (string) $h, 'perfdd' );
				}
			);
		};
		$this->assertSame( array(), $ours( wp_scripts()->queue ) );
		$this->assertSame( array(), $ours( wp_styles()->queue ) );
	}

	private const WINDOWS = "09:00-12:00\n13:00-16:00 Sat";

	public function test_slot_row_offers_only_the_windows_of_the_chosen_day() {
		$this->settings(
			array(
				'ask_slot'       => 'optional',
				'delivery_slots' => self::WINDOWS,
			)
		);
		$this->product();
		$_POST['post_data'] = 'perfdd_date=2027-03-05&perfdd_date_for=delivery'; // A Friday.
		$html               = $this->rendered();
		$this->assertStringContainsString( '<tr class="perfdd-slot">', $html );
		$this->assertStringContainsString( '>Delivery time</label>', $html );
		$this->assertStringContainsString( 'name="perfdd_slot"', $html );
		$this->assertStringContainsString( '<option value="09:00-12:00">09:00-12:00</option>', $html );
		$this->assertStringNotContainsString( '13:00-16:00', $html );
		$this->assertStringContainsString( 'No preference', $html );
		$this->assertStringContainsString( 'class="update_totals_on_change"', $html );

		$_POST['post_data'] = 'perfdd_date=2027-03-06&perfdd_date_for=delivery&perfdd_slot=13%3A00-16%3A00'; // A Saturday.
		$html               = $this->rendered();
		$this->assertStringContainsString( '13:00-16:00', $html );
		$this->assertMatchesRegularExpression( '/<option value="13:00-16:00" selected/', $html );
	}

	public function test_required_slot_row_has_no_empty_choice() {
		$this->settings(
			array(
				'ask_slot'       => 'required',
				'delivery_slots' => self::WINDOWS,
			)
		);
		$this->product();
		$html = $this->rendered();
		$this->assertStringNotContainsString( 'No preference', $html );
		$this->assertStringContainsString( '<abbr class="required"', substr( $html, (int) strpos( $html, 'perfdd-slot' ) ) );
	}

	public function test_no_slot_row_when_off_or_no_window_for_the_date() {
		$this->settings( array( 'delivery_slots' => self::WINDOWS ) );
		$this->product();
		$this->assertStringNotContainsString( 'perfdd-slot', $this->rendered() );

		$this->settings(
			array(
				'ask_slot'       => 'optional',
				'delivery_slots' => '13:00-16:00 Sat',
			)
		);
		$_POST['post_data'] = 'perfdd_date=2027-03-05&perfdd_date_for=delivery';
		$this->assertStringNotContainsString( 'perfdd-slot', $this->rendered() );
	}

	public function test_slot_row_adds_no_queries() {
		global $wpdb;
		$this->product();
		$count = function ( array $extra ) use ( $wpdb ): int {
			$this->settings( $extra );
			wp_cache_delete( 'perfdd_settings', 'options' );
			wp_cache_delete( 'perfdd_closed_dates', 'options' );
			Rules::reset();
			$before = $wpdb->num_queries;
			$this->rendered();
			return $wpdb->num_queries - $before;
		};

		$this->assertSame(
			$count( array() ),
			$count(
				array(
					'ask_slot'       => 'optional',
					'delivery_slots' => self::WINDOWS,
				)
			)
		);
	}

	private function take( string $ymd, ?string $slot, int $times ) {
		$counts = (array) get_option( 'perfdd_counts', Limits::empty_counts() );
		for ( $i = 0; $i < $times; $i++ ) {
			$counts = Limits::add( $counts, 'delivery', $ymd, $slot, 1 );
		}
		update_option( 'perfdd_counts', $counts, false );
		Rules::reset();
	}

	public function test_a_full_date_and_a_full_window_are_not_listed() {
		$this->settings(
			array(
				'delivery_limit' => '2',
				'ask_slot'       => 'optional',
				'delivery_slots' => "09:00-12:00 1\n13:00-16:00",
			)
		);
		$this->product();
		$this->take( '2027-03-04', null, 2 );
		$this->take( '2027-03-05', '09:00-12:00', 1 );
		$_POST['post_data'] = 'perfdd_date=2027-03-05&perfdd_date_for=delivery';
		$html               = $this->rendered();
		$this->assertNotContains( '2027-03-04', $this->values( $html ) );
		$this->assertContains( '2027-03-05', $this->values( $html ) );
		$this->assertStringNotContainsString( '09:00-12:00', $html );
		$this->assertStringContainsString( '13:00-16:00', $html );
	}

	public function test_with_no_limit_set_the_output_is_as_before() {
		$this->product();
		$this->settings();
		$plain = $this->rendered();
		$this->take( '2027-03-04', null, 5 );
		$this->assertSame( $plain, $this->rendered() );
		$this->assertContains( '2027-03-04', $this->values( $this->rendered() ), 'A date with counts and no limit is still offered.' );
	}

	public function test_a_limit_adds_no_queries_to_the_page() {
		global $wpdb;
		$this->product();
		$count = function ( array $extra ) use ( $wpdb ): int {
			$this->settings( $extra );
			$this->take( '2027-03-04', null, 2 );
			foreach ( array( 'perfdd_settings', 'perfdd_closed_dates', 'perfdd_counts' ) as $name ) {
				wp_cache_delete( $name, 'options' );
			}
			wp_cache_delete( 'alloptions', 'options' );
			Rules::reset();
			$before = $wpdb->num_queries;
			$this->rendered();
			return $wpdb->num_queries - $before;
		};
		$plain = $count( array() );
		$this->assertLessThanOrEqual( $plain, $count( array( 'delivery_limit' => '2' ) ) );
	}

	public function test_a_forged_window_is_refused_on_validate() {
		$this->settings(
			array(
				'ask_slot'       => 'optional',
				'delivery_slots' => self::WINDOWS,
			)
		);
		$this->product();
		$_POST['perfdd_date'] = '2027-03-03';
		$_POST['perfdd_slot'] = '01:00-02:00';
		$errors               = new WP_Error();
		Classic::validate( array(), $errors );
		$this->assertSame( 'That time is no longer available. Please choose another time.', $errors->get_error_message() );
		$this->assertSame( 'refused', Validator::last()['slot_status'] );
	}

	public function test_registered_on_the_review_table_and_validation() {
		Classic::register();
		$this->assertNotFalse( has_action( 'woocommerce_review_order_before_order_total', array( Classic::class, 'render' ) ) );
		$this->assertNotFalse( has_action( 'woocommerce_after_checkout_validation', array( Classic::class, 'validate' ) ) );
	}
}
