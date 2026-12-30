<?php
/**
 * Multisite: each site keeps its own settings, closed dates and time zone, and Rules never carries one answer into another (SPEC §11, §12).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use DateTimeImmutable;
use Performant\DeliveryDate\ClosedDates;
use Performant\DeliveryDate\Limits;
use Performant\DeliveryDate\Order\Counts;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Settings;
use Performant\DeliveryDate\Status;
use WP_UnitTestCase;

/**
 * Covers the per-site behaviour of a network. Runs in the multisite PHPUnit run only.
 */
class MultisiteTest extends WP_UnitTestCase {

	private const MOMENT = '2027-03-01T03:30:00Z'; // Sunday 22:30 in Toronto, Monday 12:30 in Tokyo.

	/**
	 * One skip for the class on single site, not one per test.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		if ( ! is_multisite() ) {
			self::markTestSkipped( 'Multisite only.' );
		}
	}

	public function set_up() {
		parent::set_up();
		Rules::reset();
	}

	public function tear_down() {
		remove_all_filters( 'perfdd_now' );
		Rules::reset();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		parent::tear_down();
	}

	private function need_woo() {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_load_cart' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		wc_load_cart();
	}

	/**
	 * Give a site its time zone, a delivery-only Monday to Saturday schedule and optional closed days.
	 *
	 * @param int               $blog_id     The site.
	 * @param string            $tz          Its time zone.
	 * @param array<int,string> $closed_days Single closed dates, Y-m-d.
	 */
	private function configure_site( int $blog_id, string $tz, array $closed_days ): void {
		switch_to_blog( $blog_id );
		update_option( 'timezone_string', $tz );
		Settings::save(
			array(
				'ask'           => 'delivery',
				'delivery_days' => array( 1, 2, 3, 4, 5, 6 ),
				'delivery_lead' => 1,
			)
		);
		$rows = array();
		foreach ( $closed_days as $day ) {
			$rows[] = array(
				'from'   => $day,
				'to'     => $day,
				'yearly' => false,
			);
		}
		update_option( ClosedDates::OPTION, $rows, false );
		restore_current_blog();
	}

	/**
	 * The delivery answer for the cart on the current site, through Rules (no reset in between).
	 *
	 * @return array<string,mixed>
	 */
	private function delivery_offer(): array {
		$result = Rules::for_cart( WC()->cart, array( 'flat_rate:1' ) );
		return $result['offered'];
	}

	public function test_sites_keep_their_own_dates_in_one_request() {
		$this->need_woo();
		$site_1 = get_current_blog_id();
		$site_2 = self::factory()->blog->create();
		$this->configure_site( $site_1, 'America/Toronto', array() );
		$this->configure_site( $site_2, 'Asia/Tokyo', array( '2027-03-03' ) );
		WC()->cart->add_to_cart( $this->product()->get_id() );
		add_filter(
			'perfdd_now',
			static fn() => new DateTimeImmutable( self::MOMENT )
		);

		$first = $this->delivery_offer();
		$this->assertSame( '2027-02-28', $first['day_zero'] );
		$this->assertSame( '2027-03-01', $first['earliest'] );
		$this->assertContains( '2027-03-03', $first['dates'] );

		switch_to_blog( $site_2 );
		$second = $this->delivery_offer();
		restore_current_blog();
		$this->assertSame( '2027-03-01', $second['day_zero'] );
		$this->assertSame( '2027-03-02', $second['earliest'] );
		$this->assertNotContains( '2027-03-03', $second['dates'] );

		$third = $this->delivery_offer();
		$this->assertSame( '2027-02-28', $third['day_zero'] );
		$this->assertSame( '2027-03-01', $third['earliest'] );
		$this->assertContains( '2027-03-03', $third['dates'] );
	}

