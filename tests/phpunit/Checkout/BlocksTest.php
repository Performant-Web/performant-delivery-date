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
}
