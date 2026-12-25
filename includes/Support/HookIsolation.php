<?php
/**
 * Reports the callbacks attached to hooks that a simulated request leaves out.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Support;

defined( 'ABSPATH' ) || exit;

/** Lists the callbacks on a hook with the source of each, and can take hooks out of use for a while. */
final class HookIsolation {

	/**
	 * @param array<string, list<array>>   $detached Callbacks removed from each hook, as callbacks() lists them.
	 * @param array<string, \WP_Hook|null> $saved    The removed hook objects; null where there was none.
	 */
	private function __construct( public readonly array $detached, private array $saved ) {}

	/**
	 * The callbacks on one hook, in the order WordPress runs them. A hook with none gives `[]`.
	 *
	 * The listed callbacks are not called and $wp_filter is not changed. Finding a callback's
	 * owner calls get_theme_root(), which applies the `theme_root` filter.
	 *
	 * @return list<array{priority: int, kind: string, name: string, file: ?string, line: ?int, owner: string}>
	 */
	public static function callbacks( string $hook ): array {
		$registered = $GLOBALS['wp_filter'][ $hook ] ?? null;
		$items      = array();
		foreach ( $registered instanceof \WP_Hook ? $registered->callbacks : array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$items[] = array( 'priority' => $priority ) + CallbackResolver::resolve( $callback['function'] );
			}
		}
		return $items;
	}

	/**
	 * The callbacks() list of each named hook. A hook with none has an empty list.
	 *
	 * @return array<string, list<array>>
	 */
	public static function callbacks_by_hook( array $hooks ): array {
		$lists = array();
		foreach ( $hooks as $hook ) {
			$lists[ $hook ] = self::callbacks( $hook );
		}
		return $lists;
	}

	/**
	 * Removes every callback from the named hooks until restore(), which the caller runs in `finally`.
	 *
	 * Restore overlapping isolations in reverse order. A callback added to one of these hooks in
	 * the meantime can run, and is dropped by restore(). Callbacks on the `all` hook still run.
	 */
	public static function detach( array $hooks ): self {
		// Listed before anything is saved or removed: listing can throw, or add callbacks.
		$detached = self::callbacks_by_hook( $hooks );
		$saved    = array();
		foreach ( $hooks as $hook ) {
			$saved[ $hook ] = $GLOBALS['wp_filter'][ $hook ] ?? null;
		}
		foreach ( $hooks as $hook ) {
			unset( $GLOBALS['wp_filter'][ $hook ] );
		}
		return new self( $detached, $saved );
	}

	/** Puts the original hook objects back. A second call does nothing. */
	public function restore(): void {
		foreach ( $this->saved as $hook => $registered ) {
			if ( null === $registered ) {
				unset( $GLOBALS['wp_filter'][ $hook ] );
			} else {
				$GLOBALS['wp_filter'][ $hook ] = $registered;
			}
		}
		$this->saved = array();
	}
}
