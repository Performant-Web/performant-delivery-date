<?php
/**
 * Editor: changing the date on the order screen (SPEC F7).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests\Order;

use Performant\DeliveryDate\Order\Counts;
use Performant\DeliveryDate\Order\Editor;
use Performant\DeliveryDate\Settings;
use WC_Order;
use WC_Order_Item_Shipping;
use WP_UnitTestCase;

/**
 * Covers Order\Editor.
 */
class EditorTest extends WP_UnitTestCase {

	/**
	 * Emails attempted.
	 *
	 * @var int
	 */
	private int $mails = 0;

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		update_option( 'date_format', 'j F Y' );
		update_option( 'time_format', 'H:i' );
		delete_option( 'perfdd_settings' );
		$this->mails = 0;
		add_filter( 'pre_wp_mail', array( $this, 'count_mail' ) );
		$_POST = array();
	}

	public function tear_down() {
		remove_all_filters( 'perfdd_now' );
		\Performant\DeliveryDate\Rules::reset();
		remove_filter( 'pre_wp_mail', array( $this, 'count_mail' ) );
		delete_option( 'woocommerce_custom_orders_table_enabled' );
		delete_option( 'date_format' );
		delete_option( 'time_format' );
		$_POST = array();
		unset( $_GET['action'] );
		wp_dequeue_script( Editor::HANDLE );
		wp_deregister_script( Editor::HANDLE );
		parent::tear_down();
	}

	/**
	 * Count a mail and stop it.
	 *
	 * @return bool
	 */
	public function count_mail() {
		++$this->mails;
		return true;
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
	 * An order with a date (or none), a shipping line, a status and a total.
	 *
	 * @param string $hpos   Whether HPOS is on.
	 * @param string $date   The _perfdd_date value, or '' for none.
	 * @param string $method The shipping line's method id.
	 */
	private function order( string $hpos, string $date, string $method = 'flat_rate' ): WC_Order {
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos );
		$order = wc_create_order();
		$line  = new WC_Order_Item_Shipping();
		$line->set_method_id( $method );
		$line->set_total( '5' );
		$order->add_item( $line );
		$order->set_total( '25.00' );
		$order->set_status( 'processing' );
		if ( '' !== $date ) {
			$order->update_meta_data( '_perfdd_date', $date );
			$order->update_meta_data( '_perfdd_choice', 'delivery' );
		}
		$order->save();
		// Setting the status sends WooCommerce's new-order mail. That is setup, not the edit, so the count starts here.
		$this->mails = 0;
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Log in as a user with a role.
	 *
	 * @param string $role The role.
	 */
	private function as_user( string $role ): void {
		wp_set_current_user(
			self::factory()->user->create(
				array(
					'role'         => $role,
					'display_name' => 'Sam Keeper',
				)
			)
		);
		if ( 'shop_manager' === $role ) {
			// WooCommerce's roles aren't loaded in the test site.
			wp_get_current_user()->add_cap( 'edit_shop_orders' );
		}
	}

	/**
	 * Post the field (with a valid nonce unless told otherwise) and run the save.
	 *
	 * @param WC_Order    $order The order.
	 * @param string      $date  The posted value.
	 * @param bool        $nonce Whether to send the nonce.
	 * @param string|null $slot  The posted window, or null to not send the field.
	 */
	private function post( WC_Order $order, string $date, bool $nonce = true, ?string $slot = null ): WC_Order {
		$_POST = array( 'perfdd_date_edit' => $date );
		if ( null !== $slot ) {
			$_POST['perfdd_slot_edit'] = $slot;
		}
		if ( $nonce ) {
			$_POST['perfdd_edit_nonce'] = wp_create_nonce( 'perfdd_edit_date' );
		}
		Editor::save( $order->get_id() );
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Our notes on the order.
	 *
	 * @param WC_Order $order The order.
	 * @return string[]
	 */
	private function notes( WC_Order $order ): array {
		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		$ours  = array();
		foreach ( $notes as $note ) {
			$c = $note->content;
			if ( false !== strpos( $c, 'date changed' ) || false !== strpos( $c, 'time changed' ) ) {
				$this->assertFalse( (bool) $note->customer_note );
				$ours[] = $note->content;
			}
		}
		return array_reverse( $ours );
	}

	/**
	 * Both storages.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_a_change_is_saved_noted_and_keeps_the_original( string $hpos ) {
		$this->as_user( 'shop_manager' );
		$order = $this->order( $hpos, '2027-03-05' );

		$order = $this->post( $order, '2027-03-08' );
		$this->assertSame( '2027-03-08', $order->get_meta( '_perfdd_date' ) );
		$this->assertSame( '2027-03-05', $order->get_meta( '_perfdd_original_date' ) );
		$this->assertSame( array( 'Delivery date changed from Friday, 5 March 2027 to Monday, 8 March 2027 by Sam Keeper' ), $this->notes( $order ) );

		$order = $this->post( $order, '2027-03-09' );
		$this->assertSame( '2027-03-09', $order->get_meta( '_perfdd_date' ) );
		$this->assertSame( '2027-03-05', $order->get_meta( '_perfdd_original_date' ) );
		$this->assertCount( 2, $this->notes( $order ) );

		$this->assertSame( 0, $this->mails );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( '25.00', $order->get_total() );
	}

	public function test_without_the_capability_the_input_is_readonly_and_the_save_does_nothing() {
		$this->as_user( 'customer' );
		$order = $this->order( 'yes', '2027-03-05' );

		ob_start();
		Editor::render( $order );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'readonly', $html );
		$this->assertStringNotContainsString( 'perfdd_edit_nonce', $html );

		$order = $this->post( $order, '2027-03-08' );
		$this->assertSame( '2027-03-05', $order->get_meta( '_perfdd_date' ) );
		$this->assertSame( array(), $this->notes( $order ) );
	}

	public function test_a_manager_sees_an_editable_field_and_the_copy_button() {
		$this->as_user( 'shop_manager' );
		$order = $this->order( 'yes', '2027-03-05' );

		ob_start();
		Editor::render( $order );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'value="2027-03-05"', $html );
		$this->assertStringNotContainsString( 'readonly', $html );
		$this->assertStringContainsString( 'perfdd_edit_nonce', $html );
		$this->assertStringContainsString( 'data-perfdd-note="Your delivery date is now Friday, 5 March 2027."', $html );
	}

	public function test_without_the_nonce_nothing_changes() {
		$this->as_user( 'shop_manager' );
		$order = $this->order( 'yes', '2027-03-05' );
		$order = $this->post( $order, '2027-03-08', false );
		$this->assertSame( '2027-03-05', $order->get_meta( '_perfdd_date' ) );
		$this->assertSame( array(), $this->notes( $order ) );
	}

	public function test_a_closed_date_is_accepted_and_a_malformed_one_is_not() {
		$this->as_user( 'shop_manager' );
		$order = $this->order( 'yes', '2027-03-05' );

		$order = $this->post( $order, '2027-02-30' );
		$this->assertSame( '2027-03-05', $order->get_meta( '_perfdd_date' ) );
		$this->assertSame( array(), $this->notes( $order ) );

		// 2027-03-07 is a Sunday, closed by the default delivery days.
		$order = $this->post( $order, '2027-03-07' );
		$this->assertSame( '2027-03-07', $order->get_meta( '_perfdd_date' ) );
	}

	public function test_an_order_without_a_date_gets_one_and_its_choice_from_shipping() {
		$this->as_user( 'shop_manager' );
		$order = $this->order( 'yes', '', 'local_pickup' );

		$order = $this->post( $order, '2027-03-08' );
		$this->assertSame( '2027-03-08', $order->get_meta( '_perfdd_date' ) );
		$this->assertSame( 'pickup', $order->get_meta( '_perfdd_choice' ) );
		$this->assertSame( '', $order->get_meta( '_perfdd_original_date' ) );
		$this->assertSame( '', $order->get_meta( '_perfdd_lead_days' ) );
		$this->assertSame( array( 'Pickup date changed from none to Monday, 8 March 2027 by Sam Keeper' ), $this->notes( $order ) );
	}

	public function test_the_script_loads_on_the_order_edit_screens_only() {
		Editor::enqueue( 'index.php' );
		Editor::enqueue( 'woocommerce_page_wc-orders' );
		$this->assertFalse( wp_script_is( Editor::HANDLE, 'enqueued' ) );

		$_GET['action'] = 'edit';
		Editor::enqueue( 'woocommerce_page_wc-orders' );
		$this->assertTrue( wp_script_is( Editor::HANDLE, 'enqueued' ) );

		wp_dequeue_script( Editor::HANDLE );
		set_current_screen( 'shop_order' );
		Editor::enqueue( 'post.php' );
		$this->assertTrue( wp_script_is( Editor::HANDLE, 'enqueued' ) );

		wp_dequeue_script( Editor::HANDLE );
		set_current_screen( 'edit-post' );
		Editor::enqueue( 'post.php' );
		$this->assertFalse( wp_script_is( Editor::HANDLE, 'enqueued' ) );
		set_current_screen( 'front' );
	}

	/**
	 * Both storages.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_a_window_change_keeps_the_first_window_and_the_date( string $hpos ) {
		$this->as_user( 'shop_manager' );
		$order = $this->order( $hpos, '2027-03-05' );
		$order->update_meta_data( '_perfdd_slot', '09:00-12:00' );
		$order->save();

		$order = $this->post( $order, '2027-03-05', true, '13:00-16:00' );
		$this->assertSame( '13:00-16:00', $order->get_meta( '_perfdd_slot' ) );
		$this->assertSame( '09:00-12:00', $order->get_meta( '_perfdd_original_slot' ) );
		$this->assertSame( '2027-03-05', $order->get_meta( '_perfdd_date' ) );
		$this->assertCount( 1, $this->notes( $order ) );
		$this->assertStringStartsWith( 'Delivery time changed from 09:00', $this->notes( $order )[0] );
		$this->assertStringEndsWith( ' by Sam Keeper', $this->notes( $order )[0] );

		$order = $this->post( $order, '2027-03-05', true, '14:00-15:00' );
		$this->assertSame( '09:00-12:00', $order->get_meta( '_perfdd_original_slot' ) );
		$this->assertSame( 0, $this->mails );
	}

	/**
	 * Both storages.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_clearing_the_window_removes_it_and_keeps_the_date( string $hpos ) {
		$this->as_user( 'shop_manager' );
		$order = $this->order( $hpos, '2027-03-05' );
		$order->update_meta_data( '_perfdd_slot', '09:00-12:00' );
		$order->save();

		$order = $this->post( $order, '2027-03-05', true, '' );
		$this->assertSame( '', $order->get_meta( '_perfdd_slot' ) );
		$this->assertSame( '2027-03-05', $order->get_meta( '_perfdd_date' ) );
		$this->assertSame( '09:00-12:00', $order->get_meta( '_perfdd_original_slot' ) );
		$notes = $this->notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( ' to none by Sam Keeper', $notes[0] );
	}

	/**
	 * Both storages.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_a_bad_window_or_a_user_without_the_capability_stores_nothing( string $hpos ) {
		$this->as_user( 'shop_manager' );
		$order = $this->order( $hpos, '2027-03-05' );
		$order->update_meta_data( '_perfdd_slot', '09:00-12:00' );
		$order->save();

		foreach ( array( '09:10-10:00', '09:00-10:00 Mon', "09:00-10:00\n10:00-11:00", 'soon' ) as $bad ) {
			$order = $this->post( $order, '2027-03-05', true, $bad );
			$this->assertSame( '09:00-12:00', $order->get_meta( '_perfdd_slot' ) );
		}
		$this->assertSame( array(), $this->notes( $order ) );

		$this->as_user( 'customer' );
		$order = $this->post( $order, '2027-03-05', true, '13:00-16:00' );
		$this->assertSame( '09:00-12:00', $order->get_meta( '_perfdd_slot' ) );
		$this->assertSame( '', $order->get_meta( '_perfdd_original_slot' ) );
		$this->assertSame( array(), $this->notes( $order ) );
		$this->assertSame( 0, $this->mails );
	}

	/**
	 * Both storages.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_a_pickup_window_change_gets_exactly_one_pickup_note( string $hpos ) {
		$this->as_user( 'shop_manager' );
		$order = $this->order( $hpos, '2027-03-05', 'local_pickup' );
		$order->update_meta_data( '_perfdd_choice', 'pickup' );
		$order->update_meta_data( '_perfdd_slot', '09:00-12:00' );
		$order->save();

		$order = $this->post( $order, '2027-03-05', true, '13:00-16:00' );
		$this->assertSame(
			array( 'Pickup time changed from 09:00 to 12:00 to 13:00 to 16:00 by Sam Keeper' ),
			$this->notes( $order )
		);
	}

	/**
	 * Both storages.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_a_date_only_change_keeps_the_window_and_adds_only_the_date_note( string $hpos ) {
		$this->as_user( 'shop_manager' );
		$order = $this->order( $hpos, '2027-03-05' );
		$order->update_meta_data( '_perfdd_slot', '09:00-12:00' );
		$order->save();

		// The window field is not posted, so the window must be left alone.
		$order = $this->post( $order, '2027-03-08' );
		$this->assertSame( '2027-03-08', $order->get_meta( '_perfdd_date' ) );
		$this->assertSame( '09:00-12:00', $order->get_meta( '_perfdd_slot' ) );
		$this->assertSame( '', $order->get_meta( '_perfdd_original_slot' ) );
		$this->assertSame(
			array( 'Delivery date changed from Friday, 5 March 2027 to Monday, 8 March 2027 by Sam Keeper' ),
			$this->notes( $order )
		);
	}

	public function test_the_field_is_prefilled_and_the_copy_text_has_the_window() {
		$this->as_user( 'shop_manager' );
		$order = $this->order( 'yes', '2027-03-05' );
		$order->update_meta_data( '_perfdd_slot', '09:00-12:00' );
		$order->save();

		ob_start();
		Editor::render( $order );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="perfdd_slot_edit" value="09:00-12:00" placeholder="09:00-12:00"', $html );
		$this->assertMatchesRegularExpression( '/data-perfdd-note="Your delivery date is now Friday, 5 March 2027, 09:00 to 12:00\./', $html );
	}

	/**
	 * The stored delivery count for a date, or null.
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
	 * An order on 2027-03-05 holding a place, with a limit of 2 and 2027-03-06 already full.
	 *
	 * @param string $hpos Whether HPOS is on.
	 */
	private function counted( string $hpos ): WC_Order {
		delete_option( 'perfdd_counts' );
		add_filter(
			'perfdd_now',
			static function () {
				return new \DateTimeImmutable( '2027-03-02 10:00:00', wp_timezone() );
			}
		);
		\Performant\DeliveryDate\Rules::reset();
		Settings::save(
			array(
				'delivery_days'  => array( 1, 2, 3, 4, 5, 6, 7 ),
				'delivery_limit' => '2',
			)
		);
		$order = $this->order( $hpos, '2027-03-05' );
		Counts::place( $order, true );
		Counts::move( 'delivery', null, null, '2027-03-06', null );
		Counts::move( 'delivery', null, null, '2027-03-06', null );
		$this->as_user( 'shop_manager' );
		return $order;
	}

	/**
	 * Both order storages.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_an_edit_moves_the_place_even_to_a_full_date( string $hpos ) {
		$order = $this->counted( $hpos );
		$this->post( $order, '2027-03-06' );
		$this->assertSame( '2027-03-06', wc_get_order( $order->get_id() )->get_meta( '_perfdd_date' ) );
		$this->assertSame( 3, $this->held( '2027-03-06' ) );
		$this->assertNull( $this->held( '2027-03-05' ) );
	}

	public function test_editing_only_the_window_moves_the_window_count() {
		$order = $this->counted( 'no' );
		$this->post( $order, '2027-03-05', true, '09:00-12:00' );
		$this->assertSame( 1, $this->held( '2027-03-05' ) );
		$this->assertSame( 1, $this->held( '2027-03-05', '09:00-12:00' ) );
		$this->post( wc_get_order( $order->get_id() ), '2027-03-05', true, '13:00-17:00' );
		$this->assertNull( $this->held( '2027-03-05', '09:00-12:00' ) );
		$this->assertSame( 1, $this->held( '2027-03-05', '13:00-17:00' ) );
	}

	public function test_editing_a_cancelled_order_changes_no_count() {
		$order = $this->counted( 'no' );
		$order->set_status( 'cancelled' );
		$order->save();
		$before = get_option( 'perfdd_counts' );
		$this->post( $order, '2027-03-06' );
		$this->assertSame( $before, get_option( 'perfdd_counts' ) );
	}
}
