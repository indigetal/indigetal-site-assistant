<?php
/**
 * Ability: indigetal/inspect-blocks.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Abilities\Review;

use Indigetal\SiteAssistant\Abilities\Ability;
use Indigetal\SiteAssistant\Support\BlockParser;
use Indigetal\SiteAssistant\Support\GreenShift\Bindings;
use Indigetal\SiteAssistant\Support\GreenShift\GridPreparation;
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
		return __( 'Reads a post\'s saved block tree with secret block attributes masked. greenshift_render_default marks a setting that is not saved and gets its value from GreenShift\'s code; defaults_unverified means that GreenShift Query\'s version differs from the one those values were copied from. html_not_checked marks a setting that is not saved and that the block keeps in its HTML, if it has a value: this ability did not read that HTML, so use indigetal/get-object for the raw content of the post or synced pattern in which the block is saved. renders_as is what WordPress uses instead of a saved value that the block\'s schema rejects, before block bindings and other changes made while the page is built. block_id returns all matches, depth-first. max_depth limits children relative to each returned root; children_truncated marks omitted children with reason max_depth or pattern_depth_limit. greenshift_bindings lists the names of the fields, options and other stored keys that a GreenShift block reads, never their values: kind is what is read, key the name to look up (null if none is usable, or if it is withheld, as for remote_request) and attribute the setting it comes from. In its extra, gate names the GreenShift check that applies to the key, not its result, and source latest_item means the current post, not the newest one. A block without greenshift_bindings can still be dynamic: not every setting is covered. To learn whether GreenShift allows a name, whether Meta Box knows it, whose value it is and what the other codes in extra mean, use indigetal/greenshift-bindings. For a query grid (greenshift-blocks/querygrid) or advanced listing (greenshift-blocks/advanced-listing), saved settings such as the name of its data_source do not show which posts it lists; to check its query on a page, use indigetal/greenshift-query with that page\'s url. A missing post or block returns not_found.', 'indigetal-site-assistant' );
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
		$tree = self::add_bindings( BlockParser::parse( $post->post_content ), array() );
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
		$result = array(
			'post_id' => $post->ID,
			'tree'    => $this->label_nodes( $tree ),
		);
		array_walk_recursive( $result, static function ( mixed &$value ): void { // A saved 1e999 becomes INF, which JSON cannot hold.
			$value = is_float( $value ) && ! is_finite( $value ) ? '[number out of range: ' . var_export( $value, true ) . ']' : $value;
		} );
		return $result;
	}

	/** Add what each GreenShift block reads. Runs on the whole tree, before it is filtered, cut or labeled: a binding depends on the repeater around the block. No key if none was found, because an empty list would look like proof. */
	private static function add_bindings( array $nodes, array $repeater ): array {
		foreach ( $nodes as &$node ) {
			$bindings = Bindings::extract( $node, $repeater );
			if ( $bindings ) {
				$node['greenshift_bindings'] = array_map( static fn( array $binding ): array => array_diff_key( $binding, array( 'path' => true, 'block' => true, 'gs_id' => true ) ), $bindings );
			}
			$node['inner_blocks'] = self::add_bindings( $node['inner_blocks'], Bindings::inner_repeater( $node, $repeater ) );
		}
		unset( $node );
		return $nodes;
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

	/** Add saved, registered-default and GreenShift render-default labels to a parsed tree. */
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
					$render   = array();
					if ( $type && in_array( $name, array( 'greenshift-blocks/querygrid', GridPreparation::LISTING ), true ) ) {
						$prepared = GridPreparation::build_args( array( 'blockName' => $name, 'attrs' => array() ) );
						$prepared = is_wp_error( $prepared ) ? array( 'render_defaults_error' => $prepared->get_error_message() ) : $prepared;
						// Null is GreenShift's own value for some unsaved settings: its default does not apply to those.
						$render = array_filter( $prepared['build_args'] ?? array(), static fn( mixed $value ): bool => null !== $value );
						$node  += array_diff_key( $prepared, array( 'build_args' => true ) );
					}
					$unsaved = static fn( int|string $key ): array => match ( true ) {
						isset( $schema[ $key ]['default'] ) => array( 'source' => 'schema_default', 'value' => $defaults[ $key ] ),
						isset( $render[ $key ] ) => array( 'source' => 'greenshift_render_default', 'value' => $render[ $key ] ),
						default => array( 'source' => 'unset' ),
					};
					// Kept in the block's HTML, not in its settings. The schema of core/html does not say so. renders_as must not use this: WordPress does not read the HTML either.
					$in_html = static fn( int|string $key ): bool => isset( $schema[ $key ]['source'] ) ? 'meta' !== $schema[ $key ]['source'] : 'core/html' === $name && 'content' === $key;
					foreach ( array_unique( array_merge( array_keys( $schema ), array_keys( $attrs ), array_keys( $render ) ) ) as $key ) {
						$saved          = array_key_exists( $key, $attrs );
						$labels[ $key ] = match ( true ) {
							$saved => array( 'source' => 'saved', 'value' => $attrs[ $key ] ),
							$in_html( $key ) => array( 'source' => 'html_not_checked' ),
							default => $unsaved( $key ),
						};
						// The same test as core's prepare_attributes_for_render(). A masked value is not the saved one, so it cannot be tested.
						if ( $saved && isset( $schema[ $key ] ) && $type->is_dynamic() && ! str_contains( (string) wp_json_encode( $attrs[ $key ] ), Redactor::MASK )
							&& is_wp_error( rest_validate_value_from_schema( $attrs[ $key ], $schema[ $key ], $key ) ) ) {
							$labels[ $key ]['renders_as'] = $unsaved( $key );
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
