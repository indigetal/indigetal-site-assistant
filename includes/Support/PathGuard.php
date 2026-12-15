<?php
/**
 * Path handling shared by abilities and support classes.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Reports file paths relative to the WordPress root. Step 10 adds the read-code guard here.
 */
final class PathGuard {

	/**
	 * Path relative to ABSPATH, or null when the path is outside it.
	 */
	public static function relative( string $path ): ?string {
		$root = wp_normalize_path( ABSPATH );
		$path = wp_normalize_path( $path );
		return str_starts_with( $path, $root ) ? substr( $path, strlen( $root ) ) : null;
	}
}
