<?php
/**
 * WooCommerce requirement, clean disable and feature declarations (SPEC §14).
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
}
