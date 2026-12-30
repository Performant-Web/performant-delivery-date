<?php
/**
 * Recorder: saving the date on the order and the no-date notes (SPEC F5, F6).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests\Order;

use DateTimeImmutable;
use Performant\DeliveryDate\Checkout\Validator;
use Performant\DeliveryDate\Order\Recorder;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Settings;
use WP_UnitTestCase;

/**
 * Covers Order\Recorder.
 */
class RecorderTest extends WP_UnitTestCase {

	/** Tuesday 2027-03-02, 10:00 store time. */
	private const NOW = '2027-03-02 10:00:00';

	/**
	 * Calls to wp_mail() during the test class; a test that sends mail must fail.
	 *
	 * @var int
	 */
	private $mails = 0;

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_load_cart' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		wc_load_cart();
		$this->mails = 0;
		add_filter( 'pre_wp_mail', array( $this, 'count_mail' ) );
		delete_option( 'perfdd_settings' );
		delete_option( 'perfdd_status' );
		update_option( 'timezone_string', 'UTC' );
		add_filter(
			'perfdd_now',
			static function () {
				return new DateTimeImmutable( self::NOW, wp_timezone() );
			}
		);
		Rules::reset();
		Validator::reset();
		WC()->session->set( 'chosen_shipping_methods', array( 'flat_rate:1' ) );
		$this->settings();
		$p = new \WC_Product_Simple();
		$p->set_name( 'Thing' );
		$p->set_regular_price( '5' );
		$p->save();
		WC()->cart->add_to_cart( $p->get_id() );
	}

	/**
	 * Short-circuits wp_mail() and counts the calls.
	 *
	 * @return bool
	 */
	public function count_mail() {
		++$this->mails;
		return true;
	}

	public function tear_down() {
		remove_all_filters( 'perfdd_now' );
		remove_all_filters( 'pre_wp_mail' );
		remove_all_actions( 'perfdd_date_saved' );
		remove_all_actions( 'perfdd_slot_saved' );
		update_option( 'timezone_string', '' );
		delete_option( 'perfdd_status' );
		delete_option( 'woocommerce_custom_orders_table_enabled' );
		delete_option( 'woocommerce_custom_orders_table_data_sync_enabled' );
		Rules::reset();
		Validator::reset();
		WC()->cart->empty_cart();
		parent::tear_down();
	}

	/**
	 * Save settings over the defaults of this test.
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
				),
				$extra
			)
		);
		Rules::reset();
	}

	private function verdict( ?string $posted, bool $present = true ) {
		Validator::for_request( $posted, $present, WC()->cart, array( 'flat_rate:1' ) );
	}

	/**
	 * The data provider's two storages.
	 *
	 * @return array<string,array{string}>
	 */
	public function storages(): array {
		return array(
			'HPOS'  => array( 'yes' ),
			'posts' => array( 'no' ),
		);
	}

	/**
	 * Both order storages.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_classic_hooks_save_the_three_keys( string $hpos ) {
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos );
		$this->settings( array( 'delivery_lead' => '2' ) );
		$this->verdict( '2027-03-05' );
		$fired = array();
		add_action(
			'perfdd_date_saved',
			static function ( $order, $date, $choice ) use ( &$fired ) {
				$fired[] = array( $date, $choice );
			},
			10,
			3
		);
		$order = wc_create_order();
		Recorder::write_classic( $order );
		$order->save();
		$loaded = wc_get_order( $order->get_id() );
		$this->assertSame( '2027-03-05', $loaded->get_meta( '_perfdd_date' ) );
		$this->assertSame( 'delivery', $loaded->get_meta( '_perfdd_choice' ) );
		$this->assertSame( '2', $loaded->get_meta( '_perfdd_lead_days' ) );
		$this->assertSame( array( array( '2027-03-05', 'delivery' ) ), $fired );
	}

	public function test_pickup_choice_is_saved() {
		WC()->session->set( 'chosen_shipping_methods', array( 'local_pickup:1' ) );
		Rules::reset();
		Validator::for_request( '2027-03-05', true, WC()->cart, array( 'local_pickup:1' ) );
		$order = wc_create_order();
		Recorder::write_classic( $order );
		$order->save();
		$loaded = wc_get_order( $order->get_id() );
		$this->assertSame( '2027-03-05', $loaded->get_meta( '_perfdd_date' ) );
		$this->assertSame( 'pickup', $loaded->get_meta( '_perfdd_choice' ) );
	}

	public function test_block_hooks_save_the_same_keys() {
		$this->verdict( '2027-03-05' );
		$order = wc_create_order();
		Recorder::write_block( $order );
		$loaded = wc_get_order( $order->get_id() );
		$this->assertSame( '2027-03-05', $loaded->get_meta( '_perfdd_date' ) );
		$this->assertSame( 'delivery', $loaded->get_meta( '_perfdd_choice' ) );
		$this->assertSame( '1', $loaded->get_meta( '_perfdd_lead_days' ) );
	}

	public function test_no_date_adds_note_and_counter_but_no_meta() {
		$this->settings(
			array(
				'delivery_lead' => '5',
				'max_days'      => '1',
			)
		);
		$this->verdict( null, true );
		$this->assertSame( 'no_date', Validator::last()['status'] );
		$order = wc_create_order();
		Recorder::write_classic( $order );
		Recorder::note( $order );
		$order->save();
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_perfdd_date' ) );
		$this->assertSame( array( 'No delivery date was available at checkout.' ), $this->notes( $order ) );
		$missing = get_option( 'perfdd_status' )['missing'];
		$entry   = array(
			'order'  => $order->get_id(),
			'reason' => 'no_date',
			'at'     => '2027-03-02',
		);
		$this->assertSame( array( $entry ), $missing );
	}

	public function test_field_not_loaded_without_a_kept_verdict() {
		// No verdict was kept: Recorder asks Validator as if the field was missing.
		$order = wc_create_order();
		Recorder::note( $order );
		$this->assertSame( array( 'The delivery date field did not load.' ), $this->notes( $order ) );
		$this->assertSame( 'not_loaded', get_option( 'perfdd_status' )['missing'][0]['reason'] );
	}

	/**
	 * Delivery windows 09:00-12:00 and 13:00-17:00 on every open day.
	 *
	 * @param string $ask The ask_slot setting.
	 */
	private function slot_settings( string $ask = 'optional' ) {
		$this->settings(
			array(
				'ask_slot'       => $ask,
				'delivery_slots' => "09:00-12:00\n13:00-17:00",
			)
		);
	}

	/**
	 * The chosen window is saved on the order, and perfdd_slot_saved fires once after perfdd_date_saved (SPEC F10).
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_chosen_window_is_saved_after_the_date( string $hpos ) {
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos );
		$this->slot_settings();
		Validator::for_request( '2027-03-03', true, WC()->cart, array( 'flat_rate:1' ), '09:00-12:00', true );
		$log = array();
		add_action(
			'perfdd_date_saved',
			static function () use ( &$log ) {
				$log[] = 'date';
			}
		);
		add_action(
			'perfdd_slot_saved',
			static function ( $order, $slot ) use ( &$log ) {
				$log[] = array( $order instanceof \WC_Order, $slot );
			},
			10,
			2
		);
		$order = wc_create_order();
		Recorder::write_classic( $order );
		$order->save();
		$this->assertSame( '09:00-12:00', wc_get_order( $order->get_id() )->get_meta( '_perfdd_slot' ) );
		$this->assertSame( array( 'date', array( true, '09:00-12:00' ) ), $log );
	}

	/**
	 * A window the shopper's posted value does not match is refused before the order; Recorder writes no window for it.
	 */
	public function test_refused_window_writes_no_slot_and_fires_nothing() {
		$this->slot_settings();
		Validator::for_request( '2027-03-03', true, WC()->cart, array( 'flat_rate:1' ), '08:00-09:00', true );
		$this->assertSame( 'refused', Validator::last()['slot_status'] );
		$fired = 0;
		add_action(
			'perfdd_slot_saved',
			static function () use ( &$fired ) {
				++$fired;
			}
		);
		$order = wc_create_order();
		Recorder::write_classic( $order );
		$order->save();
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_perfdd_slot' ) );
		$this->assertSame( 0, $fired );
	}

	/**
	 * The date is still saved when the time field did not load; the order gets a note and a counter entry (SPEC F10 Status).
	 */
	public function test_window_that_did_not_load_keeps_the_date_and_is_noted() {
		$this->slot_settings();
		Validator::for_request( '2027-03-03', true, WC()->cart, array( 'flat_rate:1' ), null, false );
		$this->assertSame( 'not_loaded', Validator::last()['slot_status'] );
		$order = wc_create_order();
		Recorder::write_classic( $order );
		$order->save();
		Recorder::note( $order );
		$loaded = wc_get_order( $order->get_id() );
		$this->assertSame( '2027-03-03', $loaded->get_meta( '_perfdd_date' ) );
		$this->assertSame( '', $loaded->get_meta( '_perfdd_slot' ) );
		$this->assertSame( array( 'The time field did not load.' ), $this->notes( $order ) );
		$this->assertSame( 'slot_not_loaded', get_option( 'perfdd_status' )['missing'][0]['reason'] );
	}

	/**
	 * With slots off nothing about a window is written or noted.
	 */
	public function test_slots_off_writes_no_slot_and_no_note() {
		$this->slot_settings( 'off' );
		Validator::for_request( '2027-03-03', true, WC()->cart, array( 'flat_rate:1' ), null, false );
		$order = wc_create_order();
		Recorder::write_classic( $order );
		Recorder::note( $order );
		$order->save();
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_perfdd_slot' ) );
		$this->assertSame( array(), $this->notes( $order ) );
	}

	/**
	 * A classic order placed when the field did not load, with the shopper's note.
	 *
	 * @param string $note The customer note.
	 * @return \WC_Order The saved order, loaded again.
	 */
	private function not_loaded_order( string $note ) {
		$this->verdict( null, false );
		$this->assertSame( 'not_loaded', Validator::last()['status'] );
		$order = wc_create_order();
		$order->set_customer_note( $note );
		Recorder::write_classic( $order );
		$order->save();
		Recorder::note( $order );
		return wc_get_order( $order->get_id() );
	}

	public function test_notes_fallback_starts_the_customer_note() {
		$this->settings( array( 'notes_fallback' => '1' ) );
		$order = $this->not_loaded_order( 'Friday please' );
		$this->assertSame( "Delivery date wanted:\nFriday please", $order->get_customer_note() );
		$this->assertSame( array( 'The delivery date field did not load.' ), $this->notes( $order ) );
		$this->assertSame( 'not_loaded', get_option( 'perfdd_status' )['missing'][0]['reason'] );
	}

	public function test_notes_fallback_says_pickup_for_pickup() {
		$this->settings( array( 'notes_fallback' => '1' ) );
		WC()->session->set( 'chosen_shipping_methods', array( 'local_pickup:1' ) );
		Rules::reset();
		Validator::for_request( null, false, WC()->cart, array( 'local_pickup:1' ) );
		$order = wc_create_order();
		$order->set_customer_note( 'Friday please' );
		Recorder::write_classic( $order );
		$this->assertSame( "Pickup date wanted:\nFriday please", $order->get_customer_note() );
	}

	public function test_customer_note_unchanged_when_off_empty_or_block() {
		$this->assertSame( 'Friday please', $this->not_loaded_order( 'Friday please' )->get_customer_note(), 'Setting off.' );

		$this->settings( array( 'notes_fallback' => '1' ) );
		Validator::reset();
		$this->assertSame( '', $this->not_loaded_order( '' )->get_customer_note(), 'No note written.' );

		Validator::reset();
		$this->verdict( null, false );
		$order = wc_create_order();
		$order->set_customer_note( 'Friday please' );
		Recorder::write_block( $order );
		$order->save();
		$this->assertSame( 'Friday please', wc_get_order( $order->get_id() )->get_customer_note(), 'Block checkout: note and warning only.' );
	}

	public function test_old_entries_are_dropped_and_other_keys_kept() {
		$old  = array(
			'order'  => 1,
			'reason' => 'no_date',
			'at'     => '2027-01-30',
		);
		$kept = array(
			'order'  => 2,
			'reason' => 'no_date',
			'at'     => '2027-02-01',
		);
		update_option(
			'perfdd_status',
			array(
				'block_field' => 'x',
				'missing'     => array( $old, $kept ),
			)
		);
		$order = wc_create_order();
		Recorder::note( $order );
		$state = get_option( 'perfdd_status' );
		$this->assertSame( 'x', $state['block_field'] );
		$this->assertSame( array( $order->get_id(), 2 ), array_column( $state['missing'], 'order' ), '31 days old is dropped, 29 kept.' );
	}

	public function test_not_asked_writes_nothing_and_order_is_untouched() {
		$this->settings( array( 'ask' => 'off' ) );
		$this->verdict( null, false );
		$this->assertSame( 'not_asked', Validator::last()['status'] );
		$order = wc_create_order();
		$order->set_status( 'pending' );
		$order->set_total( '12.50' );
		$order->save();
		Recorder::write_classic( $order );
		Recorder::write_block( $order );
		Recorder::note( $order );
		$loaded = wc_get_order( $order->get_id() );
		$this->assertSame( '', $loaded->get_meta( '_perfdd_date' ) );
		$this->assertSame( array(), $this->notes( $order ) );
		$this->assertFalse( get_option( 'perfdd_status' ) );
		$this->assertSame( 'pending', $loaded->get_status() );
		$this->assertSame( '12.50', $loaded->get_total() );
	}

	public function test_pickup_no_date_note_says_pickup() {
		WC()->session->set( 'chosen_shipping_methods', array( 'local_pickup:1' ) );
		$this->settings(
			array(
				'pickup_lead' => '5',
				'max_days'    => '1',
			)
		);
		Validator::for_request( null, true, WC()->cart, array( 'local_pickup:1' ) );
		$this->assertSame( 'no_date', Validator::last()['status'] );
		$order = wc_create_order();
		Recorder::note( $order );
		$this->assertSame( array( 'No pickup date was available at checkout.' ), $this->notes( $order ) );
		$this->assertSame( 'no_date', get_option( 'perfdd_status' )['missing'][0]['reason'] );
	}

	public function test_pickup_not_loaded_note_says_pickup() {
		WC()->session->set( 'chosen_shipping_methods', array( 'local_pickup:1' ) );
		Validator::for_request( null, false, WC()->cart, array( 'local_pickup:1' ) );
		$this->assertSame( 'not_loaded', Validator::last()['status'] );
		$order = wc_create_order();
		Recorder::note( $order );
		$this->assertSame( array( 'The pickup date field did not load.' ), $this->notes( $order ) );
	}

	// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's checkout hooks, fired on purpose.
	public function test_classic_hook_wiring_saves_and_notes() {
		$this->assertSame( 10, has_action( 'woocommerce_checkout_create_order', array( Recorder::class, 'write_classic' ) ) );
		$this->assertSame( 10, has_action( 'woocommerce_checkout_order_created', array( Recorder::class, 'note' ) ) );

		$this->verdict( '2027-03-05' );
		$order = wc_create_order();
		do_action( 'woocommerce_checkout_create_order', $order, array() );
		$order->save();
		do_action( 'woocommerce_checkout_order_created', $order );
		$loaded = wc_get_order( $order->get_id() );
		$this->assertSame( '2027-03-05', $loaded->get_meta( '_perfdd_date' ) );
		$this->assertSame( 'delivery', $loaded->get_meta( '_perfdd_choice' ) );
		$this->assertSame( '1', $loaded->get_meta( '_perfdd_lead_days' ) );
		$this->assertSame( array(), $this->notes( $loaded ) );
	}

	public function test_classic_hook_wiring_notes_no_date() {
		$this->settings(
			array(
				'delivery_lead' => '5',
				'max_days'      => '1',
			)
		);
		$this->verdict( null, true );
		$order = wc_create_order();
		do_action( 'woocommerce_checkout_create_order', $order, array() );
		$order->save();
		do_action( 'woocommerce_checkout_order_created', $order );
		$loaded = wc_get_order( $order->get_id() );
		$this->assertSame( '', $loaded->get_meta( '_perfdd_date' ) );
		$this->assertSame( array( 'No delivery date was available at checkout.' ), $this->notes( $loaded ) );
	}

	public function test_block_hook_wiring_saves_and_notes() {
		$this->assertSame( 10, has_action( 'woocommerce_store_api_checkout_update_order_from_request', array( Recorder::class, 'write_block' ) ) );
		$this->assertSame( 10, has_action( 'woocommerce_store_api_checkout_order_processed', array( Recorder::class, 'note' ) ) );

		$this->verdict( '2027-03-05' );
		$order   = wc_create_order();
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		do_action( 'woocommerce_store_api_checkout_update_order_from_request', $order, $request );
		do_action( 'woocommerce_store_api_checkout_order_processed', $order );
		$loaded = wc_get_order( $order->get_id() );
		$this->assertSame( '2027-03-05', $loaded->get_meta( '_perfdd_date' ) );
		$this->assertSame( 'delivery', $loaded->get_meta( '_perfdd_choice' ) );
		$this->assertSame( '1', $loaded->get_meta( '_perfdd_lead_days' ) );
	}

	public function test_block_hook_wiring_notes_no_date() {
		$this->settings(
			array(
				'delivery_lead' => '5',
				'max_days'      => '1',
			)
		);
		$this->verdict( null, true );
		$order   = wc_create_order();
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		do_action( 'woocommerce_store_api_checkout_update_order_from_request', $order, $request );
		do_action( 'woocommerce_store_api_checkout_order_processed', $order );
		$loaded = wc_get_order( $order->get_id() );
		$this->assertSame( '', $loaded->get_meta( '_perfdd_date' ) );
		$this->assertSame( array( 'No delivery date was available at checkout.' ), $this->notes( $loaded ) );
	}

	public function verdicts(): array {
		return array(
			'not asked' => array( array( 'ask' => 'off' ), null, false ),
			'ok'        => array( array(), '2027-03-05', true ),
			'no date'   => array(
				array(
					'delivery_lead' => '5',
					'max_days'      => '1',
				),
				null,
				true,
			),
		);
	}

	/**
	 * Every verdict crossed with both order storages.
	 *
	 * @return array<string,array{array<string,string>,?string,bool,string}>
	 */
	public function verdicts_on_both_storages(): array {
		$sets = array();
		foreach ( $this->verdicts() as $verdict => $args ) {
			foreach ( $this->storages() as $storage => $hpos ) {
				$sets[ $verdict . ' on ' . $storage ] = array_merge( $args, $hpos );
			}
		}
		return $sets;
	}

	/**
	 * Status, total and product stock are unchanged, and no mail is sent, for every verdict on both storages.
	 *
	 * @dataProvider verdicts_on_both_storages
	 * @param array<string,string> $settings Settings for this verdict.
	 * @param string|null          $posted   The posted date.
	 * @param bool                 $present  Whether the field was in the request.
	 * @param string               $hpos     Whether HPOS is on.
	 */
	public function test_order_status_total_and_stock_are_untouched( array $settings, ?string $posted, bool $present, string $hpos ) {
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos );
		$this->settings( $settings );
		$this->verdict( $posted, $present );
		$product = new \WC_Product_Simple();
		$product->set_name( 'Stocked' );
		$product->set_regular_price( '5' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->save();
		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->set_status( 'pending' );
		$order->set_total( '12.50' );
		$order->save();

		Recorder::write_classic( $order );
		Recorder::write_block( $order );
		Recorder::note( $order );
		$loaded = wc_get_order( $order->get_id() );
		$this->assertSame( 'pending', $loaded->get_status() );
		$this->assertSame( '12.50', $loaded->get_total() );
		$this->assertSame( 10, wc_get_product( $product->get_id() )->get_stock_quantity() );
		$this->assertSame( 0, $this->mails );
	}

	// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

	public function test_src_has_no_direct_query_on_order_tables() {
		$checked = 0;
		$root    = dirname( __DIR__, 3 ) . '/src';
		$it      = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root ) );
		foreach ( $it as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			++$checked;
			$code = (string) $file->openFile()->fread( max( 1, $file->getSize() ) );
			$this->assertFalse( $this->has_direct_order_query( $file->getFilename(), $code ), $file->getPathname() );
		}
		$this->assertGreaterThan( 5, $checked );
	}

	/**
	 * Whether a source file queries the order tables directly. Lifecycle.php is exempt only inside
	 * its uninstall method (SPEC §14): WooCommerce may be inactive then, so there is no API to call.
	 * That exemption takes the method's doc comment too, which names the tables in prose.
	 *
	 * @param string $filename The file's name.
	 * @param string $code     The file's source.
	 * @return bool
	 */
	private function has_direct_order_query( string $filename, string $code ): bool {
		if ( 'Lifecycle.php' === $filename ) {
			$code = (string) preg_replace( '/(^\t\/\*\*(?:(?!\*\/).)*\*\/\n)?^[^\n]*function delete_order_meta\(.*?^\t\}$\n?/ms', '', $code );
		}
		if ( false === strpos( $code, '$wpdb' ) ) {
			return false;
		}
		return 1 === preg_match( '/(posts|postmeta|wc_orders|wc_orders_meta)\b/', $code );
	}

	public function test_direct_query_scan_still_sees_lifecycle() {
		$code = implode(
			"\n",
			array(
				'<?php',
				'final class Lifecycle {',
				"\tprivate static function delete_order_meta() {",
				"\t\tglobal \$wpdb;",
				"\t\t\$wpdb->delete( \$wpdb->prefix . 'wc_orders_meta', array( 'meta_key' => 'x' ) );",
				"\t}",
				'',
				"\tprivate static function sneak() {",
				"\t\tglobal \$wpdb;",
				"\t\t\$wpdb->get_results( \"SELECT * FROM {\$wpdb->prefix}wc_orders\" );",
				"\t}",
				'}',
				'',
			)
		);
		$this->assertTrue( $this->has_direct_order_query( 'Lifecycle.php', $code ) );
		$uninstall_only = implode( "\n", array_slice( explode( "\n", $code ), 0, 6 ) ) . "\n}\n";
		$this->assertFalse( $this->has_direct_order_query( 'Lifecycle.php', $uninstall_only ) );
	}

	/**
	 * The stored count for a delivery date, or null.
	 *
	 * @param string      $ymd  The date.
	 * @param string|null $slot A window, or null for the date.
	 */
	private function held( string $ymd, ?string $slot = null ): ?int {
		$counts = get_option( 'perfdd_counts' );
		$day    = is_array( $counts ) ? ( $counts['delivery'][ $ymd ] ?? null ) : null;
		if ( null === $day ) {
			return null;
		}
		return null === $slot ? $day['date'] : ( $day['slots'][ $slot ] ?? null );
	}

	/**
	 * Write a classic order on a date, through the hooks.
	 *
	 * @param string $hpos Whether HPOS is on.
	 * @param string $date The chosen date.
	 */
	private function placed( string $hpos, string $date = '2027-03-05' ): \WC_Order {
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos );
		delete_option( 'perfdd_counts' );
		$this->settings( array( 'delivery_limit' => '2' ) );
		$this->verdict( $date );
		$order = wc_create_order();
		Recorder::write_classic( $order );
		$order->set_status( 'processing' );
		$order->save();
		return $order;
	}

	private function lock_is_free(): bool {
		global $wpdb;
		return 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK( %s )', 'perfdd_' . get_current_blog_id() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the named lock has no WordPress function.
	}

	public function test_the_lock_is_free_after_a_limited_order_is_written_and_after_a_refusal() {
		$this->placed( 'no' );
		$this->assertTrue( $this->lock_is_free() );
		$this->verdict( '2027-03-05' ); // Date now 1 of 2: passes and holds the lock.
		$this->assertFalse( $this->lock_is_free() );
		Recorder::write_classic( wc_create_order() );
		$this->assertTrue( $this->lock_is_free() );
		$this->verdict( '2027-03-05' ); // Now 2 of 2: refused, lock freed.
		$this->assertSame( 'refused', Validator::last()['status'] );
		$this->assertTrue( $this->lock_is_free() );
	}

	public function test_a_busy_lock_adds_the_note_and_the_lock_busy_entry() {
		$this->placed( 'no' );
		$other = new \mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME ); // phpcs:ignore WordPress.DB.RestrictedClasses
		$other->query( "SELECT GET_LOCK( 'perfdd_" . get_current_blog_id() . "', 0 )" );
		$this->verdict( '2027-03-04' );
		$order = wc_create_order();
		Recorder::write_classic( $order );
		Recorder::note( $order );
		$other->close();
		$this->assertContains( 'The order limit was not checked because the store was busy.', $this->notes( $order ) );
		$this->assertSame( 'lock_busy', \Performant\DeliveryDate\Status::missing_entries()[0]['reason'] );
		$this->assertSame( 1, $this->held( '2027-03-04' ), 'the place is still taken' );
	}

	/**
	 * Both order storages.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_orders_take_a_place_and_a_second_write_does_not( string $hpos ) {
		$order = $this->placed( $hpos );
		$this->assertSame( 1, $this->held( '2027-03-05' ) );
		Recorder::write_classic( $order );
		$this->assertSame( 1, $this->held( '2027-03-05' ) );
		$other = wc_create_order();
		Recorder::write_classic( $other );
		$this->assertSame( 2, $this->held( '2027-03-05' ) );
	}

	public function test_an_order_with_a_window_adds_to_the_window() {
		delete_option( 'perfdd_counts' );
		$this->slot_settings();
		$this->settings(
			array(
				'delivery_limit' => '2',
				'ask_slot'       => 'optional',
				'delivery_slots' => "09:00-12:00\n13:00-17:00",
			)
		);
		Validator::for_request( '2027-03-03', true, WC()->cart, array( 'flat_rate:1' ), '09:00-12:00', true );
		$order = wc_create_order();
		Recorder::write_classic( $order );
		$this->assertSame( 1, $this->held( '2027-03-03' ) );
		$this->assertSame( 1, $this->held( '2027-03-03', '09:00-12:00' ) );
	}

	/**
	 * Both order storages.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_status_frees_and_takes_the_place( string $hpos ) {
		$order = $this->placed( $hpos );
		foreach ( array( 'cancelled', 'failed', 'refunded' ) as $free ) {
			$order->set_status( $free );
			$order->save();
			$this->assertNull( $this->held( '2027-03-05' ), $free );
			$order->set_status( 'processing' );
			$order->save();
			$this->assertSame( 1, $this->held( '2027-03-05' ), $free );
		}
	}

	/**
	 * Both order storages.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_trash_frees_restore_takes_and_delete_frees( string $hpos ) {
		$order = $this->placed( $hpos );
		$order->delete( false );
		$this->assertNull( $this->held( '2027-03-05' ) );
		// WooCommerce's own restore cannot be driven from a test (it reloads the order); its status change out of the trash is.
		do_action( 'woocommerce_order_status_changed', $order->get_id(), 'trash', 'processing', $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
		$this->assertSame( 1, $this->held( '2027-03-05' ) );
		$order->set_status( 'processing' ); // In memory only: it stands for the restored order.
		do_action( 'woocommerce_before_delete_order', $order->get_id(), $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
		$this->assertNull( $this->held( '2027-03-05' ) );
	}

	public function test_with_no_limit_nothing_is_written() {
		delete_option( 'perfdd_counts' );
		$this->verdict( '2027-03-05' );
		$order = wc_create_order();
		Recorder::write_classic( $order );
		$order->set_status( 'cancelled' );
		$order->save();
		$this->assertFalse( get_option( 'perfdd_counts' ) );
	}

	/**
	 * Private note texts of an order.
	 *
	 * @param \WC_Order $order The order.
	 * @return string[]
	 */
	private function notes( $order ): array {
		return array_map(
			static function ( $note ) {
				return $note->content;
			},
			wc_get_order_notes( array( 'order_id' => $order->get_id() ) )
		);
	}
}
