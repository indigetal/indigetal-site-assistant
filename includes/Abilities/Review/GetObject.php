<?php
/**
 * Ability: indigetal/get-object.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Abilities\Review;

use Indigetal\SiteAssistant\Abilities\Ability;
use Indigetal\SiteAssistant\Support\Redactor;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Reads one saved object with its settings, with secrets masked by Redactor.
 */
final class GetObject extends Ability {

	/**
	 * Type => method. The `type` enum is built from these keys, so it lists only implemented types.
	 */
	private const TYPES = array(
		'post'   => 'post',
		'term'   => 'term',
		'option' => 'option',
	);

	/**
	 * Options readable by default (Implementation Approach -> Data exposure). `theme_mods_{stylesheet}` is added at run time.
	 */
	private const OPTIONS = array( 'home', 'siteurl', 'blogname', 'permalink_structure', 'show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'template', 'stylesheet', 'gspb_template_replace' );

	/**
	 * D11: an array option over this many bytes of JSON comes back as its top-level keys with their sizes. 16 KB (about 4k tokens) is
	 * far above the other allowlisted options (scalars; GreenShift's template rules) and far below Blocksy's theme mods (93 KB locally).
	 */
	private const OPTION_MAX_BYTES = 16384;

	/**
	 * Left out of the post fields: content is returned once, through the redaction path (review B5);
	 * `filter` is a WP_Post property, not a database field.
	 */
	private const OMITTED_FIELDS = array( 'post_content', 'post_content_filtered', 'filter' );

	public function name(): string {
		return 'indigetal/get-object';
	}

	public function label(): string {
		return __( 'Get object', 'indigetal-site-assistant' );
	}

	public function description(): string {
		return __( 'Reads one saved object. A post of any type or status, by id or slug: its fields, its raw block content, all meta (unserialized), its terms, its direct children (up to limit; trash, auto-drafts and revisions are left out) and its revision count. A term, by id or by slug with its taxonomy: its fields, all meta and its number of direct children. An option, only if its name is on the allowlist; an array option over 16 KB as JSON comes back as its top-level keys with their sizes in bytes (value_omitted true), and keys reads the ones you need. Secrets are masked as "[redacted]" with the key kept; content_redacted is true when a block attribute in the content was masked.', 'indigetal-site-assistant' );
	}

	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'type'  => array(
					'type'        => 'string',
					'enum'        => array_keys( self::TYPES ),
					'description' => __( 'What kind of object to read.', 'indigetal-site-assistant' ),
				),
				'id'    => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'Post or term id.', 'indigetal-site-assistant' ),
				),
				'slug'  => array(
					'type'        => 'string',
					'description' => __( 'Post or term slug, when the id is unknown. A post slug is searched across every post type, and a draft may have no slug yet; a term slug needs its taxonomy.', 'indigetal-site-assistant' ),
				),
				'name'     => array(
					'type'        => 'string',
					'description' => __( 'Option name. Only options on the allowlist can be read.', 'indigetal-site-assistant' ),
				),
				'keys'     => array(
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
					'description' => __( 'Top-level keys of an array option to read. Keys it lacks are listed in missing_keys; when none match, the result is the same as without keys. In theme mods, a missing key has no saved value, so the theme\'s default applies if the key is a real setting; otherwise the name is wrong.', 'indigetal-site-assistant' ),
				),
				'taxonomy' => array(
					'type'        => 'string',
					'description' => __( 'Taxonomy of the term. Required with a term slug; with a term id, the term must be in it.', 'indigetal-site-assistant' ),
				),
				'limit' => $this->limit_schema(),
			),
			'required'             => array( 'type' ),
			'additionalProperties' => false,
		);
	}

	public function execute( mixed $input = null ): array|WP_Error {
		$type   = (string) ( $input['type'] ?? '' );
		$method = self::TYPES[ $type ] ?? null;
		if ( null === $method ) {
			/* translators: %s: requested type. */
			return $this->error( 'unknown_type', sprintf( __( 'Unknown type "%s".', 'indigetal-site-assistant' ), $type ) );
		}
		return $this->$method( (array) $input );
	}

	/**
	 * A post's database fields without its content. A set password shows as MASK.
	 */
	private function post( array $input ): array|WP_Error {
		$id   = (int) ( $input['id'] ?? 0 );
		$slug = isset( $input['slug'] ) ? sanitize_title_for_query( (string) $input['slug'] ) : null;
		if ( ( $id > 0 ) === ( null !== $slug ) || '' === $slug ) {
			return $this->error( 'missing_identifier', __( 'Give either the post id or a non-empty slug, not both.', 'indigetal-site-assistant' ) );
		}
		$post = null === $slug ? get_post( $id ) : $this->post_by_slug( $slug );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! $post instanceof WP_Post ) {
			return $this->error( 'not_found', __( 'No post with that id or slug.', 'indigetal-site-assistant' ) );
		}
		$id = $post->ID;
		$fields = array_diff_key( get_object_vars( $post ), array_flip( self::OMITTED_FIELDS ) );
		if ( '' !== $fields['post_password'] ) {
			$fields['post_password'] = Redactor::MASK;
		}
		return array(
			'type'   => 'post',
			'fields' => $fields,
		) + $this->content( $post->post_content ) + $this->meta( get_post_meta( $id ) ) + array(
			'terms'          => $this->post_terms( $post ),
			'children'       => $this->children( $id, (int) ( $input['limit'] ?? self::LIMIT_DEFAULT ) ),
			'revision_count' => count(
				get_posts(
					array(
						'post_type'      => 'revision',
						'post_parent'    => $id,
						'post_status'    => 'inherit',
						'posts_per_page' => -1,
						'fields'         => 'ids',
					)
				)
			),
		);
	}

	/**
	 * Meta unserialized and redacted. A key with one value gives the value; several give a list (D4).
	 */
	private function meta( array $raw ): array {
		$meta  = array();
		$multi = array();
		foreach ( $raw as $key => $values ) {
			$values       = array_map( 'maybe_unserialize', $values );
			$meta[ $key ] = 1 === count( $values ) ? $values[0] : $values;
			if ( count( $values ) > 1 ) {
				$multi[] = $key;
			}
		}
		return array(
			'meta'             => Redactor::values( $meta ),
			'multi_value_keys' => $multi,
		);
	}

	/**
	 * Terms in each taxonomy attached to the post type.
	 */
	private function post_terms( WP_Post $post ): array {
		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$found              = wp_get_object_terms( $post->ID, $taxonomy );
			$terms[ $taxonomy ] = is_wp_error( $found ) ? array() : array_map(
				fn( \WP_Term $term ): array => array(
					'id'   => $term->term_id,
					'slug' => $term->slug,
					'name' => $term->name,
				),
				$found
			);
		}
		return $terms;
	}

	/**
	 * Raw content, returned once (review B5). Byte-exact unless a block attribute needed masking.
	 * Content without any trigger word is never parsed.
	 */
	private function content( string $content ): array {
		if ( ! $this->may_hold_secrets( $content ) ) {
			return array(
				'content'          => $content,
				'content_redacted' => false,
			);
		}
		$blocks   = parse_blocks( $content );
		$redacted = $this->redact_blocks( $blocks );
		return array(
			'content'          => $redacted === $blocks ? $content : serialize_blocks( $redacted ),
			'content_redacted' => $redacted !== $blocks,
		);
	}

	/**
	 * Case-insensitive search for the API-connector keys and Redactor's substring list.
	 */
	private function may_hold_secrets( string $content ): bool {
		foreach ( array_merge( array( 'apiheaders', 'apiurl', 'apibody' ), Redactor::SUBSTRINGS ) as $needle ) {
			if ( false !== stripos( $content, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Block-attribute mode on every block at every depth. Attributes that failed to parse (null) are left as they are (N50).
	 */
	private function redact_blocks( array $blocks ): array {
		foreach ( $blocks as $index => $block ) {
			if ( is_array( $block['attrs'] ) ) {
				$blocks[ $index ]['attrs'] = Redactor::block_attributes( $block['attrs'] );
			}
			$blocks[ $index ]['innerBlocks'] = $this->redact_blocks( $block['innerBlocks'] );
		}
		return $blocks;
	}

	/**
	 * Direct children of every post type except revisions, in menu order, then id (D3).
	 */
	private function children( int $id, int $limit ): array {
		$posts = get_posts(
			array(
				'post_parent'            => $id,
				'post_type'              => self::post_types(),
				'post_status'            => 'any',
				'posts_per_page'         => -1,
				'orderby'                => array(
					'menu_order' => 'ASC',
					'ID'         => 'ASC',
				),
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		return $this->list_result( array_map( array( self::class, 'summary' ), $posts ), $limit );
	}

	/**
	 * The one post with this slug, null when none, or an error naming the candidates (D2).
	 * `post_name__in`, not `name`: a `name` query is a single-post query, whose status check drops
	 * drafts and attachments for the review user and rewrites `post_date` for editors (review B8).
	 */
	private function post_by_slug( string $slug ): WP_Post|WP_Error|null {
		$posts = get_posts(
			array(
				'post_name__in'  => array( $slug ),
				'post_type'      => self::post_types(),
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		if ( count( $posts ) > 1 ) {
			return $this->error( 'ambiguous_slug', __( 'Several posts have this slug. Ask again by id.', 'indigetal-site-assistant' ), array( 'candidates' => array_map( array( self::class, 'summary' ), $posts ) ) );
		}
		return $posts[0] ?? null;
	}

	/**
	 * Every post type except revisions. `post_type => any` would leave out types excluded from search (review B6).
	 */
	private static function post_types(): array {
		return array_values( array_diff( get_post_types(), array( 'revision' ) ) );
	}

	/**
	 * Id, type and status: the shape of children (D3) and of slug candidates (D2).
	 */
	private static function summary( WP_Post $post ): array {
		return array(
			'id'          => $post->ID,
			'post_type'   => $post->post_type,
			'post_status' => $post->post_status,
		);
	}

	/**
	 * A term's fields, meta (D4, redacted) and number of direct children. By id, or by slug within a taxonomy.
	 */
	private function term( array $input ): array|WP_Error {
		$id       = (int) ( $input['id'] ?? 0 );
		$taxonomy = (string) ( $input['taxonomy'] ?? '' );
		if ( ( $id > 0 ) === isset( $input['slug'] ) || ( isset( $input['slug'] ) && '' === $taxonomy ) ) {
			return $this->error( 'missing_identifier', __( 'Give either the term id or its slug with a taxonomy, not both.', 'indigetal-site-assistant' ) );
		}
		if ( '' !== $taxonomy && ! taxonomy_exists( $taxonomy ) ) {
			/* translators: %s: taxonomy name. */
			return $this->error( 'unknown_taxonomy', sprintf( __( 'No taxonomy "%s" is registered.', 'indigetal-site-assistant' ), $taxonomy ) );
		}
		$term = $id > 0 ? get_term( $id, $taxonomy ) : get_term_by( 'slug', (string) $input['slug'], $taxonomy );
		if ( is_wp_error( $term ) && 'ambiguous_term_id' === $term->get_error_code() ) {
			return $this->error( 'ambiguous_term', __( 'This term id is shared by several taxonomies. Ask again with the taxonomy.', 'indigetal-site-assistant' ) );
		}
		if ( ! $term instanceof \WP_Term ) {
			return $this->error( 'not_found', __( 'No term with that id, or with that slug in that taxonomy.', 'indigetal-site-assistant' ) );
		}
		return array(
			'type'   => 'term',
			'fields' => array_diff_key( get_object_vars( $term ), array( 'filter' => true ) ),
		) + $this->meta( get_term_meta( $term->term_id ) ) + array(
			'children_count' => (int) wp_count_terms(
				array(
					'taxonomy'   => $term->taxonomy,
					'parent'     => $term->term_id,
					'hide_empty' => false,
				)
			),
		);
	}

	/**
	 * One allowlisted option, redacted with its name as the key, so a sensitive option name masks the whole value.
	 */
	private function option( array $input ): array|WP_Error {
		$name = (string) ( $input['name'] ?? '' );
		/**
		 * Filters the option names indigetal/get-object may read.
		 *
		 * @param string[] $allowed Option names, including `theme_mods_{stylesheet}` for the active stylesheet.
		 */
		$allowed = (array) apply_filters( 'indigetal_assistant_option_allowlist', array_merge( self::OPTIONS, array( 'theme_mods_' . get_option( 'stylesheet' ) ) ) );
		if ( ! in_array( $name, $allowed, true ) ) {
			/* translators: %s: option name. */
			return $this->error( 'option_not_allowed', sprintf( __( 'Option "%s" is not on the allowlist.', 'indigetal-site-assistant' ), $name ), array( 'allowed' => array_values( $allowed ) ) );
		}
		$missing = new \stdClass();
		$value   = get_option( $name, $missing );
		$result  = array(
			'type'          => 'option',
			'name'          => $name,
			'exists'        => $missing !== $value,
			'value'         => null,
			'value_omitted' => false,
		);
		if ( $missing === $value ) {
			return $result;
		}
		$value = Redactor::values( array( $name => $value ) )[ $name ];
		$keys  = array_map( 'strval', (array) ( $input['keys'] ?? array() ) );
		if ( $keys ) {
			if ( Redactor::MASK === $value ) {
				$value = array_fill_keys( $keys, Redactor::MASK ); // N58: masked as a whole, masked for any key.
			}
			if ( ! is_array( $value ) ) {
				return $this->error( 'option_not_array', __( 'This option is not an array, so it has no keys.', 'indigetal-site-assistant' ) );
			}
			$found                  = array_values( array_intersect( $keys, array_map( 'strval', array_keys( $value ) ) ) );
			$result['missing_keys'] = array_values( array_diff( $keys, $found ) );
			if ( $found ) {
				$result['value'] = (object) array_combine( $found, array_map( static fn( $key ) => $value[ $key ], $found ) );
				return $result;
			}
		}
		$json = (string) wp_json_encode( $value );
		if ( ! is_array( $value ) || strlen( $json ) <= self::OPTION_MAX_BYTES ) {
			return array_merge( $result, array( 'value' => $value ) );
		}
		$result['value_omitted'] = true;
		$result['value_bytes']   = strlen( $json );
		$result['key_bytes']     = (object) array_map( static fn( $item ) => strlen( (string) wp_json_encode( $item ) ), $value );
		return $result;
	}
}
