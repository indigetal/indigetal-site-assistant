<?php
/** @package Indigetal\SiteAssistant */

namespace Indigetal\SiteAssistant\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Stands in for a hook's WP_Hook, so that one function decides a filter's result after every callback.
 */
final class SealedHook {

	/** Not empty: core drops a hook without callbacks. The real ones are in $hook. */
	public array $callbacks = array( 10 => array() );

	/** Final functions that started and have not returned: those that threw, once $callback has ended. */
	private int $unfinished = 0;

	private function __construct( private \WP_Hook $hook, private ?\Closure $final ) {}

	/**
	 * Runs $callback in HookIsolation::contain() with filters sealed. Throws if a seal is gone at the end, or a final function threw, even if other code caught that. Do not nest, or seal `all`.
	 * @param array<string, \Closure> $finals By hook: gets the filtered value and the filter's arguments, returns the result.
	 */
	public static function run( array $finals, callable $callback ): mixed {
		return HookIsolation::contain( static function () use ( $finals, $callback ): mixed {
			$seals = array();
			foreach ( $finals as $name => $final ) {
				$seals[ $name ] = new self( $GLOBALS['wp_filter'][ $name ] ?? new \WP_Hook(), $final );
			}
			$GLOBALS['wp_filter'] = $seals + $GLOBALS['wp_filter'];
			try {
				$result = $callback();
				foreach ( $seals as $name => $seal ) {
					if ( $seal->unfinished || ( $GLOBALS['wp_filter'][ $name ] ?? null ) !== $seal ) {
						throw new \RuntimeException( "The seal on $name was removed, or its final function threw." );
					}
				}
				return $result;
			} finally {
				foreach ( $seals as $name => $seal ) {
					if ( ( $GLOBALS['wp_filter'][ $name ] ?? null ) === $seal ) {
						$GLOBALS['wp_filter'][ $name ] = $seal->hook;
					}
					$seal->final     = null; // Other code may have kept the seal: from now on it only passes through.
					$seal->callbacks = &$seal->hook->callbacks;
				}
			}
		} );
	}

	public function apply_filters( mixed $value, array $args ): mixed {
		$value = $this->hook->apply_filters( $value, $args );
		if ( $this->final ) {
			++$this->unfinished;
			$value = ( $this->final )( $value, $args );
			--$this->unfinished;
		}
		return $value;
	}

	public function has_filters(): bool {
		return $this->final || $this->hook->has_filters();
	}

	public function __call( string $method, array $args ): mixed {
		if ( $this->final && ! $this->hook->callbacks ) {
			$this->hook = new \WP_Hook(); // As core does with an emptied hook.
		}
		return $this->hook->$method( ...$args );
	}
}
