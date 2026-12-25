<?php
/**
 * Plugin entry point.
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once. When WooCommerce is missing or too old, only the notice is wired.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		// The action fires only when WooCommerce is active, at its init, which comes after plugins_loaded.
		add_action( 'before_woocommerce_init', array( Lifecycle::class, 'declare_compatibility' ) );

		if ( ! Lifecycle::ready() ) {
			add_action( 'admin_notices', array( Lifecycle::class, 'render_notice' ) );
			return;
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfdd_loaded' );
	}
}
