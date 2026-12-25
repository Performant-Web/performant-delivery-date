<?php
/**
 * Editor: lets a shop manager change the date on the order screen, with a private note and the shopper's original kept (SPEC F7).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Order;

use DateTimeImmutable;
use Performant\DeliveryDate\Rules;
use WC_Order;

/**
 * Writes only our own meta and a private note; never the order's status, stock, totals or shipping, and never an email (SPEC §6).
 */
final class Editor {

	public const HANDLE     = 'perfdd-order-editor';
	private const NONCE     = 'perfdd_edit_date';
	private const NONCE_KEY = 'perfdd_edit_nonce';
	private const FIELD     = 'perfdd_date_edit';

	/**
	 * Hook in. WooCommerce's hooks: woocommerce_admin_order_data_after_shipping_address (the order screen, after Display's line at 10)
	 * and woocommerce_process_shop_order_meta( $order_id ), which runs on save for HPOS and posts storage.
	 */
	public static function register(): void {
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( self::class, 'render' ), 20, 1 );
		add_action( 'woocommerce_process_shop_order_meta', array( self::class, 'save' ), 10, 1 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * The field, the nonce and the "Copy to customer note" button.
	 *
	 * @param mixed $order The order.
	 */
	public static function render( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$date     = self::valid( $order->get_meta( '_perfdd_date' ) );
		$pickup   = 'pickup' === $order->get_meta( '_perfdd_choice' );
		$can_edit = current_user_can( 'edit_shop_orders' );
		$label    = $pickup ? __( 'Pickup date', 'performant-delivery-date-for-woocommerce' ) : __( 'Delivery date', 'performant-delivery-date-for-woocommerce' );

		echo '<p class="form-field perfdd-edit"><label for="' . esc_attr( self::FIELD ) . '">' . esc_html( $label ) . '</label>';
		echo '<input type="date" id="' . esc_attr( self::FIELD ) . '" name="' . esc_attr( self::FIELD ) . '" value="' . esc_attr( (string) $date ) . '"' . ( $can_edit ? '' : ' readonly' ) . '>';
		if ( null !== $date ) {
			echo ' <button type="button" class="button perfdd-copy-note" data-perfdd-note="' . esc_attr( self::customer_text( $date, $pickup ) ) . '">' . esc_html__( 'Copy to customer note', 'performant-delivery-date-for-woocommerce' ) . '</button>';
		}
		echo '</p>';
		if ( $can_edit ) {
			wp_nonce_field( self::NONCE, self::NONCE_KEY );
		}
	}

	/**
	 * Save a new date sent from the order screen.
	 *
	 * @param mixed $order_id The order's ID.
	 */
	public static function save( $order_id ): void {
		if ( ! current_user_can( 'edit_shop_orders' ) || ! isset( $_POST[ self::NONCE_KEY ], $_POST[ self::FIELD ] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_KEY ] ) ), self::NONCE ) ) {
			return;
		}
		$order  = wc_get_order( absint( $order_id ) );
		$posted = sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) );
		if ( ! $order instanceof WC_Order || '' === $posted ) {
			return;
		}
		$new = self::valid( $posted );
		if ( null === $new ) {
			if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
				\WC_Admin_Meta_Boxes::add_error( __( 'Enter the date as YYYY-MM-DD.', 'performant-delivery-date-for-woocommerce' ) );
			}
			return;
		}
		self::change( $order, $new );
	}

	/**
	 * Set the new date, keep the shopper's original once, save, and add the private note.
	 *
	 * @param WC_Order $order The order.
	 * @param string   $date  The new date, Y-m-d.
	 */
	private static function change( WC_Order $order, string $date ): void {
		$old = self::valid( $order->get_meta( '_perfdd_date' ) );
		if ( $date === $old ) {
			return;
		}
		if ( null !== $old && '' === (string) $order->get_meta( '_perfdd_original_date' ) ) {
			$order->update_meta_data( '_perfdd_original_date', $old );
		}
		$choice = (string) $order->get_meta( '_perfdd_choice' );
		if ( 'pickup' !== $choice && 'delivery' !== $choice ) {
			$choice = self::choice_from_shipping( $order );
			$order->update_meta_data( '_perfdd_choice', $choice );
		}
		$order->update_meta_data( '_perfdd_date', $date );
		$order->save();
		$order->add_order_note( self::note_text( $old, $date, 'pickup' === $choice ) );

		/** This action is documented in src/Order/Recorder.php */
		do_action( 'perfdd_date_saved', $order, $date, $choice );
	}

	/**
	 * Delivery or pickup, from the order's shipping lines.
	 *
	 * @param WC_Order $order The order.
	 */
	private static function choice_from_shipping( WC_Order $order ): string {
		$methods = array();
		foreach ( $order->get_items( 'shipping' ) as $line ) {
			$methods[] = (string) ( $line instanceof \WC_Order_Item_Shipping ? $line->get_method_id() : '' );
		}
		return Rules::choice_for( $methods );
	}

	/**
	 * "Delivery date changed from Friday, 5 March 2027 to Monday, 8 March 2027 by Sam".
	 *
	 * @param string|null $old    The previous date, or null for none.
	 * @param string      $date   The new date.
	 * @param bool        $pickup Whether it is a pickup order.
	 */
	private static function note_text( ?string $old, string $date, bool $pickup ): string {
		$from = null === $old ? __( 'none', 'performant-delivery-date-for-woocommerce' ) : Display::format( $old );
		$name = wp_get_current_user()->display_name;
		return $pickup
			/* translators: 1: old date or "none", 2: new date, 3: the user's display name */
			? sprintf( __( 'Pickup date changed from %1$s to %2$s by %3$s', 'performant-delivery-date-for-woocommerce' ), $from, Display::format( $date ), $name )
			/* translators: 1: old date or "none", 2: new date, 3: the user's display name */
			: sprintf( __( 'Delivery date changed from %1$s to %2$s by %3$s', 'performant-delivery-date-for-woocommerce' ), $from, Display::format( $date ), $name );
	}

	/**
	 * The text the button puts in WooCommerce's customer note box.
	 *
	 * @param string $date   The saved date.
	 * @param bool   $pickup Whether it is a pickup order.
	 */
	private static function customer_text( string $date, bool $pickup ): string {
		return $pickup
			/* translators: %s: the date, such as Friday, 5 March 2027 */
			? sprintf( __( 'Your pickup date is now %s.', 'performant-delivery-date-for-woocommerce' ), Display::format( $date ) )
			/* translators: %s: the date, such as Friday, 5 March 2027 */
			: sprintf( __( 'Your delivery date is now %s.', 'performant-delivery-date-for-woocommerce' ), Display::format( $date ) );
	}

	/**
	 * The script, on the order edit screens only (HPOS and posts storage).
	 *
	 * @param mixed $hook_suffix The admin page's hook suffix.
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( ! self::is_order_edit( (string) $hook_suffix ) ) {
			return;
		}
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/order-editor.js', PERFDD_FILE ), array(), PERFDD_VERSION, true );
	}

	/**
	 * Whether this admin page edits an order.
	 *
	 * @param string $hook_suffix The admin page's hook suffix.
	 */
	private static function is_order_edit( string $hook_suffix ): bool {
		if ( 'woocommerce_page_wc-orders' === $hook_suffix ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which screen this is.
			return isset( $_GET['action'] ) && 'edit' === sanitize_key( wp_unslash( $_GET['action'] ) );
		}
		if ( 'post.php' !== $hook_suffix ) {
			return false;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return null !== $screen && 'shop_order' === $screen->post_type;
	}

	/**
	 * A strict Y-m-d date, or null (the same check as Checkout\Validator).
	 *
	 * @param mixed $value Candidate.
	 */
	private static function valid( $value ): ?string {
		if ( ! is_string( $value ) || '' === $value ) {
			return null;
		}
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
		return ( false !== $parsed && $parsed->format( 'Y-m-d' ) === $value ) ? $value : null;
	}
}
