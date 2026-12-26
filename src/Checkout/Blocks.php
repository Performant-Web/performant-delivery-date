<?php
/**
 * Blocks: the date field in the block checkout, the cart's dates in the Store API, and the server check (SPEC F3, F5).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Checkout;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;
use DateTimeImmutable;
use DateTimeZone;
use Performant\DeliveryDate\Calendar;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Settings;
use Performant\DeliveryDate\Slots;
use Throwable;
use WP_Error;
use WP_REST_Request;

/**
 * The field's options are fixed at registration, so it lists every date that could be offered;
 * the Store API tells the page which of them this cart is offered (SPEC §15 q1).
 */
final class Blocks {

	public const FIELD = 'perfdd/date';

	public const SLOT_FIELD = 'perfdd/slot';

	/**
	 * Whether WooCommerce holds the time window field on this request.
	 *
	 * @var bool
	 */
	private static $slot_registered = false;

	/**
	 * Whether this request has registered the field and the Store API data.
	 *
	 * @var bool
	 */
	private static $done = false;

	/**
	 * The method of the Store API request being served, so a partial update (PUT) is not checked as a placed order.
	 *
	 * @var string
	 */
	private static $method = '';

	/**
	 * Hook in. Nothing is read here: the settings query waits for the checkout page or a Store API request (SPEC §10).
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'on_page' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'rest_pre_dispatch', array( self::class, 'on_rest' ), 10, 3 );
		add_action( 'woocommerce_validate_additional_field', array( self::class, 'validate_field' ), 10, 3 );
		add_action( 'woocommerce_blocks_validate_location_order_fields', array( self::class, 'validate_location' ), 10, 2 );
	}

	/**
	 * The checkout and order-received pages.
	 */
	public static function on_page(): void {
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			self::setup();
		}
	}

	/**
	 * The script that shows this cart's dates in the block checkout: only on a checkout page that holds the block (SPEC §10).
	 */
	public static function enqueue(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ! has_block( 'woocommerce/checkout', get_queried_object_id() ) ) {
			return;
		}
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			return;
		}
		wp_enqueue_script( 'perfdd-checkout-blocks', plugins_url( 'assets/checkout-blocks.js', PERFDD_FILE ), array( 'wp-data' ), PERFDD_VERSION, true );
		$config = array(
			'fieldLabel'     => Settings::label( 'delivery' ),
			'noDelivery'     => __( 'No delivery date can be offered right now. You can still place your order.', 'performant-delivery-date-for-woocommerce' ),
			'noPickup'       => __( 'No pickup date can be offered right now. You can still place your order.', 'performant-delivery-date-for-woocommerce' ),
			'slotFieldLabel' => __( 'Time', 'performant-delivery-date-for-woocommerce' ),
			'slotDelivery'   => __( 'Delivery time', 'performant-delivery-date-for-woocommerce' ),
			'slotPickup'     => __( 'Pickup time', 'performant-delivery-date-for-woocommerce' ),
			'noPreference'   => __( 'No preference', 'performant-delivery-date-for-woocommerce' ),
		);
		wp_add_inline_script( 'perfdd-checkout-blocks', 'window.perfddCheckoutBlocks = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * Store API requests (the cart, the checkout). Returns the dispatch result unchanged.
	 *
	 * @param mixed $result  The short-circuit result.
	 * @param mixed $server  The REST server.
	 * @param mixed $request The request.
	 * @return mixed
	 */
	public static function on_rest( $result, $server, $request ) {
		unset( $server );
		if ( $request instanceof WP_REST_Request && 0 === strpos( $request->get_route(), '/wc/store/' ) ) {
			self::$method = $request->get_method();
			self::setup();
		}
		return $result;
	}

	/**
	 * Register the field and the Store API data, once per request. Never fatal (SPEC §6 rule 1).
	 */
	public static function setup(): void {
		if ( self::$done ) {
			return;
		}
		self::$done = true;
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) || ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		self::register_field();
		self::register_slot_field();
		self::register_store_data();
	}

	/**
	 * Forget the per-request state (tests).
	 */
	public static function reset(): void {
		self::$done            = false;
		self::$method          = '';
		self::$slot_registered = false;
	}

	/**
	 * Register perfdd/date, and record in perfdd_status whether WooCommerce took it.
	 */
	public static function register_field(): void {
		$error = null;
		try {
			$options = self::options();
			$result  = woocommerce_register_additional_checkout_field( self::field( self::FIELD, Settings::label( 'delivery' ), $options ) );
			if ( is_wp_error( $result ) ) {
				$error = $result->get_error_message();
			} elseif ( ! self::registered( self::FIELD, $options ) ) {
				// WooCommerce refuses a field with _doing_it_wrong and returns nothing.
				$error = __( 'WooCommerce did not register the block checkout date field.', 'performant-delivery-date-for-woocommerce' );
			}
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		self::record_status( 'block_field', $error );
	}

	/**
	 * Register perfdd/slot when time windows are asked for and at least one exists (SPEC F10), and record the outcome.
	 */
	public static function register_slot_field(): void {
		$error   = null;
		$options = array();
		try {
			$options = self::slot_options();
			if ( 'off' === Settings::get( 'ask_slot' ) || ! $options ) {
				self::record_status( 'slot_field', null );
				return;
			}
			$result = woocommerce_register_additional_checkout_field( self::field( self::SLOT_FIELD, __( 'Time', 'performant-delivery-date-for-woocommerce' ), $options ) );
			if ( is_wp_error( $result ) ) {
				$error = $result->get_error_message();
			} elseif ( ! self::registered( self::SLOT_FIELD, $options ) ) {
				$error = __( 'WooCommerce did not register the block checkout time field.', 'performant-delivery-date-for-woocommerce' );
			}
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		self::$slot_registered = null === $error;
		self::record_status( 'slot_field', $error );
	}

	/**
	 * Every window of both choices, once each, in the order they were saved.
	 *
	 * @return list<array{value:string,label:string}>
	 */
	public static function slot_options(): array {
		$options = array();
		foreach ( array( 'delivery', 'pickup' ) as $choice ) {
			$stored = Settings::get( $choice . '_slots' );
			foreach ( is_array( $stored ) ? $stored : array() as $slot ) {
				if ( is_array( $slot ) && Slots::readable( array( $slot ) ) ) {
					$text             = Slots::text( $slot );
					$options[ $text ] = array(
						'value' => $text,
						'label' => $text,
					);
				}
			}
		}
		return array_values( $options );
	}

	/**
	 * The field definition.
	 *
	 * @param string                                 $id      The field id.
	 * @param string                                 $label   The label.
	 * @param list<array{value:string,label:string}> $options The select's options.
	 * @return array<string,mixed>
	 */
	private static function field( string $id, string $label, array $options ): array {
		$field = array(
			'id'       => $id,
			'label'    => $label,
			'location' => 'order',
			'type'     => 'select',
			// Never required in WooCommerce's eyes, so a cart with no open date can always order (SPEC §6 rule 1).
			'required' => false,
			'options'  => $options,
		);
		// Order\Display prints the date itself; WooCommerce would print a second copy.
		$field['show_in_order_confirmation'] = false;
		// Older WooCommerce has no cart rules; the stub PHPStan reads always has the method.
		if ( method_exists( CheckoutFields::class, 'is_conditional_field' ) ) { // @phpstan-ignore function.alreadyNarrowedType
			// The rule form of WooCommerce's checkout-document-schema.json: cart.needs_shipping is a boolean.
			$field['hidden'] = array(
				'type'       => 'object',
				'properties' => array(
					'cart' => array(
						'properties' => array(
							'needs_shipping' => array( 'const' => false ),
						),
					),
				),
			);
		}
		return $field;
	}

	/**
	 * Every date from the store date through the store date plus max_days plus 1 that is open for delivery or pickup.
	 *
	 * @return list<array{value:string,label:string}>
	 */
	public static function options(): array {
		$max      = (int) Settings::get( 'max_days' );
		$delivery = Rules::calendar_rules( 'delivery', 0 );
		$pickup   = Rules::calendar_rules( 'pickup', 0 );
		$date     = Rules::now()->setTime( 0, 0 );
		$options  = array();
		for ( $i = 0; $i <= $max + 1; $i++ ) {
			$ymd = $date->format( 'Y-m-d' );
			if ( Calendar::is_open( $ymd, $delivery ) || Calendar::is_open( $ymd, $pickup ) ) {
				$options[] = array(
					'value' => $ymd,
					'label' => Classic::display( $ymd ),
				);
			}
			$date = $date->modify( '+1 day' );
		}
		return $options;
	}

	/**
	 * Whether WooCommerce holds our field with our options.
	 *
	 * @param string                                 $id      The field id.
	 * @param list<array{value:string,label:string}> $options The options we passed.
	 */
	private static function registered( string $id, array $options ): bool {
		$field = Package::container()->get( CheckoutFields::class )->get_additional_fields()[ $id ] ?? null;
		return is_array( $field ) && 'select' === ( $field['type'] ?? '' )
			&& array_column( (array) ( $field['options'] ?? array() ), 'value' ) === array_column( $options, 'value' );
	}

	/**
	 * Keep the registration error for the status header, writing only on a change.
	 *
	 * @param string      $key   The perfdd_status key.
	 * @param string|null $error The error message, or null after a success.
	 */
	private static function record_status( string $key, ?string $error ): void {
		$status = get_option( 'perfdd_status', array() );
		$status = is_array( $status ) ? $status : array();
		$before = $status[ $key ] ?? null;
		if ( null === $error ) {
			unset( $status[ $key ] );
		} else {
			$status[ $key ] = $error;
		}
		if ( $before !== $error ) {
			update_option( 'perfdd_status', $status, false );
		}
	}

	/**
	 * Publish the cart's offered dates under extensions.perfdd of the Store API cart.
	 */
	private static function register_store_data(): void {
		try {
			woocommerce_store_api_register_endpoint_data(
				array(
					'endpoint'        => CartSchema::IDENTIFIER,
					'namespace'       => 'perfdd',
					'data_callback'   => array( self::class, 'data' ),
					'schema_callback' => array( self::class, 'schema' ),
					'schema_type'     => ARRAY_A,
				)
			);
		} catch ( Throwable $e ) {
			return;
		}
	}

	/**
	 * Check a posted date (SPEC F5 steps 1 and 2). WooCommerce runs this only for a non-empty value.
	 *
	 * @param WP_Error $errors The field's errors.
	 * @param string   $key    The field id.
	 * @param mixed    $value  The posted value.
	 */
	public static function validate_field( $errors, $key, $value ): void {
		if ( self::FIELD !== $key ) {
			return;
		}
		self::check( $errors, $value, true );
	}

	/**
	 * Check an empty or missing date when an order is placed: WooCommerce skips the per-field action for those.
	 *
	 * @param WP_Error            $errors The location's errors.
	 * @param array<string,mixed> $fields The posted fields of the location.
	 */
	public static function validate_location( $errors, $fields ): void {
		if ( in_array( self::$method, array( 'PUT', 'PATCH' ), true ) ) {
			return;
		}
		$fields = (array) $fields;
		$value  = $fields[ self::FIELD ] ?? null;
		$slot   = self::$slot_registered ? ( $fields[ self::SLOT_FIELD ] ?? null ) : null;
		$known  = self::$slot_registered && array_key_exists( self::SLOT_FIELD, $fields );
		if ( is_string( $value ) && '' !== trim( $value ) ) {
			// validate_field() has checked the date; the window needs the date too, so it is checked here.
			if ( self::$slot_registered ) {
				self::check( $errors, $value, true, $slot, $known, true );
			}
			return;
		}
		self::check( $errors, null, array_key_exists( self::FIELD, $fields ), $slot, $known );
	}

	/**
	 * Run the shared check and add its message.
	 *
	 * @param mixed $errors  A WP_Error.
	 * @param mixed $value   The posted value.
	 * @param bool  $present Whether the field was posted.
	 * @param mixed $slot    The posted time window.
	 * @param bool  $slot_known Whether the time window was posted.
	 * @param bool  $slot_only Add only the time window's message (the date's was added already).
	 */
	private static function check( $errors, $value, bool $present, $slot = null, bool $slot_known = false, bool $slot_only = false ): void {
		if ( ! $errors instanceof WP_Error || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		try {
			$verdict = Validator::for_request( $value, $present, WC()->cart, self::chosen_methods(), $slot, $slot_known );
		} catch ( Throwable $e ) {
			return; // The order goes through (SPEC F5 step 4).
		}
		if ( null === $verdict['message'] ) {
			return;
		}
		if ( in_array( $verdict['slot_status'], array( 'refused', 'missing' ), true ) ) {
			$errors->add( 'perfdd_slot', $verdict['message'] );
		} elseif ( ! $slot_only ) {
			$errors->add( 'perfdd_date', $verdict['message'] );
		}
	}

	/**
	 * The extensions.perfdd data for the current cart (SPEC F3). Any failure leaves the field unasked.
	 *
	 * @return array<string,mixed>
	 */
	public static function data(): array {
		$data = array(
			'ask'      => false,
			'choice'   => 'delivery',
			'label'    => '',
			'help'     => '',
			'required' => false,
			'status'   => 'no_date',
			'dates'    => array(),
			'selected' => null,
		);
		try {
			if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
				return $data;
			}
			$cart  = Rules::for_cart( WC()->cart, self::chosen_methods() );
			$dates = array_values( (array) ( $cart['offered']['dates'] ?? array() ) );
			$data  = array_merge(
				$data,
				array(
					'ask'      => (bool) $cart['ask'],
					'choice'   => (string) $cart['choice'],
					'label'    => (string) $cart['label'],
					'help'     => (string) Settings::get( 'help' ),
					'required' => array() !== $dates && (bool) Settings::get( 'required' ),
					'status'   => array() === $dates ? 'no_date' : 'ok',
					'selected' => array() !== $dates && Settings::get( 'preselect' ) ? (string) $dates[0] : null,
				)
			);
			foreach ( $dates as $ymd ) {
				$data['dates'][] = array(
					'value' => (string) $ymd,
					'label' => Classic::display( (string) $ymd ),
				);
			}
			$data = array_merge( $data, self::slot_data( $cart, $dates ) );
		} catch ( Throwable $e ) {
			$data['ask'] = false;
		}
		return $data;
	}

	/**
	 * The time window keys of extensions.perfdd (SPEC F10). Off, or with no window saved, it is only slot_ask.
	 *
	 * The windows are listed once (slot_windows); each offered date names a set (slots: date => set number)
	 * and each set lists indexes into slot_windows (slot_sets), so 60 dates cost bytes, not kilobytes (SPEC §10).
	 *
	 * @param array<string,mixed> $cart  What Rules::for_cart() returned.
	 * @param string[]            $dates The offered dates.
	 * @return array<string,mixed>
	 */
	private static function slot_data( array $cart, array $dates ): array {
		$ask = (string) Settings::get( 'ask_slot' );
		$all = self::slot_options();
		if ( 'off' === $ask || ! $all ) {
			return array( 'slot_ask' => 'off' );
		}
		$index  = array_flip( array_column( $all, 'value' ) );
		$stored = Settings::get( $cart['choice'] . '_slots' );
		$stored = is_array( $stored ) ? $stored : array();
		$now    = Rules::now();
		$sets   = array();
		$by_day = array();
		foreach ( $dates as $ymd ) {
			$weekday = (int) ( new DateTimeImmutable( $ymd . ' 12:00:00', new DateTimeZone( 'UTC' ) ) )->format( 'N' );
			$found   = Slots::offered( $stored, $ymd, $weekday, $now->format( 'Y-m-d' ), $now->format( 'H:i' ) )['offered'];
			$set     = array();
			foreach ( $found as $text ) {
				if ( isset( $index[ $text ] ) ) {
					$set[] = $index[ $text ];
				}
			}
			$key = implode( ',', $set );
			if ( ! isset( $sets[ $key ] ) ) {
				$sets[ $key ] = array(
					'id'      => count( $sets ),
					'windows' => $set,
				);
			}
			$by_day[ $ymd ] = $sets[ $key ]['id'];
		}
		return array(
			'slot_ask'     => $ask,
			'slot_windows' => $all,
			'slot_sets'    => array_column( $sets, 'windows' ),
			'slots'        => $by_day,
		);
	}

	/**
	 * The schema of extensions.perfdd.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function schema(): array {
		$prop    = static function ( $type, string $description, array $extra = array() ): array {
			return array_merge(
				array(
					'description' => $description,
					'type'        => $type,
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
				$extra
			);
		};
		$date    = array(
			'type'       => 'object',
			'properties' => array(
				'value' => array( 'type' => 'string' ),
				'label' => array( 'type' => 'string' ),
			),
		);
		$indexes = array(
			'type'  => 'array',
			'items' => array( 'type' => 'integer' ),
		);
		return array(
			'ask'          => $prop( 'boolean', 'Whether the cart is asked for a date.' ),
			'choice'       => $prop( 'string', 'delivery or pickup.', array( 'enum' => array( 'delivery', 'pickup' ) ) ),
			'label'        => $prop( 'string', 'The field label.' ),
			'help'         => $prop( 'string', 'The help text.' ),
			'required'     => $prop( 'boolean', 'Whether a date must be chosen.' ),
			'status'       => $prop( 'string', 'ok, or no_date when no date can be offered.', array( 'enum' => array( 'ok', 'no_date' ) ) ),
			'dates'        => $prop( 'array', 'The offered dates.', array( 'items' => $date ) ),
			'selected'     => $prop( array( 'string', 'null' ), 'The date to select first, or null.' ),
			'slot_ask'     => $prop( 'string', 'Whether a time window is asked for: off, optional or required.', array( 'enum' => array( 'off', 'optional', 'required' ) ) ),
			'slot_windows' => $prop( 'array', 'Every time window of both choices, listed once.', array( 'items' => $date ) ),
			'slot_sets'    => $prop( 'array', 'Sets of indexes into slot_windows; the windows one offered date shows.', array( 'items' => $indexes ) ),
			'slots'        => $prop( 'object', 'For each offered date (Y-m-d), the number of its set in slot_sets.', array( 'additionalProperties' => array( 'type' => 'integer' ) ) ),
		);
	}

	/**
	 * The chosen shipping rate ids from the session.
	 *
	 * @return array<int|string,mixed>
	 */
	private static function chosen_methods(): array {
		return function_exists( 'WC' ) && WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods' ) : array();
	}
}
