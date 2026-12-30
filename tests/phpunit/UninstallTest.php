<?php
/**
 * Uninstall removes our options, transients and order meta unless "Keep data" (SPEC §14, §9).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Performant\DeliveryDate\Lifecycle;
use Performant\DeliveryDate\Order\Counts;
use WP_UnitTestCase;

/**
 * Covers Lifecycle::uninstall(). The order cases need WooCommerce (bin/dev up with WOOCOMMERCE=on) and skip
 * without it; the multisite case runs in the multisite PHPUnit run only.
 */
class UninstallTest extends WP_UnitTestCase {

	private const KEPT_OPTIONS = array(
		'_transient_perfdd_err_1',
		'_transient_timeout_perfdd_err_1',
		'perfdd_closed_dates',
		'perfdd_counts',
		'perfdd_settings',
		'perfdd_status',
	);

	private const META = array(
		'_perfdd_date'          => '2030-01-02',
		'_perfdd_choice'        => 'delivery',
		'_perfdd_lead_days'     => '1',
		'_perfdd_original_date' => '2030-01-01',
		'_perfdd_slot'          => '09:00-12:00',
		'_perfdd_original_slot' => '13:00-16:00',
	);

	/**
	 * The HPOS tables as real tables: created inside a test they would be temporary, which SHOW TABLES
	 * (what uninstall checks) doesn't list.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		if ( function_exists( 'wc_get_container' ) ) {
			$synchronizer = wc_get_container()->get( DataSynchronizer::class );
			if ( ! $synchronizer->check_orders_table_exists() ) {
				$synchronizer->create_database_tables();
			}
		}
	}

	public function tear_down(): void {
		delete_option( 'woocommerce_custom_orders_table_enabled' );
		delete_option( 'woocommerce_custom_orders_table_data_sync_enabled' );
		parent::tear_down();
	}

	/**
	 * HPOS on, then posts storage.
	 *
	 * @return array<string,array{string}>
	 */
	public static function storage_provider(): array {
		return array(
			'HPOS'          => array( 'yes' ),
			'posts storage' => array( 'no' ),
		);
	}

	/**
	 * Without "Keep data", nothing of ours is left and the private note stays.
	 *
	 * @dataProvider storage_provider
	 * @param string $hpos 'yes' for HPOS, 'no' for posts storage.
	 */
	public function test_uninstall_removes_everything_but_the_note( string $hpos ): void {
		$order_id = $this->seed_with_order( $hpos, false );
		$this->assertCount( 6, $this->our_meta( 'yes' === $hpos ? 'wc_orders_meta' : 'postmeta' ), 'The order meta is where uninstall looks.' );

		Lifecycle::uninstall();

		$this->assertSame( array(), $this->our_options(), 'No perfdd option or transient left.' );
		$this->assertSame( array(), $this->our_meta( 'postmeta' ), 'No order meta left in postmeta.' );
		$this->assertSame( array(), $this->our_meta( 'wc_orders_meta' ), 'No order meta left in wc_orders_meta.' );
		$notes = wc_get_order_notes( array( 'order_id' => $order_id ) );
		$this->assertCount( 1, $notes, 'The private order note stays.' );
		$this->assertSame( 'Delivery date set.', $notes[0]->content );
	}

	/**
	 * With "Keep data", every option, transient and meta key stays.
	 *
	 * @dataProvider storage_provider
	 * @param string $hpos 'yes' for HPOS, 'no' for posts storage.
	 */
	public function test_keep_data_keeps_everything( string $hpos ): void {
		$this->seed_with_order( $hpos, true );

		Lifecycle::uninstall();

		$this->assertSame( self::KEPT_OPTIONS, $this->our_options(), 'The four options and the transient with its timeout stay.' );
		$meta = 'yes' === $hpos ? $this->our_meta( 'wc_orders_meta' ) : $this->our_meta( 'postmeta' );
		$this->assertSame( $this->sorted_meta_keys(), $meta, 'The six meta keys stay.' );
	}

