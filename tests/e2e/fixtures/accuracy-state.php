<?php
/**
 * Test-only: builds, reads and removes the state tests/e2e/accuracy.spec.ts compares the screens with.
 *
 * Run with `wp eval-file <this file> <setup|close|read|cleanup>`. "read" works the truth out from the
 * orders and options themselves, with no call into our plugin's classes.
 *
 * @package Performant\DeliveryDate
 */

// phpcs:disable -- a test fixture, not shipped.

$mode   = $args[0] ?? 'read';
$keys   = array( 'perfdd_settings', 'perfdd_closed_dates', 'perfdd_status' );
$tz     = wp_timezone();
$today  = new DateTimeImmutable( 'today', $tz );
$day    = static function ( int $offset ) use ( $today ): string {
	return $today->modify( ( $offset >= 0 ? '+' : '' ) . $offset . ' days' )->format( 'Y-m-d' );
};
$ids    = static function (): array {
	return array_map( 'intval', (array) get_option( 'perfdd_accuracy_ids', array() ) );
};

if ( 'setup' === $mode ) {
	$backup = array();
	foreach ( $keys as $key ) {
		$backup[ $key ] = get_option( $key, '__absent__' );
	}
	update_option( 'perfdd_accuracy_backup', $backup, false );

	$settings = is_array( $backup['perfdd_settings'] ) ? $backup['perfdd_settings'] : array();
	update_option(
		'perfdd_settings',
		array_merge(
			$settings,
			array(
				'ask'            => 'both',
				'ask_slot'       => 'optional',
				'delivery_slots' => array( array( 'from' => '09:00', 'to' => '12:00' ) ),
				'pickup_slots'   => array( array( 'from' => '13:00', 'to' => '16:00' ) ),
			)
		),
		false
	);
	delete_option( 'perfdd_closed_dates' );

	$make = static function ( string $status, ?string $date, string $choice, string $slot ) {
		$order = wc_create_order();
		$order->set_status( $status );
		if ( null !== $date ) {
			$order->update_meta_data( '_perfdd_date', $date );
			$order->update_meta_data( '_perfdd_choice', $choice );
			if ( '' !== $slot ) {
				$order->update_meta_data( '_perfdd_slot', $slot );
			}
		}
		$order->save();
		return $order->get_id();
	};
	$delivery = $make( 'processing', $day( 10 ), 'delivery', '09:00-12:00' );
	$pickup   = $make( 'processing', $day( 3 ), 'pickup', '13:00-16:00' );
	$nodate   = $make( 'processing', null, 'delivery', '' );
	update_option( 'perfdd_accuracy_ids', array( 'delivery' => $delivery, 'pickup' => $pickup, 'nodate' => $nodate ), false );

	// What the checkout records for an order placed without a date (Recorder::count()).
	update_option( 'perfdd_status', array( 'missing' => array( array( 'order' => $nodate, 'reason' => 'no_date', 'at' => $day( 0 ) ) ) ), false );
	echo wp_json_encode( get_option( 'perfdd_accuracy_ids' ) );
	return;
}

if ( 'close' === $mode ) {
	update_option(
		'perfdd_closed_dates',
		array(
			array( 'from' => $day( 10 ), 'to' => $day( 10 ), 'yearly' => false ),
			array( 'from' => $day( 40 ), 'to' => $day( 41 ), 'yearly' => true ),
		),
		false
	);
	return;
}

if ( 'cleanup' === $mode ) {
	foreach ( (array) get_option( 'perfdd_accuracy_ids', array() ) as $id ) {
		$order = wc_get_order( (int) $id );
		if ( $order ) {
			$order->delete( true );
		}
	}
	$backup = get_option( 'perfdd_accuracy_backup', array() );
	foreach ( $keys as $key ) {
		if ( ! is_array( $backup ) || ! array_key_exists( $key, $backup ) || '__absent__' === $backup[ $key ] ) {
			delete_option( $key );
		} else {
			update_option( $key, $backup[ $key ], false );
		}
	}
	delete_option( 'perfdd_accuracy_ids' );
	delete_option( 'perfdd_accuracy_backup' );
	return;
}

// read: the sources of truth.
$closed_rows = get_option( 'perfdd_closed_dates', array() );
$is_closed   = static function ( string $ymd ) use ( $closed_rows ): bool {
	foreach ( (array) $closed_rows as $row ) {
		if ( $ymd >= $row['from'] && $ymd <= $row['to'] ) {
			return true;
		}
		if ( ! empty( $row['yearly'] ) ) {
			foreach ( array( -1, 0, 1 ) as $shift ) {
				$year = (int) substr( $ymd, 0, 4 ) + $shift;
				$from = $year . substr( $row['from'], 4 );
				$to   = ( (int) substr( $row['to'], 0, 4 ) - (int) substr( $row['from'], 0, 4 ) + $year ) . substr( $row['to'], 4 );
				if ( $ymd >= $from && $ymd <= $to ) {
					return true;
				}
			}
		}
	}
	return false;
};
$closed_next_year = 0;
for ( $i = 0; $i < 365; $i++ ) {
	if ( $is_closed( $day( $i ) ) ) {
		++$closed_next_year;
	}
}

$known   = $ids();
$missing = array();
foreach ( wc_get_orders( array( 'limit' => -1, 'include' => array_values( $known ), 'date_created' => '>=' . $today->modify( '-30 days' )->getTimestamp() ) ) as $order ) {
	if ( '' === (string) $order->get_meta( '_perfdd_date' ) ) {
		$missing[] = array( 'id' => $order->get_id(), 'url' => $order->get_edit_order_url() );
	}
}

$flagged = 0;
foreach ( wc_get_orders( array( 'limit' => -1, 'status' => array( 'processing', 'on-hold' ) ) ) as $order ) {
	$date = (string) $order->get_meta( '_perfdd_date' );
	if ( '' !== $date && ( $date < $day( 0 ) || $is_closed( $date ) ) ) {
		++$flagged;
	}
}

$shown = array();
foreach ( $known as $name => $id ) {
	$order = wc_get_order( $id );
	$date  = (string) $order->get_meta( '_perfdd_date' );
	if ( '' === $date ) {
		continue;
	}
	$text = wp_date( 'l, ' . get_option( 'date_format' ), strtotime( $date . ' 12:00:00 UTC' ), new DateTimeZone( 'UTC' ) );
	$slot = (string) $order->get_meta( '_perfdd_slot' );
	if ( preg_match( '/^(\d\d:\d\d)-(\d\d:\d\d)$/', $slot, $m ) ) {
		$clock = static function ( string $hm ): string {
			return wp_date( get_option( 'time_format' ), strtotime( '1970-01-01 ' . $hm . ':00 UTC' ), new DateTimeZone( 'UTC' ) );
		};
		$text .= ', ' . $clock( $m[1] ) . ' to ' . $clock( $m[2] );
	}
	$shown[ $name ] = array(
		'id'     => $id,
		'url'    => $order->get_edit_order_url(),
		'label'  => 'pickup' === $order->get_meta( '_perfdd_choice' ) ? 'Pickup date:' : 'Delivery date:',
		'text'   => $text,
		'pickup' => 'pickup' === $order->get_meta( '_perfdd_choice' ),
	);
}

echo wp_json_encode(
	array(
		'missing'     => $missing,
		'closed'      => $closed_next_year,
		'flagged'     => $flagged,
		'shown'       => $shown,
		'wordpress'   => get_bloginfo( 'version' ),
		'woocommerce' => WC()->version,
	)
);
