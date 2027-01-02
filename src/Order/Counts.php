<?php
/**
 * Counts: the one place that reads and writes perfdd_counts (SPEC F11 Counting).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Order;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the named lock and a read that must skip the object cache have no WordPress function.

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\DeliveryDate\Limits;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Settings;
use WC_Order;
use Throwable;

/**
 * Part of the Order\Recorder component. Every change to the array goes through Limits and
 * change(), under a named database lock, and holds only dates, windows and counts: nothing
 * about an order or a shopper.
 */
final class Counts {

	public const OPTION = 'perfdd_counts';

	private const LOCK_WAIT   = 3;
	private const PAGE        = 200;
	private const MAX_PAGES   = 50;
	private const NOT_COUNTED = array( 'cancelled', 'failed', 'refunded', 'trash', 'checkout-draft' );

	/**
	 * Whether this request holds the lock.
	 *
	 * @var bool
	 */
	private static $held = false;

	/**
	 * Whether the lock was busy for this request, so later writes do not wait for it again.
	 *
	 * @var bool
	 */
	private static $gave_up = false;

	/**
	 * The stored value fresh() just read while this request holds the lock, so change() need not read it again.
	 * Nobody else writes while we hold the lock. Null when there is none.
	 *
	 * @var array{0:mixed}|null
	 */
	private static $seen = null;

	/**
	 * Hook in: build the counts when the first limit is set, and free the lock at shutdown.
	 */
	public static function register(): void {
		add_action( 'update_option_' . Settings::OPTION, array( self::class, 'settings_saved' ), 10, 2 );
		add_action( 'add_option_' . Settings::OPTION, array( self::class, 'settings_added' ), 10, 2 );
		add_action( 'shutdown', array( self::class, 'unlock' ) );
	}

	/**
	 * The counts. An absent option is empty; an unreadable one is rebuilt from the orders.
	 *
	 * @return array<string,mixed>
	 */
	public static function read(): array {
		$raw = get_option( self::OPTION, null );
		if ( null === $raw || false === $raw ) {
			return Limits::empty_counts();
		}
		if ( ! Limits::readable( $raw ) ) {
			return self::rebuild( true );
		}
		return $raw;
	}

	/**
	 * Apply a Limits change to the stored counts, prune, and write, under the lock. With no limit
	 * set nothing is written. A lock that cannot be had does not hold the change up (SPEC §6 rule 1).
	 *
	 * @param callable $change Takes the counts and returns the new counts.
	 * @return array<string,mixed> The counts after the change.
	 */
	public static function change( callable $change ): array {
		$took = ! self::$held && self::lock();
		try {
			$seen       = self::$held ? self::$seen : null;
			$counts     = null !== $seen ? $seen[0] : self::stored();
			$exists     = null !== $counts;
			self::$seen = null;
			if ( null === $counts ) {
				$counts = Limits::empty_counts();
			} elseif ( ! Limits::readable( $counts ) ) {
				$counts = self::rebuild( true );
			}
			$counts = Limits::prune( $change( $counts ), Rules::now()->format( 'Y-m-d' ) );
			if ( Limits::any( Settings::all() ) ) {
				self::write( $counts, $exists );
			}
			return $counts;
		} finally {
			if ( $took ) {
				self::unlock();
			}
		}
	}

	/**
	 * Move an order's place from one date and window to another, with no limit check (an admin edit
	 * may go over a limit). With no limit set nothing is written. A failed write is dropped: it never
	 * stops an order save, a status change or an edit.
	 *
	 * @param string      $choice   'delivery' or 'pickup'.
	 * @param string|null $old_ymd  Old date, or null.
	 * @param string|null $old_slot Old window, or null.
	 * @param string|null $new_ymd  New date, or null.
	 * @param string|null $new_slot New window, or null.
	 */
	public static function move( string $choice, ?string $old_ymd, ?string $old_slot, ?string $new_ymd, ?string $new_slot ): void {
		if ( ! Limits::any( Settings::all() ) || ( $old_ymd === $new_ymd && $old_slot === $new_slot ) ) {
			return;
		}
		try {
			self::change(
				static function ( array $counts ) use ( $choice, $old_ymd, $old_slot, $new_ymd, $new_slot ): array {
					return Limits::move( $counts, $choice, $old_ymd, $old_slot, $new_ymd, $new_slot );
				}
			);
		} catch ( Throwable $e ) {
			unset( $e ); // Counting is best effort.
		}
	}

	/**
	 * Take the order's saved place away (+false) or give it back (+true). An order with no date or choice is ignored.
	 *
	 * @param WC_Order $order The order.
	 * @param bool     $take  True to take a place, false to free it.
	 */
	public static function place( WC_Order $order, bool $take ): void {
		$choice = (string) $order->get_meta( '_perfdd_choice' );
		$ymd    = (string) $order->get_meta( '_perfdd_date' );
		$slot   = (string) $order->get_meta( '_perfdd_slot' );
		if ( ( 'delivery' !== $choice && 'pickup' !== $choice ) || '' === $ymd ) {
			return;
		}
		$slot = '' !== $slot ? $slot : null;
		if ( $take ) {
			self::move( $choice, null, null, $ymd, $slot );
		} else {
			self::move( $choice, $ymd, $slot, null, null );
		}
	}

	/**
	 * Take the lock for this site, waiting a few seconds.
	 */
	public static function lock(): bool {
		if ( self::$held ) {
			return true;
		}
		if ( self::$gave_up ) {
			return false;
		}
		global $wpdb;
		$got = 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', self::lock_name(), self::LOCK_WAIT ) );
		if ( $got ) {
			self::$held = true;
		}
		return $got;
	}

