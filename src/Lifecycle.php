<?php
/**
 * WooCommerce requirement, clean disable, feature declarations, privacy text (SPEC §13) and uninstall (SPEC §14).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

/**
 * When WooCommerce is missing or too old the plugin stays active but inert, with a Plugins-screen notice,
 * so updating WooCommerce brings it back without reactivation.
 */
final class Lifecycle {

	/**
	 * The options removed on uninstall (SPEC §9). perfdd_counts is per site, so each site's copy goes with its own "Keep data".
	 */
	private const OPTIONS = array( Settings::OPTION, ClosedDates::OPTION, Order\Counts::OPTION, 'perfdd_status' );

	/**
	 * The order meta keys removed on uninstall (SPEC §9). Private order notes stay: they are the store's history.
	 */
	private const ORDER_META = array(
		'_perfdd_date',
		'_perfdd_choice',
		'_perfdd_lead_days',
		'_perfdd_original_date',
		'_perfdd_slot',
		'_perfdd_original_slot',
	);

	/**
	 * The running WooCommerce version, or null when WooCommerce is not loaded.
	 *
	 * @return string|null
	 */
	public static function woocommerce_version() {
		return defined( 'WC_VERSION' ) ? (string) WC_VERSION : null;
	}

	/**
	 * Whether WooCommerce is loaded and new enough to run the plugin.
	 *
	 * @return bool
	 */
	public static function ready() {
		return array() === Requirements::woocommerce_unmet( self::woocommerce_version() );
	}

	/**
	 * Declare HPOS (custom order tables) and block checkout compatibility (STANDARDS §7.3).
	 *
	 * @return void
	 */
	public static function declare_compatibility() {
		if ( class_exists( FeaturesUtil::class ) ) {
			FeaturesUtil::declare_compatibility( 'custom_order_tables', PERFDD_FILE, true );
			FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PERFDD_FILE, true );
		}
	}

	/**
	 * Admin notices for the messages, one error box each.
	 *
	 * @param string[] $messages Plain-text messages.
	 * @return string
	 */
	public static function notice_html( array $messages ) {
		$html = '';
		foreach ( $messages as $message ) {
			$html .= sprintf( '<div class="notice notice-error" data-perfdd-notice><p>%s</p></div>', esc_html( $message ) );
		}
		return $html;
	}

	/**
	 * Show the WooCommerce notice on the Plugins screen only.
	 *
	 * @return void
	 */
	public static function render_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id ) {
			return;
		}
		// Built with esc_html() in notice_html().
		echo self::notice_html( Requirements::woocommerce_unmet( self::woocommerce_version() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Add the suggested privacy-policy text to WordPress's Privacy Policy Guide (SPEC §13). Runs on admin_init.
	 * No exporter or eraser: the date lives only on the order, which WooCommerce's order erasure removes.
	 *
	 * @return void
	 */
	public static function privacy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = __( 'When you place an order and choose a delivery or pickup date, and a time window if the store asks for one, this store saves them on your order, with whether it is a delivery or a pickup. They are kept with the order for as long as the store keeps the order, and they are removed when the order is erased. No cookie or other record about you is kept for this.', 'performant-delivery-date-for-woocommerce' );
		wp_add_privacy_policy_content( 'Performant Delivery Date for WooCommerce', wp_kses_post( wpautop( $text ) ) );
	}

	/**
	 * Remove our data on every site, each site deciding by its own "Keep data" (SPEC §14).
	 *
	 * @return void
	 */
	public static function uninstall() {
		if ( ! is_multisite() ) {
			self::uninstall_site();
			return;
		}
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			self::uninstall_site();
			restore_current_blog();
		}
	}

	/**
	 * Remove our options, transients and order meta on the current site, unless "Keep data" is ticked.
	 * Calls no WooCommerce function: WooCommerce may be inactive or gone by now.
	 *
	 * @return void
	 */
	public static function uninstall_site() {
		$stored = get_option( Settings::OPTION );
		if ( is_array( $stored ) && ! empty( $stored['keep_data'] ) ) {
			return;
		}
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		self::delete_transients();
		self::delete_order_meta();
	}

	/**
	 * Delete every perfdd_ transient, for all users, in one query.
	 *
	 * @return void
	 */
	private static function delete_transients() {
		global $wpdb;
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One bounded cleanup at uninstall; the cache is cleared below.
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_perfdd_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_perfdd_' ) . '%'
			)
		);
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Delete our order meta from posts storage and, when it exists, the HPOS meta table, so HPOS,
	 * posts storage and sync mode are all cleaned.
	 *
	 * @return void
	 */
	private static function delete_order_meta() {
		global $wpdb;
		foreach ( self::ORDER_META as $key ) {
			delete_post_meta_by_key( $key );
		}
		$table = $wpdb->prefix . 'wc_orders_meta';
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A one-off check at uninstall.
			return;
		}
		foreach ( self::ORDER_META as $key ) {
			$wpdb->delete( $table, array( 'meta_key' => $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- WooCommerce may be gone: no API to call; meta_key is indexed.
		}
	}
}
