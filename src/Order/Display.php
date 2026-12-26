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
	 * The window as "09:00 to 12:00" in the site's time format, or '' when the stored text is not a window.
	 *
	 * The stored window is shown as it was saved, even if the window has since been removed from the settings.
	 *
	 * @param string $slot The saved window, HH:MM-HH:MM (end may be 24:00).
	 */
	public static function format_slot( string $slot ): string {
		if ( 1 !== preg_match( '/^((?:[01]\d|2[0-3]):[0-5]\d)-((?:[01]\d|2[0-3]):[0-5]\d|24:00)$/', $slot, $m ) ) {
			return '';
		}
		$text = sprintf(
			/* translators: 1: window start, 2: window end, both times in the site's time format. */
			__( '%1$s to %2$s', 'performant-delivery-date-for-woocommerce' ),
			self::clock( $m[1] ),
			self::clock( $m[2] )
		);
		return (string) apply_filters( 'perfdd_slot_label', $text, $slot );
	}

	/**
	 * A clock time as the site's time format shows it. 24:00 is midnight, the end of the day.
	 *
	 * @param string $hm HH:MM, or 24:00.
	 */
	private static function clock( string $hm ): string {
		$at = new DateTimeImmutable( '1970-01-01 ' . ( '24:00' === $hm ? '00:00' : $hm ), new DateTimeZone( 'UTC' ) );
		return (string) wp_date( (string) get_option( 'time_format' ), $at->getTimestamp(), new DateTimeZone( 'UTC' ) );
	}

	/**
	 * The date text with the window after it, when there is a readable window.
	 *
	 * @param string $date_text The date as shown.
	 * @param string $slot      The saved window, or ''.
	 */
	private static function with_window( string $date_text, string $slot ): string {
		$window = self::format_slot( $slot );
		return '' === $window ? $date_text : $date_text . ', ' . $window;
	}

	/**
	 * The order's date, choice and window, or null when it has no (valid) date.
	 *
	 * @param mixed $order The order.
	 * @return array{date:string,choice:string,slot:string}|null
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
		$slot   = $order->get_meta( '_perfdd_slot' );
		return array(
			'date'   => $date,
			'choice' => $choice,
			'slot'   => is_string( $slot ) ? $slot : '',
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
		echo '<p class="perfdd-date"><strong>' . esc_html( self::label( $saved['choice'] ) ) . '</strong> ' . esc_html( self::shown( $saved ) ) . '</p>';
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
			'value' => esc_html( self::shown( $saved ) ),
		);
		return $rows;
	}

	/**
	 * The date with its window, as the screen, the totals and the emails show it.
	 *
	 * @param array{date:string,choice:string,slot:string} $saved The order's date, choice and window.
	 */
	private static function shown( array $saved ): string {
		return self::with_window( self::format( $saved['date'] ), $saved['slot'] );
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
		$day  = (string) wp_date( Settings::date_format(), $noon ? $noon->getTimestamp() : 0, new DateTimeZone( 'UTC' ) );
		$html = esc_html( self::with_window( $day, $saved['slot'] ) );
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
