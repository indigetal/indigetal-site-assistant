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
	 * Build literal candidate needles for a resolved pattern ID or slug.
	 *
	 * @return list<string> Literal needles; SQL callers must escape them for LIKE.
	 */
	public static function usage_needles( int|string $target ): array {
		if ( is_int( $target ) ) {
			if ( $target < 0 ) {
				throw new \InvalidArgumentException( 'Pattern ID must be nonnegative.' );
			}
			return array( '"ref":' . $target, '"patternName":"core/block/' . $target . '"' );
		}
		if ( '' === $target ) {
			throw new \InvalidArgumentException( 'Pattern slug must not be empty.' );
		}
		$marker = serialize_block_attributes( array( 'patternName' => $target ) );
		$slug = serialize_block_attributes( array( 'slug' => $target ) );
		if ( ! str_starts_with( $marker, '{"patternName":"' ) || ! str_ends_with( $marker, '"}' )
			|| ! str_starts_with( $slug, '{"slug":"' ) || ! str_ends_with( $slug, '"}' ) ) {
			throw new \LogicException( 'Could not serialize pattern slug.' );
		}
		return array( substr( $marker, 1, -1 ), 'wp:pattern ' . substr( $slug, 0, -1 ) );
	}

	/**
	 * Classify one raw parse_blocks() block against a resolved pattern ID or slug.
	 *
	 * An ID matches integer refs and core/block/{id} markers; a slug matches
	 * pattern blocks and markers by exact string comparison.
	 *
	 * @return list<string> Applicable usage types, in classification order.
	 */
	public static function classify_use( array $block, int|string $target ): array {
		$attrs = $block['attrs'] ?? null;
		$attrs = is_array( $attrs ) ? $attrs : array();
		$metadata = $attrs['metadata'] ?? null;
		$metadata = is_array( $metadata ) ? $metadata : array();
		$name = $block['blockName'] ?? null;
		$marker = $metadata['patternName'] ?? null;
		$uses = array();

		if ( is_int( $target ) ) {
			if ( 'core/block' === $name && $target === ( $attrs['ref'] ?? null ) ) {
				$uses[] = 'synced_use';
			}
			if ( 'core/block/' . $target === $marker ) {
				$uses[] = 'marked_copy';
			}
		} else {
			if ( $target === $marker ) {
				$uses[] = 'marked_copy';
			}
			if ( 'core/pattern' === $name && $target === ( $attrs['slug'] ?? null ) ) {
				$uses[] = 'pattern_block';
			}
		}
		return $uses;
	}

	/**
	 * Find pattern uses in saved content without expanding referenced patterns.
	 *
	 * @return list<array{path: list<int>, types: list<string>}>
	 */
	public static function find_uses( string $content, int|string $target ): array {
		$found = array();
		self::walk_uses( parse_blocks( $content ), $target, array(), $found );
		return $found;
	}

	/** Confirm pattern uses in candidate rows and build saved-post hits. */
	public static function confirm_usage( array $candidates, int|string $target ): array {
		$hits = array();
		foreach ( $candidates as $row ) {
			$uses = self::find_uses( $row->post_content, $target );
			if ( ! $uses ) {
				continue;
			}
			$type_counts = array( 'synced_use' => 0, 'marked_copy' => 0, 'pattern_block' => 0 );
			foreach ( $uses as $use ) {
				foreach ( $use['types'] as $type ) {
					++$type_counts[ $type ];
				}
			}
			$hit = array(
				'id'          => (int) $row->ID,
				'post_type'   => $row->post_type,
				'post_status' => $row->post_status,
				'title'       => $row->post_title,
				'occurrences' => (int) count( $uses ),
				'uses'        => $uses,
				'type_counts' => $type_counts,
			);
			if ( 'revision' === $row->post_type ) {
				$hit['parent'] = (int) $row->post_parent;
			}
			$hits[] = $hit;
		}
		return $hits;
	}

	/** Collect classified raw blocks in depth-first order, retaining their paths. */
	private static function walk_uses( array $blocks, int|string $target, array $parent_path, array &$found ): void {
		foreach ( $blocks as $index => $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$path = array_merge( $parent_path, array( (int) $index ) );
			$types = self::classify_use( $block, $target );
			if ( $types ) {
				$found[] = array(
					'path'  => $path,
					'types' => $types,
				);
			}
			$children = $block['innerBlocks'] ?? null;
			if ( is_array( $children ) ) {
				self::walk_uses( $children, $target, $path, $found );
			}
		}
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
