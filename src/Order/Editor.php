<?php
/**
 * Editor: lets a shop manager change the date on the order screen, with a private note and the shopper's original kept (SPEC F7).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Order;

use DateTimeImmutable;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Slots;
use WC_Order;

/**
 * Writes only our own meta and a private note; never the order's status, stock, totals or shipping, and never an email (SPEC §6).
 */
final class Editor {

	public const HANDLE     = 'perfdd-order-editor';
	private const NONCE     = 'perfdd_edit_date';
	private const NONCE_KEY = 'perfdd_edit_nonce';
	private const FIELD     = 'perfdd_date_edit';
	private const SLOT      = 'perfdd_slot_edit';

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
		$slot = self::stored_slot( $order );
		if ( $can_edit ) {
			echo ' <input type="text" id="' . esc_attr( self::SLOT ) . '" name="' . esc_attr( self::SLOT ) . '" value="' . esc_attr( $slot ) . '" placeholder="09:00-12:00" size="12" aria-label="' . esc_attr__( 'Time window', 'performant-delivery-date-for-woocommerce' ) . '">';
		} elseif ( '' !== $slot ) {
			echo ' <span class="perfdd-slot">' . esc_html( Display::format_slot( $slot ) ) . '</span>';
		}
		if ( null !== $date ) {
			echo ' <button type="button" class="button perfdd-copy-note" data-perfdd-note="' . esc_attr( self::customer_text( $date, $pickup, $slot ) ) . '">' . esc_html__( 'Copy to customer note', 'performant-delivery-date-for-woocommerce' ) . '</button>';
		}
		echo '</p>';
		if ( $can_edit ) {
			wp_nonce_field( self::NONCE, self::NONCE_KEY );
		}
	}

	/**
	 * Save a new date and/or window sent from the order screen. A bad value refuses the whole save.
	 *
	 * @param mixed $order_id The order's ID.
	 */
	public static function save( $order_id ): void {
		if ( ! current_user_can( 'edit_shop_orders' ) || ! isset( $_POST[ self::NONCE_KEY ] ) || ( ! isset( $_POST[ self::FIELD ] ) && ! isset( $_POST[ self::SLOT ] ) ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_KEY ] ) ), self::NONCE ) ) {
			return;
		}
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$date   = null;
		$slot   = null;
		$failed = false;
		$posted = isset( $_POST[ self::FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) ) : '';
		if ( '' !== $posted ) {
			$date = self::valid( $posted );
			if ( null === $date ) {
				self::refuse( __( 'Enter the date as YYYY-MM-DD.', 'performant-delivery-date-for-woocommerce' ) );
				$failed = true;
			}
		}
		if ( isset( $_POST[ self::SLOT ] ) ) {
			$text = trim( sanitize_text_field( wp_unslash( $_POST[ self::SLOT ] ) ) );
			$slot = '' === $text ? '' : self::clean_slot( $text );
			if ( null === $slot ) {
				self::refuse( __( 'Enter the time as HH:MM-HH:MM, on the quarter hour.', 'performant-delivery-date-for-woocommerce' ) );
				$failed = true;
			}
		}
		if ( ! $failed ) {
			self::change( $order, $date, $slot );
		}
	}

	/**
	 * Show an error on the order screen.
	 *
	 * @param string $message The message.
	 */
	private static function refuse( string $message ): void {
		if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
			\WC_Admin_Meta_Boxes::add_error( $message );
		}
	}

	/**
	 * One window, HH:MM-HH:MM on the quarter hour (any, not only the configured ones), or null.
	 *
	 * @param string $text What was typed.
	 */
	private static function clean_slot( string $text ): ?string {
		$parsed = Slots::parse( $text, array( 1, 2, 3, 4, 5, 6, 7 ), 'delivery' );
		if ( 1 !== count( $parsed['slots'] ) || array() !== $parsed['slots'][0]['days'] ) {
			return null;
		}
		return Slots::text( $parsed['slots'][0] );
	}

	/**
	 * The saved window, or '' when there is none.
	 *
	 * @param WC_Order $order The order.
	 */
	private static function stored_slot( WC_Order $order ): string {
		$slot = $order->get_meta( '_perfdd_slot' );
		return is_string( $slot ) ? $slot : '';
	}

	/**
	 * Set the new date and/or window, keep the shopper's originals once, save, and add the private notes.
	 *
	 * @param WC_Order    $order The order.
	 * @param string|null $date  The new date, Y-m-d, or null to leave it.
	 * @param string|null $slot  The new window, '' to clear it, or null to leave it.
	 */
	private static function change( WC_Order $order, ?string $date, ?string $slot ): void {
		$old      = self::valid( $order->get_meta( '_perfdd_date' ) );
		$old_slot = self::stored_slot( $order );
		$date     = $date === $old ? null : $date;
		$slot     = $slot === $old_slot ? null : $slot;
		if ( null === $date && null === $slot ) {
			return;
		}
		$choice = (string) $order->get_meta( '_perfdd_choice' );
		if ( 'pickup' !== $choice && 'delivery' !== $choice ) {
			$choice = self::choice_from_shipping( $order );
			$order->update_meta_data( '_perfdd_choice', $choice );
		}
		$pickup = 'pickup' === $choice;
		if ( null !== $date ) {
			if ( null !== $old && '' === (string) $order->get_meta( '_perfdd_original_date' ) ) {
				$order->update_meta_data( '_perfdd_original_date', $old );
			}
			$order->update_meta_data( '_perfdd_date', $date );
		}
		if ( null !== $slot ) {
			if ( '' !== $old_slot && '' === (string) $order->get_meta( '_perfdd_original_slot' ) ) {
				$order->update_meta_data( '_perfdd_original_slot', $old_slot );
			}
			if ( '' === $slot ) {
				$order->delete_meta_data( '_perfdd_slot' ); // @phpstan-ignore method.notFound
			} else {
				$order->update_meta_data( '_perfdd_slot', $slot );
			}
		}
		$order->save();
		if ( null !== ( $date ?? $old ) && ! in_array( $order->get_status(), array( 'cancelled', 'failed', 'refunded' ), true ) ) {
			$now_slot = self::stored_slot( $order );
			Counts::move( $choice, $old, '' !== $old_slot ? $old_slot : null, $date ?? $old, '' !== $now_slot ? $now_slot : null );
		}
		if ( null !== $date ) {
			$order->add_order_note( self::note_text( $old, $date, $pickup ) );
		}
		if ( null !== $slot ) {
			$order->add_order_note( self::slot_note_text( $old_slot, $slot, $pickup ) );
		}
		if ( null !== $date ) {
			/** This action is documented in src/Order/Recorder.php */
			do_action( 'perfdd_date_saved', $order, $date, $choice );
		}
	}

	/**
	 * "Delivery time changed from 09:00 to 12:00 to 13:00 to 16:00 by Sam".
	 *
	 * @param string $old    The previous window, or ''.
	 * @param string $slot   The new window, or '' for none.
	 * @param bool   $pickup Whether it is a pickup order.
	 */
	private static function slot_note_text( string $old, string $slot, bool $pickup ): string {
		$none = __( 'none', 'performant-delivery-date-for-woocommerce' );
		$from = '' === $old ? $none : ( '' !== Display::format_slot( $old ) ? Display::format_slot( $old ) : $old );
		$to   = '' === $slot ? $none : Display::format_slot( $slot );
		$name = wp_get_current_user()->display_name;
		return $pickup
			/* translators: 1: old window or "none", 2: new window or "none", 3: the user's display name */
			? sprintf( __( 'Pickup time changed from %1$s to %2$s by %3$s', 'performant-delivery-date-for-woocommerce' ), $from, $to, $name )
			/* translators: 1: old window or "none", 2: new window or "none", 3: the user's display name */
			: sprintf( __( 'Delivery time changed from %1$s to %2$s by %3$s', 'performant-delivery-date-for-woocommerce' ), $from, $to, $name );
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
	 * @param string $slot   The saved window, or ''.
	 */
	private static function customer_text( string $date, bool $pickup, string $slot = '' ): string {
		$date_text = Display::format( $date );
		$window    = Display::format_slot( $slot );
		if ( '' !== $window ) {
			$date_text .= ', ' . $window;
		}
		return $pickup
			/* translators: %s: the date, such as Friday, 5 March 2027 */
			? sprintf( __( 'Your pickup date is now %s.', 'performant-delivery-date-for-woocommerce' ), $date_text )
			/* translators: %s: the date, such as Friday, 5 March 2027 */
			: sprintf( __( 'Your delivery date is now %s.', 'performant-delivery-date-for-woocommerce' ), $date_text );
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
