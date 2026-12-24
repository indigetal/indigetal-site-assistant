<?php
/**
 * Path handling shared by abilities and support classes.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Support;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reports file paths relative to the WordPress root, and decides which code files
 * read-code and grep-code may open.
 */
final class PathGuard {

	/**
	 * Folders that may be read, relative to the real WordPress root.
	 */
	private const FOLDERS = array( 'wp-content/plugins', 'wp-content/themes', 'wp-includes', 'wp-admin' );

	/**
	 * File extensions that may be read, lowercase.
	 */
	private const TYPES = array( 'php', 'js', 'json', 'css', 'html', 'txt', 'md' );

	/**
	 * Largest file that may be read: 2 MB.
	 */
	public const MAX_BYTES = 2097152;

	/**
	 * Path relative to ABSPATH, or null when the path is outside it.
	 */
	public static function relative( string $path ): ?string {
		$root = wp_normalize_path( ABSPATH );
		$path = wp_normalize_path( $path );
		return str_starts_with( $path, $root ) ? substr( $path, strlen( $root ) ) : null;
	}

	/**
	 * The real WordPress root and the real uploads folder (null when it does not exist), for
	 * resolve(). Work it out once and pass it to every resolve() call of one walk, so the
	 * `upload_dir` filter and these realpath calls run once, not once per file.
	 *
	 * @return array{root: string, uploads: ?string}
	 */
	public static function context(): array {
		$uploads = realpath( wp_upload_dir( null, false )['basedir'] );
		return array(
			'root'    => wp_normalize_path( (string) realpath( ABSPATH ) ),
			'uploads' => false === $uploads ? null : wp_normalize_path( $uploads ),
		);
	}

	/**
	 * Resolves a path relative to the WordPress root with realpath (so `..` and symlinks are
	 * followed first) and checks it against the allowed folders, the uploads exclusion and,
	 * for files, the name, type, size and readability rules. The folders are literal paths
	 * under the real root; a symlinked plugin or theme folder that points elsewhere is denied.
	 *
	 * @param string $path      Path relative to the WordPress root; a leading slash is ignored.
	 * @param bool   $directory Whether a directory is accepted. Directories get no file checks.
	 * @param ?array $context   From context(); worked out here when omitted.
	 * @return array{absolute: string, path: string}|WP_Error Real path and its path relative to the root,
	 *                                                       or `indigetal_assistant_path_denied`.
	 */
	public static function resolve( string $path, bool $directory = false, ?array $context = null ): array|WP_Error {
		$context ??= self::context();
		$root      = $context['root'];
		$real = str_contains( $path, "\0" ) ? false : realpath( $root . '/' . ltrim( $path, '/' ) );
		if ( false === $real ) {
			return self::deny( $path, 'missing', __( 'The path does not exist.', 'indigetal-site-assistant' ) );
		}
		$real   = wp_normalize_path( $real );
		$inside = static fn( string $folder ): bool => str_starts_with( $real . '/', $folder . '/' );
		if ( ! array_filter( self::FOLDERS, static fn( string $folder ): bool => $inside( $root . '/' . $folder ) ) ) {
			return self::deny( $path, 'outside', __( 'Only files under wp-content/plugins, wp-content/themes, wp-includes and wp-admin can be read; must-use plugins cannot.', 'indigetal-site-assistant' ) );
		}
		// A missing uploads folder holds no files, so the rule is skipped when it is null.
		if ( null !== $context['uploads'] && $inside( $context['uploads'] ) ) {
			return self::deny( $path, 'uploads', __( 'Files in the uploads folder cannot be read.', 'indigetal-site-assistant' ) );
		}
		$resolved = array(
			'absolute' => $real,
			'path'     => substr( $real, strlen( $root ) + 1 ),
		);
		if ( is_dir( $real ) ) {
			return $directory ? $resolved : self::deny( $path, 'directory', __( 'The path is a directory; give a file.', 'indigetal-site-assistant' ) );
		}
		if ( 0 === strcasecmp( basename( $real ), 'wp-config.php' ) ) {
			return self::deny( $path, 'wp_config', __( 'wp-config.php is never read.', 'indigetal-site-assistant' ) );
		}
		if ( ! in_array( strtolower( pathinfo( $real, PATHINFO_EXTENSION ) ), self::TYPES, true ) ) {
			return self::deny( $path, 'type', __( 'Only .php, .js, .json, .css, .html, .txt and .md files can be read.', 'indigetal-site-assistant' ) );
		}
		if ( filesize( $real ) > self::MAX_BYTES ) {
			return self::deny( $path, 'size', __( 'The file is larger than 2 MB.', 'indigetal-site-assistant' ) );
		}
		if ( ! is_readable( $real ) ) {
			return self::deny( $path, 'unreadable', __( 'The file is not readable.', 'indigetal-site-assistant' ) );
		}
		return $resolved;
	}

	/**
	 * Denial with the input path and a reason slug in the error data.
	 */
	private static function deny( string $path, string $reason, string $message ): WP_Error {
		$data = array(
			'path'   => $path,
			'reason' => $reason,
		);
		return new WP_Error( 'indigetal_assistant_path_denied', $message, $data );
	}
}
