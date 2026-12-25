<?php
/**
 * Flagger: finds orders whose date is no longer open (SPEC F7). It only reads; nothing changes an order (SPEC §6 rule 4).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate;

use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Order;

/**
 * An order is flagged when it is Processing or On hold and its date is before today or is now a closed date.
 */
final class Flagger {

	public const LIMIT = 20;

	private const STATUSES = array( 'processing', 'on-hold' );

	/**
	 * Today's store date, Y-m-d.
	 */
	private static function today(): string {
		return Rules::now()->format( 'Y-m-d' );
	}

	/**
	 * Whether one loaded order is flagged. No query beyond the order itself and the cached closed-dates option.
	 *
	 * @param mixed $order The order.
	 */
	public static function is_flagged( $order ): bool {
		if ( ! $order instanceof WC_Order || ! in_array( $order->get_status(), self::STATUSES, true ) ) {
			return false;
		}
		$date = $order->get_meta( '_perfdd_date' );
		if ( ! is_string( $date ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return false;
		}
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
		if ( ! $parsed || $parsed->format( 'Y-m-d' ) !== $date ) {
			return false;
		}
		return $date < self::today() || ClosedDates::is_closed( $date, ClosedDates::all() );
	}

	/**
	 * How many orders are flagged, and the first 20 by date then ID.
	 *
	 * @return array{count:int,orders:list<WC_Order>}
	 */
	public static function find(): array {
		$today  = self::today();
		$sets   = array( self::query( '<', $today ) );
		$end    = Rules::now()->modify( '+365 days' )->format( 'Y-m-d' );
		$closed = ClosedDates::between( $today, $end, ClosedDates::all() );
		if ( array() !== $closed ) {
			$sets[] = self::query( 'IN', $closed );
		}

		$count  = 0;
		$orders = array();
		foreach ( $sets as $set ) {
			$count += $set['count'];
			$orders = array_merge( $orders, $set['orders'] );
		}
		usort(
			$orders,
			static function ( WC_Order $a, WC_Order $b ): int {
				return array( (string) $a->get_meta( '_perfdd_date' ), $a->get_id() ) <=> array( (string) $b->get_meta( '_perfdd_date' ), $b->get_id() );
			}
		);
		return array(
			'count'  => $count,
			'orders' => array_slice( $orders, 0, self::LIMIT ),
		);
	}

	/**
	 * One paginated read: the total and at most 20 orders, earliest date first.
	 *
	 * @param string          $compare < or IN.
	 * @param string|string[] $value   Today, or the closed dates.
	 * @return array{count:int,orders:list<WC_Order>}
	 */
	private static function query( string $compare, $value ): array {
		$clause = array(
			'key'     => '_perfdd_date',
			'value'   => $value,
			'compare' => $compare,
			'type'    => 'CHAR',
		);
		$args   = array(
			'status'   => self::STATUSES,
			'limit'    => self::LIMIT,
			'paginate' => true,
			'meta_key' => '_perfdd_date', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded to 20 orders (SPEC §10).
			'orderby'  => 'meta_value',
			'order'    => 'ASC',
		);
		// WooCommerce's posts storage runs a meta_query but warns about it, so it gets ours through a filter.
		$hpos = OrderUtil::custom_orders_table_usage_is_enabled();
		$add  = static function ( $wp_args ) use ( $clause ) {
			$wp_args['meta_query'][] = $clause;
			return $wp_args;
		};
		if ( $hpos ) {
			$args['meta_query'] = array( $clause ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded to 20 orders (SPEC §10).
		} else {
			add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $add );
		}
		$result = wc_get_orders( $args );
		remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $add );

		$orders = array();
		foreach ( (array) ( $result->orders ?? array() ) as $order ) {
			if ( $order instanceof WC_Order ) {
				$orders[] = $order;
			}
		}
		return array(
			'count'  => (int) ( $result->total ?? 0 ),
			'orders' => $orders,
		);
	}
}
