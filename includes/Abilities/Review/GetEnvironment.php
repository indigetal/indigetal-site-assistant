<?php
/**
 * Ability: indigetal/get-environment.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Abilities\Review;

use Indigetal\SiteAssistant\Abilities\Ability;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reports the site, versions, environment, selected constants, caching, plugins and themes.
 */
final class GetEnvironment extends Ability {

	/**
	 * Constants reported by value. Nothing else is read from wp-config.php.
	 */
	private const CONSTANTS = array( 'WP_DEBUG', 'WP_DEBUG_LOG', 'SCRIPT_DEBUG', 'WP_CACHE', 'DISABLE_WP_CRON', 'WP_MEMORY_LIMIT', 'WP_ENVIRONMENT_TYPE' );

	public function name(): string {
		return 'indigetal/get-environment';
	}

	public function label(): string {
		return __( 'Get environment', 'indigetal-site-assistant' );
	}

	public function description(): string {
		return __( 'Returns the site name and URLs, language, timezone, WordPress, PHP and database versions, environment type, debug and cache constants, object and page cache drop-ins, plugins (version, active), must-use plugins, drop-ins, and the active and installed themes. File paths are relative to the WordPress root. Use it first to learn what runs on the site.', 'indigetal-site-assistant' );
	}

	public function execute( mixed $input = null ): array|WP_Error {
		global $wpdb;

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$constants = array();
		foreach ( self::CONSTANTS as $name ) {
			$constants[ $name ] = defined( $name ) ? constant( $name ) : null;
		}

		return array(
			'site'             => array(
				'name'     => get_bloginfo( 'name' ),
				'home'     => get_option( 'home' ),
				'siteurl'  => get_option( 'siteurl' ),
				'language' => get_locale(),
				'timezone' => wp_timezone_string(),
			),
			'versions'         => array(
				'wordpress' => get_bloginfo( 'version' ),
				'php'       => PHP_VERSION,
				'database'  => method_exists( $wpdb, 'db_server_info' ) ? ( $wpdb->db_server_info() ?? '' ) : '',
			),
			'environment_type' => wp_get_environment_type(),
			'constants'        => $constants,
			'cache'            => array(
				'external_object_cache' => (bool) wp_using_ext_object_cache(),
				'advanced_cache_dropin' => file_exists( WP_CONTENT_DIR . '/advanced-cache.php' ),
				'object_cache_dropin'   => file_exists( WP_CONTENT_DIR . '/object-cache.php' ),
			),
			'plugins'          => self::plugin_list( get_plugins(), WP_PLUGIN_DIR, true ),
			'mu_plugins'       => self::plugin_list( get_mu_plugins(), WPMU_PLUGIN_DIR, false ),
			'dropins'          => self::plugin_list( get_dropins(), WP_CONTENT_DIR, false ),
			'themes'           => self::themes(),
		);
	}

	/**
	 * Lists plugins from a get_plugins()-style array.
	 *
	 * @param array  $plugins Plugin data keyed by file relative to $dir.
	 * @param string $dir     Directory the keys are relative to.
	 * @param bool   $regular Regular plugins also get `slug` and `active`.
	 */
	private static function plugin_list( array $plugins, string $dir, bool $regular ): array {
		$list = array();
		foreach ( $plugins as $file => $data ) {
			$item = array(
				'file'    => self::relative( $dir . '/' . $file ),
				'name'    => $data['Name'],
				'version' => $data['Version'],
			);
			if ( $regular ) {
				$item['slug']   = str_contains( $file, '/' ) ? dirname( $file ) : basename( $file, '.php' );
				$item['active'] = is_plugin_active( $file );
			}
			$list[] = $item;
		}
		return $list;
	}

	/**
	 * The active theme with its parent, and every installed theme.
	 */
	private static function themes(): array {
		$theme     = wp_get_theme();
		$parent    = $theme->parent();
		$installed = array();
		foreach ( wp_get_themes() as $stylesheet => $installed_theme ) {
			$installed[] = array(
				'stylesheet' => $stylesheet,
				'name'       => $installed_theme->get( 'Name' ),
				'version'    => $installed_theme->get( 'Version' ),
			);
		}
		return array(
			'active'    => array(
				'stylesheet' => $theme->get_stylesheet(),
				'name'       => $theme->get( 'Name' ),
				'version'    => $theme->get( 'Version' ),
				'parent'     => $parent ? array(
					'template' => $parent->get_stylesheet(),
					'name'     => $parent->get( 'Name' ),
					'version'  => $parent->get( 'Version' ),
				) : null,
			),
			'installed' => $installed,
		);
	}

	/**
	 * Path relative to ABSPATH, or null when the path is outside it.
	 */
	private static function relative( string $path ): ?string {
		$root = wp_normalize_path( ABSPATH );
		$path = wp_normalize_path( $path );
		return str_starts_with( $path, $root ) ? substr( $path, strlen( $root ) ) : null;
	}
}