	/**
	 * The lock was busy: do not wait for it again in this request (SPEC §6 rule 1).
	 */
	public static function give_up(): void {
		self::$gave_up = true;
	}

	/**
	 * The counts read straight from the database, past the object cache. Use under the lock.
	 *
	 * @return array<string,mixed>
	 */
	public static function fresh(): array {
		$raw        = self::stored();
		self::$seen = self::$held ? array( $raw ) : null;
		if ( null === $raw ) {
			return Limits::empty_counts();
		}
		return Limits::readable( $raw ) ? $raw : self::rebuild( true );
	}

	/**
	 * Free the lock, once, if this request holds it.
	 */
	public static function unlock(): void {
		self::$gave_up = false;
		self::$seen    = null;
		if ( ! self::$held ) {
			return;
		}
		global $wpdb;
		self::$held = false;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::lock_name() ) );
	}

	/**
	 * Build the counts again from the orders from today on, prune and write them.
	 *
	 * @param bool $unreadable Whether the stored value could not be read; records the date if so.
	 * @return array<string,mixed>
	 */
	public static function rebuild( bool $unreadable ): array {
		$took   = ! self::$held && self::lock();
		$today  = Rules::now()->format( 'Y-m-d' );
		$counts = Limits::prune( self::from_orders( $today ), $today );
		if ( Limits::any( Settings::all() ) ) {
			self::write( $counts );
			if ( $unreadable ) {
				$status                   = get_option( 'perfdd_status', array() );
				$status                   = is_array( $status ) ? $status : array();
				$status['counts_rebuilt'] = $today;
				update_option( 'perfdd_status', $status, false );
			}
		}
		if ( $took ) {
			self::unlock();
		}
		return $counts;
	}

	/**
	 * When settings go from no limit to a limit, count the orders already placed.
	 *
	 * @param mixed $old The old settings.
	 * @param mixed $new_value The new settings.
	 */
	public static function settings_saved( $old, $new_value ): void {
		if ( ! Limits::any( is_array( $old ) ? $old : array() ) && Limits::any( is_array( $new_value ) ? $new_value : array() ) ) {
			self::rebuild( false );
		}
	}

	/**
	 * The settings row was created with its first value.
	 *
	 * @param string $option The option name.
	 * @param mixed  $value  The new settings.
	 */
	public static function settings_added( $option, $value ): void {
		self::settings_saved( array(), $value );
	}

	/**
	 * The counts from the orders, in pages of 200 by ID, up to a fixed number of pages.
	 *
	 * @param string $today The store's date, Y-m-d.
	 * @return array<string,mixed>
	 */
	private static function from_orders( string $today ): array {
		$counts   = Limits::empty_counts();
		$names    = array_keys( wc_get_order_statuses() ); // @phpstan-ignore function.notFound
		$statuses = array();
		foreach ( $names as $name ) {
			$name = preg_replace( '/^wc-/', '', (string) $name );
			if ( ! in_array( $name, self::NOT_COUNTED, true ) ) {
				$statuses[] = $name;
			}
		}
		$clause = array(
			'key'     => '_perfdd_date',
			'value'   => $today,
			'compare' => '>=',
			'type'    => 'CHAR',
		);
		// WooCommerce's older order storage runs a meta_query but warns about it, so it gets ours through a filter.
		$add  = static function ( $wp_args ) use ( $clause ) {
			$wp_args['meta_query'][] = $clause;
			return $wp_args;
		};
		$hpos = OrderUtil::custom_orders_table_usage_is_enabled();
		if ( ! $hpos ) {
			add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $add );
		}
		for ( $page = 1; $page <= self::MAX_PAGES; $page++ ) {
			$args = array(
				'limit'   => self::PAGE,
				'paged'   => $page,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'status'  => $statuses,
				'type'    => 'shop_order',
			);
			if ( $hpos ) {
				$args['meta_query'] = array( $clause ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded by pages and run only on a rebuild.
			}
			$orders = (array) wc_get_orders( $args );
			foreach ( $orders as $order ) {
				$choice = (string) $order->get_meta( '_perfdd_choice' );
				$ymd    = (string) $order->get_meta( '_perfdd_date' );
				$slot   = (string) $order->get_meta( '_perfdd_slot' );
				if ( ( 'delivery' === $choice || 'pickup' === $choice ) && '' !== $ymd ) {
					$counts = Limits::add( $counts, $choice, $ymd, '' !== $slot ? $slot : null, 1 );
				}
			}
			if ( count( $orders ) < self::PAGE ) {
				break;
			}
		}
		remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $add );
		return $counts;
	}

	/**
	 * The stored value read straight from the database, so another request's write is seen.
	 *
	 * @return mixed Null when absent.
	 */
	private static function stored() {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
		return null === $value ? null : maybe_unserialize( $value );
	}

	/**
	 * Write the option with autoload off. A failed write changes nothing else.
	 *
	 * @param array<string,mixed> $counts The counts.
	 * @param bool|null           $exists Whether the row exists, when the caller already knows; null reads it.
	 */
	private static function write( array $counts, ?bool $exists = null ): void {
		$exists = $exists ?? ( null !== self::stored() );
		if ( ! $exists ) {
			wp_cache_delete( self::OPTION, 'options' );
			add_option( self::OPTION, $counts, '', false );
			return;
		}
		update_option( self::OPTION, $counts, false );
	}

	/**
	 * The lock's name, per site.
	 */
	private static function lock_name(): string {
		return 'perfdd_' . get_current_blog_id();
	}
}
