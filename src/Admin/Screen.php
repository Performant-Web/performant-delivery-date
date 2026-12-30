<?php
/**
 * The WooCommerce → Delivery Date screen: the settings form, closed dates and the save handler (SPEC F1, F8).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Admin;

use DateTimeImmutable;
use DateTimeZone;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\DeliveryDate\Calendar;
use Performant\DeliveryDate\ClosedDates;
use Performant\DeliveryDate\Diagnostics;
use Performant\DeliveryDate\Flagger;
use Performant\DeliveryDate\Plugin;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Settings;
use Performant\DeliveryDate\Slots;
use Performant\DeliveryDate\Status;

/**
 * One page, one form. It works without JavaScript; the only script is the copy button's (Diagnostics).
 */
final class Screen {

	public const SLUG   = 'perfdd';
	public const ACTION = 'perfdd_save_settings';

	private const EXTRA_ROWS = 5;
	private const DAY_ABBR   = array(
		1 => 'mon',
		2 => 'tue',
		3 => 'wed',
		4 => 'thu',
		5 => 'fri',
		6 => 'sat',
		7 => 'sun',
	);

	/**
	 * The page's hook suffix, once the menu is added; the diagnostics script loads only there.
	 *
	 * @var string
	 */
	public static string $hook = '';

	/**
	 * Messages for the current render: settings errors, closed-date errors and posted rows.
	 *
	 * @var array{settings:array<string,string>,closed:array<int|string,string>,rows:?array<int|string,mixed>,posted:array<string,string>}
	 */
	private static array $messages = array(
		'settings' => array(),
		'closed'   => array(),
		'rows'     => null,
		'posted'   => array(),
	);

