<?php
/**
 * Shared reading of user patterns (`wp_block`): sync status and pattern overrides.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Pattern facts used by list-registry, inspect-blocks and search-usage.
 */
final class Patterns {

	public const SYNC_META        = 'wp_pattern_sync_status';
	public const OVERRIDES_SOURCE = 'core/pattern-overrides';

	/**
	 * Sync status of a `wp_block` post: 'synced' when the meta is absent or empty,
	 * 'unsynced', or any other stored value (for example 'partial') returned raw.
	 */
	public static function sync_status( int $post_id ): string {
		$stored = (string) get_post_meta( $post_id, self::SYNC_META, true );
		return '' === $stored ? 'synced' : $stored;
	}

	/**
	 * Whether a status from sync_status() renders as synced. Only 'unsynced' is not,
	 * which is how the editor treats a stored 'partial' or other value.
	 */
	public static function is_synced( string $status ): bool {
		return 'unsynced' !== $status;
	}

	/**
	 * Blocks, at any depth, that have a `metadata.name` and any binding whose source is
	 * `core/pattern-overrides` (the `__default` form or a per-attribute binding).
	 *
	 * @return list<array{name: string, block: string|null}>
	 */
	public static function overridable_blocks( string $content ): array {
		$found = array();
		self::walk( parse_blocks( $content ), $found );
		return $found;
	}

	/**
	 * Override key names and attribute names saved on a `core/block` instance, never the values.
	 * Mirrors render_block_core_block(): `content` (unwrapping a legacy associative `values`),
	 * else the legacy `overrides` attribute, read without unwrapping.
	 *
	 * @param array $attrs The `core/block` instance's saved attributes.
	 * @return array{shape: string, values_wrapper: bool, keys: list<array{name: string, attributes: list<string>}>}
	 */
	public static function override_keys( array $attrs ): array {
		$shape = isset( $attrs['content'] ) ? 'content' : ( isset( $attrs['overrides'] ) ? 'overrides' : 'none' );
		$data  = 'none' === $shape ? array() : $attrs[ $shape ];
		$found = array(
			'shape'          => $shape,
			'values_wrapper' => false,
			'keys'           => array(),
		);
		foreach ( is_array( $data ) ? $data : array() as $name => $entry ) {
			if ( 'content' === $shape && is_array( $entry ) && isset( $entry['values'] ) && is_array( $entry['values'] ) && ! wp_is_numeric_array( $entry['values'] ) ) {
				$entry                   = $entry['values'];
				$found['values_wrapper'] = true;
			}
			$found['keys'][] = array(
				'name'       => (string) $name,
				'attributes' => is_array( $entry ) ? array_map( 'strval', array_keys( $entry ) ) : array(),
			);
		}
		return $found;
	}

	/**
	 * Why a synced use (`core/block` with this `ref`) renders nothing, or null when it renders.
	 * Uses render_block_core_block()'s own tests, in its order; re-entry is a render-chain check.
	 */
	public static function renders_nothing( mixed $ref ): ?string {
		if ( empty( $ref ) ) {
			return 'no_ref';
		}
		$post = get_post( $ref );
		if ( ! $post ) {
			return 'missing';
		}
		if ( 'wp_block' !== $post->post_type ) {
			return 'not_wp_block';
		}
		if ( 'publish' !== $post->post_status ) {
			return 'not_published';
		}
		return empty( $post->post_password ) ? null : 'password_protected';
	}

	/**
	 * Collects overridable blocks from a parsed block list and its inner blocks.
	 */
	private static function walk( array $blocks, array &$found ): void {
		foreach ( $blocks as $block ) {
			$metadata = $block['attrs']['metadata'] ?? null;
			if ( is_array( $metadata ) && ! empty( $metadata['name'] ) && is_string( $metadata['name'] )
				&& self::has_override_binding( $metadata['bindings'] ?? null ) ) {
				$found[] = array(
					'name'  => $metadata['name'],
					'block' => $block['blockName'] ?? null,
				);
			}
			self::walk( (array) ( $block['innerBlocks'] ?? array() ), $found );
		}
	}

	/**
	 * Whether any binding entry has source `core/pattern-overrides`. Malformed shapes are false.
	 */
	private static function has_override_binding( mixed $bindings ): bool {
		if ( ! is_array( $bindings ) ) {
			return false;
		}
		foreach ( $bindings as $binding ) {
			if ( is_array( $binding ) && self::OVERRIDES_SOURCE === ( $binding['source'] ?? null ) ) {
				return true;
			}
		}
		return false;
	}
}
