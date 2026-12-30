<?php
/**
 * Blocks: the block checkout field, the Store API data and the server check (SPEC F3, F5).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests\Checkout;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use DateTimeImmutable;
use Performant\DeliveryDate\Checkout\Blocks;
use Performant\DeliveryDate\Checkout\Validator;
use Performant\DeliveryDate\Limits;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Settings;
use WP_Error;
use WP_UnitTestCase;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hooks, fired here as WooCommerce fires them.

/**
 * Covers Checkout\Blocks.
 */
class BlocksTest extends WP_UnitTestCase {

	/** Tuesday 2027-03-02, 10:00 store time. */
	private const NOW = '2027-03-02 10:00:00';

	/**
	 * WooCommerce's checkout fields service.
	 *
	 * @var CheckoutFields
	 */
	private $fields;

	public function set_up() {
		parent::set_up();
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		$this->fields = Package::container()->get( CheckoutFields::class );
		$this->fields->deregister_checkout_field( Blocks::FIELD );
		$this->fields->deregister_checkout_field( Blocks::SLOT_FIELD );
		WC()->initialize_session();
		WC()->initialize_cart();
		delete_option( 'perfdd_settings' );
		delete_option( 'perfdd_status' );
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
		Blocks::reset();
		WC()->session->set( 'chosen_shipping_methods', array( 'flat_rate:1' ) );
	}

	public function tear_down() {
		remove_all_filters( 'perfdd_now' );
		remove_all_filters( 'perfdd_item_lead_days' );
		update_option( 'timezone_string', '' );
		if ( $this->fields ) {
			$this->fields->deregister_checkout_field( Blocks::FIELD );
			$this->fields->deregister_checkout_field( Blocks::SLOT_FIELD );
		}
		Rules::reset();
		Validator::reset();
		Blocks::reset();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		parent::tear_down();
	}

	/**
	 * Monday to Saturday open (or every day), delivery lead 1.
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

	private function product() {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Thing' );
		$p->set_regular_price( '5' );
		$p->save();
		WC()->cart->add_to_cart( $p->get_id() );
		return $p;
	}

	public function test_registers_a_select_of_every_date_that_could_be_offered() {
		$this->settings(
			array(
				'delivery_days' => array( 1, 2, 3, 4, 5, 6, 7 ),
				'pickup_days'   => array( 1, 2, 3, 4, 5, 6, 7 ),
				'max_days'      => '120',
			)
		);
		Blocks::setup();

		$field = $this->fields->get_additional_fields()[ Blocks::FIELD ] ?? null;
		$this->assertNotNull( $field, 'perfdd/date is registered.' );
		$this->assertSame( 'select', $field['type'] );
		$this->assertSame( 'order', $this->fields->get_field_location( Blocks::FIELD ) );
		$this->assertFalse( $field['required'] );
		$this->assertSame( '2027-03-02', $field['options'][0]['value'], 'The first option is the store date.' );
		$this->assertSame( 'Tuesday, 2 March 2027', $field['options'][0]['label'] );
		$this->assertLessThanOrEqual( 122, count( $field['options'] ) );
		$this->assertCount( 122, $field['options'], 'Store date through store date + 120 + 1, every day open.' );
		$this->assertArrayNotHasKey( 'block_field', (array) get_option( 'perfdd_status', array() ) );
	}

	public function test_store_api_cart_carries_the_offered_dates() {
		$this->settings();
		$this->product();

		$data = $this->cart_extension();
		$this->assertTrue( $data['ask'] );
		$this->assertSame( 'delivery', $data['choice'] );
		$this->assertSame( 'ok', $data['status'] );
		$this->assertSame( '2027-03-03', $data['dates'][0]['value'], 'Wednesday is the first open day after Tuesday.' );
		$this->assertSame( '2027-03-03', $data['selected'] );
		$this->assertFalse( $data['required'] );
	}

	public function test_store_api_cart_follows_item_lead_days() {
		$this->settings();
		$this->product();
		add_filter(
			'perfdd_item_lead_days',
			static function () {
				return 5;
			}
		);

		$data = $this->cart_extension();
		// Open days after Tue 2 March: Wed 3, Thu 4, Fri 5, Sat 6, (Sunday closed) Mon 8.
		$this->assertSame( '2027-03-08', $data['dates'][0]['value'] );
	}

	/**
	 * Slot settings: delivery windows (one starts before the store time) and pickup windows.
	 *
	 * @param array<string,mixed> $extra Settings to override.
	 */
	private function slot_settings( array $extra = array() ) {
		$this->settings(
			array_merge(
				array(
					'ask_slot'       => 'optional',
					'delivery_slots' => "08:00-10:00\n12:00-14:00",
					'pickup_slots'   => '16:00-18:00',
				),
				$extra
			)
		);
	}