	/**
	 * Hook the menu and the save handler.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ), 60 );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_save' ) );
	}

	/**
	 * The one submenu.
	 */
	public static function add_menu(): void {
		self::$hook = (string) add_submenu_page(
			'woocommerce',
			__( 'Delivery Date', 'performant-delivery-date-for-woocommerce' ),
			__( 'Delivery Date', 'performant-delivery-date-for-woocommerce' ),
			Plugin::capability(),
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	/**
	 * Save the form, remember any errors for 60 seconds, and go back to the page.
	 */
	public static function handle_save(): void {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'performant-delivery-date-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked above; Settings validates each value.
		$settings = isset( $_POST['perfdd'] ) && is_array( $_POST['perfdd'] ) ? wp_unslash( $_POST['perfdd'] ) : array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked above; ClosedDates validates each row.
		$posted = isset( $_POST['perfdd_closed'] ) && is_array( $_POST['perfdd_closed'] ) ? wp_unslash( $_POST['perfdd_closed'] ) : array();

		// Appended, not keyed by the posted index: the error keys must match the positions render_closed() prints.
		$rows = array();
		foreach ( $posted as $row ) {
			if ( is_array( $row ) && empty( $row['remove'] ) ) {
				$rows[] = $row;
			}
		}

		$settings_errors = Settings::save( $settings );
		$closed_errors   = ClosedDates::save( $rows );

		$url = admin_url( 'admin.php?page=' . self::SLUG );
		if ( $settings_errors || $closed_errors ) {
			set_transient(
				self::transient_key(),
				array(
					'settings' => $settings_errors,
					'closed'   => $closed_errors,
					'rows'     => $closed_errors ? $rows : null,
					'posted'   => self::refused_slot_text( $settings, $settings_errors ),
				),
				MINUTE_IN_SECONDS
			);
		} else {
			$url = add_query_arg( 'saved', '1', $url );
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * What the owner typed in a slot box that was refused, so the box can show it again.
	 *
	 * @param array<string,mixed>  $posted Unslashed form post.
	 * @param array<string,string> $errors Settings errors by key.
	 * @return array<string,string>
	 */
	private static function refused_slot_text( array $posted, array $errors ): array {
		$text = array();
		foreach ( array( 'delivery_slots', 'pickup_slots' ) as $key ) {
			if ( isset( $errors[ $key ] ) && is_string( $posted[ $key ] ?? null ) ) {
				$text[ $key ] = $posted[ $key ];
			}
		}
		return $text;
	}

	/**
	 * Print the page.
	 */
	public static function render(): void {
		if ( ! current_user_can( Plugin::capability() ) ) {
			return;
		}
		$stored = get_transient( self::transient_key() );
		if ( is_array( $stored ) ) {
			delete_transient( self::transient_key() );
			self::$messages = array_merge( self::$messages, $stored );
		}
		$values = Settings::all();
		if ( ! Settings::has_saved() ) {
			// Shown as the sensible choice; stored stays off until the owner saves (SPEC §14).
			$values['ask'] = 'both';
		}
		$errors = self::$messages['settings'];
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Delivery Date', 'performant-delivery-date-for-woocommerce' ); ?></h1>
			<?php self::render_status(); ?>
			<?php self::render_notice( $errors, self::$messages['closed'] ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<?php wp_nonce_field( self::ACTION ); ?>
				<?php self::render_asking( $values ); ?>
				<?php self::render_slots( $values ); ?>
				<?php self::render_days( $values ); ?>
				<?php self::render_timing( $values ); ?>
				<?php self::render_closed(); ?>
				<h2><?php esc_html_e( 'Data', 'performant-delivery-date-for-woocommerce' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php self::row_checkbox( 'keep_data', __( 'Keep data when the plugin is deleted', 'performant-delivery-date-for-woocommerce' ), $values, __( 'Keeps the settings, closed dates and every order\'s date if the plugin is deleted.', 'performant-delivery-date-for-woocommerce' ) ); ?>
				</table>
				<?php submit_button( __( 'Save changes', 'performant-delivery-date-for-woocommerce' ) ); ?>
			</form>
			<?php self::render_missing(); ?>
			<?php self::render_slot_missing(); ?>
			<?php self::render_unchecked(); ?>
			<?php self::render_flagged(); ?>
			<?php self::render_check(); ?>
			<?php Diagnostics::render_section(); ?>
		</div>
		<?php
	}

	/**
	 * The status header (SPEC F8): one native inline notice per line.
	 */
	private static function render_status(): void {
		$classes = array(
			'green' => ' notice-success',
			'amber' => ' notice-warning',
			'red'   => ' notice-error',
			'grey'  => '',
		);
		foreach ( Status::lines() as $line ) {
			echo '<div class="notice inline' . esc_attr( $classes[ $line['colour'] ] ?? '' ) . '" data-perfdd-notice><p>' . esc_html( $line['text'] ) . '</p>';
			foreach ( array( 'cause', 'fix' ) as $part ) {
				if ( isset( $line[ $part ] ) ) {
					echo '<p>' . esc_html( $line[ $part ] ) . '</p>';
				}
			}
			if ( isset( $line['link'] ) ) {
				echo '<p><a href="' . esc_url( $line['link'] ) . '">' . esc_html( $line['link_text'] ?? $line['link'] ) . '</a></p>';
			}
			echo '</div>';
		}
	}

	/**
	 * Orders placed without a date in the last 30 days (SPEC F5 steps 3 and 4): at most 20, newest first.
	 */
	private static function render_missing(): void {
		$found = Status::missing();
		echo '<h2 id="perfdd-missing">' . esc_html__( 'Orders placed without a date', 'performant-delivery-date-for-woocommerce' ) . '</h2>';
		if ( array() === $found['entries'] ) {
			echo '<p>' . esc_html__( 'No orders were placed without a date in the last 30 days.', 'performant-delivery-date-for-woocommerce' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Order', 'performant-delivery-date-for-woocommerce' ) . '</th><th>'
			. esc_html__( 'Placed', 'performant-delivery-date-for-woocommerce' ) . '</th><th>' . esc_html__( 'Reason', 'performant-delivery-date-for-woocommerce' ) . '</th></tr></thead><tbody>';
		foreach ( $found['entries'] as $entry ) {
			$reason = 'not_loaded' === $entry['reason']
				? __( 'The field did not load', 'performant-delivery-date-for-woocommerce' )
				: __( 'No date was available', 'performant-delivery-date-for-woocommerce' );
			echo '<tr><td><a href="' . esc_url( self::edit_url( $entry['order'] ) ) . '">#' . esc_html( (string) $entry['order'] ) . '</a></td><td>'
				. esc_html( self::show_date( $entry['at'] ) ) . '</td><td>' . esc_html( $reason ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Orders placed without a time because the time field did not load; nothing at all when there are none.
	 */
	private static function render_slot_missing(): void {
		$found = Status::slot_missing();
		if ( array() === $found['entries'] ) {
			return;
		}
		echo '<h2 id="perfdd-slot-missing">' . esc_html__( 'Orders placed without a time', 'performant-delivery-date-for-woocommerce' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Order', 'performant-delivery-date-for-woocommerce' ) . '</th><th>'
			. esc_html__( 'Placed', 'performant-delivery-date-for-woocommerce' ) . '</th><th>' . esc_html__( 'Reason', 'performant-delivery-date-for-woocommerce' ) . '</th></tr></thead><tbody>';
		foreach ( $found['entries'] as $entry ) {
			echo '<tr><td><a href="' . esc_url( self::edit_url( $entry['order'] ) ) . '">#' . esc_html( (string) $entry['order'] ) . '</a></td><td>'
				. esc_html( self::show_date( $entry['at'] ) ) . '</td><td>' . esc_html__( 'The time field did not load', 'performant-delivery-date-for-woocommerce' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Orders placed without the order limit check because the store was busy; nothing at all when there are none.
	 */
	private static function render_unchecked(): void {
		$found = Status::unchecked();
		if ( array() === $found['entries'] ) {
			return;
		}
		echo '<h2 id="perfdd-unchecked">' . esc_html__( 'Orders placed without the order limit check', 'performant-delivery-date-for-woocommerce' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Order', 'performant-delivery-date-for-woocommerce' ) . '</th><th>'
			. esc_html__( 'Placed', 'performant-delivery-date-for-woocommerce' ) . '</th><th>' . esc_html__( 'Reason', 'performant-delivery-date-for-woocommerce' ) . '</th></tr></thead><tbody>';
		foreach ( $found['entries'] as $entry ) {
			echo '<tr><td><a href="' . esc_url( self::edit_url( $entry['order'] ) ) . '">#' . esc_html( (string) $entry['order'] ) . '</a></td><td>'
				. esc_html( self::show_date( $entry['at'] ) ) . '</td><td>' . esc_html__( 'The store was busy', 'performant-delivery-date-for-woocommerce' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * An order's edit screen without loading the order (it may be gone).
	 *
	 * @param int $id Order ID.
	 */
	private static function edit_url( int $id ): string {
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			return admin_url( 'admin.php?page=wc-orders&action=edit&id=' . $id );
		}
		return admin_url( 'post.php?post=' . $id . '&action=edit' );
	}

	/**
	 * The orders whose date is no longer open (SPEC F7): at most 20, each linking to its edit screen.
	 */
	private static function render_flagged(): void {
		$found = Flagger::find();
		echo '<h2 id="perfdd-flagged">' . esc_html__( 'Orders with a date no longer open', 'performant-delivery-date-for-woocommerce' ) . '</h2>';
		if ( array() === $found['orders'] ) {
			echo '<p>' . esc_html__( 'No orders have a date that is no longer open.', 'performant-delivery-date-for-woocommerce' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Order', 'performant-delivery-date-for-woocommerce' ) . '</th><th>'
			. esc_html__( 'Date', 'performant-delivery-date-for-woocommerce' ) . '</th><th>' . esc_html__( 'Status', 'performant-delivery-date-for-woocommerce' ) . '</th></tr></thead><tbody>';
		foreach ( $found['orders'] as $order ) {
			echo '<tr><td><a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a></td><td>'
				. esc_html( self::show_date( (string) $order->get_meta( '_perfdd_date' ) ) ) . '</td><td>' . esc_html( wc_get_order_status_name( $order->get_status() ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $found['count'] > Flagger::LIMIT ) {
			/* translators: 1: orders shown, 2: all flagged orders. */
			echo '<p>' . esc_html( sprintf( __( 'Showing %1$d of %2$d.', 'performant-delivery-date-for-woocommerce' ), Flagger::LIMIT, $found['count'] ) ) . '</p>';
		}
	}

	/**
	 * The "Check a date" section: a GET form that only reads and records nothing (SPEC F8).
	 */
	public static function render_check(): void {
		if ( ! current_user_can( Plugin::capability() ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reads only, stores nothing; the page checks the capability.
		$asked  = isset( $_GET['perfdd_check'] );
		$choice = isset( $_GET['choice'] ) && 'pickup' === sanitize_key( wp_unslash( (string) $_GET['choice'] ) ) ? 'pickup' : 'delivery';
		$lead   = isset( $_GET['lead'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_GET['lead'] ) ) ) : (string) Settings::get( 'delivery_lead' );
		$at     = isset( $_GET['at'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['at'] ) ) : '';
		// phpcs:enable
		if ( '' === $at ) {
			$at = ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m-d\TH:i' );
		}
		echo '<h2>' . esc_html__( 'Check a date', 'performant-delivery-date-for-woocommerce' ) . '</h2>';
		echo '<form method="get" action="admin.php" id="perfdd-check"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" /><input type="hidden" name="perfdd_check" value="1" /><table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="perfdd-check-choice">' . esc_html__( 'Choice', 'performant-delivery-date-for-woocommerce' ) . '</label></th><td><select id="perfdd-check-choice" name="choice"><option value="delivery"' . selected( $choice, 'delivery', false ) . '>' . esc_html__( 'Delivery', 'performant-delivery-date-for-woocommerce' ) . '</option><option value="pickup"' . selected( $choice, 'pickup', false ) . '>' . esc_html__( 'Pickup', 'performant-delivery-date-for-woocommerce' ) . '</option></select></td></tr>';
		echo '<tr><th scope="row"><label for="perfdd-check-lead">' . esc_html__( 'Lead time (business days)', 'performant-delivery-date-for-woocommerce' ) . '</label></th><td><input type="number" id="perfdd-check-lead" name="lead" min="0" max="60" value="' . esc_attr( $lead ) . '" class="small-text" /></td></tr>';
		/* translators: %s: time zone name, for example Europe/Berlin. */
		$moment_label = sprintf( __( 'Moment (store time, %s)', 'performant-delivery-date-for-woocommerce' ), wp_timezone_string() );
		echo '<tr><th scope="row"><label for="perfdd-check-at">' . esc_html( $moment_label ) . '</label></th><td><input type="datetime-local" id="perfdd-check-at" name="at" value="' . esc_attr( $at ) . '" /></td></tr></table>';
		submit_button( __( 'Check', 'performant-delivery-date-for-woocommerce' ), 'secondary', '', false );
		echo '</form>';
		if ( $asked ) {
			self::render_check_result( $choice, $lead, $at );
		}
	}

	/**
	 * Check the input and print the result or the message.
	 *
	 * @param string $choice 'delivery' or 'pickup'.
	 * @param string $lead   The lead as typed.
	 * @param string $at     The moment as typed.
	 */
	private static function render_check_result( string $choice, string $lead, string $at ): void {
		echo '<div id="perfdd-check-result">';
		$moment = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $at, wp_timezone() );
		if ( false === $moment ) {
			$moment = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s', $at, wp_timezone() );
		}
		if ( ! preg_match( '/^(0|[1-9]\d?)$/', $lead ) || (int) $lead > 60 ) {
			echo '<p>' . esc_html__( 'Enter a lead time from 0 to 60 business days.', 'performant-delivery-date-for-woocommerce' ) . '</p>';
		} elseif ( false === $moment ) {
			echo '<p>' . esc_html__( 'Enter a date and time.', 'performant-delivery-date-for-woocommerce' ) . '</p>';
		} else {
			$rules     = Rules::calendar_rules( $choice, (int) $lead );
			$explained = Rules::explain( $choice, (int) $lead, $moment );
			self::print_explained( $explained, (string) $rules['cutoff'] );
			self::print_windows( $explained, $choice, $moment );
		}
		echo '</div>';
	}

	/**
	 * The time windows on the earliest date, when windows are asked for (SPEC F9).
	 *
	 * @param array<string,mixed> $r      The explain() result.
	 * @param string              $choice 'delivery' or 'pickup'.
	 * @param DateTimeImmutable   $moment The moment checked, in store time.
	 */
	private static function print_windows( array $r, string $choice, DateTimeImmutable $moment ): void {
		if ( 'ok' !== $r['status'] ) {
			return;
		}
		$answer = Slots::answer( (string) Settings::get( 'ask_slot' ), (array) Settings::get( $choice . '_slots' ), (string) $r['earliest'], $moment->format( 'Y-m-d' ), $moment->format( 'H:i' ) );
		if ( null === $answer ) {
			return;
		}
		$date = self::show_date( (string) $r['earliest'] );
		if ( ! $answer['has_windows'] ) {
			/* translators: %s: a date. */
			echo '<p>' . esc_html( sprintf( __( 'Time windows on %s: none set.', 'performant-delivery-date-for-woocommerce' ), $date ) ) . '</p>';
			return;
		}
		$full = Rules::full_windows( $choice, (string) $r['earliest'], $answer['offered'] );
		$open = array_values( array_diff( $answer['offered'], array_column( $full, 'window' ) ) );
		if ( $open ) {
			/* translators: 1: a date, 2: time windows as HH:MM-HH:MM, comma-separated. */
			echo '<p>' . esc_html( sprintf( __( 'Time windows on %1$s: %2$s', 'performant-delivery-date-for-woocommerce' ), $date, implode( ', ', $open ) ) ) . '</p>';
		} else {
			/* translators: %s: a date. */
			echo '<p>' . esc_html( sprintf( __( 'Time windows on %s: none on this day.', 'performant-delivery-date-for-woocommerce' ), $date ) ) . '</p>';
		}
		foreach ( $answer['started'] as $window ) {
			/* translators: %s: a time window, HH:MM-HH:MM. */
			echo '<p>' . esc_html( sprintf( __( '%s has started', 'performant-delivery-date-for-woocommerce' ), $window ) ) . '</p>';
		}
		foreach ( $full as $window ) {
			/* translators: 1: a time window, HH:MM-HH:MM, 2: orders taken, 3: the limit. */
			echo '<p>' . esc_html( sprintf( __( '%1$s is full (%2$d of %3$d orders)', 'performant-delivery-date-for-woocommerce' ), $window['window'], $window['taken'], $window['limit'] ) ) . '</p>';
		}
	}

	/**
	 * Print what explain() found.
	 *
	 * @param array<string,mixed> $r      The explain() result.
	 * @param string              $cutoff The cut-off, HH:MM, or ''.
	 */
	private static function print_explained( array $r, string $cutoff ): void {
		$domain = 'performant-delivery-date-for-woocommerce';
		if ( $r['cutoff_passed'] ) {
			/* translators: 1: the cut-off time, 2: the date counting starts on. */
			echo '<p>' . esc_html( sprintf( __( 'The cut-off (%1$s) had passed, so counting starts on %2$s.', 'performant-delivery-date-for-woocommerce' ), $cutoff, self::show_date( $r['day_zero'] ) ) ) . '</p>';
		}
		if ( 'ok' === $r['status'] ) {
			/* translators: %s: a date. */
			echo '<p><strong>' . esc_html( sprintf( __( 'Earliest date: %s', 'performant-delivery-date-for-woocommerce' ), self::show_date( $r['earliest'] ) ) ) . '</strong></p>';
			echo '<p>' . esc_html__( 'Next offered dates:', 'performant-delivery-date-for-woocommerce' ) . '</p>' . self::date_list( $r['first'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in date_list().
		}
		if ( $r['skipped'] ) {
			$items = array();
			foreach ( $r['skipped'] as $skip ) {
				/* translators: %s: a date. */
				$format  = 'weekday' === $skip['reason'] ? __( '%s (closed weekday)', 'performant-delivery-date-for-woocommerce' ) : __( '%s (closed date)', 'performant-delivery-date-for-woocommerce' );
				$items[] = sprintf( $format, self::show_date( $skip['date'] ) );
			}
			echo '<p>' . esc_html__( 'Not counted:', 'performant-delivery-date-for-woocommerce' ) . '</p>' . self::date_list( $items, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in date_list().
		}
		foreach ( $r['full'] as $full ) {
			echo '<p>' . esc_html( self::full_line( $full ) ) . '</p>';
		}
		if ( 'no_date' === $r['status'] ) {
			/* translators: 1: day zero, 2: the latest date. */
			echo '<p>' . esc_html( sprintf( __( 'No date can be offered between %1$s and %2$s. The field would not be required, and orders would go through without a date.', 'performant-delivery-date-for-woocommerce' ), self::show_date( $r['day_zero'] ), self::show_date( $r['latest'] ) ) );
			if ( null !== $r['earliest'] ) {
				/* translators: %s: a date. */
				echo ' ' . esc_html( sprintf( __( 'The next open day is %s.', 'performant-delivery-date-for-woocommerce' ), self::show_date( $r['earliest'] ) ) );
			}
			echo '</p>';
		}
	}

	/**
	 * A full date: "Full: <date> (n of m orders)", or "(all windows full)" when only its windows are full.
	 *
	 * @param array{date:string,taken:int,limit:?int} $full The full date, from Rules::explain().
	 */
	private static function full_line( array $full ): string {
		$date = self::show_date( $full['date'] );
		if ( null === $full['limit'] ) {
			/* translators: %s: a date. */
			return sprintf( __( 'Full: %s (all windows full)', 'performant-delivery-date-for-woocommerce' ), $date );
		}
		/* translators: 1: a date, 2: orders taken, 3: the limit. */
		return sprintf( __( 'Full: %1$s (%2$d of %3$d orders)', 'performant-delivery-date-for-woocommerce' ), $date, $full['taken'], $full['limit'] );
	}

	/**
	 * A list of dates (formatted when $format) as escaped HTML.
	 *
	 * @param string[] $items  Y-m-d dates, or ready text.
	 * @param bool     $format Whether the items are Y-m-d dates to format.
	 */
	private static function date_list( array $items, bool $format = true ): string {
		$html = '<ul class="ul-disc">';
		foreach ( $items as $item ) {
			$html .= '<li>' . esc_html( $format ? self::show_date( $item ) : $item ) . '</li>';
		}
		return $html . '</ul>';
	}

	/**
	 * A date as "Thursday, March 4, 2027", never shifted by a time zone.
	 *
	 * @param string $ymd Date as Y-m-d.
	 */
	private static function show_date( string $ymd ): string {
		$utc = new DateTimeZone( 'UTC' );
		$ts  = (int) ( new DateTimeImmutable( $ymd . ' 12:00:00', $utc ) )->format( 'U' );
		return wp_date( 'l', $ts, $utc ) . ', ' . wp_date( Settings::date_format(), $ts, $utc );
	}

	/**
	 * The success or error notice, on our screen only.
	 *
	 * @param array<string,string>     $errors Settings errors.
	 * @param array<int|string,string> $closed Closed-date errors.
	 */
	private static function render_notice( array $errors, array $closed ): void {
		if ( $errors || $closed ) {
			echo '<div class="notice notice-error" data-perfdd-notice><p>' . esc_html__( 'Some settings were not saved. See the messages below.', 'performant-delivery-date-for-woocommerce' ) . '</p></div>';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		} elseif ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success" data-perfdd-notice><p>' . esc_html__( 'Settings saved.', 'performant-delivery-date-for-woocommerce' ) . '</p></div>';
		}
	}

	/**
	 * The Asking section.
	 *
	 * @param array<string,mixed> $v Values.
	 */
	private static function render_asking( array $v ): void {
		$choices = array(
			'off'      => __( 'No, not yet', 'performant-delivery-date-for-woocommerce' ),
			'delivery' => __( 'For delivery orders', 'performant-delivery-date-for-woocommerce' ),
			'pickup'   => __( 'For pickup orders', 'performant-delivery-date-for-woocommerce' ),
			'both'     => __( 'For delivery and pickup orders', 'performant-delivery-date-for-woocommerce' ),
		);
		echo '<h2>' . esc_html__( 'Asking', 'performant-delivery-date-for-woocommerce' ) . '</h2><table class="form-table" role="presentation">';
		self::row_select( 'ask', __( 'Ask for a date', 'performant-delivery-date-for-woocommerce' ), $choices, (string) $v['ask'] );
		self::row_checkbox( 'required', __( 'Date required', 'performant-delivery-date-for-woocommerce' ), $v, __( 'If no date can be offered, the order still goes through without one.', 'performant-delivery-date-for-woocommerce' ) );
		self::row_checkbox( 'notes_fallback', __( 'Fall back to the order notes', 'performant-delivery-date-for-woocommerce' ), $v, __( 'If the date field cannot load, ask shoppers to type the date in the order notes.', 'performant-delivery-date-for-woocommerce' ) );
		self::row_text( 'label', __( 'Field label', 'performant-delivery-date-for-woocommerce' ), (string) $v['label'], __( 'Leave empty to use “Delivery date” or “Pickup date”.', 'performant-delivery-date-for-woocommerce' ) );
		self::row_text( 'help', __( 'Help text', 'performant-delivery-date-for-woocommerce' ), (string) $v['help'], '' );
		self::row_checkbox( 'preselect', __( 'Preselect the first available date', 'performant-delivery-date-for-woocommerce' ), $v, '' );
		echo '</table>';
	}

	/**
	 * The Time windows section (SPEC F9): the choice and one box per choice.
	 *
	 * @param array<string,mixed> $v Values.
	 */
	private static function render_slots( array $v ): void {
		$choices = array(
			'off'      => __( 'Off', 'performant-delivery-date-for-woocommerce' ),
			'optional' => __( 'Optional', 'performant-delivery-date-for-woocommerce' ),
			'required' => __( 'Required', 'performant-delivery-date-for-woocommerce' ),
		);
		echo '<h2>' . esc_html__( 'Time windows', 'performant-delivery-date-for-woocommerce' ) . '</h2><table class="form-table" role="presentation">';
		self::row_select( 'ask_slot', __( 'Ask for a time window', 'performant-delivery-date-for-woocommerce' ), $choices, (string) $v['ask_slot'] );
		$boxes = array(
			'delivery' => array( __( 'Delivery time windows', 'performant-delivery-date-for-woocommerce' ), __( 'Not used while delivery dates are off.', 'performant-delivery-date-for-woocommerce' ) ),
			'pickup'   => array( __( 'Pickup time windows', 'performant-delivery-date-for-woocommerce' ), __( 'Not used while pickup dates are off.', 'performant-delivery-date-for-woocommerce' ) ),
		);
		foreach ( $boxes as $choice => $texts ) {
			$key    = $choice . '_slots';
			$asked  = in_array( $v['ask'], array( $choice, 'both' ), true );
			$posted = self::$messages['posted'][ $key ] ?? null;
			$lines  = array();
			foreach ( (array) $v[ $key ] as $slot ) {
				$lines[] = Slots::text( $slot )
					. ( ! empty( $slot['days'] ) ? ' ' . implode( ',', array_map( static fn( $d ) => ucfirst( self::DAY_ABBR[ (int) $d ] ), $slot['days'] ) ) : '' )
					. ( ! empty( $slot['limit'] ) ? ' ' . (int) $slot['limit'] : '' );
			}
			$notes = array();
			if ( ! $asked ) {
				$notes[] = $texts[1];
			} elseif ( 'off' !== $v['ask_slot'] && ! $lines ) {
				$notes[] = __( 'Add at least one time window to ask for a time.', 'performant-delivery-date-for-woocommerce' );
			}
			self::row_textarea( $key, $texts[0], null === $posted ? implode( "\n", $lines ) : $posted, implode( ' ', $notes ) );
		}
		echo '</table>';
	}

	/**
	 * The Delivery and Pickup sections.
	 *
	 * @param array<string,mixed> $v Values.
	 */
	private static function render_days( array $v ): void {
		$sections = array(
			'delivery' => __( 'Delivery', 'performant-delivery-date-for-woocommerce' ),
			'pickup'   => __( 'Pickup', 'performant-delivery-date-for-woocommerce' ),
		);
		foreach ( $sections as $type => $title ) {
			echo '<h2>' . esc_html( $title ) . '</h2><table class="form-table" role="presentation">';
			self::row_weekdays( $type . '_days', $v[ $type . '_days' ] );
			self::row_number( $type . '_lead', __( 'Lead time (business days)', 'performant-delivery-date-for-woocommerce' ), (int) $v[ $type . '_lead' ], 0, 60 );
			self::row_limit( $type . '_limit', $v[ $type . '_limit' ] );
			echo '</table>';
		}
	}

	/**
	 * The Timing section.
	 *
	 * @param array<string,mixed> $v Values.
	 */
	private static function render_timing( array $v ): void {
		// Value => label.
		$times = array( '' => __( 'No cut-off', 'performant-delivery-date-for-woocommerce' ) );
		$utc   = new DateTimeZone( 'UTC' );
		for ( $i = 0; $i < 96; $i++ ) {
			$time           = sprintf( '%02d:%02d', intdiv( $i, 4 ), ( $i % 4 ) * 15 );
			$times[ $time ] = (string) wp_date( (string) get_option( 'time_format' ), $i * 900, $utc );
		}
		echo '<h2>' . esc_html__( 'Timing', 'performant-delivery-date-for-woocommerce' ) . '</h2><table class="form-table" role="presentation">';
		self::row_select(
			'cutoff',
			__( 'Cut-off time', 'performant-delivery-date-for-woocommerce' ),
			$times,
			(string) $v['cutoff'],
			sprintf(
				/* translators: %s: time zone name, for example Europe/Berlin. */
				__( 'Orders at or after this time count from the next day. Times are in the store\'s time zone: %s.', 'performant-delivery-date-for-woocommerce' ),
				wp_timezone_string()
			)
		);
		self::row_number( 'max_days', __( 'Maximum days ahead', 'performant-delivery-date-for-woocommerce' ), (int) $v['max_days'], 1, 120 );
		echo '</table>';
	}

	/**
	 * The closed dates table: saved rows (or the refused rows as posted), then empty rows.
	 */
	private static function render_closed(): void {
		$rows   = self::$messages['rows'] ?? ClosedDates::all();
		$errors = self::$messages['closed'];
		$rows   = array_values( $rows );
		$blank  = max( 0, min( self::EXTRA_ROWS, ClosedDates::MAX_ROWS - count( $rows ) ) );
		for ( $i = 0; $i < $blank; $i++ ) {
			$rows[] = array();
		}
		echo '<h2>' . esc_html__( 'Closed dates', 'performant-delivery-date-for-woocommerce' ) . '</h2>';
		if ( isset( $errors['count'] ) ) {
			echo '<p class="description" id="perfdd-err-closed" style="color:#b32d2e">' . esc_html( $errors['count'] ) . '</p>';
		}
		if ( ! ClosedDates::all() ) {
			echo '<p>' . esc_html__( 'No closed dates yet.', 'performant-delivery-date-for-woocommerce' ) . '</p>';
		}
		if ( count( $rows ) >= ClosedDates::MAX_ROWS && ! $blank ) {
			echo '<p>' . esc_html__( '100 closed dates is the limit.', 'performant-delivery-date-for-woocommerce' ) . '</p>';
		}
		echo '<table class="widefat striped" style="max-width:640px"><thead><tr>';
		foreach ( array( __( 'From', 'performant-delivery-date-for-woocommerce' ), __( 'To (optional)', 'performant-delivery-date-for-woocommerce' ), __( 'Every year', 'performant-delivery-date-for-woocommerce' ), __( 'Remove', 'performant-delivery-date-for-woocommerce' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $i => $row ) {
			self::closed_row( (int) $i, $row, $errors[ $i ] ?? '' );
		}
		echo '</tbody></table>';
	}

	/**
	 * One closed-date row: its two dates and two boxes, then its error under it.
	 *
	 * @param int                 $i     Row index, as the error keys use it.
	 * @param array<string,mixed> $row   Row values.
	 * @param string              $error Error message, or ''.
	 */
	private static function closed_row( int $i, array $row, string $error ): void {
		$name  = 'perfdd_closed[' . $i . ']';
		$attrs = '' !== $error ? ' aria-invalid="true" aria-describedby="perfdd-err-closed-' . $i . '"' : '';
		echo '<tr' . ( '' !== $error ? ' class="form-invalid"' : '' ) . '>';
		foreach ( array( 'from', 'to' ) as $field ) {
			$label = 'from' === $field ? __( 'From', 'performant-delivery-date-for-woocommerce' ) : __( 'To (optional)', 'performant-delivery-date-for-woocommerce' );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attrs is built from an int above.
			echo '<td><input type="date" aria-label="' . esc_attr( $label ) . '" name="' . esc_attr( $name . '[' . $field . ']' ) . '" value="' . esc_attr( is_string( $row[ $field ] ?? null ) ? $row[ $field ] : '' ) . '"' . $attrs . ' /></td>';
		}
		echo '<td><input type="checkbox" name="' . esc_attr( $name . '[yearly]' ) . '" value="1" aria-label="' . esc_attr__( 'Every year', 'performant-delivery-date-for-woocommerce' ) . '"' . checked( ! empty( $row['yearly'] ), true, false ) . ' /></td>';
		echo '<td><input type="checkbox" name="' . esc_attr( $name . '[remove]' ) . '" value="1" aria-label="' . esc_attr__( 'Remove', 'performant-delivery-date-for-woocommerce' ) . '" /></td></tr>';
		if ( '' !== $error ) {
			echo '<tr class="form-invalid"><td colspan="4"><p class="description" id="perfdd-err-closed-' . (int) $i . '">' . esc_html( $error ) . '</p></td></tr>';
		}
	}

	/**
	 * Attributes and message for a field's error.
	 *
	 * @param string $key Setting key.
	 * @return array{attrs:string,message:string,row:string}
	 */
	private static function error_for( string $key ): array {
		$message = self::$messages['settings'][ $key ] ?? '';
		if ( '' === $message ) {
			return array(
				'attrs'   => '',
				'message' => '',
				'row'     => '',
			);
		}
		return array(
			'attrs'   => ' aria-invalid="true" aria-describedby="perfdd-err-' . esc_attr( $key ) . '"',
			'message' => '<p class="description" id="perfdd-err-' . esc_attr( $key ) . '">' . esc_html( $message ) . '</p>',
			'row'     => ' class="form-invalid"',
		);
	}

	/**
	 * A table row around a control.
	 *
	 * @param string $key     Setting key.
	 * @param string $label   Row label.
	 * @param string $control Escaped control markup.
	 * @param string $help    Description.
	 * @param string $message Escaped error markup.
	 * @param string $row     Row attributes.
	 */
	private static function row( string $key, string $label, string $control, string $help, string $message, string $row ): void {
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped by its builder.
		echo '<tr' . $row . '><th scope="row"><label for="perfdd-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>' . $control;
		echo '' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '';
		echo $message . '</td></tr>';
		// phpcs:enable
	}

	/**
	 * A select row.
	 *
	 * @param string               $key      Setting key.
	 * @param string               $label    Label.
	 * @param array<string,string> $choices  Value => label.
	 * @param string               $selected Selected value.
	 * @param string               $help     Description.
	 */
	private static function row_select( string $key, string $label, array $choices, string $selected, string $help = '' ): void {
		$err     = self::error_for( $key );
		$control = '<select id="perfdd-' . esc_attr( $key ) . '" name="perfdd[' . esc_attr( $key ) . ']"' . $err['attrs'] . '>';
		foreach ( $choices as $value => $text ) {
			$control .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $value, $selected, false ) . '>' . esc_html( $text ) . '</option>';
		}
		self::row( $key, $label, $control . '</select>', $help, $err['message'], $err['row'] );
	}

	/**
	 * A checkbox row.
	 *
	 * @param string              $key    Setting key.
	 * @param string              $label  Label.
	 * @param array<string,mixed> $values Values.
	 * @param string              $help   Description.
	 */
	private static function row_checkbox( string $key, string $label, array $values, string $help ): void {
		$err     = self::error_for( $key );
		$control = '<input type="checkbox" id="perfdd-' . esc_attr( $key ) . '" name="perfdd[' . esc_attr( $key ) . ']" value="1"' . checked( ! empty( $values[ $key ] ), true, false ) . $err['attrs'] . ' />';
		self::row( $key, $label, $control, $help, $err['message'], $err['row'] );
	}

	/**
	 * A text row.
	 *
	 * @param string $key   Setting key.
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $help  Description.
	 */
	private static function row_text( string $key, string $label, string $value, string $help ): void {
		$err     = self::error_for( $key );
		$control = '<input type="text" class="regular-text" maxlength="100" id="perfdd-' . esc_attr( $key ) . '" name="perfdd[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '"' . $err['attrs'] . ' />';
		self::row( $key, $label, $control, $help, $err['message'], $err['row'] );
	}

	/**
	 * A textarea row for a list typed one per line.
	 *
	 * @param string $key   Setting key.
	 * @param string $label Label.
	 * @param string $value Text.
	 * @param string $note  A note printed under the help text, or ''.
	 */
	private static function row_textarea( string $key, string $label, string $value, string $note ): void {
		$err     = self::error_for( $key );
		$control = '<textarea class="large-text" rows="4" id="perfdd-' . esc_attr( $key ) . '" name="perfdd[' . esc_attr( $key ) . ']"' . $err['attrs'] . '>' . esc_textarea( $value ) . '</textarea>';
		$help    = __( 'One window per line, such as 09:00-12:00 or 09:00-12:00 Mon,Tue. Add a number at the end to limit orders in that window, e.g. 09:00-12:00 Mon,Tue 5. Up to 12.', 'performant-delivery-date-for-woocommerce' );
		self::row( $key, $label, $control, trim( $help . ' ' . $note ), $err['message'], $err['row'] );
	}

	/**
	 * A number row.
	 *
	 * @param string $key   Setting key.
	 * @param string $label Label.
	 * @param int    $value Value.
	 * @param int    $min   Minimum.
	 * @param int    $max   Maximum.
	 */
	private static function row_number( string $key, string $label, int $value, int $min, int $max ): void {
		$err     = self::error_for( $key );
		$control = '<input type="number" class="small-text" min="' . (int) $min . '" max="' . (int) $max . '" id="perfdd-' . esc_attr( $key ) . '" name="perfdd[' . esc_attr( $key ) . ']" value="' . (int) $value . '"' . $err['attrs'] . ' />';
		self::row( $key, $label, $control, '', $err['message'], $err['row'] );
	}

	/**
	 * The "Orders per date" row: a whole number from 1 to 9999, or empty for no limit (SPEC F11).
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Stored limit, or null.
	 */
	private static function row_limit( string $key, $value ): void {
		$err     = self::error_for( $key );
		$control = '<input type="number" class="small-text" min="1" max="9999" id="perfdd-' . esc_attr( $key ) . '" name="perfdd[' . esc_attr( $key ) . ']" value="' . ( null === $value ? '' : (int) $value ) . '"' . $err['attrs'] . ' />';
		$help    = __( 'Leave empty for no limit. When a date has this many orders it is no longer offered.', 'performant-delivery-date-for-woocommerce' );
		self::row( $key, __( 'Orders per date', 'performant-delivery-date-for-woocommerce' ), $control, $help, $err['message'], $err['row'] );
	}

	/**
	 * The seven weekday checkboxes.
	 *
	 * @param string $key  Setting key.
	 * @param mixed  $days Stored days.
	 */
	private static function row_weekdays( string $key, $days ): void {
		$err     = self::error_for( $key );
		$names   = array(
			1 => __( 'Monday', 'performant-delivery-date-for-woocommerce' ),
			2 => __( 'Tuesday', 'performant-delivery-date-for-woocommerce' ),
			3 => __( 'Wednesday', 'performant-delivery-date-for-woocommerce' ),
			4 => __( 'Thursday', 'performant-delivery-date-for-woocommerce' ),
			5 => __( 'Friday', 'performant-delivery-date-for-woocommerce' ),
			6 => __( 'Saturday', 'performant-delivery-date-for-woocommerce' ),
			7 => __( 'Sunday', 'performant-delivery-date-for-woocommerce' ),
		);
		$control = '<fieldset' . $err['attrs'] . '>';
		foreach ( $names as $n => $name ) {
			$control .= '<label style="margin-right:12px"><input type="checkbox" name="perfdd[' . esc_attr( $key ) . '][]" value="' . (int) $n . '"' . checked( in_array( $n, (array) $days, true ), true, false ) . ' /> ' . esc_html( $name ) . '</label>';
		}
		self::row( $key, __( 'Open weekdays', 'performant-delivery-date-for-woocommerce' ), $control . '</fieldset>', '', $err['message'], $err['row'] );
	}

	/**
	 * The transient that carries errors across the redirect (SPEC §9).
	 */
	private static function transient_key(): string {
		return 'perfdd_err_' . get_current_user_id();
	}
}
