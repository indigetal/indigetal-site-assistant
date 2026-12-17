<?php
/** @package Indigetal\SiteAssistant */

namespace Indigetal\SiteAssistant\Support;

defined( 'ABSPATH' ) || exit;

/** Builds the shared saved-block tree. */
final class BlockParser {

	private const PATTERN_MAX_DEPTH = 10;

	/** @return list<array<string, mixed>> */
	public static function parse( string $content ): array {
		return self::nodes( parse_blocks( $content ), array() );
	}

	/** @return array<string, mixed>|null */
	public static function find_by_id( array $nodes, string $id, int $occurrence = 0 ): ?array {
		$found = 0;
		$match = null;
		$walk  = null;
		$walk  = static function ( array $branch ) use ( &$walk, &$found, &$match, $id, $occurrence ): void {
			foreach ( $branch as $node ) {
				$attrs = $node['attrs'] ?? null;
				if ( is_array( $attrs ) && ( $attrs['id'] ?? null ) === $id && $found++ === $occurrence ) {
					$match = $node;
					return;
				}
				$walk( $node['inner_blocks'] ?? array() );
				if ( null !== $match ) {
					return;
				}
			}
		};
		$walk( $nodes );
		return $match;
	}

	/** @return list<array<string, mixed>> */
	private static function nodes( array $blocks, array $parent_path, ?array $source = null, array $source_parent_path = array(), array $visited = array() ): array {
		$nodes = array();
		foreach ( $blocks as $index => $block ) {
			$path  = array_merge( $parent_path, array( (int) $index ) );
			$source_path = array_merge( $source_parent_path, array( (int) $index ) );
			$attrs = $block['attrs'] ?? null;
			$node     = array(
				'path'         => $path,
				'blockName'    => $block['blockName'] ?? null,
				'attrs'        => is_array( $attrs ) ? Redactor::block_attributes( $attrs ) : null,
				'inner_blocks' => self::nodes( (array) ( $block['innerBlocks'] ?? array() ), $path, $source, $source_path, $visited ),
			);
			if ( null !== $source ) {
				$node['source'] = $source + array( 'path' => $source_path );
			}
			$origin = is_array( $attrs['metadata'] ?? null ) ? ( $attrs['metadata']['patternName'] ?? null ) : null;
			if ( is_string( $origin ) ) {
				$node['pattern_origin'] = $origin;
			}
			if ( 'core/block' === $node['blockName'] ) {
				$node = self::expand_reference( $node, $attrs['ref'] ?? null, $visited );
			}
			if ( 'core/pattern' === $node['blockName'] ) {
				$node = self::expand_pattern( $node, $attrs['slug'] ?? null, $visited );
			}
			$nodes[] = $node;
		}
		return $nodes;
	}

	/** Expand registered pattern content with the shared chain guards. */
	private static function expand_pattern( array $node, mixed $slug, array $visited ): array {
		$node['inner_blocks'] = array();
		if ( ! is_string( $slug ) || '' === $slug ) {
			$node['renders_nothing'] = 'no_slug';
			return $node;
		}
		$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( $slug );
		if ( ! $pattern ) {
			$node['renders_nothing'] = 'unregistered_pattern';
			return $node;
		}
		$key = 'pattern:' . $slug;
		if ( in_array( $key, $visited, true ) ) {
			$node['renders_nothing'] = 'cycle';
			return $node;
		}
		if ( count( $visited ) >= self::PATTERN_MAX_DEPTH ) {
			$node['children_truncated'] = true;
			$node['truncation_reason'] = 'pattern_depth_limit';
			return $node;
		}
		$visited[] = $key;
		$node['inner_blocks'] = self::nodes(
			parse_blocks( $pattern['content'] ),
			$node['path'],
			array( 'type' => 'pattern', 'slug' => $slug ),
			array(),
			$visited
		);
		return $node;
	}