	/**
	 * Multisite: each site's own "Keep data" decides for that site.
	 */
	public function test_each_site_decides_for_itself(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->seed_site( false );
		$site_2 = self::factory()->blog->create();
		switch_to_blog( $site_2 );
		$this->seed_site( true );
		restore_current_blog();

		Lifecycle::uninstall();

		$this->assertSame( array(), $this->our_options(), 'Site 1 is cleaned.' );
		$this->assertSame( array(), $this->our_meta( 'postmeta' ) );
		switch_to_blog( $site_2 );
		$this->assertSame( self::KEPT_OPTIONS, $this->our_options(), 'Site 2 keeps its options, counts and transient.' );
		$this->assertSame( $this->sorted_meta_keys(), $this->our_meta( 'postmeta' ), 'Site 2 keeps its meta.' );
		restore_current_blog();
	}

	/**
	 * The six meta keys in the order the database sorts them.
	 *
	 * @return string[]
	 */
	private function sorted_meta_keys(): array {
		$keys = array_keys( self::META );
		sort( $keys );
		return $keys;
	}

	/**
	 * Our options and transient, and an order with our six meta keys and a private note.
	 *
	 * @param string $hpos      'yes' for HPOS, 'no' for posts storage.
	 * @param bool   $keep_data The "Keep data" setting.
	 * @return int The order ID.
	 */
	private function seed_with_order( string $hpos, bool $keep_data ): int {
		if ( ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos );
		$this->seed_options( $keep_data );

		$order = wc_create_order();
		foreach ( self::META as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->save();
		$order->add_order_note( 'Delivery date set.', 0, false );
		return $order->get_id();
	}

	/**
	 * Our options and transient, and a post with our six meta keys, on the current site.
	 *
	 * @param bool $keep_data The "Keep data" setting.
	 */
	private function seed_site( bool $keep_data ): void {
		$this->seed_options( $keep_data );
		$post_id = self::factory()->post->create();
		foreach ( self::META as $key => $value ) {
			update_post_meta( $post_id, $key, $value );
		}
	}

	/**
	 * The four options (perfdd_counts holds one date with one order on it) and a form-error transient.
	 *
	 * @param bool $keep_data The "Keep data" setting.
	 */
	private function seed_options( bool $keep_data ): void {
		update_option( 'perfdd_settings', array( 'keep_data' => $keep_data ), false );
		update_option( 'perfdd_closed_dates', array( array( '2030-12-25', '2030-12-26' ) ), false );
		update_option(
			Counts::OPTION,
			array(
				'v'        => 1,
				'delivery' => array(
					'2030-01-02' => array(
						'date'  => 1,
						'slots' => array(),
					),
				),
				'pickup'   => array(),
			),
			false
		);
		update_option( 'perfdd_status', array( 'failures' => 1 ), false );
		set_transient( 'perfdd_err_1', array( 'label' => 'Too long.' ), 60 );
	}

	/**
	 * Every option name on the current site starting with perfdd_, _transient_perfdd_ or _transient_timeout_perfdd_.
	 *
	 * @return string[]
	 */
	private function our_options(): array {
		global $wpdb;
		// The options table itself, not the cache: what uninstall leaves in the database.
		return $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'perfdd\\_%' OR option_name LIKE '\\_transient\\_perfdd\\_%' OR option_name LIKE '\\_transient\\_timeout\\_perfdd\\_%' ORDER BY option_name" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Constant table name and pattern.
	}

	/**
	 * Our meta keys in a meta table of the current site; none when the table doesn't exist.
	 *
	 * @param string $table 'postmeta' or 'wc_orders_meta'.
	 * @return string[]
	 */
	private function our_meta( string $table ): array {
		global $wpdb;
		// postmeta always exists; on a site made in the test it is a temporary table, which SHOW TABLES doesn't list.
		$name = 'postmeta' === $table ? $wpdb->postmeta : $wpdb->prefix . $table;
		if ( 'postmeta' !== $table && $name !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A test reading the database.
			return array();
		}
		return $wpdb->get_col( "SELECT meta_key FROM {$name} WHERE meta_key LIKE '\\_perfdd\\_%' ORDER BY meta_key" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb; constant pattern.
	}
}
