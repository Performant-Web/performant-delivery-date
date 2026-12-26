<?php
/**
 * Display: the saved date on the order screen, the list column, the order details table and the emails (SPEC F6).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests\Order;

use Performant\DeliveryDate\Order\Display;
use WC_Order;
use WP_UnitTestCase;

/**
 * Covers Order\Display.
 */
class DisplayTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		update_option( 'date_format', 'j F Y' );
		delete_option( 'perfdd_settings' );
	}

	public function tear_down() {
		delete_option( 'woocommerce_custom_orders_table_enabled' );
		delete_option( 'date_format' );
		delete_option( 'time_format' );
		parent::tear_down();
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
	 * Make an order with the given meta.
	 *
	 * @param string $hpos   Whether HPOS is on.
	 * @param string $date   The _perfdd_date value, or '' for none.
	 * @param string $choice delivery or pickup.
	 */
	private function order( string $hpos, string $date, string $choice = 'delivery' ): WC_Order {
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos );
		$order = wc_create_order();
		$order->set_billing_email( 'shopper@example.com' );
		if ( '' !== $date ) {
			$order->update_meta_data( '_perfdd_date', $date );
			$order->update_meta_data( '_perfdd_choice', $choice );
		}
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Capture what a callback prints.
	 *
	 * @param callable $callback The callback.
	 */
	private function printed( callable $callback ): string {
		ob_start();
		$callback();
		return (string) ob_get_clean();
	}

	/**
	 * Both order storages.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_the_date_shows_on_the_screen_the_column_and_the_totals( string $hpos ) {
		$order = $this->order( $hpos, '2027-03-05' );

		$screen = $this->printed( static fn() => Display::render_admin( $order ) );
		$this->assertStringContainsString( 'Delivery date:', $screen );
		$this->assertStringContainsString( 'Friday, 5 March 2027', $screen );

		$cell = $this->printed( static fn() => Display::render_hpos_cell( 'perfdd_date', $order ) );
		$this->assertSame( '5 March 2027', $cell );
		$post = $this->printed( static fn() => Display::render_post_cell( 'perfdd_date', $order->get_id() ) );
		$this->assertSame( '5 March 2027', $post );

		$rows = $order->get_order_item_totals();
		$this->assertSame( 'Delivery date:', $rows['perfdd_date']['label'] );
		$this->assertSame( 'Friday, 5 March 2027', $rows['perfdd_date']['value'] );
	}

	public function test_the_customer_and_admin_emails_contain_the_line() {
		$order = $this->order( 'no', '2027-03-05' );
		$thing = new \WC_Product_Simple();
		$thing->set_name( 'Thing' );
		$thing->set_regular_price( '5' );
		$thing->save();
		$order->add_product( $thing, 1 );
		$order->calculate_totals();
		$order->save();
		$mails = WC()->mailer()->get_emails();
		// The test case restores the hooks WooCommerce added when it built its mailer, so add the order table's back.
		add_action( 'woocommerce_email_order_details', array( WC()->mailer(), 'order_details' ), 10, 4 );
		foreach ( array( 'WC_Email_Customer_Processing_Order', 'WC_Email_New_Order' ) as $id ) {
			$email         = $mails[ $id ];
			$email->object = $order;
			$html          = $email->get_content_html();
			$this->assertStringContainsString( 'Friday, 5 March 2027', $html, $id );
		}
	}

	public function test_a_pickup_order_says_pickup() {
		$order = $this->order( 'no', '2027-03-05', 'pickup' );
		$this->assertSame( 'Pickup date:', $order->get_order_item_totals()['perfdd_date']['label'] );
		$this->assertStringContainsString( 'Pickup date:', $this->printed( static fn() => Display::render_admin( $order ) ) );
		$this->assertSame( '5 March 2027<br>Pickup', $this->printed( static fn() => Display::render_hpos_cell( 'perfdd_date', $order ) ) );
	}

	public function test_no_date_or_a_malformed_date_prints_nothing() {
		foreach ( array( '', '2027-3-5', '2027-02-30', 'tomorrow' ) as $bad ) {
			$order = $this->order( 'no', '' );
			if ( '' !== $bad ) {
				$order->update_meta_data( '_perfdd_date', $bad );
			}
			$this->assertSame( '', $this->printed( static fn() => Display::render_admin( $order ) ), $bad );
			$this->assertSame( '', $this->printed( static fn() => Display::render_hpos_cell( 'perfdd_date', $order ) ), $bad );
			$this->assertArrayNotHasKey( 'perfdd_date', $order->get_order_item_totals(), $bad );
		}
	}

	public function test_the_column_adds_no_queries_and_is_sortable() {
		$orders = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$orders[] = $this->order( 'yes', '2027-03-05' );
		}
		$orders = array_map(
			static fn( $o ) => wc_get_order( $o->get_id() ),
			$orders
		);
		global $wpdb;
		$before = $wpdb->num_queries;
		foreach ( $orders as $order ) {
			$this->printed( static fn() => Display::render_hpos_cell( 'perfdd_date', $order ) );
		}
		$this->assertSame( 0, $wpdb->num_queries - $before );

		$this->assertArrayHasKey( 'perfdd_date', Display::add_sortable( array() ) );
		Display::register();
		$this->assertTrue( has_filter( 'woocommerce_shop_order_list_table_sortable_columns', array( Display::class, 'add_sortable' ) ) > 0 );
		$this->assertTrue( has_filter( 'manage_edit-shop_order_sortable_columns', array( Display::class, 'add_sortable' ) ) > 0 );
		$this->assertArrayHasKey( 'perfdd_date', Display::add_column( array( 'order_date' => 'Date' ) ) );
	}

	/**
	 * Both order storages.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_sorting_puts_orders_without_a_date_last( string $hpos ) {
		$late  = $this->order( $hpos, '2027-03-09' );
		$none  = $this->order( $hpos, '' );
		$early = $this->order( $hpos, '2027-03-05' );
		Display::register();
		foreach ( array( 'ASC', 'DESC' ) as $dir ) {
			if ( 'yes' === $hpos ) {
				$ids = wc_get_orders(
					array(
						'orderby' => 'perfdd_date',
						'order'   => $dir,
						'return'  => 'ids',
						'limit'   => 10,
					)
				);
			} else {
				set_current_screen( 'edit-shop_order' );
				$query = new \WP_Query();
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- makes this query the main query, as the list's is.
				$GLOBALS['wp_the_query'] = $query;
				$ids                     = $query->query(
					array(
						'post_type'   => 'shop_order',
						'post_status' => 'any',
						'orderby'     => 'perfdd_date',
						'order'       => $dir,
						'fields'      => 'ids',
					)
				);
			}
			$this->assertCount( 3, $ids );
			$this->assertSame( $none->get_id(), end( $ids ), $dir );
			$this->assertSame( 'ASC' === $dir ? $early->get_id() : $late->get_id(), $ids[0], $dir );
		}
	}

	/**
	 * An order with a date and a saved window, as Recorder leaves it.
	 *
	 * @param string $hpos Whether HPOS is on.
	 * @param string $slot The _perfdd_slot value.
	 */
	private function windowed( string $hpos, string $slot ): WC_Order {
		$order = $this->order( $hpos, '2027-03-05' );
		$order->update_meta_data( '_perfdd_slot', $slot );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * The window goes with the date on the screen, the list, the totals and the emails (SPEC F10).
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_the_window_shows_with_the_date( string $hpos ) {
		update_option( 'time_format', 'H:i' );
		$order = $this->windowed( $hpos, '09:00-12:00' );

		$screen = $this->printed( static fn() => Display::render_admin( $order ) );
		$this->assertStringContainsString( 'Friday, 5 March 2027, 09:00 to 12:00', $screen );

		$cell = $this->printed( static fn() => Display::render_hpos_cell( 'perfdd_date', $order ) );
		$this->assertSame( '5 March 2027, 09:00 to 12:00', $cell );

		$this->assertSame(
			'Friday, 5 March 2027, 09:00 to 12:00',
			$order->get_order_item_totals()['perfdd_date']['value']
		);
	}

	public function test_the_window_follows_the_site_time_format() {
		update_option( 'time_format', 'g:i a' );
		$order = $this->windowed( 'no', '09:00-12:00' );
		$this->assertSame(
			'Friday, 5 March 2027, 9:00 am to 12:00 pm',
			$order->get_order_item_totals()['perfdd_date']['value']
		);
		$this->assertSame( '9:00 am to 12:00 pm', Display::format_slot( '09:00-12:00' ) );
	}

	public function test_a_window_ending_at_midnight_is_shown_as_midnight() {
		update_option( 'time_format', 'H:i' );
		$this->assertSame( '20:00 to 00:00', Display::format_slot( '20:00-24:00' ) );
	}

	public function test_the_label_filter_changes_the_window_text() {
		update_option( 'time_format', 'H:i' );
		$filter = static fn( $label, $slot ) => '09:00-12:00' === $slot ? 'Morning' : $label;
		add_filter( 'perfdd_slot_label', $filter, 10, 2 );
		$this->assertSame( 'Morning', Display::format_slot( '09:00-12:00' ) );
		$this->assertSame( '20:00 to 00:00', Display::format_slot( '20:00-24:00' ) );
		remove_filter( 'perfdd_slot_label', $filter, 10 );
	}

	public function test_a_stored_value_that_is_not_a_window_is_not_shown() {
		update_option( 'time_format', 'H:i' );
		foreach ( array( '', '9-12', '25:00-26:00', '09:00', '09:00 to 12:00', '<b>x</b>' ) as $bad ) {
			$this->assertSame( '', Display::format_slot( $bad ), $bad );
			$order = $this->windowed( 'no', $bad );
			$this->assertSame(
				'Friday, 5 March 2027',
				$order->get_order_item_totals()['perfdd_date']['value'],
				$bad
			);
		}
	}

	public function test_a_window_removed_from_the_settings_still_shows() {
		update_option( 'time_format', 'H:i' );
		update_option( 'perfdd_settings', array( 'delivery_slots' => '' ) );
		$order = $this->windowed( 'no', '13:00-14:00' );
		$this->assertSame(
			'Friday, 5 March 2027, 13:00 to 14:00',
			$order->get_order_item_totals()['perfdd_date']['value']
		);
	}
}
