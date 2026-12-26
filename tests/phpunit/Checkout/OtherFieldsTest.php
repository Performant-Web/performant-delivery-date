<?php
/**
 * Other checkout fields next to ours: our date still prints, checks and saves in the classic and block checkouts (SPEC §12).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests\Checkout;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use DateTimeImmutable;
use Performant\DeliveryDate\Checkout\Blocks;
use Performant\DeliveryDate\Checkout\Classic;
use Performant\DeliveryDate\Checkout\Validator;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Settings;
use WP_Error;
use WP_UnitTestCase;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hooks, fired here as WooCommerce fires them.
// phpcs:disable WordPress.Security.NonceVerification.Missing -- the posted values are set directly, as WooCommerce would have them after its nonce check.

/**
 * Covers our date field next to another plugin's checkout fields. The other plugin is a test double:
 * its field, row and check are the callbacks below, hooked where that plugin would hook them.
 */
class OtherFieldsTest extends WP_UnitTestCase {

	/** Tuesday 2027-03-02, 10:00 store time. */
	private const NOW = '2027-03-02 10:00:00';

	private const OTHER_VAT  = 'billing_vat_number';
	private const OTHER_NOTE = 'other-plugin/gift-note';

	/**
	 * WooCommerce's checkout fields service.
	 *
	 * @var CheckoutFields
	 */
	private $fields;

