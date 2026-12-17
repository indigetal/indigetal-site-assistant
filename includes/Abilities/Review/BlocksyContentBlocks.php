<?php
/**
 * Ability: indigetal/blocksy-content-blocks.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Abilities\Review;

use Indigetal\SiteAssistant\Abilities\Ability;
use Indigetal\SiteAssistant\Support\Redactor;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/** Lists Blocksy Content Blocks with type, conditions and replacement behavior. */
final class BlocksyContentBlocks extends Ability {

	private const TYPES = array( 'hook', 'popup', '404', 'header', 'footer', 'archive', 'single', 'nothing_found', 'maintenance' );

	public function name(): string {
		return 'indigetal/blocksy-content-blocks';
	}

	public function label(): string {
		return __( 'Blocksy Content Blocks', 'indigetal-site-assistant' );
	}

	public function description(): string {
		return __( 'Lists Blocksy Content Blocks (any status except trash and auto-draft), newest first: type, conditions, replacement subtype (saved, or Blocksy\'s default: canvas for single, card otherwise), and for hook blocks the location, priority and whether the hook is enabled. Empty conditions on a single or archive block never match. Filter by template_type or id. A missing id, a post that is not a Content Block, and trash or auto-draft, return not_found.', 'indigetal-site-assistant' );
	}

	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'template_type' => array(
					'type'        => 'string',
					'enum'        => self::TYPES,
					'description' => __( 'Only blocks of this type.', 'indigetal-site-assistant' ),
				),
				'id'            => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'One Content Block id.', 'indigetal-site-assistant' ),
				),
				'limit'         => $this->limit_schema(),
			),
			'additionalProperties' => false,
			'default'              => array(),
		);
	}

	public function execute( mixed $input = null ): array|WP_Error {
		if ( ! function_exists( 'blocksy_companion_get_content_blocks' ) ) {
			return $this->error( 'blocksy_inactive', __( 'Blocksy Content Blocks need the Blocksy theme and Blocksy Companion Pro, both active.', 'indigetal-site-assistant' ) );
		}
		$id    = isset( $input['id'] ) ? (int) $input['id'] : 0;
		$type  = isset( $input['template_type'] ) ? (string) $input['template_type'] : '';
		$limit = (int) ( $input['limit'] ?? self::LIMIT_DEFAULT );
		$posts = $this->posts( $id );
		if ( $id > 0 && array() === $posts ) {
			return $this->error( 'not_found', __( 'No Content Block with that id.', 'indigetal-site-assistant' ) );
		}
		$items = array();
		foreach ( $posts as $post ) {
			$item = $this->item( $post );
			if ( '' === $type || $item['template_type'] === $type ) {
				$items[] = $item;
			}
		}
		return $this->list_result( $items, $limit );
	}

	private function posts( int $id ): array {
		if ( $id > 0 ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post || 'ct_content_block' !== $post->post_type || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
				return array();
			}
			return array( $post );
		}
		return get_posts(
			array(
				'post_type'        => 'ct_content_block',
				'post_status'      => 'any',
				'posts_per_page'   => -1,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'suppress_filters' => true,
			)
		);
	}

	private function item( \WP_Post $post ): array {
		$options = function_exists( 'blocksy_get_post_options' ) ? blocksy_get_post_options( (int) $post->ID ) : get_post_meta( $post->ID, 'blocksy_post_meta_options', true );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		$options    = Redactor::values( $options );
		$type       = (string) get_post_meta( $post->ID, 'template_type', true );
		$saved      = array_key_exists( 'template_subtype', $options );
		$default    = 'single' === $type ? 'canvas' : 'card';
		$conditions = $options['conditions'] ?? array();
		$item       = array(
			'id'               => (int) $post->ID,
			'title'            => $post->post_title,
			'status'           => $post->post_status,
			'post_date'        => $post->post_date,
			'template_type'    => $type,
			'conditions'       => $conditions,
			'template_subtype' => $saved ? $options['template_subtype'] : $default,
			'subtype_source'   => $saved ? 'saved' : 'default',
		);
		if ( in_array( $type, array( 'single', 'archive' ), true ) && empty( $conditions ) ) {
			$item['note'] = 'never matches';
		}
		if ( 'hook' === $type ) {
			$item['location']             = $options['location'] ?? '';
			$item['priority']             = $options['priority'] ?? '10';
			$item['custom_location']      = $options['custom_location'] ?? '';
			$item['additional_locations'] = $options['additional_locations'] ?? array();
			$item['is_hook_enabled']      = $options['is_hook_enabled'] ?? 'yes';
		}
		return $item;
	}
}
