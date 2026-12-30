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

		// The order data stays while WooCommerce is away, so the privacy text is offered either way.
		add_action( 'admin_init', array( Lifecycle::class, 'privacy_text' ) );

		if ( ! Lifecycle::ready() ) {
			add_action( 'admin_notices', array( Lifecycle::class, 'render_notice' ) );
			return;
		}

		Cli::register();
		if ( is_admin() ) {
			Admin\Screen::register();
			Order\Editor::register();
			add_filter( 'debug_information', array( Diagnostics::class, 'site_health' ) );
			add_action( 'admin_enqueue_scripts', array( Diagnostics::class, 'enqueue' ) );
		}
		if ( ! is_admin() || wp_doing_ajax() ) {
			Checkout\Classic::register();
		}
		// Blocks checks for WooCommerce's field API when it registers, since WooCommerce may load it after us.
		Checkout\Blocks::register();
		Order\Recorder::register();
		Order\Counts::register();
		Order\Display::register();

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfdd_loaded' );
	}

	/**
	 * The capability needed for our screen and its actions (SPEC §8).
	 */
	public static function capability(): string {
		/**
		 * Filters the capability that opens our screen and runs its actions.
		 *
		 * @param string $capability Default manage_woocommerce.
		 */
		return (string) apply_filters( 'perfdd_capability', 'manage_woocommerce' );
	}
}