	public function test_slot_field_lists_every_window_of_both_choices() {
		$this->slot_settings();
		Blocks::setup();

		$field = $this->fields->get_additional_fields()[ Blocks::SLOT_FIELD ] ?? null;
		$this->assertNotNull( $field );
		$this->assertSame( 'select', $field['type'] );
		$this->assertFalse( $field['required'] );
		$this->assertSame( 'Time', $field['label'] );
		$this->assertSame( array( '08:00-10:00', '12:00-14:00', '16:00-18:00' ), array_column( $field['options'], 'value' ) );
		$this->assertArrayNotHasKey( 'slot_field', (array) get_option( 'perfdd_status', array() ) );
	}

	public function test_slot_field_is_absent_when_slots_are_off() {
		$this->settings();
		$this->product();
		Blocks::setup();

		$this->assertArrayNotHasKey( Blocks::SLOT_FIELD, $this->fields->get_additional_fields() );
		$data = $this->cart_extension();
		$this->assertSame( 'off', $data['slot_ask'] );
		$this->assertArrayNotHasKey( 'slots', $data );
		$this->assertArrayNotHasKey( 'slot_windows', $data );
	}

	public function test_store_api_leaves_out_a_full_date_and_a_full_window() {
		$this->slot_settings(
			array(
				'delivery_lead'  => '0',
				'delivery_limit' => '2',
				'delivery_slots' => "08:00-10:00 1\n12:00-14:00",
			)
		);
		$this->product();
		$first  = Blocks::data()['dates'][0]['value'];
		$next   = Blocks::data()['dates'][1]['value'];
		$counts = Limits::add( Limits::empty_counts(), 'delivery', $first, null, 1 );
		$counts = Limits::add( $counts, 'delivery', $first, null, 1 );
		$counts = Limits::add( $counts, 'delivery', $next, '08:00-10:00', 1 );
		update_option( 'perfdd_counts', $counts, false );
		Rules::reset();

		$data   = Blocks::data();
		$values = array_column( $data['dates'], 'value' );
		$this->assertNotContains( $first, $values );
		$this->assertContains( $next, $values );
		$this->assertArrayNotHasKey( $first, $data['slots'] );
		$windows = array_column( $data['slot_windows'], 'value' );
		$set     = array_map( static fn( $i ) => $windows[ $i ], $data['slot_sets'][ $data['slots'][ $next ] ] );
		$this->assertSame( array( '12:00-14:00' ), $set );
	}

	public function test_store_api_lists_per_date_only_the_windows_offered_that_day() {
		$this->slot_settings( array( 'delivery_lead' => '0' ) );
		$this->product();

		$data = $this->cart_extension();
		$this->assertSame( 'optional', $data['slot_ask'] );
		$names = static function ( array $data, string $ymd ): array {
			return array_map(
				static function ( $i ) use ( $data ) {
					return $data['slot_windows'][ $i ]['value'];
				},
				$data['slot_sets'][ $data['slots'][ $ymd ] ]
			);
		};
		$this->assertSame( array( '12:00-14:00' ), $names( $data, '2027-03-02' ), 'Today at 10:00: the 08:00 window has started.' );
		$this->assertSame( array( '08:00-10:00', '12:00-14:00' ), $names( $data, '2027-03-03' ) );
		$this->assertCount( count( $data['dates'] ), $data['slots'], 'Only offered dates.' );
	}

	public function test_slot_data_stays_small_with_12_windows_and_60_dates() {
		$lines = array();
		for ( $h = 6; $h < 18; $h++ ) {
			$lines[] = sprintf( '%02d:00-%02d:30', $h, $h );
		}
		$this->settings(
			array(
				'delivery_days' => array( 1, 2, 3, 4, 5, 6, 7 ),
				'max_days'      => '60',
			)
		);
		$this->product();
		$off = strlen( wp_json_encode( $this->cart_extension() ) );
		$this->settings(
			array(
				'ask_slot'       => 'optional',
				'delivery_slots' => implode( "\n", $lines ),
			)
		);
		Rules::reset();
		$on = strlen( wp_json_encode( $this->cart_extension() ) );
		$this->assertLessThanOrEqual( 2048, $on - $off );
	}

	/**
	 * Posted block checkout fields.
	 *
	 * @param string $date The date.
	 * @param string $slot The window.
	 * @return array<string,string>
	 */
	private function posted( string $date, string $slot ): array {
		return array(
			Blocks::FIELD      => $date,
			Blocks::SLOT_FIELD => $slot,
		);
	}

	public function test_location_check_refuses_a_window_that_is_not_offered() {
		$this->slot_settings();
		$this->product();
		Blocks::setup();
		$refused = 'That time is no longer available. Please choose another time.';

		$errors = new WP_Error();
		do_action( 'woocommerce_blocks_validate_location_order_fields', $errors, $this->posted( '2027-03-03', '16:00-18:00' ), 'other' );
		$this->assertContains( $refused, $errors->get_error_messages(), 'A pickup window is not offered to a delivery cart.' );

		$errors = new WP_Error();
		do_action( 'woocommerce_blocks_validate_location_order_fields', $errors, $this->posted( '2027-03-03', '12:00-14:00' ), 'other' );
		$this->assertFalse( $errors->has_errors() );
	}