	public function test_each_site_saves_its_own_options() {
		$site_1 = get_current_blog_id();
		$site_2 = self::factory()->blog->create();
		$this->configure_site( $site_1, 'America/Toronto', array( '2027-03-10' ) );
		$this->configure_site( $site_2, 'Asia/Tokyo', array( '2027-03-03' ) );

		switch_to_blog( $site_1 );
		$settings_1 = get_option( Settings::OPTION );
		$closed_1   = get_option( ClosedDates::OPTION );
		restore_current_blog();

		switch_to_blog( $site_2 );
		Settings::save( array( 'label' => 'Tokyo date' ) );
		update_option( ClosedDates::OPTION, array(), false );
		restore_current_blog();

		switch_to_blog( $site_1 );
		$this->assertSame( $settings_1, get_option( Settings::OPTION ) );
		$this->assertSame( $closed_1, get_option( ClosedDates::OPTION ) );
		$this->assertSame( 'America/Toronto', get_option( 'timezone_string' ) );
		$this->assertSame( '', Settings::get( 'label' ) );
		$this->assertSame( array( '2027-03-10' ), array_column( ClosedDates::all(), 'from' ) );
		restore_current_blog();

		switch_to_blog( $site_2 );
		$this->assertSame( 'Tokyo date', Settings::get( 'label' ) );
		$this->assertSame( array(), ClosedDates::all() );
		restore_current_blog();
	}

	public function test_network_activation_asks_for_no_date_until_each_site_saves() {
		$site_1 = get_current_blog_id();
		$site_2 = self::factory()->blog->create();
		foreach ( array( $site_1, $site_2 ) as $blog_id ) {
			switch_to_blog( $blog_id );
			delete_option( Settings::OPTION );
			$this->assertFalse( Settings::has_saved() );
			$this->assertSame( 'grey', Status::worst() );
			restore_current_blog();
		}
	}

	/**
	 * Each site's perfdd_counts holds only its own places: a place taken on site 2 does not count on site 1.
	 */
	public function test_counts_are_kept_per_site() {
		$site_1 = get_current_blog_id();
		$site_2 = self::factory()->blog->create();
		$this->configure_site( $site_1, 'America/Toronto', array() );
		$this->configure_site( $site_2, 'Asia/Tokyo', array() );
		switch_to_blog( $site_2 );
		update_option( Settings::OPTION, array_merge( Settings::all(), array( 'delivery_limit' => 2 ) ), false );
		Counts::change(
			static function ( array $counts ): array {
				return Limits::add( $counts, 'delivery', '2027-03-03', null, 1 );
			}
		);
		restore_current_blog();

		switch_to_blog( $site_1 );
		$this->assertSame( Limits::empty_counts(), get_option( Counts::OPTION, Limits::empty_counts() ), 'Site 1 has no places.' );
		restore_current_blog();

		switch_to_blog( $site_2 );
		$this->assertArrayHasKey( '2027-03-03', Counts::read()['delivery'], 'Site 2 has its own place.' );
		restore_current_blog();
	}

	/**
	 * While another connection holds site 1's lock, site 2 takes its own at once: the lock is per site.
	 */
	public function test_a_busy_lock_on_one_site_does_not_delay_another() {
		$site_1 = get_current_blog_id();
		$site_2 = self::factory()->blog->create();
		$other  = new \mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME ); // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli
		$other->query( "SELECT GET_LOCK( 'perfdd_{$site_1}', 0 )" );

		switch_to_blog( $site_2 );
		$start = microtime( true );
		$got   = Counts::lock();
		$took  = microtime( true ) - $start;
		Counts::unlock();
		restore_current_blog();

		$other->query( "SELECT RELEASE_LOCK( 'perfdd_{$site_1}' )" );
		$other->close();
		$this->assertTrue( $got, 'Site 2 gets its lock while site 1 holds its own.' );
		$this->assertLessThan( 1.0, $took, 'Site 2 does not wait for site 1.' );
	}

	/**
	 * A product that needs shipping.
	 */
	private function product() {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Thing' );
		$p->set_regular_price( '5' );
		$p->save();
		return $p;
	}
}
