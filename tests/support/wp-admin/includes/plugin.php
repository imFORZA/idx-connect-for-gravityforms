<?php
/**
 * Stand-in for WordPress wp-admin/includes/plugin.php.
 *
 * The plugin include_once()s this file before it will register its hook.
 * Gravity Forms being active is the only check that file performs; the
 * submission path itself is exercised by the test runner.
 */
if ( ! function_exists( 'is_plugin_active' ) ) {
	function is_plugin_active( $plugin ) {
		return $plugin === 'gravityforms/gravityforms.php';
	}
}

if ( ! function_exists( 'deactivate_plugins' ) ) {
	function deactivate_plugins( $plugins, $silent = false, $network_wide = null ) {
	}
}
