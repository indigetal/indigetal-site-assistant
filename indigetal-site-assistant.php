<?php
/**
 * Plugin Name:       Indigetal Site Assistant
 * Description:       Read-only abilities that let an AI assistant understand how this site is configured.
 * Version:           0.1.0
 * Requires at least: 7.2
 * Requires PHP:      8.1
 * Author:            Indigetal WebCraft
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       indigetal-site-assistant
 * Update URI:        false
 *
 * @package Indigetal\SiteAssistant
 */

defined( 'ABSPATH' ) || exit;

define( 'INDIGETAL_ASSISTANT_VERSION', '0.1.0' );
define( 'INDIGETAL_ASSISTANT_FILE', __FILE__ );
define( 'INDIGETAL_ASSISTANT_DIR', plugin_dir_path( __FILE__ ) );

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'Indigetal\\SiteAssistant\\';
		if ( ! str_starts_with( $class, $prefix ) ) {
			return;
		}
		$file = INDIGETAL_ASSISTANT_DIR . 'includes/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

register_activation_hook( __FILE__, array( \Indigetal\SiteAssistant\Capabilities::class, 'sync' ) );
add_action( 'init', array( \Indigetal\SiteAssistant\Capabilities::class, 'maybe_sync' ) );
add_action( 'wp_abilities_api_categories_init', array( \Indigetal\SiteAssistant\Abilities\Registry::class, 'register_categories' ) );
add_action( 'wp_abilities_api_init', array( \Indigetal\SiteAssistant\Abilities\Registry::class, 'register_abilities' ) );
add_filter( 'mcp_adapter_create_default_server', '__return_false' );
add_action( 'mcp_adapter_init', array( \Indigetal\SiteAssistant\Mcp\Server::class, 'register' ) );
