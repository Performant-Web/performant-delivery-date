<?php
/**
 * Spike for SPEC §15 question 1: what WooCommerce's additional checkout fields API does.
 *
 * Each method probes one question against the installed WooCommerce. No product code is
 * involved: the probe fields exist only inside the test process.
 *
 * @package Performant\DeliveryDate
 */

declare( strict_types=1 );

namespace Performant\DeliveryDate\Tests;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use WP_UnitTestCase;

/**
 * The block checkout's additional field API, one test per question.
 */
class BlockFieldApiTest extends WP_UnitTestCase {

	/**
	 * The service behind woocommerce_register_additional_checkout_field().
	 *
	 * @var CheckoutFields
	 */
	private $fields;

	/**
	 * Skip without WooCommerce and get the service.
	 */
	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		$this->fields = Package::container()->get( CheckoutFields::class );
	}

	/**
	 * Remove every probe field.
	 */
	public function tear_down(): void {
		if ( $this->fields ) {
			foreach ( array_keys( $this->fields->get_additional_fields() ) as $id ) {
				if ( 0 === strpos( $id, 'perfdd-spike/' ) ) {
					$this->fields->deregister_checkout_field( $id );
				}
			}
		}
		parent::tear_down();
	}

	/**
	 * The options for a probe field.
	 *
	 * @param string $question The question name, used in the field id.
	 * @param array  $extra    Options to add or replace.
	 * @return array
	 */
	private function probe( string $question, array $extra = array() ): array {
		return array_merge(
			array(
				'id'       => 'perfdd-spike/' . $question,
				'label'    => 'Probe ' . $question,
				'location' => 'order',
				'type'     => 'text',
			),
			$extra
		);
	}

	/**
	 * A list of select options.
	 *
	 * @param int $count How many.
	 * @return array
	 */
	private function options( int $count ): array {
		$options = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$options[] = array(
				'value' => sprintf( '2030-01-%03d', $i ),
				'label' => 'Day ' . $i,
			);
		}
		return $options;
	}

	/**
	 * Q1: a date type is registered from 11.2.0 and refused before it.
	 */
	public function test_date_type(): void {
		$id    = 'perfdd-spike/date';
		$has   = version_compare( WC_VERSION, '11.2.0', '>=' );
		$types = $this->probe( 'date', array( 'type' => 'date' ) );
		if ( ! $has ) {
			$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		}
		woocommerce_register_additional_checkout_field( $types );
		$this->assertSame(
			$has,
			isset( $this->fields->get_additional_fields()[ $id ] ),
			'A type "date" field is registered from WooCommerce 11.2.0 and refused with a _doing_it_wrong notice before it.'
		);
	}

	/**
	 * Q2: the types the installed code accepts.
	 */
	public function test_accepted_types(): void {
		$expected = version_compare( WC_VERSION, '11.2.0', '>=' )
			? array( 'text', 'select', 'checkbox', 'date' )
			: array( 'text', 'select', 'checkbox' );

		$property = new \ReflectionProperty( $this->fields, 'field_types' );
		$property->setAccessible( true );
		$this->assertSame(
			$expected,
			array_keys( $property->getValue( $this->fields ) ),
			'Types are text, select and checkbox, plus date from 11.2.0.'
		);
	}

	/**
	 * Q3: the order location, and "additional" as the deprecated name.
	 */
	public function test_location(): void {
		woocommerce_register_additional_checkout_field( $this->probe( 'location' ) );
		$this->assertSame( 'order', $this->fields->get_field_location( 'perfdd-spike/location' ) );

		$this->setExpectedDeprecated( 'location' );
		woocommerce_register_additional_checkout_field( $this->probe( 'location-old', array( 'location' => 'additional' ) ) );
		$this->assertSame(
			'order',
			$this->fields->get_field_location( 'perfdd-spike/location-old' ),
			'"additional" is a deprecated alias of "order".'
		);
	}

	/**
	 * Q4: a select with 120 options, the registration hook, and options fixed after registration.
	 */
	public function test_select_and_timing(): void {
		woocommerce_register_additional_checkout_field(
			$this->probe(
				'select',
				array(
					'type'    => 'select',
					'options' => $this->options( 120 ),
				)
			)
		);
		$field = $this->fields->get_additional_fields()['perfdd-spike/select'] ?? null;
		$this->assertNotNull( $field, 'A select with 120 options is accepted.' );
		$this->assertCount( 120, $field['options'] );

		// Registered before after_setup_theme: accepted but flagged.
		global $wp_actions;
		$saved = $wp_actions['after_setup_theme'] ?? 0;
		unset( $wp_actions['after_setup_theme'] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		woocommerce_register_additional_checkout_field( $this->probe( 'early' ) );
		$wp_actions['after_setup_theme'] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertArrayHasKey(
			'perfdd-spike/early',
			$this->fields->get_additional_fields(),
			'Registering before after_setup_theme is flagged with _doing_it_wrong but still registers.'
		);

		// No public way to change options: a second registration of the id is refused.
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		woocommerce_register_additional_checkout_field(
			$this->probe(
				'select',
				array(
					'type'    => 'select',
					'options' => $this->options( 3 ),
				)
			)
		);
		$this->assertCount(
			120,
			$this->fields->get_additional_fields()['perfdd-spike/select']['options'],
			'Options are fixed at registration: re-registering the same id is refused.'
		);
	}

	/**
	 * Q5: the value is order meta, on HPOS and on posts storage.
	 */
	public function test_storage(): void {
		woocommerce_register_additional_checkout_field(
			$this->probe(
				'storage',
				array(
					'type'    => 'select',
					'options' => $this->options( 3 ),
				)
			)
		);

		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		foreach ( array( 'yes', 'no' ) as $hpos ) {
			update_option( 'woocommerce_custom_orders_table_enabled', $hpos );
			$order = new \WC_Order();
			$order->save();

			$storage = method_exists( $this->fields, 'persist_field_for_order' )
				? $this->fields
				: Package::container()->get( \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFieldsStorage::class );
			$storage->persist_field_for_order( 'perfdd-spike/storage', '2030-01-002', $order, 'other', false );
			$order->save();

			$fresh = wc_get_order( $order->get_id() );
			$this->assertSame(
				'2030-01-002',
				$fresh->get_meta( '_wc_other/perfdd-spike/storage' ),
				"Order meta under _wc_other/<id> with HPOS '$hpos'."
			);
			$fresh->delete( true );
		}
		delete_option( 'woocommerce_custom_orders_table_enabled' );
	}

	/**
	 * Q6: a validate_callback and the validate action can refuse a value with our message.
	 */
	public function test_validation(): void {
		woocommerce_register_additional_checkout_field(
			$this->probe(
				'validate',
				array(
					'validate_callback' => static function () {
						return new \WP_Error( 'perfdd_callback', 'Callback message' );
					},
				)
			)
		);
		$field  = $this->fields->get_additional_fields()['perfdd-spike/validate'];
		$result = $this->fields->validate_field( $field, 'x' );
		$this->assertContains( 'Callback message', $result->get_error_messages(), 'The validate_callback message is in the WP_Error.' );

		add_action(
			'woocommerce_validate_additional_field',
			static function ( $errors, $key ) {
				if ( 'perfdd-spike/validate' === $key ) {
					$errors->add( 'perfdd_action', 'Action message' );
				}
			},
			10,
			2
		);
		$result = $this->fields->validate_field( $field, 'x' );
		$this->assertContains( 'Action message', $result->get_error_messages(), 'The woocommerce_validate_additional_field action message is in the WP_Error.' );
	}

	/**
	 * Q7: required and hidden accept cart rules from the version that adds the conditional methods.
	 */
	public function test_conditions(): void {
		$rule = array(
			'type'       => 'object',
			'properties' => array(
				'cart' => array(
					'properties' => array(
						'needs_shipping' => array( 'const' => false ),
					),
				),
			),
		);
		woocommerce_register_additional_checkout_field( $this->probe( 'conditions', array( 'hidden' => $rule ) ) );

		$field       = $this->fields->get_additional_fields()['perfdd-spike/conditions'] ?? null;
		$conditional = method_exists( $this->fields, 'is_conditional_field' );
		$this->assertNotNull( $field );
		if ( $conditional ) {
			$this->assertTrue( $this->fields->is_conditional_field( 'perfdd-spike/conditions' ), 'hidden accepts a rule on the cart (needs_shipping, shipping_rates, items_type).' );
			$this->assertSame( $rule, $field['hidden'] );
		} else {
			$this->assertFalse( $field['hidden'], 'Before the conditional API, hidden is a boolean only and a rule is dropped.' );
		}
	}

	/**
	 * Q8: Store API extension data reaches GET /wc/store/v1/cart.
	 */
	public function test_store_api_extension_data(): void {
		// Checkout\Blocks registers the same namespace on the first Store API request; keep the probe's data.
		remove_filter( 'rest_pre_dispatch', array( \Performant\DeliveryDate\Checkout\Blocks::class, 'on_rest' ) );
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
				'namespace'       => 'perfdd',
				'data_callback'   => static function () {
					return array( 'dates' => array( '2030-01-001' ) );
				},
				'schema_callback' => static function () {
					return array(
						'dates' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					);
				},
				'schema_type'     => ARRAY_A,
			)
		);
		WC()->initialize_session();
		WC()->initialize_cart();
		$response = rest_do_request( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );
		$data     = json_decode( wp_json_encode( $response->get_data() ), true );
		$this->assertSame( array( '2030-01-001' ), $data['extensions']['perfdd']['dates'] ?? null, 'Extension data is in the cart response under extensions.perfdd.' );
	}
}
