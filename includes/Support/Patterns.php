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
	 * @return list<array{path: list<int>, types: list<string>, override_keys?: array}> Synced uses add override_keys(); marked copies add drift() fields when an origin is given.
	 */
	public static function find_uses( string $content, int|string $target, ?array $origin = null ): array {
		$found = array();
		self::walk_uses( parse_blocks( $content ), $target, array(), $found, $origin );
		return $found;
	}

	/** Confirm pattern uses in candidate rows and build saved-post hits. */
	public static function confirm_usage( array $candidates, int|string $target, ?array $origin = null ): array {
		$hits = array();
		foreach ( $candidates as $row ) {
			$uses = self::find_uses( $row->post_content, $target, $origin );
			if ( ! $uses ) {
				continue;
			}
			$hit = array(
				'id'          => (int) $row->ID,
				'post_type'   => $row->post_type,
				'post_status' => $row->post_status,
				'title'       => $row->post_title,
				'occurrences' => (int) count( $uses ),
				'uses'        => $uses,
				'type_counts' => self::type_counts( $uses ),
			);
			if ( 'revision' === $row->post_type ) {
				$hit['parent'] = (int) $row->post_parent;
			}
			$hits[] = $hit;
		}
		return $hits;
	}

	/** Count each usage type across confirmed uses. */
	private static function type_counts( array $uses ): array {
		$type_counts = array( 'synced_use' => 0, 'marked_copy' => 0, 'pattern_block' => 0 );
		foreach ( $uses as $use ) {
			foreach ( $use['types'] as $type ) {
				++$type_counts[ $type ];
			}
		}
		return $type_counts;
	}

	/**
	 * Use counts for many patterns in one pass: post content per classification (as type_counts()) and block widget uses per block (`widget_block`, as occurrences).
	 * Map keys follow PHP array-key rules (a numeric slug such as "123" becomes int 123), so look counts up by the item's own id or name.
	 *
	 * @return array{ids: array<int, array<string, int>>, slugs: array<int|string, array<string, int>>}
	 */
	public static function usage_counts( array $ids, array $slugs, array $posts, array $widgets ): array {
		$zero   = array( 'synced_use' => 0, 'marked_copy' => 0, 'pattern_block' => 0, 'widget_block' => 0 );
		$counts = array(
			'ids'   => array_fill_keys( $ids, $zero ),
			'slugs' => array_fill_keys( $slugs, $zero ),
		);
		foreach ( $posts as $content ) {
			self::count_uses( parse_blocks( $content ), $counts, false );
		}
		foreach ( $widgets as $content ) {
			self::count_uses( parse_blocks( $content ), $counts, true );
		}
		return $counts;
	}

	/** Add each block's uses of the requested targets at any depth; candidates come from the block, classify_use() confirms them. */
	private static function count_uses( array $blocks, array &$counts, bool $widget ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$attrs  = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$marker = is_array( $attrs['metadata'] ?? null ) ? ( $attrs['metadata']['patternName'] ?? null ) : null;
			$ids    = is_int( $attrs['ref'] ?? null ) ? array( $attrs['ref'] ) : array();
			if ( is_string( $marker ) && str_starts_with( $marker, 'core/block/' ) ) {
				$ids[] = (int) substr( $marker, 11 );
			}
			$slugs = array_filter( array( $marker, $attrs['slug'] ?? null ), 'is_string' );
			foreach ( array( 'ids' => array_unique( $ids ), 'slugs' => array_unique( $slugs ) ) as $map => $targets ) {
				foreach ( $targets as $target ) {
					$types = isset( $counts[ $map ][ $target ] ) ? self::classify_use( $block, $target ) : array();
					if ( $widget && $types ) {
						++$counts[ $map ][ $target ]['widget_block'];
					}
					foreach ( $widget ? array() : $types as $type ) {
						++$counts[ $map ][ $target ][ $type ];
					}
				}
			}
			$children = $block['innerBlocks'] ?? null;
			if ( is_array( $children ) ) {
				self::count_uses( $children, $counts, $widget );
			}
		}
	}

	/**
	 * Saved content for usage_counts(), read once: post content outside revisions, trash and auto-draft (keep in step with search-usage's
	 * content_candidates()) prefiltered on the prefix of every usage_needles() form, and widget_contents() as returned. Null when a read fails.
	 *
	 * @return array{posts: list<string>, widgets: array{stored: bool, malformed: bool, skipped: int, contents: array<int, string>}}|null
	 */
	public static function usage_contents(): ?array {
		global $wpdb;
		$sql = $wpdb->prepare(
			"SELECT post_content FROM {$wpdb->posts}
			WHERE ( post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s )
			AND post_status NOT IN (%s, %s)
			AND post_type <> %s
			ORDER BY ID ASC",
			'%' . $wpdb->esc_like( '"ref":' ) . '%',
			'%' . $wpdb->esc_like( '"patternName":"' ) . '%',
			'%' . $wpdb->esc_like( 'wp:pattern {"slug":"' ) . '%',
			'trash',
			'auto-draft',
			'revision'
		);
		$previous = $wpdb->suppress_errors( true );
		try {
			$count = $wpdb->query( $sql );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
		if ( false === $count ) {
			return null;
		}
		$posts   = wp_list_pluck( $wpdb->last_result, 'post_content' );
		$widgets = self::widget_contents();
		return null === $widgets ? null : array(
			'posts'   => array_values( $posts ),
			'widgets' => $widgets,
		);
	}

	/**
	 * Read stored block widget instances (option widget_block, not placement), bypassing option filters and caches.
	 *
	 * @return array{stored: bool, malformed: bool, skipped: int, contents: array<int, string>}|null Null when the query fails.
	 */
	public static function widget_contents(): ?array {
		global $wpdb;
		$sql = $wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE BINARY option_name = BINARY %s",
			'widget_block'
		);
		$previous = $wpdb->suppress_errors( true );
		try {
			$count = $wpdb->query( $sql );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
		if ( false === $count ) {
			return null;
		}
		$result = array(
			'stored'    => $count > 0,
			'malformed' => false,
			'skipped'   => 0,
			'contents'  => array(),
		);
		if ( ! $result['stored'] ) {
			return $result;
		}
		$raw = $wpdb->last_result[0]->option_value;
		$value = is_serialized( $raw ) ? @unserialize( trim( $raw ), array( 'allowed_classes' => false ) ) : $raw; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- maybe_unserialize() without classes.
		if ( ! is_array( $value ) ) {
			$result['malformed'] = true;
			return $result;
		}
		foreach ( $value as $number => $instance ) {
			if ( '_multiwidget' === $number || '__i__' === $number ) {
				continue;
			}
			$content = is_array( $instance ) ? ( $instance['content'] ?? null ) : null;
			if ( ! is_int( $number ) || ! is_string( $content ) ) {
				++$result['skipped'];
				continue;
			}
			$result['contents'][ $number ] = $content;
		}
		return $result;
	}

	/** Confirm pattern uses in stored block widget contents (from widget_contents()), keyed by instance number. */
	public static function widget_usage( array $contents, int|string $target, ?array $origin = null ): array {
		$hits = array();
		foreach ( $contents as $number => $content ) {
			$uses = self::find_uses( $content, $target, $origin );
			if ( ! $uses ) {
				continue;
			}
			$hits[] = array(
				'id'          => 'widget_block:' . $number,
				'widget_id'   => 'block-' . $number,
				'occurrences' => count( $uses ),
				'uses'        => $uses,
				'type_counts' => self::type_counts( $uses ),
			);
		}
		return $hits;
	}

	/**
	 * Compare a marked copy with its pattern's top-level block (`block`), or pass on why it cannot be (`reason`).
	 * Attributes as stored, without metadata, redacted on both sides; inner blocks by ordered names (`inner_blocks`).
	 */
	public static function drift( array $block, array $origin ): array {
		if ( isset( $origin['reason'] ) ) {
			return array(
				'matches_origin' => null,
				'reason'         => (string) $origin['reason'],
			);
		}
		$copy   = self::compared_attrs( $block );
		$source = self::compared_attrs( $origin['block'] );
		$keys   = array();
		foreach ( array_keys( $copy + $source ) as $key ) {
			if ( ! array_key_exists( $key, $copy ) || ! array_key_exists( $key, $source ) || $copy[ $key ] !== $source[ $key ] ) {
				$keys[] = (string) $key;
			}
		}
		if ( self::inner_names( $block ) !== self::inner_names( $origin['block'] ) ) {
			$keys[] = 'inner_blocks';
		}
		return array(
			'matches_origin' => array() === $keys,
			'differing_keys' => $keys,
		);
	}

	/** Saved attributes as drift() compares them: no metadata, block-attribute redaction, nested keys sorted. */
	private static function compared_attrs( array $block ): array {
		$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		unset( $attrs['metadata'] );
		return self::canonical( Redactor::block_attributes( $attrs ) );
	}

	/** Sort the keys of associative arrays at any depth; lists keep their order. */
	private static function canonical( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$value = array_map( self::canonical( ... ), $value );
		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}
		return $value;
	}

	/** Inner block names in order, for drift()'s count-and-names comparison. */
	private static function inner_names( array $block ): array {
		return array_map( static fn( mixed $inner ): mixed => is_array( $inner ) ? ( $inner['blockName'] ?? null ) : null, (array) ( $block['innerBlocks'] ?? array() ) );
	}

	/**
	 * The pattern's one top-level block for drift(), a reason there is none, or null when the stored read fails.
	 * An ID reads its stored wp_block row; a slug reads registered content, including blocks hooked now. N skips whitespace-only freeform.
	 */
	public static function origin_block( int|string $target ): ?array {
		if ( is_int( $target ) ) {
			$content = self::stored_pattern_content( $target );
			if ( false === $content ) {
				return null;
			}
		} else {
			$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( $target );
			$content = null === $pattern ? null : (string) $pattern['content'];
		}
		if ( null === $content ) {
			return array( 'reason' => 'pattern_missing' );
		}
		$blocks = array();
		foreach ( parse_blocks( trim( $content ) ) as $block ) {
			if ( null === $block['blockName'] && '' === trim( $block['innerHTML'] ) ) {
				continue;
			}
			$blocks[] = $block;
		}
		if ( 1 !== count( $blocks ) ) {
			return array( 'reason' => sprintf( 'pattern has %d top-level blocks', count( $blocks ) ) );
		}
		return array( 'block' => $blocks[0] );
	}

	/** Stored content of a wp_block outside trash and auto-draft: null when there is none, false when the query fails. */
	private static function stored_pattern_content( int $id ): string|false|null {
		global $wpdb;
		$sql = $wpdb->prepare(
			"SELECT post_content FROM {$wpdb->posts} WHERE ID = %d AND post_type = %s AND post_status NOT IN (%s, %s)",
			$id,
			'wp_block',
			'trash',
			'auto-draft'
		);
		$previous = $wpdb->suppress_errors( true );
		try {
			$count = $wpdb->query( $sql );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
		if ( false === $count ) {
			return false;
		}
		return $count > 0 ? (string) $wpdb->last_result[0]->post_content : null;
	}

	/** Collect classified raw blocks in depth-first order, retaining their paths. */
	private static function walk_uses( array $blocks, int|string $target, array $parent_path, array &$found, ?array $origin = null ): void {
		foreach ( $blocks as $index => $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$path = array_merge( $parent_path, array( (int) $index ) );
			$types = self::classify_use( $block, $target );
			if ( $types ) {
				$use = array(
					'path'  => $path,
					'types' => $types,
				);
				if ( in_array( 'synced_use', $types, true ) ) {
					$use['override_keys'] = self::override_keys( $block['attrs'] );
				}
				if ( null !== $origin && in_array( 'marked_copy', $types, true ) ) {
					$use += self::drift( $block, $origin );
				}
				$found[] = $use;
			}
			$children = $block['innerBlocks'] ?? null;
			if ( is_array( $children ) ) {
				self::walk_uses( $children, $target, $path, $found, $origin );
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
