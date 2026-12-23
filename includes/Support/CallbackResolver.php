<?php
/**
 * Resolves stored callables to their source.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Names a callable as WordPress stores it (on a hook or in a registry) and finds the
 * file and start line of its code with Reflection. Nothing is called.
 */
final class CallbackResolver {

	/**
	 * Resolves a stored callable.
	 *
	 * `file` is relative to ABSPATH. `file` and `line` are both null for a PHP built-in,
	 * for a function, class or method that does not exist, and for code outside ABSPATH.
	 * `owner` is read from the absolute path, so it is set even when `file` is null.
	 *
	 * @param mixed $callback Callable as stored.
	 * @return array{kind: string, name: string, file: ?string, line: ?int, owner: string}
	 */
	public static function resolve( mixed $callback ): array {
		[ $kind, $name, $target ] = self::describe( $callback );
		$absolute                 = null;
		$line                     = null;
		if ( null !== $target ) {
			try {
				$ref      = is_array( $target ) ? new \ReflectionMethod( $target[0], $target[1] ) : new \ReflectionFunction( $target );
				$absolute = $ref->getFileName() ?: null;
				$line     = $ref->getStartLine() ?: null;
			} catch ( \ReflectionException ) {
				// The function, class or method does not exist: no source to report.
			}
		}
		$file = null === $absolute ? null : PathGuard::relative( $absolute );
		return array(
			'kind'  => $kind,
			'name'  => $name,
			'file'  => $file,
			'line'  => null === $file ? null : $line,
			'owner' => null === $absolute ? 'other' : self::owner( $absolute ),
		);
	}

	/**
	 * `plugin:<slug>`, `theme:<slug>`, `mu-plugin`, `core` (wp-includes, wp-admin) or `other`
	 * (drop-ins, root files, code outside these folders).
	 */
	private static function owner( string $absolute ): string {
		$path = wp_normalize_path( $absolute );
		foreach ( array( 'plugin' => WP_PLUGIN_DIR, 'theme' => get_theme_root() ) as $type => $dir ) {
			$dir = trailingslashit( wp_normalize_path( $dir ) );
			if ( str_starts_with( $path, $dir ) ) {
				return $type . ':' . basename( explode( '/', substr( $path, strlen( $dir ) ), 2 )[0], '.php' );
			}
		}
		if ( str_starts_with( $path, trailingslashit( wp_normalize_path( WPMU_PLUGIN_DIR ) ) ) ) {
			return 'mu-plugin';
		}
		$file = PathGuard::relative( $path );
		return null !== $file && ( str_starts_with( $file, WPINC . '/' ) || str_starts_with( $file, 'wp-admin/' ) ) ? 'core' : 'other';
	}

	/**
	 * Kind, display name and Reflection target (a function or [class or object, method]).
	 *
	 * @return array{0: string, 1: string, 2: mixed}
	 */
	private static function describe( mixed $callback ): array {
		if ( $callback instanceof \Closure ) {
			return array( 'closure', 'Closure', $callback );
		}
		if ( is_object( $callback ) ) {
			return array( 'invokable', self::class_name( $callback ) . '::__invoke', array( $callback, '__invoke' ) );
		}
		if ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
			$callback = explode( '::', $callback, 2 );
		}
		if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) && is_string( $callback[1] ) && ( is_object( $callback[0] ) || is_string( $callback[0] ) ) ) {
			$kind = is_object( $callback[0] ) ? 'instance_method' : 'static_method';
			return array( $kind, self::class_name( $callback[0] ) . '::' . $callback[1], array( $callback[0], $callback[1] ) );
		}
		if ( is_string( $callback ) ) {
			return array( 'function', $callback, $callback );
		}
		return array( 'unknown', gettype( $callback ), null );
	}

	/**
	 * Class name for display. An anonymous class's runtime name holds a NUL byte and an
	 * absolute path, so it is reported as `class@anonymous`.
	 */
	private static function class_name( object|string $class ): string {
		if ( is_string( $class ) ) {
			return $class;
		}
		return ( new \ReflectionClass( $class ) )->isAnonymous() ? 'class@anonymous' : get_class( $class );
	}
}
