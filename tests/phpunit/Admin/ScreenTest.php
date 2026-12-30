<?php
/**
 * Admin\Screen: menu, save handler and page (SPEC F1, F8).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests\Admin;

use Performant\DeliveryDate\Admin\Screen;
use Performant\DeliveryDate\ClosedDates;
use Performant\DeliveryDate\Settings;
use WP_UnitTestCase;

/**
 * Covers Screen.
 */
class ScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( ClosedDates::OPTION );
	}

	private function login( string $role ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );
		if ( 'subscriber' !== $role && 'editor' !== $role ) {
			// WooCommerce's roles aren't loaded in the test site.
			wp_get_current_user()->add_cap( 'manage_woocommerce' );
		}
		return $id;
	}

	/**
	 * Run the handler; returns the redirect URL, 'died:<status>', or 'returned'.
	 *
	 * @param array<string,mixed> $post  The form post.
	 * @param bool                $nonce Whether to add a valid nonce.
	 */
	private function submit( array $post, bool $nonce = true ): string {
		if ( $nonce ) {
			$post['_wpnonce'] = wp_create_nonce( Screen::ACTION );
		}
		$_POST    = $post;
		$_REQUEST = $post;
		$thrower  = static function ( $location ) {
			throw new \RuntimeException( 'redirect:' . esc_url_raw( $location ) );
		};
		$handler  = static function () {
			return static function ( $message, $title = '', $args = array() ) {
				throw new \RuntimeException( 'died:' . (int) ( is_array( $args ) ? ( $args['response'] ?? 0 ) : 0 ) );
			};
		};
		add_filter( 'wp_redirect', $thrower );
		add_filter( 'wp_die_handler', $handler );
		try {
			Screen::handle_save();
			return 'returned';
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $thrower );
			remove_filter( 'wp_die_handler', $handler );
		}
	}

	private function valid_post(): array {
		return array(
			'perfdd'        => array(
				'ask'           => 'delivery',
				'delivery_days' => array( '1', '6' ),
				'pickup_days'   => array( '1' ),
				'delivery_lead' => '3',
				'pickup_lead'   => '0',
				'cutoff'        => '',
				'max_days'      => '60',
			),
			'perfdd_closed' => array(
				array(
					'from'   => '2027-12-24',
					'to'     => '2028-01-02',
					'yearly' => '1',
				),
			),
		);
	}

	public function test_submenu_registered_with_capability() {
		$this->login( 'administrator' );
		global $submenu;
		add_menu_page( 'WooCommerce', 'WooCommerce', 'read', 'woocommerce', '__return_null' );
		Screen::add_menu();
		$found = array_filter( $submenu['woocommerce'] ?? array(), static fn( $item ) => 'perfdd' === $item[2] );
		$this->assertCount( 1, $found );
		$this->assertSame( 'manage_woocommerce', array_values( $found )[0][1] );
	}

	public function test_capability_filter() {
		add_filter( 'perfdd_capability', static fn() => 'edit_posts' );
		$this->login( 'editor' );
		$this->assertStringStartsWith( 'redirect:', $this->submit( $this->valid_post() ) );
	}

	public function test_shop_manager_saves() {
		$this->login( 'shop_manager' );
		$this->assertStringContainsString( 'saved=1', $this->submit( $this->valid_post() ) );
		$this->assertSame( 3, Settings::get( 'delivery_lead' ) );
		$this->assertCount( 1, ClosedDates::all() );
	}

	public function test_subscriber_gets_403_and_nothing_changes() {
		$this->login( 'subscriber' );
		$this->assertSame( 'died:403', $this->submit( $this->valid_post() ) );
		$this->assertFalse( Settings::has_saved() );
		$this->assertSame( array(), ClosedDates::all() );
	}

	public function test_missing_nonce_changes_nothing() {
		$this->login( 'shop_manager' );
		$this->submit( $this->valid_post(), false );
		$this->assertFalse( Settings::has_saved() );
		$this->assertSame( array(), ClosedDates::all() );
	}

	public function test_no_weekday_keeps_earlier_days_and_stores_error() {
		$id = $this->login( 'shop_manager' );
		$this->submit( $this->valid_post() );
		$post                            = $this->valid_post();
		$post['perfdd']['delivery_days'] = array();
		$this->assertStringNotContainsString( 'saved=1', $this->submit( $post ) );
		$this->assertSame( array( 1, 6 ), Settings::get( 'delivery_days' ) );
		$stored = get_transient( 'perfdd_err_' . $id );
		$this->assertSame( 'Pick at least one open weekday.', $stored['settings']['delivery_days'] );
	}

	public function test_long_range_refused_and_remove_drops_row() {
		$id = $this->login( 'shop_manager' );
		$this->submit( $this->valid_post() );
		$post                  = $this->valid_post();
		$post['perfdd_closed'] = array(
			array(
				'from' => '2027-01-01',
				'to'   => '2028-01-02',
			),
		);
		$this->submit( $post );
		$stored = get_transient( 'perfdd_err_' . $id );
		$this->assertSame( 'A closed range can be 366 days at most.', $stored['closed'][0] );
		$this->assertSame( '2027-12-24', ClosedDates::all()[0]['from'] );

		$post['perfdd_closed'] = array(
			array(
				'from'   => '2027-12-24',
				'to'     => '2028-01-02',
				'remove' => '1',
			),
		);
		$this->submit( $post );
		$this->assertSame( array(), ClosedDates::all() );
	}

	public function test_closed_error_stays_under_its_row_after_an_earlier_row_is_removed() {
		$id                    = $this->login( 'shop_manager' );
		$post                  = $this->valid_post();
		$post['perfdd_closed'] = array(
			array(
				'from'   => '2027-12-24',
				'to'     => '2027-12-24',
				'remove' => '1',
			),
			array(
				'from' => '2027-06-01',
				'to'   => '',
			),
			array(
				'from' => '2027-01-01',
				'to'   => '2028-01-02',
			),
		);
		$this->submit( $post );
		$stored = get_transient( 'perfdd_err_' . $id );
		$this->assertSame( array( 1 => 'A closed range can be 366 days at most.' ), $stored['closed'] );

		ob_start();
		Screen::render();
		$html = ob_get_clean();
		$this->assertMatchesRegularExpression( '/name="perfdd_closed\[1\]\[from\]" value="2027-01-01" aria-invalid="true" aria-describedby="perfdd-err-closed-1"/', $html );
		$this->assertMatchesRegularExpression( '/value="2027-01-01".*?<tr class="form-invalid"><td colspan="4"><p class="description" id="perfdd-err-closed-1">A closed range can be 366 days at most\.<\/p>/s', $html );
		$this->assertDoesNotMatchRegularExpression( '/name="perfdd_closed\[0\]\[from\]"[^>]*aria-invalid/', $html );
	}

	public function test_slot_windows_are_saved_and_a_refused_list_keeps_the_earlier_one() {
		$id                               = $this->login( 'shop_manager' );
		$post                             = $this->valid_post();
		$post['perfdd']['delivery_slots'] = "09:00-12:00\n13:00-16:00 Sat";
		$this->assertStringContainsString( 'saved=1', $this->submit( $post ) );
		$this->assertSame( array( '09:00-12:00', '13:00-16:00' ), array_map( array( \Performant\DeliveryDate\Slots::class, 'text' ), Settings::get( 'delivery_slots' ) ) );

		$post['perfdd']['delivery_slots'] = '12:00-09:00';
		$this->assertStringNotContainsString( 'saved=1', $this->submit( $post ) );
		$this->assertCount( 2, Settings::get( 'delivery_slots' ) );
		$stored = get_transient( 'perfdd_err_' . $id );
		$this->assertStringContainsString( 'Line 1', $stored['settings']['delivery_slots'] );

		ob_start();
		Screen::render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Line 1', $html );
		$this->assertStringContainsString( '>12:00-09:00</textarea>', $html );
	}

	public function test_slots_not_saved_without_permission_or_nonce() {
		$post                             = $this->valid_post();
		$post['perfdd']['delivery_slots'] = '09:00-12:00';
		$this->login( 'subscriber' );
		$this->submit( $post );
		$this->assertSame( array(), Settings::get( 'delivery_slots' ) );
		$this->login( 'shop_manager' );
		$this->submit( $post, false );
		$this->assertSame( array(), Settings::get( 'delivery_slots' ) );
	}

	public function test_empty_state_asks_for_a_window() {
		$this->login( 'shop_manager' );
		$post                       = $this->valid_post();
		$post['perfdd']['ask_slot'] = 'optional';
		$this->submit( $post );
		ob_start();
		Screen::render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Add at least one time window to ask for a time.', $html );
		$this->assertStringContainsString( 'Not used while pickup dates are off.', $html );
	}

	public function test_page_preselects_both_before_first_save_and_enqueues_nothing() {
		$this->login( 'administrator' );
		ob_start();
		Screen::render();
		$html = ob_get_clean();
		$this->assertMatchesRegularExpression( '/<option value="both"\s+selected=\'selected\'>For delivery and pickup orders/', $html );
		$this->assertSame( 'off', Settings::get( 'ask' ) );
		foreach ( array( wp_scripts(), wp_styles() ) as $queue ) {
			foreach ( $queue->queue as $handle ) {
				$this->assertStringStartsNotWith( 'perfdd', $handle );
			}
		}
	}

	public function test_diagnostics_section_follows_flagged_orders() {
		$this->login( 'administrator' );
		ob_start();
		Screen::render();
		$html = ob_get_clean();
		$this->assertMatchesRegularExpression( '/id="perfdd-flagged".*<label for="perfdd-diagnostics" class="screen-reader-text">Diagnostics<\/label>\s*<textarea id="perfdd-diagnostics"[^>]* readonly>/s', $html );
		$this->assertMatchesRegularExpression( '/id="perfdd-copy-diagnostics" hidden>/', $html );
		$this->assertStringContainsString( esc_textarea( \Performant\DeliveryDate\Diagnostics::text() ), $html );
	}

	public function test_header_prints_under_the_title_and_missing_orders_are_listed() {
		add_filter( 'perfdd_now', static fn() => new \DateTimeImmutable( '2027-03-01 10:00', wp_timezone() ) );
		\Performant\DeliveryDate\Rules::reset();
		$this->login( 'administrator' );
		update_option(
			'perfdd_status',
			array(
				'missing' => array(
					array(
						'order'  => 78,
						'reason' => 'not_loaded',
						'at'     => '2027-02-27',
					),
					array(
						'order'  => 77,
						'reason' => 'no_date',
						'at'     => '2027-02-28',
					),
				),
			)
		);
		ob_start();
		Screen::render();
		$html = ob_get_clean();
		delete_option( 'perfdd_status' );
		remove_all_filters( 'perfdd_now' );
		\Performant\DeliveryDate\Rules::reset();
		$this->assertMatchesRegularExpression( '/<\/h1>\s*<div class="notice inline[^"]*" data-perfdd-notice>/', $html );
		$this->assertStringContainsString( 'id="perfdd-missing"', $html );
		$this->assertStringContainsString( '#77', $html );
		$this->assertStringContainsString( 'No date was available', $html );
		$this->assertStringContainsString( 'The field did not load', $html );
		$this->assertLessThan( strpos( $html, '#78' ), strpos( $html, '#77' ) );
	}

	public function test_time_failures_are_listed_apart_and_the_section_is_absent_without_them() {
		add_filter( 'perfdd_now', static fn() => new \DateTimeImmutable( '2027-03-01 10:00', wp_timezone() ) );
		\Performant\DeliveryDate\Rules::reset();
		$this->login( 'administrator' );
		ob_start();
		Screen::render();
		$none = ob_get_clean();
		update_option(
			'perfdd_status',
			array(
				'missing' => array(
					array(
						'order'  => 91,
						'reason' => 'slot_not_loaded',
						'at'     => '2027-02-27',
					),
				),
			)
		);
		ob_start();
		Screen::render();
		$html = ob_get_clean();
		delete_option( 'perfdd_status' );
		remove_all_filters( 'perfdd_now' );
		\Performant\DeliveryDate\Rules::reset();
		$this->assertStringNotContainsString( 'perfdd-slot-missing"', $none );
		$this->assertStringContainsString( 'id="perfdd-slot-missing"', $html );
		$this->assertStringContainsString( 'The time field did not load', $html );
		$this->assertStringContainsString( '#91', $html );
		$this->assertStringNotContainsString( 'No date was available', $html );
	}

	public function test_unchecked_orders_are_listed_newest_first_at_most_20() {
		add_filter( 'perfdd_now', static fn() => new \DateTimeImmutable( '2027-03-01 10:00', wp_timezone() ) );
		\Performant\DeliveryDate\Rules::reset();
		$this->login( 'administrator' );
		$list = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$list[] = array(
				'order'  => 100 + $i,
				'reason' => 'lock_busy',
				'at'     => '2027-02-27',
			);
		}
		update_option( 'perfdd_status', array( 'missing' => $list ) );
		ob_start();
		Screen::render();
		$html = ob_get_clean();
		delete_option( 'perfdd_status' );
		remove_all_filters( 'perfdd_now' );
		\Performant\DeliveryDate\Rules::reset();
		$this->assertStringContainsString( 'id="perfdd-unchecked"', $html );
		$part = substr( $html, (int) strpos( $html, 'id="perfdd-unchecked"' ) );
		$this->assertSame( 20, substr_count( substr( $part, 0, (int) strpos( $part, '</table>' ) ), '<tr><td>' ) );
		$this->assertStringContainsString( '#125</a>', $part );
		$this->assertStringContainsString( '#106</a>', $part );
		$this->assertStringNotContainsString( '#105</a>', $part );
		$this->assertLessThan( strpos( $part, '#124' ), strpos( $part, '#125' ) );
		$this->assertStringContainsString( 'post=125', $part );
	}

	/**
	 * Both order storages.
	 *
	 * @dataProvider flagged_storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_screen_lists_flagged_orders_within_the_query_budget( string $hpos ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		add_filter( 'perfdd_now', static fn() => new \DateTimeImmutable( '2027-03-01 10:00', wp_timezone() ) );
		\Performant\DeliveryDate\Rules::reset();
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos );
		$this->login( 'administrator' );

		ob_start();
		Screen::render();
		$this->assertStringContainsString( 'No orders have a date that is no longer open.', ob_get_clean() );

		$first = null;
		for ( $i = 0; $i < 25; $i++ ) {
			$order = wc_create_order();
			$order->set_status( 'processing' );
			$order->update_meta_data( '_perfdd_date', '2027-02-20' );
			$order->save();
			$first = $first ?? $order;
		}
		global $wpdb;
		$before = $wpdb->num_queries;
		ob_start();
		Screen::render();
		$html = ob_get_clean();
		$this->assertLessThanOrEqual( 15, $wpdb->num_queries - $before );
		$this->assertStringContainsString( esc_url( $first->get_edit_order_url() ), $html );
		$this->assertStringContainsString( 'Showing 20 of 25.', $html );

		remove_all_filters( 'perfdd_now' );
		\Performant\DeliveryDate\Rules::reset();
		delete_option( 'woocommerce_custom_orders_table_enabled' );
	}

	/**
	 * The two storages.
	 *
	 * @return array<string,array{string}>
	 */
	public function flagged_storages(): array {
		return array(
			'HPOS'  => array( 'yes' ),
			'posts' => array( 'no' ),
		);
	}

	private function clear_screen_messages(): void {
		$prop = new \ReflectionProperty( Screen::class, 'messages' );
		$prop->setAccessible( true );
		$prop->setValue(
			null,
			array(
				'settings' => array(),
				'closed'   => array(),
				'rows'     => null,
				'posted'   => array(),
			)
		);
	}

	public function test_limits_print_with_labels_and_a_slot_limit_prints_back() {
		$this->login( 'shop_manager' );
		$post                             = $this->valid_post();
		$post['perfdd']['delivery_limit'] = '12';
		$post['perfdd']['delivery_slots'] = '09:00-12:00 Mon,Sat 5';
		$this->assertStringContainsString( 'saved=1', $this->submit( $post ) );
		$this->clear_screen_messages();
		ob_start();
		Screen::render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'for="perfdd-delivery_limit"', $html );
		$this->assertStringContainsString( 'for="perfdd-pickup_limit"', $html );
		$this->assertMatchesRegularExpression( '/id="perfdd-delivery_limit"[^>]*value="12"/', $html );
		$this->assertMatchesRegularExpression( '/id="perfdd-pickup_limit"[^>]*value=""/', $html );
		$this->assertStringContainsString( '>09:00-12:00 Mon,Sat 5</textarea>', $html );
	}

	public function test_a_refused_limit_shows_its_error() {
		$this->login( 'shop_manager' );
		$post                           = $this->valid_post();
		$post['perfdd']['pickup_limit'] = '0';
		$this->assertStringNotContainsString( 'saved=1', $this->submit( $post ) );
		$this->clear_screen_messages();
		ob_start();
		Screen::render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'id="perfdd-err-pickup_limit"', $html );
		$this->assertStringContainsString( 'Enter a whole number from 1 to 9999', $html );
	}
}
