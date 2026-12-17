<?php
/**
 * Ability: indigetal/inspect-blocks.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Abilities\Review;

use Indigetal\SiteAssistant\Abilities\Ability;
use Indigetal\SiteAssistant\Support\BlockParser;
use Indigetal\SiteAssistant\Support\Redactor;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/** Reads a post's saved block tree. */
final class InspectBlocks extends Ability {

	public function name(): string {
		return 'indigetal/inspect-blocks';
	}

	public function label(): string {
		return __( 'Inspect blocks', 'indigetal-site-assistant' );
	}

	public function description(): string {
		return __( 'Reads a post\'s saved block tree with secret block attributes masked. block_id returns all matches, depth-first. max_depth limits children relative to each returned root; children_truncated marks omitted children with reason max_depth or pattern_depth_limit. A missing post or block returns not_found.', 'indigetal-site-assistant' );
	}

	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'post_id' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'Post id.', 'indigetal-site-assistant' ),
				),
				'block_id' => array(
					'type'        => 'string',
					'minLength'   => 1,
					'description' => __( 'GreenShift block id; returns all matches, depth-first.', 'indigetal-site-assistant' ),
				),
				'max_depth' => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => __( 'Maximum depth relative to each returned root; root is depth 0.', 'indigetal-site-assistant' ),
				),
			),
			'required'             => array( 'post_id' ),
			'additionalProperties' => false,
		);
	}

	public function execute( mixed $input = null ): array|WP_Error {
		$post = get_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( ! $post instanceof WP_Post ) {
			return $this->error( 'not_found', __( 'No post with that id.', 'indigetal-site-assistant' ) );
		}
		$tree = BlockParser::parse( $post->post_content );
		if ( isset( $input['block_id'] ) ) {
			$matches = array();
			$occurrence = 0;
			while ( true ) {
				$node = BlockParser::find_by_id( $tree, (string) $input['block_id'], $occurrence );
				if ( null === $node ) {
					break;
				}
				$matches[] = $node;
				++$occurrence;
			}
			if ( ! $matches ) {
				return $this->error( 'not_found', __( 'No block with that id in this post.', 'indigetal-site-assistant' ) );
			}
			$tree = $matches;
		}
		if ( isset( $input['max_depth'] ) ) {
			$tree = $this->trim_depth( $tree, (int) $input['max_depth'] );
		}
		return array(
			'post_id' => $post->ID,
			'tree'    => $this->label_nodes( $tree ),
		);
	}

	/** Cut child trees at the requested depth, marking nodes with omitted children. */
	private function trim_depth( array $nodes, int $remaining ): array {
		foreach ( $nodes as &$node ) {
			if ( 0 === $remaining && ! empty( $node['inner_blocks'] ) ) {
				$node['inner_blocks'] = array();
				$node['children_truncated'] = true;
				$node['truncation_reason'] = 'max_depth';
			} elseif ( $remaining > 0 ) {
				$node['inner_blocks'] = $this->trim_depth( $node['inner_blocks'], $remaining - 1 );
			}
		}
		unset( $node );
		return $nodes;
	}

	/** Add saved and registered-default labels to a parsed tree. */
	private function label_nodes( array $nodes ): array {
		$registry = \WP_Block_Type_Registry::get_instance();
		foreach ( $nodes as &$node ) {
			$name  = $node['blockName'];
			$attrs = $node['attrs'];
			if ( is_string( $name ) ) {
				$type = $registry->get_registered( $name );
				if ( ! $type ) {
					$node['unregistered'] = true;
				}
				if ( is_array( $attrs ) ) {
					$schema   = $type ? $type->get_attributes() : array();
					$defaults = array();
					foreach ( $schema as $key => $definition ) {
						if ( isset( $definition['default'] ) ) {
							$defaults[ $key ] = $definition['default'];
						}
					}
					$defaults = Redactor::block_attributes( $defaults );
					$labels   = array();
					foreach ( array_unique( array_merge( array_keys( $schema ), array_keys( $attrs ) ) ) as $key ) {
						if ( array_key_exists( $key, $attrs ) ) {
							$labels[ $key ] = array( 'source' => 'saved', 'value' => $attrs[ $key ] );
						} elseif ( isset( $schema[ $key ]['default'] ) ) {
							$labels[ $key ] = array( 'source' => 'schema_default', 'value' => $defaults[ $key ] );
						} else {
							$labels[ $key ] = array( 'source' => 'unset' );
						}
					}
					$node['attrs'] = $labels;
				}
			}
			$node['inner_blocks'] = $this->label_nodes( $node['inner_blocks'] );
		}
		unset( $node );
		return $nodes;
	}
}
