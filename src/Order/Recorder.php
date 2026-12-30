<?php
/**
 * Recorder: saves the chosen date on the order and notes the orders that had none (SPEC F5, F6).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Order;

use Performant\DeliveryDate\Checkout\Validator;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Settings;
use WC_Order;

/**
 * Writes through the order object only (HPOS and posts storage both work), and never changes the order's status, stock, price or shipping.
 */
final class Recorder {

	private const KEEP_DAYS     = 30;
	private const KEEP_ENTRIES  = 100;
	private const FREE_STATUSES = array( 'cancelled', 'failed', 'refunded', 'trash' );

	/**
	 * Hook into both checkouts. Each hook's arguments are WooCommerce's: includes/class-wc-checkout.php (classic: `woocommerce_checkout_create_order( $order, $data )`, `woocommerce_checkout_order_created( $order )`) and src/StoreApi/Utilities/CheckoutTrait.php, src/StoreApi/Routes/V1/Checkout.php (block: `woocommerce_store_api_checkout_update_order_from_request( $order, $request )`, `woocommerce_store_api_checkout_order_processed( $order )`).
	 */
	public static function register(): void {
		add_action( 'woocommerce_checkout_create_order', array( self::class, 'write_classic' ), 10, 1 );
		add_action( 'woocommerce_checkout_order_created', array( self::class, 'note' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'write_block' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'note' ), 10, 1 );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'status_changed' ), 10, 4 );
		add_action( 'woocommerce_before_trash_order', array( self::class, 'trashing' ), 10, 2 );
		add_action( 'woocommerce_before_delete_order', array( self::class, 'deleting' ), 10, 2 );
	}

	/**
	 * Classic: set the meta; WooCommerce saves the order right after.
	 *
	 * @param mixed $order The order being created.
	 */
	public static function write_classic( $order ): void {
		self::write( $order, false );
		if ( $order instanceof WC_Order ) {
			// Only the classic checkout asks for the date in the notes; the block checkout gets the note and warning only (§15 question 3).
			$verdict = self::verdict();
			if ( 'not_loaded' === ( $verdict['status'] ?? '' ) ) {
				self::mark_customer_note( $order, (string) $verdict['choice'] );
			}
		}
	}

	/**
	 * Block: set the meta, then save, as WooCommerce does not save here on its own.
	 *
	 * @param mixed $order The order being created.
	 */
	public static function write_block( $order ): void {
		self::write( $order, true );
	}

	/**
	 * Add the private note and the counter entry for an order placed without a date.
	 *
	 * @param mixed $order The created order.
	 */
	public static function note( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$verdict = self::verdict();
		if ( 'unchecked' === ( $verdict['limit'] ?? '' ) ) {
			$order->add_order_note( __( 'The order limit was not checked because the store was busy.', 'performant-delivery-date-for-woocommerce' ) );
			self::count( $order, 'lock_busy' );
		}
		if ( 'ok' === ( $verdict['status'] ?? '' ) && 'not_loaded' === $verdict['slot_status'] ) {
			// The date is kept; only the time window is missing, so it gets its own note and counter reason (SPEC F10 Status).
			$order->add_order_note( __( 'The time field did not load.', 'performant-delivery-date-for-woocommerce' ) );
			self::count( $order, 'slot_not_loaded' );
			return;
		}
		$status = $verdict['status'] ?? '';
		if ( 'no_date' !== $status && 'not_loaded' !== $status ) {
			return;
		}
		$word = 'pickup' === ( $verdict['choice'] ?? '' ) ? 'pickup' : 'delivery';
		if ( 'no_date' === $status ) {
			/* translators: %s: delivery or pickup */
			$text = sprintf( __( 'No %s date was available at checkout.', 'performant-delivery-date-for-woocommerce' ), $word );
		} else {
			/* translators: %s: delivery or pickup */
			$text = sprintf( __( 'The %s date field did not load.', 'performant-delivery-date-for-woocommerce' ), $word );
		}
		$order->add_order_note( $text );
		self::count( $order, $status );
	}

	/**
	 * Set the three meta keys when the verdict has a date.
	 *
	 * @param mixed $order Whether it is a WC_Order is checked here.
	 * @param bool  $save  Whether to save the order afterwards.
	 */
	private static function write( $order, bool $save ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$verdict = self::verdict();
		if ( 'ok' !== ( $verdict['status'] ?? '' ) || empty( $verdict['date'] ) ) {
			return;
		}
		$old_date = (string) $order->get_meta( '_perfdd_date' );
		$old_slot = (string) $order->get_meta( '_perfdd_slot' );
		$order->update_meta_data( '_perfdd_date', $verdict['date'] );
		$order->update_meta_data( '_perfdd_choice', $verdict['choice'] );
		$order->update_meta_data( '_perfdd_lead_days', (string) $verdict['lead'] );
		$slot = self::saved_slot( $verdict );
		if ( null !== $slot ) {
			$order->update_meta_data( '_perfdd_slot', $slot );
		}
		if ( $save ) {
			$order->save();
		}
		// The old place is what this order held before this write, so a draft saved twice takes one place (SPEC F11).
		Counts::move(
			(string) $verdict['choice'],
			'' !== $old_date ? $old_date : null,
			'' !== $old_slot ? $old_slot : null,
			(string) $verdict['date'],
			$slot
		);
		Counts::unlock(); // The place is taken; the lock the Validator kept is no longer needed.
		/**
		 * Fires after the date is set on the order.
		 *
		 * @param WC_Order $order  The order.
		 * @param string   $date   Y-m-d.
		 * @param string   $choice delivery or pickup.
		 */
		do_action( 'perfdd_date_saved', $order, $verdict['date'], $verdict['choice'] );
		if ( null !== $slot ) {
			/**
			 * Fires after the date and the chosen time window are set on the order.
			 *
			 * @param WC_Order $order The order.
			 * @param string   $slot  The window, HH:MM-HH:MM.
			 */
			do_action( 'perfdd_slot_saved', $order, $slot );
		}
	}

	/**
	 * A status change frees the place of an order that is cancelled, failed or refunded, and takes it again when it leaves those.
	 *
	 * @param mixed $order_id The order's ID.
	 * @param mixed $from     The old status, without wc-.
	 * @param mixed $to       The new status, without wc-.
	 * @param mixed $order    The order.
	 */
	public static function status_changed( $order_id, $from, $to, $order = null ): void {
		if ( ! $order instanceof WC_Order || 'trash' === (string) $to ) {
			return; // Trashing is handled by trashing(), before the status changes.
		}
		self::hold( $order, ! in_array( (string) $to, self::FREE_STATUSES, true ), ! in_array( (string) $from, self::FREE_STATUSES, true ) );
	}

	/**
	 * A trashed order is not going to be delivered: free its place. Restoring it is a status change out of the trash, which takes it again.
	 *
	 * @param mixed $order_id The order's ID.
	 * @param mixed $order    The order, still in its old status.
	 */
	public static function trashing( $order_id, $order = null ): void {
		if ( $order instanceof WC_Order ) {
			self::hold( $order, false, ! in_array( $order->get_status(), self::FREE_STATUSES, true ) );
		}
	}

	/**
	 * A permanent delete of an order that still counted frees its place. Trashing and restoring are status changes (to and from trash), so status_changed() handles them.
	 *
	 * @param mixed $order_id The order's ID.
	 * @param mixed $order    The order.
	 */
	public static function deleting( $order_id, $order = null ): void {
		if ( $order instanceof WC_Order ) {
			self::hold( $order, false, ! in_array( $order->get_status(), self::FREE_STATUSES, true ) );
		}
	}

	/**
	 * Take the order's place when it starts to hold one, free it when it stops.
	 *
	 * @param WC_Order $order Order.
	 * @param bool     $now   Whether it holds a place after the change.
	 * @param bool     $was   Whether it held one before.
	 */
	private static function hold( WC_Order $order, bool $now, bool $was ): void {
		if ( $now !== $was ) {
			Counts::place( $order, $now );
		}
	}

	/**
	 * The chosen time window, when the check passed and the shopper chose one; nothing is written otherwise.
	 *
	 * @param array<string,mixed> $verdict The verdict.
	 * @return string|null
	 */
	private static function saved_slot( array $verdict ): ?string {
		if ( 'ok' !== ( $verdict['slot_status'] ?? '' ) || empty( $verdict['slot'] ) ) {
			return null;
		}
		return (string) $verdict['slot'];
	}

	/**
	 * With "Fall back to the order notes" on, start the shopper's note with "Delivery date wanted:" so the owner sees the
	 * typed date is a request (SPEC F5 step 4). An empty note is left alone. The shopper's text is kept as written.
	 *
	 * @param WC_Order $order  The order being created.
	 * @param string   $choice delivery or pickup.
	 */
	private static function mark_customer_note( WC_Order $order, string $choice ): void {
		$note = $order->get_customer_note();
		if ( '' === trim( $note ) || ! Settings::get( 'notes_fallback' ) ) {
			return;
		}
		$line = 'pickup' === $choice
			? __( 'Pickup date wanted:', 'performant-delivery-date-for-woocommerce' )
			: __( 'Delivery date wanted:', 'performant-delivery-date-for-woocommerce' );
		$order->set_customer_note( $line . "\n" . $note );
	}

	/**
	 * The request's verdict; when the field's check never ran, ask Validator as if the field was missing.
	 *
	 * @return array{status:string,date:?string,choice:string,lead:int,message:?string,slot:?string,slot_status:string,limit?:string}|array{}
	 */
	private static function verdict(): array {
		$last = Validator::last();
		if ( null !== $last ) {
			return $last;
		}
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return array();
		}
		$methods = WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods' ) : array();
		return Validator::for_request( null, false, WC()->cart, $methods );
	}

	/**
	 * Add the order to perfdd_status['missing'], dropping old entries and capping the list.
	 *
	 * @param WC_Order $order  The order.
	 * @param string   $reason no_date, not_loaded, slot_not_loaded or lock_busy.
	 */
	private static function count( WC_Order $order, string $reason ): void {
		$today  = Rules::now();
		$oldest = $today->modify( '-' . self::KEEP_DAYS . ' days' )->format( 'Y-m-d' );
		$state  = get_option( 'perfdd_status', array() );
		$state  = is_array( $state ) ? $state : array();
		$list   = is_array( $state['missing'] ?? null ) ? $state['missing'] : array();

		array_unshift(
			$list,
			array(
				'order'  => $order->get_id(),
				'reason' => $reason,
				'at'     => $today->format( 'Y-m-d' ),
			)
		);
		$list = array_filter(
			$list,
			static function ( $entry ) use ( $oldest ) {
				return is_array( $entry ) && isset( $entry['at'] ) && (string) $entry['at'] >= $oldest;
			}
		);

		$state['missing'] = array_slice( array_values( $list ), 0, self::KEEP_ENTRIES );
		update_option( 'perfdd_status', $state, false );
	}
}
