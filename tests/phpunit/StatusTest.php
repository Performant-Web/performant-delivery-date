<?php
/**
 * Status: the header's lines (SPEC F8).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use DateTimeImmutable;
use Performant\DeliveryDate\ClosedDates;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Settings;
use Performant\DeliveryDate\Status;
use WP_UnitTestCase;

/**
 * Covers Status.
 */
class StatusTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( ClosedDates::OPTION );
		delete_option( 'perfdd_status' );
		add_filter( 'perfdd_now', static fn() => new DateTimeImmutable( '2027-03-01 10:00', wp_timezone() ) );
		Rules::reset();
	}

	public function tear_down() {
		remove_all_filters( 'perfdd_now' );
		Rules::reset();
		delete_option( 'perfdd_status' );
		delete_option( 'woocommerce_checkout_page_id' );
		delete_option( 'woocommerce_custom_orders_table_enabled' );
		parent::tear_down();
	}

	private function asking(): void {
		update_option( Settings::OPTION, array( 'ask' => 'both' ) );
	}

	private function close( string $ymd ): void {
		update_option(
			ClosedDates::OPTION,
			array(
				array(
					'from'   => $ymd,
					'to'     => $ymd,
					'yearly' => false,
				),
			)
		);
	}

	/**
	 * The texts of the lines.
	 *
	 * @return string[]
	 */
	private function texts(): array {
		return array_column( Status::lines(), 'text' );
	}

	public function test_fresh_install_is_one_grey_line() {
		$lines = Status::lines();
		$this->assertCount( 1, $lines );
		$this->assertSame( 'grey', $lines[0]['colour'] );
		$this->assertSame( 'Not asking for a date yet.', $lines[0]['text'] );
	}

	public function test_closed_dates_decide_the_amber_line() {
		$this->asking();
		$this->assertStringStartsWith( 'No closed dates in the next 12 months', $this->texts()[0] );
		$this->close( '2027-03-31' );
		$this->assertSame( array( 'Shoppers choose a date at checkout.' ), $this->texts() );
		$this->assertSame( 'green', Status::worst() );
	}

	public function test_orders_without_a_date_are_counted_for_30_days() {
		$this->asking();
		$this->close( '2027-03-31' );
		update_option(
			'perfdd_status',
			array(
				'missing' => array(
					array(
						'order'  => 5,
						'reason' => 'not_loaded',
						'at'     => '2027-02-28',
					),
					array(
						'order'  => 4,
						'reason' => 'no_date',
						'at'     => '2027-01-29',
					),
				),
			)
		);
		$lines = Status::lines();
		$this->assertCount( 1, $lines );
		$this->assertSame( '1 order in the last 30 days was placed without a date.', $lines[0]['text'] );
		$this->assertSame( '#perfdd-missing', $lines[0]['link'] );
		$this->assertSame( 'amber', Status::worst() );
	}

	public function test_time_field_failures_are_kept_apart_from_date_failures() {
		$this->asking();
		$this->close( '2027-03-31' );
		$entry = static fn( int $order, string $reason, string $at ) => array(
			'order'  => $order,
			'reason' => $reason,
			'at'     => $at,
		);
		update_option(
			'perfdd_status',
			array(
				'missing' => array(
					$entry( 1, 'no_date', '2027-02-27' ),
					$entry( 2, 'not_loaded', '2027-02-27' ),
					$entry( 3, 'slot_not_loaded', '2027-02-28' ),
					$entry( 4, 'slot_not_loaded', '2027-02-26' ),
					$entry( 5, 'slot_not_loaded', '2027-01-29' ),
					$entry( 6, 'no_date', '2027-01-29' ),
				),
			)
		);
		$this->assertSame( 2, Status::missing()['count'] );
		$this->assertSame( 2, Status::slot_missing()['count'] );
		$this->assertSame( array( 3, 4 ), array_column( Status::slot_missing()['entries'], 'order' ) );
		$lines = Status::lines();
		$this->assertCount( 2, $lines );
		$this->assertSame( '2 orders in the last 30 days were placed without a date.', $lines[0]['text'] );
		$this->assertSame( '2 orders in the last 30 days were placed without a time because the time field did not load.', $lines[1]['text'] );
		$this->assertSame( '#perfdd-slot-missing', $lines[1]['link'] );
		$this->assertSame( 'amber', $lines[1]['colour'] );
	}

	public function test_orders_placed_unchecked_are_counted_for_30_days() {
		$this->asking();
		$this->close( '2027-03-31' );
		update_option(
			'perfdd_status',
			array(
				'missing' => array(
					array(
						'order'  => 1,
						'reason' => 'lock_busy',
						'at'     => '2027-02-27',
					),
					array(
						'order'  => 2,
						'reason' => 'lock_busy',
						'at'     => '2027-03-01',
					),
					array(
						'order'  => 3,
						'reason' => 'lock_busy',
						'at'     => '2027-01-29',
					),
				),
			)
		);
		$lines = Status::lines();
		$this->assertCount( 1, $lines );
		$this->assertSame( '2 orders in the last 30 days were placed without the order limit check because the store was busy.', $lines[0]['text'] );
		$this->assertSame( 'amber', $lines[0]['colour'] );
		$this->assertSame( '#perfdd-unchecked', $lines[0]['link'] );
		$this->assertSame( array( 2, 1 ), array_column( Status::unchecked()['entries'], 'order' ) );
		$this->assertSame( 0, Status::missing()['count'] );
	}

	public function test_a_rebuilt_count_shows_for_30_days() {
		$this->asking();
		$this->close( '2027-03-31' );
		update_option( 'perfdd_status', array( 'counts_rebuilt' => '2027-02-19' ) );
		$lines = Status::lines();
		$this->assertCount( 1, $lines );
		$this->assertSame( 'amber', $lines[0]['colour'] );
		$this->assertSame(
			'The order counts could not be read and were rebuilt from the orders on ' . wp_date( Settings::date_format(), strtotime( '2027-02-19 12:00 UTC' ), new \DateTimeZone( 'UTC' ) ) . '.',
			$lines[0]['text']
		);
		update_option( 'perfdd_status', array( 'counts_rebuilt' => '2027-01-29' ) );
		$this->assertSame( '', Status::rebuilt_on() );
		$this->assertCount( 1, Status::lines() );
		$this->assertSame( 'green', Status::lines()[0]['colour'] );
		delete_option( 'perfdd_status' );
		$this->assertSame( 'green', Status::lines()[0]['colour'] );
	}

	public function test_a_flagged_order_is_counted() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		$this->asking();
		$this->close( '2027-03-31' );
		$order = wc_create_order();
		$order->set_status( 'processing' );
		$order->update_meta_data( '_perfdd_date', '2027-02-20' );
		$order->save();
		$this->assertSame( array( '1 order has a date that is no longer open.' ), $this->texts() );
	}

	public function test_block_field_failure_is_red_with_cause_fix_and_link() {
		$this->asking();
		$this->close( '2027-03-31' );
		$page = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => '<!-- wp:woocommerce/checkout --><div></div><!-- /wp:woocommerce/checkout -->',
			)
		);
		update_option( 'woocommerce_checkout_page_id', $page );
		update_option( 'perfdd_status', array( 'block_field' => 'Bad option' ) );
		$line = Status::lines()[0];
		$this->assertSame( 'red', $line['colour'] );
		$this->assertSame( 'The date field is not in the block checkout.', $line['text'] );
		$this->assertSame( 'WooCommerce did not accept the field: Bad option.', $line['cause'] );
		$this->assertStringContainsString( 'Update WooCommerce', $line['fix'] );
		$this->assertSame( Status::GUIDE, $line['link'] );
		$this->assertSame( 'red', Status::worst() );
	}

	/**
	 * Settings with time windows on, a closed date so no closed-dates line shows, and the given slots.
	 *
	 * @param array<string,mixed> $extra Settings to add.
	 */
	private function asking_for_slots( array $extra ): void {
		$this->close( '2027-03-31' );
		update_option(
			Settings::OPTION,
			array_merge(
				array(
					'ask'      => 'both',
					'ask_slot' => 'optional',
				),
				$extra
			)
		);
	}

	private function window(): array {
		return array(
			array(
				'from' => '09:00',
				'to'   => '12:00',
				'days' => array( 1, 2, 3, 4, 5 ),
			),
		);
	}

	public function test_a_choice_asked_for_a_date_with_no_time_windows_has_an_amber_line() {
		$this->asking_for_slots(
			array(
				'delivery_slots' => $this->window(),
			)
		);
		$this->assertSame( array( 'Time windows are on but pickup has none.' ), $this->texts() );
		$lines = Status::lines();
		$this->assertSame( 'amber', $lines[0]['colour'] );
		$this->assertSame( 'amber', Status::worst() );
	}

	public function test_a_choice_not_asked_for_a_date_has_no_none_line() {
		$this->asking_for_slots(
			array(
				'ask'            => 'delivery',
				'delivery_slots' => $this->window(),
			)
		);
		$this->assertSame( array( 'Shoppers choose a date at checkout.' ), $this->texts() );
	}

	public function test_no_none_line_when_time_windows_are_off_or_ask_is_off() {
		$this->asking_for_slots(
			array(
				'ask_slot' => 'off',
			)
		);
		$this->assertSame( array( 'Shoppers choose a date at checkout.' ), $this->texts() );
		update_option(
			Settings::OPTION,
			array(
				'ask'      => 'off',
				'ask_slot' => 'optional',
			)
		);
		$this->assertSame( array( 'Not asking for a date yet.' ), $this->texts() );
	}

	public function test_the_delivery_and_pickup_none_lines_come_in_that_order() {
		$this->asking_for_slots(
			array(
				'delivery_slots' => array(),
				'pickup_slots'   => array(),
			)
		);
		$this->assertSame(
			array( 'Time windows are on but delivery has none.', 'Time windows are on but pickup has none.' ),
			$this->texts()
		);
	}

	public function test_an_unreadable_window_list_is_amber_and_is_not_also_a_none_line() {
		$this->asking_for_slots(
			array(
				'delivery_slots' => 'x',
			)
		);
		$this->assertSame(
			array( 'The saved delivery time windows cannot be read, so none are offered. Save them again below.', 'Time windows are on but pickup has none.' ),
			$this->texts()
		);
	}

	public function test_an_unreadable_pickup_list_is_named_as_pickup() {
		$this->asking_for_slots(
			array(
				'ask'          => 'pickup',
				'pickup_slots' => array( array( 'from' => '09:00' ) ),
			)
		);
		$this->assertSame(
			array( 'The saved pickup time windows cannot be read, so none are offered. Save them again below.' ),
			$this->texts()
		);
	}

	public function test_no_slot_line_when_every_choice_has_windows() {
		$this->asking_for_slots(
			array(
				'delivery_slots' => $this->window(),
				'pickup_slots'   => $this->window(),
			)
		);
		$this->assertSame( array( 'Shoppers choose a date at checkout.' ), $this->texts() );
		$this->assertSame( 'green', Status::worst() );
	}

	public function test_a_lock_busy_entry_is_not_a_missing_date_and_raises_no_notice() {
		update_option(
			'perfdd_status',
			array(
				'missing' => array(
					array(
						'order'  => 7,
						'reason' => 'lock_busy',
						'at'     => Rules::now()->format( 'Y-m-d' ),
					),
				),
			),
			false
		);
		$this->assertSame( 0, Status::missing()['count'] );
		$this->assertSame( 'lock_busy', Status::missing_entries()[0]['reason'] );
		$this->assertIsArray( \Performant\DeliveryDate\Diagnostics::fields() );
	}
}