	public function set_up() {
		parent::set_up();
		if ( ! function_exists( 'wc_load_cart' ) || ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		wc_load_cart();
		WC()->initialize_session();
		WC()->initialize_cart();
		$this->fields = Package::container()->get( CheckoutFields::class );
		$this->fields->deregister_checkout_field( Blocks::FIELD );
		$this->fields->deregister_checkout_field( self::OTHER_NOTE );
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
		Classic::reset();
		Blocks::reset();
		WC()->session->set( 'chosen_shipping_methods', array( 'flat_rate:1' ) );
	}

	public function tear_down() {
		remove_all_filters( 'perfdd_now' );
		remove_action( 'woocommerce_review_order_before_order_total', array( self::class, 'other_row' ), 5 );
		remove_action( 'woocommerce_after_checkout_validation', array( self::class, 'other_check' ), 5 );
		remove_filter( 'woocommerce_checkout_fields', array( self::class, 'other_fields' ) );
		update_option( 'timezone_string', '' );
		unset( $_POST['post_data'], $_POST['perfdd_date'], $_POST[ self::OTHER_VAT ] );
		if ( $this->fields ) {
			$this->fields->deregister_checkout_field( Blocks::FIELD );
			$this->fields->deregister_checkout_field( self::OTHER_NOTE );
		}
		wp_set_current_user( 0 );
		Rules::reset();
		Validator::reset();
		Classic::reset();
		Blocks::reset();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		parent::tear_down();
	}

	/**
	 * The other plugin's required billing field, registered through woocommerce_checkout_fields.
	 *
	 * @param array<string,mixed> $fields The checkout fields.
	 * @return array<string,mixed>
	 */
	public static function other_fields( $fields ) {
		$fields['billing'][ self::OTHER_VAT ] = array(
			'label'    => 'VAT number',
			'required' => true,
			'priority' => 25,
		);
		return $fields;
	}

	/**
	 * The other plugin's row, printed before the order total, ahead of ours.
	 */
	public static function other_row(): void {
		echo '<tr class="other-plugin-vat"><th>VAT number</th><td><input type="text" name="' . esc_attr( self::OTHER_VAT ) . '" /></td></tr>';
	}

	/**
	 * The other plugin's check, run before ours: a required VAT number.
	 *
	 * @param array<string,mixed> $data   The checkout data.
	 * @param WP_Error            $errors The checkout errors.
	 */
	public static function other_check( $data, $errors ): void {
		unset( $data );
		if ( '' === trim( sanitize_text_field( wp_unslash( $_POST[ self::OTHER_VAT ] ?? '' ) ) ) ) {
			$errors->add( self::OTHER_VAT, 'Please enter your VAT number.' );
		}
	}

	/**
	 * Hook the other plugin's callbacks where it would hook them.
	 */
	private function other_plugin_hooks(): void {
		add_filter( 'woocommerce_checkout_fields', array( self::class, 'other_fields' ) );
		add_action( 'woocommerce_review_order_before_order_total', array( self::class, 'other_row' ), 5 );
		add_action( 'woocommerce_after_checkout_validation', array( self::class, 'other_check' ), 5, 2 );
	}

	/**
	 * Monday to Saturday open, delivery lead 1: the first date is Wed 2027-03-03.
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
	}

	private function register_other_block_field(): void {
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => self::OTHER_NOTE,
				'label'    => 'Gift note',
				'location' => 'order',
				'type'     => 'text',
			)
		);
	}

	/**
	 * The classic row output from the review table action, with the other plugin's row present.
	 */
	private function review_table(): string {
		ob_start();
		do_action( 'woocommerce_review_order_before_order_total' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
		return (string) ob_get_clean();
	}

	/**
	 * The messages WooCommerce would show after the checkout validation action.
	 *
	 * @return string[]
	 */
	private function classic_errors(): array {
		$errors = new WP_Error();
		do_action( 'woocommerce_after_checkout_validation', array(), $errors ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
		return $errors->get_error_messages();
	}

	public function test_classic_row_prints_once_beside_the_other_row() {
		$this->settings();
		$this->product();
		$this->other_plugin_hooks();

		$html = $this->review_table();
		$this->assertSame( 1, substr_count( $html, 'name="perfdd_date"' ), 'One date select.' );
		$this->assertStringContainsString( 'name="' . self::OTHER_VAT . '"', $html );
		$this->assertLessThan( strpos( $html, 'name="perfdd_date"' ), strpos( $html, 'name="' . self::OTHER_VAT . '"' ), 'The other row prints first.' );
		$this->assertStringContainsString( '<option value="2027-03-03" selected=\'selected\'>', $html, 'Our first date is still preselected.' );
	}

	public function test_closed_date_and_empty_vat_give_both_errors() {
		$this->settings();
		$this->product();
		$this->other_plugin_hooks();
		$_POST['perfdd_date']     = '2027-03-07';
		$_POST[ self::OTHER_VAT ] = '';

		$this->assertSame(
			array( 'Please enter your VAT number.', 'That date is no longer available. Please choose another date.' ),
			$this->classic_errors()
		);
	}

	public function test_valid_date_with_vat_adds_no_error_from_us() {
		$this->settings();
		$this->product();
		$this->other_plugin_hooks();
		$_POST['perfdd_date']     = '2027-03-03';
		$_POST[ self::OTHER_VAT ] = 'GB123456789';

		$this->assertSame( array(), $this->classic_errors() );
	}

	/**
	 * Guests and logged-in customers get the same results (SPEC §12 "guest and logged-in shoppers").
	 *
	 * @dataProvider shoppers
	 * @param string $role The role of the shopper, or 'guest'.
	 */
	public function test_classic_results_are_the_same_for_guest_and_customer( string $role ) {
		if ( 'guest' !== $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		}
		$this->settings();
		$this->product();
		$this->other_plugin_hooks();

		$html = $this->review_table();
		$this->assertSame( 1, substr_count( $html, 'name="perfdd_date"' ) );
		$this->assertStringContainsString( '<option value="2027-03-03" selected=\'selected\'>', $html );

		$_POST['perfdd_date']     = '2027-03-07';
		$_POST[ self::OTHER_VAT ] = '';
		$this->assertSame(
			array( 'Please enter your VAT number.', 'That date is no longer available. Please choose another date.' ),
			$this->classic_errors()
		);

		$_POST['perfdd_date']     = '2027-03-03';
		$_POST[ self::OTHER_VAT ] = 'GB123456789';
		$this->assertSame( array(), $this->classic_errors() );
	}

	public function shoppers() {
		return array(
			'guest'    => array( 'guest' ),
			'customer' => array( 'customer' ),
		);
	}

	/**
	 * Our field is registered whether the other field came before it or after.
	 *
	 * @dataProvider registration_orders
	 * @param bool $other_first Whether the other plugin registered its field first.
	 */
	public function test_block_fields_coexist_in_either_registration_order( bool $other_first ) {
		$this->settings();
		$this->product();
		if ( $other_first ) {
			$this->register_other_block_field();
			Blocks::setup();
		} else {
			Blocks::setup();
			$this->register_other_block_field();
		}

		$all = $this->fields->get_additional_fields();
		$this->assertArrayHasKey( self::OTHER_NOTE, $all, 'The other field is registered.' );
		$this->assertArrayHasKey( Blocks::FIELD, $all, 'Our field is registered.' );
		$this->assertSame( 'select', $all[ Blocks::FIELD ]['type'] );
		$this->assertSame( 'order', $this->fields->get_field_location( Blocks::FIELD ) );
		$this->assertArrayNotHasKey( 'block_field', (array) get_option( 'perfdd_status', array() ), 'WooCommerce took our field.' );
	}

	public function registration_orders() {
		return array(
			'other field first' => array( true ),
			'our field first'   => array( false ),
		);
	}

	/**
	 * The block checkout's checks with the other field in the order: its value is not ours to check.
	 *
	 * @dataProvider registration_orders
	 * @param bool $other_first Whether the other plugin registered its field first.
	 */
	public function test_block_checks_ignore_the_other_field( bool $other_first ) {
		$this->settings();
		$this->product();
		if ( $other_first ) {
			$this->register_other_block_field();
			Blocks::setup();
		} else {
			Blocks::setup();
			$this->register_other_block_field();
		}

		$errors = new WP_Error();
		do_action( 'woocommerce_validate_additional_field', $errors, self::OTHER_NOTE, 'anything' );
		$this->assertFalse( $errors->has_errors(), 'The other field is not checked by us.' );

		$errors = new WP_Error();
		do_action( 'woocommerce_validate_additional_field', $errors, Blocks::FIELD, '2027-03-07' );
		$this->assertContains( 'That date is no longer available. Please choose another date.', $errors->get_error_messages(), 'Our closed date is refused.' );

		$errors = new WP_Error();
		$posted = array(
			Blocks::FIELD    => '2027-03-03',
			self::OTHER_NOTE => 'Happy birthday',
		);
		do_action( 'woocommerce_blocks_validate_location_order_fields', $errors, $posted, 'other' );
		$this->assertFalse( $errors->has_errors(), 'Both fields posted, our date valid: no error from us.' );
	}

	public function test_block_required_empty_date_errors_only_our_field() {
		$this->settings( array( 'required' => '1' ) );
		$this->product();
		$this->register_other_block_field();
		Blocks::setup();

		$errors = new WP_Error();
		$posted = array(
			Blocks::FIELD    => '',
			self::OTHER_NOTE => 'Happy birthday',
		);
		do_action( 'woocommerce_blocks_validate_location_order_fields', $errors, $posted, 'other' );
		$this->assertSame( array( 'Please choose a delivery date.' ), $errors->get_error_messages() );
	}
}
