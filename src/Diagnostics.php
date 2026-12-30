<?php
/**
 * Diagnostics: the plain-text block a site owner pastes into a support post (SPEC F8, CORE C8).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\DeliveryDate\Admin\Screen;

/**
 * Versions, settings and status; never anything about a shopper or an order.
 */
final class Diagnostics {

	private const MAX_CLOSED = 100;

	/**
	 * Every field, in order.
	 *
	 * @return list<array{label:string,value:string}>
	 */
	public static function fields(): array {
		$rows = array_merge(
			self::environment(),
			self::settings(),
			self::status(),
			self::counters(),
			self::plugins_and_theme()
		);
		$out  = array();
		foreach ( $rows as $label => $value ) {
			$out[] = array(
				'label' => (string) $label,
				'value' => (string) $value,
			);
		}
		return $out;
	}

	/**
	 * The block as plain text.
	 */
	public static function text(): string {
		$lines = array( '### Performant Delivery Date diagnostics ###' );
		foreach ( self::fields() as $field ) {
			$lines[] = $field['label'] . ': ' . $field['value'];
		}
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * The "Copy diagnostics" section of our screen (CORE C8). Works without JavaScript: the button stays hidden.
	 */
	public static function render_section(): void {
		if ( ! current_user_can( Plugin::capability() ) ) {
			return;
		}
		?>
		<h2 id="perfdd-diagnostics-title"><?php esc_html_e( 'Copy diagnostics', 'performant-delivery-date-for-woocommerce' ); ?></h2>
		<p><?php esc_html_e( 'Paste this into your support forum post. It holds versions and settings, nothing about your customers.', 'performant-delivery-date-for-woocommerce' ); ?></p>
		<p>
			<label for="perfdd-diagnostics" class="screen-reader-text"><?php esc_html_e( 'Diagnostics', 'performant-delivery-date-for-woocommerce' ); ?></label>
			<textarea id="perfdd-diagnostics" class="large-text code" rows="12" readonly><?php echo esc_textarea( self::text() ); ?></textarea>
		</p>
		<p>
			<button type="button" class="button" id="perfdd-copy-diagnostics" hidden><?php esc_html_e( 'Copy diagnostics', 'performant-delivery-date-for-woocommerce' ); ?></button>
			<span id="perfdd-copy-result" aria-live="polite"></span>
		</p>
		<?php
	}

	/**
	 * The copy script, on our own screen only.
	 *
	 * @param mixed $hook_suffix The admin page's hook suffix.
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( '' === Screen::$hook || Screen::$hook !== $hook_suffix ) {
			return;
		}
		$handle = 'perfdd-admin-diagnostics';
		wp_enqueue_script( $handle, plugins_url( 'assets/admin-diagnostics.js', PERFDD_FILE ), array(), PERFDD_VERSION, true );
		wp_localize_script(
			$handle,
			'perfddDiagnostics',
			array(
				'copied' => __( 'Copied.', 'performant-delivery-date-for-woocommerce' ),
				'manual' => __( 'Select the text and copy it.', 'performant-delivery-date-for-woocommerce' ),
			)
		);
	}

	/**
	 * Add our section to Site Health → Info.
	 *
	 * @param array<string,mixed> $info The sections.
	 * @return array<string,mixed>
	 */
	public static function site_health( array $info ): array {
		$fields = array();
		foreach ( self::fields() as $n => $field ) {
			$fields[ 'perfdd_' . $n ] = array(
				'label' => $field['label'],
				'value' => $field['value'],
			);
		}
		$info['performant-delivery-date'] = array(
			'label'  => 'Performant Delivery Date',
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * Site and server facts.
	 *
	 * @return array<string,string>
	 */
	private static function environment(): array {
		global $wpdb;
		$home   = wp_parse_url( home_url() );
		$server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		$page   = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'checkout' ) : 0;
		$block  = $page > 0 && has_block( 'woocommerce/checkout', $page );
		$hpos   = class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled();
		return array(
			'Home URL'       => ( $home['scheme'] ?? '' ) . '://' . ( $home['host'] ?? '' ),
			'WordPress'      => get_bloginfo( 'version' ),
			'PHP'            => PHP_VERSION,
			'Database'       => (string) $wpdb->db_server_info(),
			'Web server'     => '' !== $server ? $server : 'unknown',
			'WooCommerce'    => (string) Lifecycle::woocommerce_version(),
			'Plugin version' => defined( 'PERFDD_VERSION' ) ? (string) PERFDD_VERSION : '',
			'Multisite'      => self::yes_no( is_multisite() ),
			'Time zone'      => wp_timezone_string(),
			'Order storage'  => $hpos ? 'HPOS' : 'legacy post storage',
			'Checkout type'  => $block ? 'block' : 'classic',
		);
	}

	/**
	 * Every setting, the closed dates.
	 *
	 * @return array<string,string>
	 */
	private static function settings(): array {
		$names = array(
			1 => 'Mon',
			2 => 'Tue',
			3 => 'Wed',
			4 => 'Thu',
			5 => 'Fri',
			6 => 'Sat',
			7 => 'Sun',
		);
		$rows  = array();
		foreach ( Settings::all() as $key => $value ) {
			if ( null === $value && in_array( $key, array( 'delivery_limit', 'pickup_limit' ), true ) ) {
				$value = 'none';
			} elseif ( is_bool( $value ) ) {
				$value = self::yes_no( $value );
			} elseif ( is_array( $value ) && in_array( $key, array( 'delivery_slots', 'pickup_slots' ), true ) ) {
				$value = implode( ', ', array_map( static fn( array $slot ): string => self::slot_text( $slot, $names ), $value ) );
			} elseif ( is_array( $value ) ) {
				$value = implode( ', ', array_map( static fn( $d ): string => $names[ $d ] ?? (string) $d, $value ) );
			}
			$rows[ 'Setting ' . $key ] = (string) $value;
		}
		$entries = ClosedDates::all();
		$today   = Rules::now();
		$next    = ClosedDates::between( $today->format( 'Y-m-d' ), $today->modify( '+365 days' )->format( 'Y-m-d' ), $entries );

		$rows['Settings saved once']         = self::yes_no( Settings::has_saved() );
		$rows['Closed dates (entries)']      = (string) count( $entries );
		$rows['Closed dates, next 365 days'] = implode( ', ', array_slice( $next, 0, self::MAX_CLOSED ) );
		return $rows;
	}

	/**
	 * A slot with its days and limit: 09:00-12:00 Mon,Tue 5.
	 *
	 * @param array<string,mixed> $slot  The slot.
	 * @param array<int,string>   $names Weekday names by ISO number.
	 */
	private static function slot_text( array $slot, array $names ): string {
		$parts = array( Slots::text( $slot ) );
		if ( ! empty( $slot['days'] ) && is_array( $slot['days'] ) ) {
			$parts[] = implode( ',', array_map( static fn( $d ): string => $names[ $d ] ?? (string) $d, $slot['days'] ) );
		}
		if ( isset( $slot['limit'] ) ) {
			$parts[] = (string) (int) $slot['limit'];
		}
		return implode( ' ', $parts );
	}

	/**
	 * The status header's lines.
	 *
	 * @return array<string,string>
	 */
	private static function status(): array {
		$rows = array();
		foreach ( Status::lines() as $n => $line ) {
			$rows[ 'Status ' . ( $n + 1 ) ] = $line['colour'] . ': ' . $line['text'];
			if ( ! empty( $line['cause'] ) ) {
				$rows[ 'Status ' . ( $n + 1 ) . ' cause' ] = $line['cause'];
			}
			if ( ! empty( $line['fix'] ) ) {
				$rows[ 'Status ' . ( $n + 1 ) . ' fix' ] = $line['fix'];
			}
		}
		return $rows;
	}

	/**
	 * Counts of orders placed without a date, by reason; no order numbers.
	 *
	 * @return array<string,string>
	 */
	private static function counters(): array {
		$counts = array(
			'no_date'         => 0,
			'not_loaded'      => 0,
			'slot_not_loaded' => 0,
			'lock_busy'       => 0,
		);
		foreach ( Status::missing_entries() as $entry ) {
			if ( isset( $counts[ $entry['reason'] ] ) ) {
				++$counts[ $entry['reason'] ];
			}
		}
		return array(
			'Orders without a date, 30 days: no_date'    => (string) $counts['no_date'],
			'Orders without a date, 30 days: not_loaded' => (string) $counts['not_loaded'],
			'Orders without a time, 30 days: slot_not_loaded' => (string) $counts['slot_not_loaded'],
			'Order counts (dates)'                       => (string) self::count_dates(),
			'Order counts rebuilt'                       => '' !== Status::rebuilt_on() ? Status::rebuilt_on() : 'never',
			'Orders without the limit check, 30 days: lock_busy' => (string) $counts['lock_busy'],
		);
	}

	/**
	 * How many dates the stored order counts hold; 0 when there are none or they cannot be read.
	 */
	private static function count_dates(): int {
		$stored = get_option( 'perfdd_counts', array() );
		if ( ! Limits::readable( $stored ) ) {
			return 0;
		}
		return count( array_unique( array_merge( array_keys( $stored['delivery'] ), array_keys( $stored['pickup'] ) ) ) );
	}

	/**
	 * Active plugins and theme, name and version.
	 *
	 * @return array<string,string>
	 */
	private static function plugins_and_theme(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$list = array();
		foreach ( get_plugins() as $file => $data ) {
			if ( in_array( $file, $active, true ) ) {
				$list[] = $data['Name'] . ' ' . $data['Version'];
			}
		}
		$theme = wp_get_theme();
		return array(
			'Active plugins' => implode( '; ', $list ),
			'Active theme'   => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
		);
	}

	/**
	 * Yes or no.
	 *
	 * @param bool $flag The flag.
	 */
	private static function yes_no( bool $flag ): string {
		return $flag ? 'yes' : 'no';
	}
}
