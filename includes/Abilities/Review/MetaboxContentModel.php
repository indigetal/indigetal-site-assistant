<?php
/**
 * Ability: indigetal/metabox-content-model.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Abilities\Review;

use Indigetal\SiteAssistant\Abilities\Ability;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/** Lists Meta Box fields, boxes and relationships for a post type. */
final class MetaboxContentModel extends Ability {

	public function name(): string {
		return 'indigetal/metabox-content-model';
	}

	public function label(): string {
		return __( 'Meta Box content model', 'indigetal-site-assistant' );
	}

	public function description(): string {
		return __( 'Lists Meta Box fields, meta boxes and relationships for a post type. Field id is the meta key. Nested fields stay inside their parent and are not listed. A relationship field id is {id}_{opposite side} and is also in fields when that side registered a box. Each list has a limit (default 100, max 500) and reports truncated. An unknown post type returns unknown_post_type. If Meta Box is not active, returns metabox_inactive.', 'indigetal-site-assistant' );
	}

	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'post_type' => array(
					'type'        => 'string',
					'minLength'   => 1,
					'description' => __( 'Post type slug.', 'indigetal-site-assistant' ),
				),
				'limit'     => $this->limit_schema(),
			),
			'required'             => array( 'post_type' ),
			'additionalProperties' => false,
		);
	}

	public function execute( mixed $input = null ): array|WP_Error {
		if ( ! function_exists( 'rwmb_get_registry' ) ) {
			return $this->error( 'metabox_inactive', __( 'Meta Box is not active.', 'indigetal-site-assistant' ) );
		}
		$type = (string) ( $input['post_type'] ?? '' );
		if ( ! post_type_exists( $type ) ) {
			return $this->error( 'unknown_post_type', __( 'No post type with that slug.', 'indigetal-site-assistant' ) );
		}
		$limit = (int) ( $input['limit'] ?? self::LIMIT_DEFAULT );
		return array(
			'fields'         => $this->list_result( $this->fields( $type ), $limit ),
			'meta_boxes'     => $this->list_result( $this->boxes( $type ), $limit ),
			'relationships'  => $this->list_result( $this->relationships( $type ), $limit ),
		);
	}

	private function fields( string $type ): array {
		$all   = rwmb_get_registry( 'field' )->get_by_object_type( 'post' )[ $type ] ?? array();
		$items = array();
		foreach ( $all as $field ) {
			$storage = $field['storage'] ?? null;
			$items[] = array(
				'id'      => (string) ( $field['id'] ?? '' ),
				'type'    => (string) ( $field['type'] ?? '' ),
				'name'    => (string) ( $field['name'] ?? '' ),
				'clone'   => (bool) ( $field['clone'] ?? false ),
				'storage' => is_object( $storage ) ? get_class( $storage ) : '',
			);
		}
		return $items;
	}

	private function boxes( string $type ): array {
		$items = array();
		foreach ( rwmb_get_registry( 'meta_box' )->all() as $box ) {
			$types = $box->post_types;
			if ( 'post' !== $box->get_object_type() || ! is_array( $types ) || ! in_array( $type, $types, true ) ) {
				continue;
			}
			$items[] = array(
				'id'    => (string) $box->id,
				'title' => (string) $box->title,
			);
		}
		return $items;
	}

	private function relationships( string $type ): array {
		if ( ! class_exists( '\MB_Relationships_API' ) ) {
			return array();
		}
		$items = array();
		foreach ( \MB_Relationships_API::get_all_relationships_settings() as $id => $settings ) {
			$from = $settings['from'] ?? array();
			$to   = $settings['to'] ?? array();
			$from_ok = 'post' === ( $from['object_type'] ?? '' ) && $type === ( $from['field']['post_type'] ?? '' );
			$to_ok   = 'post' === ( $to['object_type'] ?? '' ) && $type === ( $to['field']['post_type'] ?? '' );
			if ( ! $from_ok && ! $to_ok ) {
				continue;
			}
			$item = array(
				'id'   => (string) $id,
				'from' => $this->side_value( $from ),
				'to'   => $this->side_value( $to ),
			);
			if ( $from_ok ) {
				$items[] = $item + array( 'field_id' => $id . '_to' );
			}
			if ( $to_ok ) {
				$items[] = $item + array( 'field_id' => $id . '_from' );
			}
		}
		return $items;
	}

	private function side_value( array $side ): string {
		$object = (string) ( $side['object_type'] ?? '' );
		if ( 'post' === $object ) {
			return (string) ( $side['field']['post_type'] ?? '' );
		}
		return $object;
	}
}
