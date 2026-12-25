<?php
/**
 * Display: shows the saved date on the order screen, in the orders list, on the customer's order page and in the emails (SPEC F6).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Order;

use DateTimeImmutable;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use DateTimeZone;
use Performant\DeliveryDate\Flagger;
use Performant\DeliveryDate\Settings;
use WC_Order;

/**
 * Reads only the order meta and never works a date out again (SPEC §7).
 */
final class Display {

	public const COLUMN = 'perfdd_date';

	/**
	 * Hook in. The WooCommerce hooks used: the order screen's woocommerce_admin_order_data_after_shipping_address; the HPOS list's
	 * manage_woocommerce_page_wc-orders_columns / _custom_column, woocommerce_shop_order_list_table_sortable_columns, woocommerce_orders_table_query_clauses (src/Internal/DataStores/Orders/OrdersTableQuery.php)
	 * and ListTable's sortable columns (src/Internal/Admin/Orders/ListTable.php); the posts list's
	 * manage_edit-shop_order_columns / manage_shop_order_posts_custom_column; and woocommerce_get_order_item_totals (WC_Abstract_Order).
	 */
	public static function register(): void {
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( self::class, 'render_admin' ), 10, 1 );
		add_filter( 'woocommerce_get_order_item_totals', array( self::class, 'add_row' ), 10, 2 );

		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( self::class, 'add_column' ) );
		add_filter( 'manage_edit-shop_order_columns', array( self::class, 'add_column' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( self::class, 'render_hpos_cell' ), 10, 2 );
		add_action( 'manage_shop_order_posts_custom_column', array( self::class, 'render_post_cell' ), 10, 2 );

		add_filter( 'woocommerce_shop_order_list_table_sortable_columns', array( self::class, 'add_sortable' ) );
		add_filter( 'manage_edit-shop_order_sortable_columns', array( self::class, 'add_sortable' ) );
		add_filter( 'woocommerce_orders_table_query_clauses', array( self::class, 'dated_first' ), 10, 3 );
		add_action( 'pre_get_posts', array( self::class, 'sort_posts' ) );
		add_filter( 'posts_clauses', array( self::class, 'dated_first_posts' ), 10, 2 );
	}

	/**
	 * The saved date as "Friday, 5 March 2027" in the site's date format, never shifted by a time zone.
	 *
	 * @param string $ymd Date as Y-m-d.
	 */
	public static function format( string $ymd ): string {
		$noon = self::parse( $ymd );
		if ( null === $noon ) {
			return '';
		}
		return (string) wp_date( 'l, ' . Settings::date_format(), $noon->getTimestamp(), new DateTimeZone( 'UTC' ) );
	}

	/**
	 * The order's date and choice, or null when it has no (valid) date.
	 *
	 * @param mixed $order The order.
	 * @return array{date:string,choice:string}|null
	 */
	private static function read( $order ): ?array {
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		$date = $order->get_meta( '_perfdd_date' );
		if ( ! is_string( $date ) || null === self::parse( $date ) ) {
			return null;
		}
		$choice = 'pickup' === $order->get_meta( '_perfdd_choice' ) ? 'pickup' : 'delivery';
		return array(
			'date'   => $date,
			'choice' => $choice,
		);
	}

	/**
	 * A strict Y-m-d date at noon UTC, or null.
	 *
	 * @param string $ymd Candidate.
	 */
	private static function parse( string $ymd ): ?DateTimeImmutable {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H', $ymd . ' 12', new DateTimeZone( 'UTC' ) );
		return $date && $date->format( 'Y-m-d' ) === $ymd ? $date : null;
	}

	/**
	 * The label: "Delivery date:" or "Pickup date:".
	 *
	 * @param string $choice delivery or pickup.
	 */
	private static function label( string $choice ): string {
		return 'pickup' === $choice
			? __( 'Pickup date:', 'performant-delivery-date-for-woocommerce' )
			: __( 'Delivery date:', 'performant-delivery-date-for-woocommerce' );
	}

	/**
	 * The line under the shipping address on the order screen.
	 *
	 * @param mixed $order The order.
	 */
	public static function render_admin( $order ): void {
		$saved = self::read( $order );
		if ( null === $saved ) {
			return;
		}
		echo '<p class="perfdd-date"><strong>' . esc_html( self::label( $saved['choice'] ) ) . '</strong> ' . esc_html( self::format( $saved['date'] ) ) . '</p>';
	}

	/**
	 * One row in WooCommerce's order details table: the customer's order page, the thank-you page and every order email.
	 *
	 * @param mixed $rows  The rows.
	 * @param mixed $order The order.
	 * @return mixed
	 */
	public static function add_row( $rows, $order ) {
		$saved = self::read( $order );
		if ( null === $saved || ! is_array( $rows ) ) {
			return $rows;
		}
		$rows[ self::COLUMN ] = array(
			'label' => self::label( $saved['choice'] ),
			'value' => esc_html( self::format( $saved['date'] ) ),
		);
		return $rows;
	}

	/**
	 * Add the column after the order date column (or at the end).
	 *
	 * @param mixed $columns The list's columns.
	 * @return mixed
	 */
	public static function add_column( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}
		$label  = __( 'Delivery date', 'performant-delivery-date-for-woocommerce' );
		$result = array();
		foreach ( $columns as $key => $value ) {
			$result[ $key ] = $value;
			if ( 'order_date' === $key ) {
				$result[ self::COLUMN ] = $label;
			}
		}
		if ( ! isset( $result[ self::COLUMN ] ) ) {
			$result[ self::COLUMN ] = $label;
		}
		return $result;
	}

	/**
	 * HPOS list cell.
	 *
	 * @param mixed $column The column key.
	 * @param mixed $order  The order.
	 */
	public static function render_hpos_cell( $column, $order ): void {
		if ( self::COLUMN === $column ) {
			echo self::cell( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in cell().
		}
	}

	/**
	 * Posts-storage list cell.
	 *
	 * @param mixed $column  The column key.
	 * @param mixed $post_id The order's ID.
	 */
	public static function render_post_cell( $column, $post_id ): void {
		if ( self::COLUMN === $column ) {
			echo self::cell( wc_get_order( (int) $post_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in cell().
		}
	}

	/**
	 * The cell: the date, and "Pickup" under it for a pickup order; empty without a date.
	 *
	 * @param mixed $order The order.
	 */
	private static function cell( $order ): string {
		$saved = self::read( $order );
		if ( null === $saved ) {
			return '';
		}
		$noon = self::parse( $saved['date'] );
		$html = esc_html( (string) wp_date( Settings::date_format(), $noon ? $noon->getTimestamp() : 0, new DateTimeZone( 'UTC' ) ) );
		if ( 'pickup' === $saved['choice'] ) {
			$html .= '<br>' . esc_html__( 'Pickup', 'performant-delivery-date-for-woocommerce' );
		}
		if ( Flagger::is_flagged( $order ) ) {
			$html .= '<br><span class="perfdd-flag">' . esc_html__( 'Date no longer open', 'performant-delivery-date-for-woocommerce' ) . '</span>';
		}
		return $html;
	}

	/**
	 * Make the column sortable (the HPOS list takes the key as the orderby; the posts list takes a pair).
	 *
	 * @param mixed $columns Sortable columns.
	 * @return mixed
	 */
	public static function add_sortable( $columns ) {
		if ( is_array( $columns ) ) {
			$columns[ self::COLUMN ] = self::COLUMN;
		}
		return $columns;
	}

	/**
	 * HPOS list: sort by the saved date, orders without one after the dated ones whichever way it sorts.
	 *
	 * @param mixed $clauses The query clauses.
	 * @param mixed $query   The query.
	 * @param mixed $args    The query args.
	 * @return mixed
	 */
	public static function dated_first( $clauses, $query = null, $args = array() ) {
		unset( $query );
		if ( ! is_array( $clauses ) || ! is_array( $args ) || self::COLUMN !== ( $args['orderby'] ?? '' ) ) {
			return $clauses;
		}
		$orders = OrdersTableDataStore::get_orders_table_name();
		$meta   = OrdersTableDataStore::get_meta_table_name();
		$dir    = 'DESC' === strtoupper( (string) ( $args['order'] ?? '' ) ) ? 'DESC' : 'ASC';

		$clauses['join']    = ( $clauses['join'] ?? '' ) . " LEFT JOIN {$meta} AS perfdd_m ON ( {$orders}.id = perfdd_m.order_id AND perfdd_m.meta_key = '_perfdd_date' )";
		$clauses['orderby'] = "perfdd_m.meta_value IS NULL, perfdd_m.meta_value {$dir}, {$orders}.id {$dir}";
		return $clauses;
	}

	/**
	 * Posts-storage list: tell dated_first_posts() to sort by the saved date.
	 *
	 * @param mixed $query The query.
	 */
	public static function sort_posts( $query ): void {
		if ( self::is_posts_sort( $query ) ) {
			$query->set( 'perfdd_sort', 'DESC' === strtoupper( (string) $query->get( 'order' ) ) ? 'DESC' : 'ASC' );
			$query->set( 'orderby', 'none' );
		}
	}

	/**
	 * Posts-storage list: sort by the saved date, orders without one after the dated ones.
	 *
	 * @param mixed $clauses The query clauses.
	 * @param mixed $query   The query.
	 * @return mixed
	 */
	public static function dated_first_posts( $clauses, $query ) {
		if ( ! is_array( $clauses ) || ! $query instanceof \WP_Query || ! $query->get( 'perfdd_sort' ) ) {
			return $clauses;
		}
		$posts = $GLOBALS['wpdb']->posts;
		$meta  = _get_meta_table( 'post' );
		$dir   = 'DESC' === $query->get( 'perfdd_sort' ) ? 'DESC' : 'ASC';

		$clauses['join']    = ( $clauses['join'] ?? '' ) . " LEFT JOIN {$meta} AS perfdd_m ON ( {$posts}.ID = perfdd_m.post_id AND perfdd_m.meta_key = '_perfdd_date' )";
		$clauses['orderby'] = "perfdd_m.meta_value IS NULL, perfdd_m.meta_value {$dir}, {$posts}.ID {$dir}";
		return $clauses;
	}

	/**
	 * Whether this is the posts-storage orders list sorted by our column.
	 *
	 * @param mixed $query The query.
	 * @phpstan-assert-if-true \WP_Query $query
	 */
	private static function is_posts_sort( $query ): bool {
		return is_admin() && $query instanceof \WP_Query && $query->is_main_query()
			&& 'shop_order' === $query->get( 'post_type' ) && self::COLUMN === $query->get( 'orderby' );
	}
}