	/** Expand a reference once per active chain, with an independent depth limit. */
	private static function expand_reference( array $node, mixed $ref, array $visited ): array {
		$node['inner_blocks'] = array();
		$node = array_merge( $node, self::reference_info( $ref ) );
		if ( isset( $node['renders_nothing'] ) ) {
			return $node;
		}
		$id = $node['pattern']['id'];
		if ( in_array( $id, $visited, true ) ) {
			$node['renders_nothing'] = 'cycle';
			return $node;
		}
		if ( count( $visited ) >= self::PATTERN_MAX_DEPTH ) {
			$node['children_truncated'] = true;
			$node['truncation_reason'] = 'pattern_depth_limit';
			return $node;
		}
		$visited[] = $id;
		$post = get_post( $id );
		$node['overrides'] = self::overrides( $node['attrs'] ?? array(), $post->post_content );
		$node['inner_blocks'] = self::nodes(
			parse_blocks( $post->post_content ),
			$node['path'],
			array( 'type' => 'post', 'id' => $id ),
			array(),
			$visited
		);
		return $node;
	}

	/** Describe override names and empty values without duplicating their values. */
	private static function overrides( array $attrs, string $content ): array {
		$report = Patterns::override_keys( $attrs );
		$blocks = Patterns::overridable_blocks( $content );
		$names = array_column( $blocks, 'name' );
		$data = $attrs[ $report['shape'] ] ?? array();
		$data = is_array( $data ) ? $data : array();
		foreach ( $report['keys'] as &$entry ) {
			$name = $entry['name'];
			$entry['matched'] = in_array( $name, $names, true );
			$values = $data[ $name ] ?? array();
			$legacy = 'overrides' === $report['shape'];
			if ( 'content' === $report['shape'] && is_array( $values ) && isset( $values['values'] ) && is_array( $values['values'] ) && ! wp_is_numeric_array( $values['values'] ) ) {
				$legacy = true;
				$values = $values['values'];
			}
			$entry['empty_attributes'] = array();
			$entry['empty_effects'] = array();
			foreach ( is_array( $values ) ? $values : array() as $key => $value ) {
				if ( '' === $value ) {
					$entry['empty_attributes'][] = (string) $key;
					foreach ( $blocks as $block ) {
						if ( $name !== $block['name'] ) {
							continue;
						}
						$entry['empty_effects'][] = array(
							'attribute' => (string) $key,
							'block'     => $block['block'],
							'effect'    => self::empty_effect( $block['block'], (string) $key, $legacy ),
						);
					}
				}
			}
		}
		unset( $entry );
		return $report;
	}

	/** Explain an empty override conservatively for its specific target. */
	private static function empty_effect( ?string $block, string $attribute, bool $legacy ): string {
		if ( $legacy ) {
			return 'Not applied on the front end until the post is re-saved in the editor.';
		}
		if ( 'greenshift-blocks/element' === $block ) {
			return "Ignored on the front end; the pattern's text shows.";
		}
		$type = is_string( $block ) ? \WP_Block_Type_Registry::get_instance()->get_registered( $block ) : null;
		$schema = $type ? $type->get_attributes() : array();
		$supported = is_string( $block ) ? get_block_bindings_supported_attributes( $block ) : array();
		if ( in_array( $attribute, $supported, true ) && in_array( $schema[ $attribute ]['source'] ?? null, array( 'html', 'rich-text', 'attribute' ), true ) ) {
			return "Front end renders empty; editor shows the pattern's text.";
		}
		return "Front-end effect depends on the block's render callback; not determined.";
	}

	/** Metadata and renderability of a referenced user pattern. */
	private static function reference_info( mixed $ref ): array {
		if ( empty( $ref ) ) {
			return array( 'renders_nothing' => 'no_ref' );
		}
		if ( ! is_numeric( $ref ) ) {
			return array( 'renders_nothing' => 'missing' );
		}
		$post = get_post( (int) $ref );
		$info = array();
		if ( $post && 'wp_block' === $post->post_type ) {
			$info['pattern'] = array(
				'id'          => $post->ID,
				'title'       => $post->post_title,
				'status'      => $post->post_status,
				'sync_status' => Patterns::sync_status( $post->ID ),
			);
		}
		$reason = Patterns::renders_nothing( (int) $ref );
		if ( null !== $reason ) {
			$info['renders_nothing'] = $reason;
		}
		return $info;
	}
}
