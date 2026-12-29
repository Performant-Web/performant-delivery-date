<?php
/**
 * Test-only fixture for tests/e2e/org/security.spec.ts (the pilot plugins). tests/ never
 * ships (.distignore).
 *
 * The spec copies this file into the tests site's wp-content/mu-plugins and removes it afterwards.
 * It answers one admin-ajax action, `e2e_security_probe`, for any logged-in user, with JSON:
 *
 * - `ajax`: the admin-ajax hooks (`wp_ajax_*`, `wp_ajax_nopriv_*`) named `perfdd_*` or with a
 *   callback in our plugin's folder;
 * - `admin_post`: the same for `admin_post_*` and `admin_post_nopriv_*`;
 * - `order_save`: one `woocommerce_process_shop_order_meta: <callback>` entry per callback of ours on
 *   that hook (the order screen's save: src/Order/Editor.php);
 * - `rest`: the REST routes under `/perfdd/` or with a callback in our plugin's folder;
 * - `nonce`: with `?nonce_for=<action>`, the current user's nonce for that action, so the spec can
 *   send a valid nonce from a user who lacks the capability.
 *
 * admin-ajax.php runs as an admin request, so the plugin's admin hooks are all registered by then.
 *
 * @package Performant\DeliveryDate
 */

/**
 * Whether one hook callback is defined in a file of our plugin.
 *
 * @param mixed $callback A callable as WordPress stores it.
 */
function perfdd_e2e_is_ours( $callback ): bool {
	if ( ! defined( 'PERFDD_FILE' ) ) {
		return false;
	}
	try {
		if ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
			$callback = explode( '::', $callback, 2 );
		}
		if ( is_array( $callback ) && 2 === count( $callback ) ) {
			$reflection = new ReflectionMethod( $callback[0], (string) $callback[1] );
		} elseif ( $callback instanceof Closure || is_string( $callback ) ) {
			$reflection = new ReflectionFunction( $callback );
		} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
			$reflection = new ReflectionMethod( $callback, '__invoke' );
		} else {
			return false;
		}
	} catch ( ReflectionException $e ) {
		return false;
	}
	$file = realpath( (string) $reflection->getFileName() );
	$ours = realpath( dirname( PERFDD_FILE ) );
	return false !== $file && false !== $ours && str_starts_with( $file, $ours . DIRECTORY_SEPARATOR );
}

/**
 * The hooks with one of these prefixes that are ours: by name (`<prefix>perfdd`) or by callback.
 *
 * @param string[] $prefixes Hook name prefixes.
 * @return string[]
 */
function perfdd_e2e_our_hooks( array $prefixes ): array {
	global $wp_filter;
	$found = array();
	foreach ( $wp_filter as $name => $hook ) {
		foreach ( $prefixes as $prefix ) {
			if ( ! str_starts_with( (string) $name, $prefix ) ) {
				continue;
			}
			$ours = str_starts_with( (string) $name, $prefix . 'perfdd' );
			foreach ( $hook->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$ours = $ours || perfdd_e2e_is_ours( $callback['function'] );
				}
			}
			if ( $ours ) {
				$found[] = (string) $name;
			}
		}
	}
	sort( $found );
	return array_values( array_unique( $found ) );
}

/**
 * A readable name for one hook callback: `Class::method`, the function name, or `closure`.
 *
 * @param mixed $callback A callable as WordPress stores it.
 */
function perfdd_e2e_callback_name( $callback ): string {
	if ( $callback instanceof Closure ) {
		return 'closure';
	}
	if ( is_array( $callback ) && 2 === count( $callback ) ) {
		$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
		return $class . '::' . $callback[1];
	}
	if ( is_object( $callback ) ) {
		return get_class( $callback ) . '::__invoke';
	}
	return (string) $callback;
}

/**
 * The order-save hook, one entry per callback of ours: `woocommerce_process_shop_order_meta: <callback>`.
 * A second save callback of ours therefore shows up here, and the spec fails until it is listed.
 *
 * @return string[]
 */
function perfdd_e2e_order_save_hooks(): array {
	global $wp_filter;
	$name  = 'woocommerce_process_shop_order_meta';
	$found = array();
	if ( empty( $wp_filter[ $name ] ) ) {
		return array();
	}
	foreach ( $wp_filter[ $name ]->callbacks as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			if ( perfdd_e2e_is_ours( $callback['function'] ) ) {
				$found[] = $name . ': ' . perfdd_e2e_callback_name( $callback['function'] );
			}
		}
	}
	sort( $found );
	return array_values( array_unique( $found ) );
}

/**
 * The REST routes that are ours: under our namespace, or with a callback in our folder.
 *
 * @return string[]
 */
function perfdd_e2e_our_routes(): array {
	$found = array();
	foreach ( rest_get_server()->get_routes() as $route => $endpoints ) {
		$ours = str_starts_with( $route, '/perfdd/' );
		foreach ( $endpoints as $endpoint ) {
			foreach ( array( 'callback', 'permission_callback' ) as $key ) {
				$ours = $ours || ( isset( $endpoint[ $key ] ) && perfdd_e2e_is_ours( $endpoint[ $key ] ) );
			}
		}
		if ( $ours ) {
			$found[] = $route;
		}
	}
	return $found;
}

add_action(
	'wp_ajax_e2e_security_probe',
	static function () {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a test-only probe, read only.
		$nonce_for = isset( $_GET['nonce_for'] ) ? sanitize_key( wp_unslash( $_GET['nonce_for'] ) ) : '';
		wp_send_json(
			array(
				'ajax'       => perfdd_e2e_our_hooks( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) ),
				'admin_post' => perfdd_e2e_our_hooks( array( 'admin_post_', 'admin_post_nopriv_' ) ),
				'order_save' => perfdd_e2e_order_save_hooks(),
				'rest'       => perfdd_e2e_our_routes(),
				'nonce'      => '' === $nonce_for ? '' : wp_create_nonce( $nonce_for ),
			)
		);
	}
);