	/**
	 * GET /wc/store/v1/cart's extensions.perfdd.
	 *
	 * @return array<string,mixed>
	 */
	private function cart_extension(): array {
		$response = rest_do_request( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );
		$data     = json_decode( wp_json_encode( $response->get_data() ), true );
		$this->assertIsArray( $data['extensions']['perfdd'] ?? null, 'extensions.perfdd is in the cart response.' );
		return $data['extensions']['perfdd'];
	}

	public function test_validate_action_refuses_a_closed_date_and_accepts_an_offered_one() {
		$this->settings();
		$this->product();
		Blocks::setup();

		$errors = new WP_Error();
		do_action( 'woocommerce_validate_additional_field', $errors, Blocks::FIELD, '2027-03-07' );
		$this->assertContains( 'That date is no longer available. Please choose another date.', $errors->get_error_messages() );

		$errors = new WP_Error();
		do_action( 'woocommerce_validate_additional_field', $errors, Blocks::FIELD, '2027-03-03' );
		$this->assertFalse( $errors->has_errors() );

		$errors = new WP_Error();
		do_action( 'woocommerce_validate_additional_field', $errors, 'other/field', '2027-03-07' );
		$this->assertFalse( $errors->has_errors(), 'Other fields are left alone.' );
	}

	public function test_location_check_requires_an_empty_date_only_when_required() {
		$this->settings( array( 'required' => '1' ) );
		$this->product();

		$errors = new WP_Error();
		do_action( 'woocommerce_blocks_validate_location_order_fields', $errors, array( Blocks::FIELD => '' ), 'other' );
		$this->assertContains( 'Please choose a delivery date.', $errors->get_error_messages() );

		$errors = new WP_Error();
		do_action( 'woocommerce_blocks_validate_location_order_fields', $errors, array(), 'other' );
		$this->assertFalse( $errors->has_errors(), 'A field the page never loaded does not block the order (F5).' );

		$this->settings( array( 'required' => '' ) );
		$errors = new WP_Error();
		do_action( 'woocommerce_blocks_validate_location_order_fields', $errors, array( Blocks::FIELD => '' ), 'other' );
		$this->assertFalse( $errors->has_errors() );
	}

	public function test_refused_registration_is_recorded_without_a_fatal() {
		$this->settings();
		// Someone else holds the id: WooCommerce refuses ours with _doing_it_wrong.
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => Blocks::FIELD,
				'label'    => 'Taken',
				'location' => 'order',
			)
		);
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		Blocks::setup();

		$status = (array) get_option( 'perfdd_status', array() );
		$this->assertNotEmpty( $status['block_field'] ?? '', 'The refusal is kept for the status header.' );

		$this->fields->deregister_checkout_field( Blocks::FIELD );
		Blocks::reset();
		Blocks::setup();
		$status = (array) get_option( 'perfdd_status', array() );
		$this->assertArrayNotHasKey( 'block_field', $status, 'A later success clears it.' );
	}

	/**
	 * Run the enqueue hook on a URL and say whether our script is queued.
	 *
	 * @param string $url The URL to load.
	 */
	private function enqueued_on( string $url ): bool {
		wp_dequeue_script( 'perfdd-checkout-blocks' );
		wp_deregister_script( 'perfdd-checkout-blocks' );
		$this->go_to( $url );
		Blocks::enqueue();
		return wp_script_is( 'perfdd-checkout-blocks', 'enqueued' );
	}

	public function test_script_is_enqueued_only_on_the_block_checkout_page() {
		$checkout = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:woocommerce/checkout --><div class="wp-block-woocommerce-checkout"></div><!-- /wp:woocommerce/checkout -->',
			)
		);
		$cart     = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart"></div><!-- /wp:woocommerce/cart -->',
			)
		);
		update_option( 'woocommerce_checkout_page_id', $checkout );
		update_option( 'woocommerce_cart_page_id', $cart );

		$this->assertTrue( $this->enqueued_on( get_permalink( $checkout ) ), 'the block checkout page' );
		$this->assertSame( array( 'wp-data' ), wp_scripts()->registered['perfdd-checkout-blocks']->deps );
		$this->assertSame( 1, wp_scripts()->get_data( 'perfdd-checkout-blocks', 'group' ), 'in the footer' );
		$this->assertFalse( $this->enqueued_on( home_url( '/' ) ), 'the front page' );
		$this->assertFalse( $this->enqueued_on( get_permalink( $cart ) ), 'the cart page' );
		$this->assertFalse( $this->enqueued_on( add_query_arg( 'order-received', '1', get_permalink( $checkout ) ) ), 'the order-received page' );
	}

	public function test_script_is_under_15_kb() {
		$this->assertLessThan( 15 * 1024, filesize( PERFDD_DIR . '/assets/checkout-blocks.js' ) );
	}
}
