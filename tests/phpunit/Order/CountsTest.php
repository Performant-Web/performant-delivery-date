<?php
/**
 * Counts: perfdd_counts read, written under the lock, pruned and rebuilt (SPEC F11).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests\Order;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the tests read the option row and the named lock directly.

use DateTimeImmutable;
use Performant\DeliveryDate\Limits;
use Performant\DeliveryDate\Order\Counts;
use Performant\DeliveryDate\Rules;
use WC_Order;
use WP_UnitTestCase;

/**
 * Covers Order\Counts.
 */
class CountsTest extends WP_UnitTestCase {

	/** Tuesday 2027-03-02, 10:00 store time. */
	private const NOW = '2027-03-02 10:00:00';

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		delete_option( 'perfdd_settings' );
		delete_option( 'perfdd_status' );
		delete_option( Counts::OPTION );
		update_option( 'timezone_string', 'UTC' );
		add_filter(
			'perfdd_now',
			static function () {
				return new DateTimeImmutable( self::NOW, wp_timezone() );
			}
		);
		Rules::reset();
	}

	public function tear_down() {
		Counts::unlock();
		parent::tear_down();
	}

	/**
	 * Both order storages.
	 *
	 * @return array<string,array<int,string>>
	 */
	public function storages(): array {
		return array(
			'HPOS'  => array( 'yes' ),
			'posts' => array( 'no' ),
		);
	}

	/**
	 * Make an order with a date and a status.
	 *
	 * @param string $hpos   Whether HPOS is on.
	 * @param string $status The status without the wc- prefix.
	 * @param string $date   The date, Y-m-d.
	 */
	private function order( string $hpos, string $status, string $date ): WC_Order {
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos );
		$order = wc_create_order();
		$order->update_meta_data( '_perfdd_date', $date );
		$order->update_meta_data( '_perfdd_choice', 'delivery' );
		$order->set_status( $status );
		$order->save();
		return $order;
	}

	private function add_delivery( string $ymd ): callable {
		return static fn( array $c ): array => Limits::add( $c, 'delivery', $ymd, null, 1 );
	}

	public function test_with_no_limit_nothing_is_written() {
		Counts::change( $this->add_delivery( '2027-03-05' ) );
		$this->assertFalse( get_option( Counts::OPTION ) );
		$this->assertSame( Limits::empty_counts(), Counts::read() );
	}

	public function test_two_changes_store_a_count_of_two_with_autoload_off() {
		update_option( 'perfdd_settings', array( 'delivery_limit' => 2 ) );
		Counts::change( $this->add_delivery( '2027-03-05' ) );
		Counts::change( $this->add_delivery( '2027-03-05' ) );
		$this->assertSame( 2, Counts::read()['delivery']['2027-03-05']['date'] );
		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Counts::OPTION ) );
		$this->assertContains( $autoload, array( 'no', 'off', 'auto-off' ) );
	}

	public function test_a_past_date_is_gone_after_the_next_change() {
		update_option( 'perfdd_settings', array( 'delivery_limit' => 2 ) );
		update_option( Counts::OPTION, Limits::add( Limits::empty_counts(), 'delivery', '2027-03-01', null, 1 ) );
		Counts::change( $this->add_delivery( '2027-03-05' ) );
		$this->assertSame( array( '2027-03-05' ), array_keys( Counts::read()['delivery'] ) );
	}

	/**
	 * Both order storages.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_an_unreadable_value_is_rebuilt_from_the_orders( string $hpos ) {
		update_option( 'perfdd_settings', array( 'delivery_limit' => 2 ) );
		$this->order( $hpos, 'cancelled', '2027-03-05' );
		$this->order( $hpos, 'processing', '2027-03-05' );
		$this->order( $hpos, 'processing', '2027-03-05' );
		update_option( Counts::OPTION, 'garbage' );

		$counts = Counts::read();

		$this->assertSame( 2, $counts['delivery']['2027-03-05']['date'] );
		$this->assertSame( '2027-03-02', get_option( 'perfdd_status' )['counts_rebuilt'] );
	}

	public function test_an_absent_option_is_not_a_rebuild() {
		update_option( 'perfdd_settings', array( 'delivery_limit' => 2 ) );
		Counts::read();
		$this->assertArrayNotHasKey( 'counts_rebuilt', (array) get_option( 'perfdd_status', array() ) );
	}

	/**
	 * Both order storages.
	 *
	 * @dataProvider storages
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_the_first_limit_counts_existing_orders_and_a_second_save_does_not( string $hpos ) {
		Counts::register();
		$this->order( $hpos, 'processing', '2027-03-05' );
		$this->order( $hpos, 'processing', '2027-03-05' );

		update_option( 'perfdd_settings', array( 'delivery_limit' => 2 ) );
		$this->assertSame( 2, Counts::read()['delivery']['2027-03-05']['date'] );

		$this->order( $hpos, 'processing', '2027-03-05' );
		update_option( 'perfdd_settings', array( 'delivery_limit' => 3 ) );
		$this->assertSame( 2, Counts::read()['delivery']['2027-03-05']['date'] );
		remove_action( 'update_option_perfdd_settings', array( Counts::class, 'settings_saved' ), 10 );
	}

	public function test_shutdown_frees_the_lock_when_no_order_is_created() {
		Counts::register();
		$this->assertTrue( Counts::lock() );
		// Run only our shutdown callback: firing the real shutdown action also runs core's output-buffer teardown.
		$this->assertIsInt( has_action( 'shutdown', array( Counts::class, 'unlock' ) ) );
		call_user_func( array( Counts::class, 'unlock' ) );
		global $wpdb;
		$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK( %s )', 'perfdd_' . get_current_blog_id() ) ) );
		remove_action( 'shutdown', array( Counts::class, 'unlock' ) );
		remove_action( 'update_option_perfdd_settings', array( Counts::class, 'settings_saved' ), 10 );
		remove_action( 'add_option_perfdd_settings', array( Counts::class, 'settings_added' ), 10 );
	}

	public function test_the_lock_times_out_while_another_connection_holds_it_and_frees_on_unlock() {
		global $wpdb;
		$name  = 'perfdd_' . get_current_blog_id();
		$other = new \mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME ); // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli
		$other->query( "SELECT GET_LOCK( '{$name}', 0 )" );

		$start = microtime( true );
		$this->assertFalse( Counts::lock() );
		$this->assertGreaterThan( 2.5, microtime( true ) - $start );

		$other->query( "SELECT RELEASE_LOCK( '{$name}' )" );
		$this->assertTrue( Counts::lock() );
		Counts::unlock();
		$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK( %s )', $name ) ) );
		$other->close();
	}
}
