<?php
/** @package Indigetal\SiteAssistant */

namespace Indigetal\SiteAssistant\Abilities\Review;

use Indigetal\SiteAssistant\Abilities\Ability;
use Indigetal\SiteAssistant\Support\BlockParser;
use Indigetal\SiteAssistant\Support\GreenShift\Bindings;
use Indigetal\SiteAssistant\Support\GreenShift\BranchNotes;
use Indigetal\SiteAssistant\Support\GreenShift\GridPreparation;
use Indigetal\SiteAssistant\Support\HookIsolation;
use Indigetal\SiteAssistant\Support\Redactor;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/** Lists the fields, options and other stored keys that a post's GreenShift blocks read. */
final class GreenShiftBindings extends Ability {

	public function name(): string {
		return 'indigetal/greenshift-bindings';
	}

	public function label(): string {
		return __( 'GreenShift bindings', 'indigetal-site-assistant' );
	}

	public function description(): string {
		return __( 'Lists the fields, options and other stored keys that the GreenShift blocks of a post read, also inside synced patterns. It returns names and settings, never a stored value. Each binding has kind (what is read), key (the name to look up; null if none is usable, or if it is withheld, as for remote_request) and attribute (the setting it comes from). context is the type of the post it reads: post_types null means unknown, an empty list means that no post is read. If a binding involves both the current post and the posts of a grid, listed_posts is the same for the grid\'s posts. owners says whose value it is, in reading order. meta_box compares a post_meta key with Meta Box\'s fields. relationship checks a relationship id and whether the post types fit it. The codes in notes, owners, meta_box, relationship and basis are explained once, in the top-level notes, owners, meta_box, relationship and context_basis. Tell the user in ordinary language about those that matter. Where these texts say grid, an advanced listing is meant too. gate is what GreenShift\'s own check says about key: allowed; blocked (GreenShift refuses to read this name); not_gated (GreenShift has no such check for this setting); not_checked (no usable key); greenshift_inactive (the GreenShift function that checks this is not available); check_failed (the check stopped with an error). The last two do not say whether the key is allowed. With the note key_escaped, GreenShift looks up a changed form of the name, so allowed and blocked are not certain. In extra, source latest_item means the current post, not the newest one. problem names what is missing or unusable: no_key, invalid_key, no_post, no_term, plugin_missing, no_url, invalid_url, no_repeater (no repeater around the block) or row_not_passed (the block has no saved repeaterField, so GreenShift gives it no row). base_key is the name before a part in brackets. match, in a visibility block\'s url_path check, means that key is text or a regular expression searched for in the whole query string, not the name of a parameter. used_when row_not_empty reads the row of the repeater at repeater_path; row_empty is the block\'s own source, used only if the row is empty. also_read before_rows: WordPress also renders blocks inside a repeater before its rows exist and GreenShift drops that output, so their own source can be read, or an API called, even if the repeater shows nothing. without_row says what happens without a row: own_source or saved_type (the block\'s own setting is used), prints_nothing, prints_empty_marker, no_link, no_title, permalink (where the link points if the block prints) or main_condition_true (extra conditions can still hide the block). remote_http_at_render possible means that GreenShift may make an API request, not that it does. patterns_not_read lists the paths of patterns nested too deep to read. Not covered, so an empty list does not prove that nothing dynamic is used: site name, archive titles and generated dates such as today or the current year (saved post dates are covered); dynamic images and backgrounds, button and container links, button labels, counters, galleries, 360 images, 3D models, Spline scenes, progress bars, countdowns and videos; the dynamic title and image blocks; {CUSTOM:} placeholders outside a page list and {{...}} placeholders; query_filters, tax_name and meta_key of a grid; product attributes; the repeater sources comments, ce and some users sources, and the meta_key and cross_ settings of taxonomy; and in visibility blocks, the checks by_cookie and post_type (with its tax_name), and extra conditions of type repeater, which count as true. An unknown post or block id returns not_found; a block without bindings returns an empty list.', 'indigetal-site-assistant' );
	}

	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'post_id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => __( 'Id of the post, template or pattern that holds the blocks.', 'indigetal-site-assistant' ) ),
				'block_id' => array( 'type' => 'string', 'minLength' => 1, 'description' => __( 'GreenShift block id. Returns the bindings of all blocks with this id and of the blocks inside them.', 'indigetal-site-assistant' ) ),
				'limit'   => $this->limit_schema(),
			),
			'required'             => array( 'post_id' ),
			'additionalProperties' => false,
		);
	}

	public function execute( mixed $input = null ): array|WP_Error {
		$post = get_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( ! $post || (int) ( $input['post_id'] ?? 0 ) < 1 ) { // get_post( 0 ) gives the current post.
			return $this->error( 'not_found', __( 'No post with that id.', 'indigetal-site-assistant' ) );
		}
		$seen  = array( 'matched' => false, 'patterns_not_read' => array() );
		$found = self::walk( BlockParser::parse( $post->post_content ), array(), $input['block_id'] ?? null, $seen, self::opened_context( $post ) );
		if ( isset( $input['block_id'] ) && ! $seen['matched'] ) {
			return $this->error( 'not_found', __( 'No block with that id was found in this post or its synced patterns, up to the pattern nesting limit.', 'indigetal-site-assistant' ) );
		}
		$list          = $this->list_result( $found, (int) ( $input['limit'] ?? self::LIMIT_DEFAULT ) );
		$list['items'] = array_map( static fn( array $binding ): array => $binding + array( 'gate' => self::gate( $binding['extra']['gate'], $binding['key'] ) ) + ( 'post_meta' === $binding['kind'] ? array( 'meta_box' => self::meta_box( $binding ) ) : array() ) + ( 'relationship' === $binding['kind'] ? array( 'relationship' => self::relationship( $binding ) ) : array() ), $list['items'] );
		array_walk_recursive( $list, static function ( mixed &$value ): void { // A saved 1e999 becomes INF, which JSON cannot hold.
			$value = is_float( $value ) && ! is_finite( $value ) ? '[number out of range: ' . var_export( $value, true ) . ']' : $value;
		} );
		$notes = array_intersect_key( self::explanations(), array_flip( array_merge( array(), ...array_column( $list['items'], 'notes' ) ) ) );
		$owner = array_intersect_key( self::owner_explanations(), array_flip( array_merge( array(), ...array_column( $list['items'], 'owners' ) ) ) );
		$basis = array_intersect_key( self::context_explanations(), array_column( array_merge( array_column( $list['items'], 'context' ), array_column( $list['items'], 'listed_posts' ) ), 'basis', 'basis' ) );
		$sides = array_merge( array(), ...array_map( 'array_values', array_column( $list['items'], 'meta_box' ) ) );
		$boxes = array_intersect_key( self::meta_box_explanations(), array_column( $sides, 'status', 'status' ) + ( array_filter( array_map( 'get_object_vars', array_column( $sides, 'registered_for' ) ) ) ? array( 'registered_for' => true ) : array() ) );
		$links = array_column( $list['items'], 'relationship' );
		$links = array_intersect_key( self::relationship_explanations(), array_flip( array_merge( array_column( $links, 'status' ), array_column( $links, 'context' ), array_column( $links, 'listed_posts' ) ) ) );
		return array( 'post_id' => $post->ID, 'post_type' => $post->post_type, 'bindings' => $list, 'notes' => (object) $notes, 'owners' => (object) $owner, 'meta_box' => (object) $boxes, 'relationship' => (object) $links, 'context_basis' => (object) $basis, 'patterns_not_read' => $seen['patterns_not_read'] );
	}

	/** The bindings of all nodes, or of the blocks with the id $id and those inside them, depth-first. $repeater: as in Bindings::extract(). $seen: whether a block matched, and the paths where BlockParser stopped. $context: the current post around the nodes, as in opened_context(). */
	private static function walk( array $nodes, array $repeater, ?string $id, array &$seen, array $context ): array {
		$found = array();
		foreach ( $nodes as $node ) {
			$match = null === $id || $id === ( $node['attrs']['id'] ?? null );
			$seen['matched'] = $seen['matched'] || $match;
			if ( isset( $node['truncation_reason'] ) ) {
				$seen['patterns_not_read'][] = $node['path'];
			}
			foreach ( ( $match ? Bindings::extract( $node, $repeater ) : array() ) as $binding ) {
				$read    = self::contexts( $binding, $node, $context );
				$found[] = $binding + $read + array( 'owners' => self::owners( $binding, $read['context'] ), 'notes' => self::notes( $binding, $node['attrs'] ?? array() ) );
			}
			array_push( $found, ...self::walk( $node['inner_blocks'], Bindings::inner_repeater( $node, $repeater ), $match ? null : $id, $seen, self::inner_context( $node, $context ) ) );
		}
		return $found;
	}

	/** The type of the current post where the opened post's blocks render: {post_types, basis}. `post_types` null means not known; context_explanations() has the text of each `basis`. */
	private static function opened_context( \WP_Post $post ): array {
		$types = 'ct_content_block' === $post->post_type ? self::condition_types( $post ) : array( $post->post_type );
		$basis = match ( $post->post_type ) {
			'ct_content_block' => $types ? 'block_conditions' : 'block_conditions_unclear',
			'wp_block' => 'pattern_placement',
			default => is_post_type_viewable( $post->post_type ) ? 'own_type' : 'type_without_page',
		};
		return array( 'post_types' => in_array( $basis, array( 'own_type', 'block_conditions' ), true ) ? $types : null, 'basis' => $basis );
	}

	/** The `context` of one binding: the post whose field it reads. If GreenShift reads the same key from the current post and from the listed posts, `listed_posts` is the second context. */
	private static function contexts( array $binding, array $node, array $context ): array {
		$from = $binding['extra']['read_from'] ?? array();
		if ( array( 'listed_posts' ) === $from ) {
			return array( 'context' => self::listed_context( $node ) );
		}
		return array( 'context' => self::read_context( $binding, $context ) ) + ( in_array( 'listed_posts', $from, true ) || 'relationship' === $binding['kind'] ? array( 'listed_posts' => self::listed_context( $node ) ) : array() );
	}

	/** The context for one binding that does not read only listed posts, as in opened_context(): the post that GreenShift reads for it, or $context, the current post. An empty `post_types` means that it reads no post. */
	private static function read_context( array $binding, array $context ): array {
		list( 'block' => $block, 'kind' => $kind, 'attribute' => $attribute, 'extra' => $extra ) = $binding;
		$type    = is_string( $extra['type'] ?? null ) ? $extra['type'] : '';
		$no_post = in_array( $kind, array( 'option', 'transient', 'query_string', 'remote_request', 'repeater_row', 'term_meta' ), true )
			|| in_array( $type, array( 'sitedata', 'user_data', 'vendor' ), true ) || str_starts_with( $type, 'currentuser' ) || array( 'visitor' ) === ( $extra['read_from'] ?? null )
			|| 'top_level' === ( $extra['terms'] ?? null ) || 'no_post' === ( $extra['problem'] ?? null )
			|| ( 'definite_item' === ( $extra['source'] ?? null ) && 'greenshift-blocks/meta' !== $block && ! isset( $extra['post_id'] ) && ! isset( $extra['newest_of'] ) ) // A missing key replaces the problem `no_post`.
			|| ( 'linkTypeField' === $attribute && 'post_meta' === $kind && 0 === ( $extra['post_id'] ?? null ) ); // Only this link does not fall back to the current post.
		if ( $no_post ) {
			return array( 'post_types' => array(), 'basis' => 'no_post_read' );
		}
		if ( ! empty( $extra['post_id'] ) ) {
			$found = $extra['post_id'] > 0 ? get_post_type( $extra['post_id'] ) : false;
			return $found ? array( 'post_types' => array( $found ), 'basis' => 'definite_post' ) : array( 'post_types' => null, 'basis' => 'definite_post_missing' );
		}
		if ( isset( $extra['newest_of'] ) ) {
			return post_type_exists( $extra['newest_of'] ) ? array( 'post_types' => array( $extra['newest_of'] ), 'basis' => 'newest_post' ) : array( 'post_types' => null, 'basis' => 'newest_type_unclear' );
		}
		return $context;
	}

	/** Whose value a binding reads, as codes in reading order; owner_explanations() has their text. Empty if it is no post, term or user, or none that can be used. $context: the binding's own `context`. */
	private static function owners( array $binding, array $context ): array {
		list( 'kind' => $kind, 'attribute' => $attribute, 'extra' => $extra ) = $binding;
		$type    = is_string( $extra['type'] ?? null ) ? $extra['type'] : '';
		$from    = $extra['read_from'] ?? array();
		$no_post = array() === $context['post_types'];
		return match ( true ) {
			in_array( $kind, array( 'user_meta', 'user_field' ), true ) => match ( true ) {
				'vendor' === $type => array( 'page_author' ),
				'user_data' === $type || str_starts_with( $type, 'currentuser' ) || array( 'visitor' ) === $from => array( 'visitor' ),
				default => $no_post || 'definite_post_missing' === $context['basis'] ? array() : array( 'post_author' ),
			},
			'term_meta' === $kind && 'linkTypeField' === $attribute => array( 'page_object_id' ), // GreenShift does not ask for a term archive here (rest.php:3327-3330).
			'term_meta' === $kind && 'taxonomy' === $type && 'definite_item' === $extra['source'] => isset( $extra['term_id'] ) ? array( 'chosen_term' ) : array(), // A missing key replaces the problem `no_term`.
			'term_meta' === $kind => array( 'current_term' ),
			$no_post || $from => $no_post ? array() : $from,
			default => array_merge( isset( $extra['terms_on_term_archive'] ) ? array( 'current_term' ) : array(), match ( true ) {
				! empty( $extra['post_id'] ) => array( 'chosen_post' ),
				isset( $extra['newest_of'] ) => isset( $extra['fallback'] ) ? array( 'newest_post', 'current_post' ) : array( 'newest_post' ),
				default => isset( $extra['fallback_post_id'] ) ? array( 'current_post', 'chosen_post' ) : array( 'current_post' ),
			} ),
		};
	}

	/** The context for the blocks inside $node, as in opened_context(): the posts it lists if it is a grid or another loop, else $context. An advanced listing prints its inner blocks once, before its loop, so it keeps $context. */
	private static function inner_context( array $node, array $context ): array {
		if ( 'greenshift-blocks/querygrid' !== $node['blockName'] ) {
			return in_array( $node['blockName'], array( 'core/post-template', 'blocksy/post-template' ), true ) ? array( 'post_types' => null, 'basis' => 'other_loop' ) : $context;
		}
		if ( self::holds_grid( $node['inner_blocks'] ) ) {
			return array( 'post_types' => null, 'basis' => 'nested_grid' );
		}
		return self::listed_context( $node );
	}

	/** The posts that a query grid, an advanced listing or a page list shows, as in opened_context(). */
	private static function listed_context( array $node ): array {
		if ( 'greenshift-blocks/pagelist' === $node['blockName'] ) {
			$type = $node['attrs']['postType'] ?? '';
			$type = is_string( $type ) && $type ? $type : 'page'; // WordPress puts the default in place of an invalid value.
			return is_post_type_hierarchical( $type ) ? array( 'post_types' => array( $type ), 'basis' => 'page_list_type' ) : array( 'post_types' => array(), 'basis' => 'page_list_empty' ); // As get_pages().
		}
		try {
			$args = GridPreparation::build_args( $node );
		} catch ( \Throwable ) { // It prepares the settings outside its own error handling.
			$args = null;
		}
		if ( ! is_array( $args ) ) {
			return array( 'post_types' => null, 'basis' => 'grid_not_prepared' );
		}
		$args   = $args['build_args'];
		$branch = BranchNotes::describe( $args )['branch'];
		list( $type, $basis ) = match ( true ) {
			'else' === $branch => array( 'post', 'grid_default' ),
			'autoshop' === $branch && class_exists( 'WooCommerce' ) => array( 'product', 'grid_products' ), // On every page (query.php:852-855).
			in_array( $branch, array( 'auto', 'autoshop', 'auto_no_children' ), true ) => array( $args['post_type'], 'grid_type_may_change' ),
			'query' === $branch => array( $args['query_filters']['post_type'] ?? null, 'grid_type' ),
			default => array( 'ids' === $branch ? null : $args['post_type'], 'grid_type' ),
		};
		return is_string( $type ) && post_type_exists( $type ) ? array( 'post_types' => array( $type ), 'basis' => $basis ) : array( 'post_types' => null, 'basis' => 'grid_type_unclear' );
	}

	/** Whether a query grid or an advanced listing is among the nodes, at any depth. */
	private static function holds_grid( array $nodes ): bool {
		foreach ( $nodes as $node ) {
			if ( in_array( $node['blockName'], array( 'greenshift-blocks/querygrid', GridPreparation::LISTING ), true ) || self::holds_grid( $node['inner_blocks'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** The post types in a Content Block's include conditions. Empty if any include can match something else. Blocksy counts a nested group as an include (conditions-manager.php:28-59); an exclude can only narrow the match. */
	private static function condition_types( \WP_Post $post ): array {
		$options = function_exists( 'blocksy_get_post_options' ) ? blocksy_get_post_options( $post->ID ) : get_post_meta( $post->ID, 'blocksy_post_meta_options', true );
		$saved   = is_array( $options ) ? $options['conditions'] ?? array() : array();
		$saved   = isset( $saved['relation'] ) ? $saved['conditions'] ?? array() : $saved;
		$types   = array();
		foreach ( is_array( $saved ) && 'nothing_found' !== get_post_meta( $post->ID, 'template_type', true ) ? $saved : array() as $condition ) {
			$rule  = $condition['rule'] ?? null;
			$known = 'include' === ( $condition['type'] ?? null ) && ! isset( $condition['conditions'] ) && is_string( $rule ) && preg_match( '/^post_type_(?:single|archive)_(.+)$/', $rule, $match ) && post_type_exists( $match[1] );
			if ( ! $known && 'exclude' !== ( $condition['type'] ?? null ) ) {
				return array();
			}
			$types += $known ? array( $match[1] => $match[1] ) : array();
		}
		return array_values( $types );
	}

	/** The codes of the notes that apply to a binding; explanations() has their text. $attrs: the block's settings, already masked by BlockParser. */
	private static function notes( array $binding, array $attrs ): array {
		list( 'block' => $block, 'kind' => $kind, 'attribute' => $attribute, 'extra' => $extra ) = $binding;
		$key     = (string) $binding['key'];
		$setting = strrchr( $attribute, '.' ); // The last part of a nested setting, with its dot.
		$value   = 'greenshift-blocks/meta' === $block && in_array( $attribute, array( 'field', 'repeaterField' ), true ); // Not the link, which is read as saved.
		$related = 'additional_field' === $attribute ? $extra['data_source'] : null;
		$escaped = $value || in_array( $related, array( 'relatedbyfield', 'metaboxrelationship' ), true ) || in_array( $setting, array( '.dynamicField', '.dynamicPostData', '.dynamicAuthorData', '.dynamicTaxonomyField', '.dynamicTaxonomyValue', '.field' ), true );
		$no_key  = 'no_key' === ( $extra['problem'] ?? null );
		$sub_row = 'repeater_row' === $kind && isset( $extra['base_key'] );
		return array_keys( array_filter( array(
			'key_escaped'             => $escaped && htmlspecialchars( $key, ENT_QUOTES, 'UTF-8', false ) !== $key, // As esc_attr(), but without its filter.
			'spaces_differ'           => 'relatedbyfield' === $related && trim( $key ) !== $key,
			'term_archive_only'       => '.dynamicTaxonomyField' === $setting && 'definite_item' !== $extra['source'],
			'post_if_term_empty'      => 'itemrelationship' === $related,
			'term_instead_of_post'    => isset( $extra['terms_on_term_archive'] ) || ( 'taxonomy' === $kind && 'greenshift-blocks/visibility-block' === $block ),
			'visitor_data'            => in_array( $setting, array( '.dynamicAuthorData', '.dynamicAuthorField' ), true ) && 'user_data' === $extra['type'],
			'no_key_hides_block'      => $no_key && 'dynamictext.dynamicField' === $attribute && 'sitedata' === $extra['type'],
			'empty_placeholder'       => $no_key && in_array( $attribute, array( 'link_before', 'link_after' ), true ),
			'quoted_sub_key'          => $sub_row && $value && false !== strpbrk( strstr( $key, '[' ), '\'"' ),
			'missing_sub_key'         => $sub_row,
			'php_warning_without_row' => 'repeater_row' === $kind && 'greenshift-blocks/visibility-block' === $block,
			'excerpt_from_content'    => 'greenshift-blocks/meta' === $block && 'post_excerpt' === $key && 'type' === $attribute,
			'api_address_elsewhere'   => 'remote_request' === $kind && 'no_url' === ( $extra['problem'] ?? null ),
			'saved_href_kept'         => str_starts_with( $attribute, 'dynamiclink.' ) && 'a' === $attrs['tag'] && ! empty( $attrs['href'] ) && is_string( $attrs['href'] ),
			'repeater_field_ignored'  => $value && 'repeaterField' === $attribute && ! is_string( $attrs['repeaterField'] ),
			'later_placeholders'      => in_array( $attribute, array( 'link_before', 'link_after' ), true ) && preg_match_all( '/{CUSTOM:(.*?)}/', $attrs[ $attribute ], $found ) && count( array_unique( $found[1] ) ) > 1,
			'url_masked'              => 'remote_request' === $kind && is_string( $attrs['api_filters']['apiUrl'] ?? null ) && str_contains( $attrs['api_filters']['apiUrl'], Redactor::MASK ),
		) ) );
	}

	/** One plain sentence or more for each code of notes(). */
	private static function explanations(): array {
		return array(
			'key_escaped'             => __( 'GreenShift turns &, quotes, < and > in this name into HTML codes before it looks the name up. A name or bracket part with such a character may not be found, and `gate` may be wrong for it.', 'indigetal-site-assistant' ),
			'spaces_differ'           => __( "This name has a space before or after it. GreenShift reads the current post's field with the space, but WordPress matches the listed posts without it.", 'indigetal-site-assistant' ),
			'term_archive_only'       => __( 'No term is chosen, so this reads the term of the current query. On the page itself that needs a term archive. In a grid it does not read the term of a card, but a term that the grid filters by can count as the term of the query.', 'indigetal-site-assistant' ),
			'post_if_term_empty'      => __( 'On a term archive, GreenShift reads this field from the term first. If the term has no value, and on every other page, it reads the field of the current post.', 'indigetal-site-assistant' ),
			'term_instead_of_post'    => __( 'On a term archive, GreenShift uses that term or its child terms instead of the terms of the post. It does not go back to the post if this gives nothing. A visibility block does this only if the term belongs to the saved taxonomy.', 'indigetal-site-assistant' ),
			'visitor_data'            => __( 'This reads the profile of the person viewing the page. For a logged-out visitor it reads nothing, but a saved fallback text can still show.', 'indigetal-site-assistant' ),
			'no_key_hides_block'      => __( 'No name is saved for this site value. When GreenShift uses this setting, the whole text block disappears.', 'indigetal-site-assistant' ),
			'empty_placeholder'       => __( 'This {CUSTOM:} placeholder has no usable field name. GreenShift then asks for all metadata of each listed page, and the page may stop with a PHP error.', 'indigetal-site-assistant' ),
			'quoted_sub_key'          => __( 'GreenShift does not find a part in brackets that has quotes here. It skips that part, so the result can be a larger value than intended.', 'indigetal-site-assistant' ),
			'missing_sub_key'         => __( 'If the row does not have a part in brackets, GreenShift skips that part, so the result can be a larger value than intended.', 'indigetal-site-assistant' ),
			'php_warning_without_row' => __( 'If this block renders without being given a row, PHP raises a warning. An empty row does not cause it. Inside a repeater, this can happen before the rows exist.', 'indigetal-site-assistant' ),
			'excerpt_from_content'    => __( "If the saved excerpt is empty, this normally shows text from the post's content.", 'indigetal-site-assistant' ),
			'api_address_elsewhere'   => __( 'This block reads its API address from `api_filters`, and none is saved there. The editor may save it in `extra_filters`, which this block does not use for the address.', 'indigetal-site-assistant' ),
			'saved_href_kept'         => __( 'This link also has a saved address. GreenShift reads the dynamic value, but when it finds one, the link still uses the saved address.', 'indigetal-site-assistant' ),
			'repeater_field_ignored'  => __( 'The saved `repeaterField` is not text, so GreenShift ignores it and reads the setting `field`.', 'indigetal-site-assistant' ),
			'later_placeholders'      => __( 'GreenShift looks up only the first {CUSTOM:} placeholder of each link text. A different one later in the text is not looked up. It stays visible as text, unless it is also the first placeholder of the other link text.', 'indigetal-site-assistant' ),
			'url_masked'              => __( 'Site Assistant hid a password or secret parameter in this address before checking it. A placeholder in the hidden part is not counted, so `url` may say `saved`.', 'indigetal-site-assistant' ),
		);
	}

	/** One plain sentence or more for each code of owners(). */
	private static function owner_explanations(): array {
		return array(
			'current_post'   => __( 'The current post: the post of the card inside a grid, otherwise normally the post of the page. After `newest_post` in the list, it is used only if no such post exists.', 'indigetal-site-assistant' ),
			'listed_posts'   => __( 'The posts that this grid or page list shows. After `current_post` in the list, GreenShift reads both and compares them.', 'indigetal-site-assistant' ),
			'chosen_post'    => __( 'The post chosen in this block. After `current_post` in the list, it is used only if there is no current post.', 'indigetal-site-assistant' ),
			'newest_post'    => __( 'The newest published post of the saved type.', 'indigetal-site-assistant' ),
			'post_author'    => __( 'The author of the post that `context` describes.', 'indigetal-site-assistant' ),
			'page_author'    => __( 'The author that the current query asks for, normally only on an author archive. It is not the author of the post.', 'indigetal-site-assistant' ),
			'visitor'        => __( 'The person who views the page. For a logged-out visitor there is no value.', 'indigetal-site-assistant' ),
			'current_term'   => __( 'The term of the current query, normally only on a term archive. If a post follows in the list, `notes` says when GreenShift uses the post.', 'indigetal-site-assistant' ),
			'chosen_term'    => __( 'The term chosen in this block.', 'indigetal-site-assistant' ),
			'page_object_id' => __( 'The term whose id is the id of the main object of the current query. On a term archive that is its term. On another page it can be an unrelated term that has the same number as the post, or none.', 'indigetal-site-assistant' ),
		);
	}

	/** One plain sentence or more for each `basis` of a context. */
	private static function context_explanations(): array {
		return array(
			'own_type'                 => __( 'The blocks are saved in this post, so its own post type counts.', 'indigetal-site-assistant' ),
			'block_conditions'         => __( "These are the post types in this Content Block's include conditions.", 'indigetal-site-assistant' ),
			'block_conditions_unclear' => __( 'Site Assistant did not work out the post type from the conditions of this Content Block. It uses only conditions for the single pages or the archive of a post type. It does not resolve nested groups of conditions, even if they name a post type, and gives no type for a template that shows when nothing is found.', 'indigetal-site-assistant' ),
			'pattern_placement'        => __( 'This is a pattern. The post type depends on where the pattern is placed.', 'indigetal-site-assistant' ),
			'type_without_page'        => __( 'Posts of this type have no page of their own, so the post type depends on the page that shows these blocks.', 'indigetal-site-assistant' ),
			'grid_type'                => __( 'This is the post type saved in the grid. It applies to the cards the grid shows; on some pages the grid may find no posts.', 'indigetal-site-assistant' ),
			'grid_type_may_change'     => __( 'This is the post type saved in the grid, but the grid follows the page. On an archive or in search results it can list other post types.', 'indigetal-site-assistant' ),
			'grid_products'            => __( 'This grid lists WooCommerce products, whatever post type is saved in it.', 'indigetal-site-assistant' ),
			'grid_default'             => __( 'With the data source settings saved in this grid, GreenShift always lists normal posts, whatever post type is saved in it.', 'indigetal-site-assistant' ),
			'grid_type_unclear'        => __( 'The settings of this grid do not name one registered post type for its cards. For example, it lists chosen posts, several types or any type.', 'indigetal-site-assistant' ),
			'grid_not_prepared'        => __( 'Site Assistant could not prepare the settings of this grid as GreenShift does, so the post type of its cards is not known.', 'indigetal-site-assistant' ),
			'nested_grid'              => __( "This grid contains another grid or an advanced listing. After that inner block, GreenShift can continue with the page's own posts or stop, so only the first card is sure to show a post of this grid.", 'indigetal-site-assistant' ),
			'page_list_type'           => __( 'This is the post type of the pages in this list.', 'indigetal-site-assistant' ),
			'page_list_empty'          => __( 'WordPress makes a page list only for a registered post type with parent and child posts. The saved type is not one, so the list is empty and nothing is read.', 'indigetal-site-assistant' ),
			'other_loop'               => __( 'These blocks are inside a post loop that is not a GreenShift grid. Site Assistant does not work out which posts it lists.', 'indigetal-site-assistant' ),
			'no_post_read'             => __( 'This does not read a post, so no post type applies. It reads something else, such as an option, a term, a user or a repeater row, or no usable post is chosen.', 'indigetal-site-assistant' ),
			'definite_post'            => __( 'A specific post is chosen in this block, so its post type counts.', 'indigetal-site-assistant' ),
			'definite_post_missing'    => __( 'A specific post is chosen in this block, but Site Assistant found no post with the saved id.', 'indigetal-site-assistant' ),
			'newest_post'              => __( 'This reads the newest published post of this type. If there is none, `fallback` in `extra` says whether the current post is used instead.', 'indigetal-site-assistant' ),
			'newest_type_unclear'      => __( 'This reads the newest published post of a saved type, but that is not one registered post type. For example, it can be any type.', 'indigetal-site-assistant' ),
		);
	}

	/** What Meta Box knows about the field of a `post_meta` binding, for each side that it reads. WordPress trims the name for the listed posts (class-wp-meta-query.php:703). */
	private static function meta_box( array $binding ): array {
		$name = $binding['extra']['trimmed_key'] ?? $binding['extra']['base_key'] ?? $binding['key'] ?? '';
		return array( 'context' => self::field_check( $name, $binding['context']['post_types'] ) )
			+ ( isset( $binding['listed_posts'] ) ? array( 'listed_posts' => self::field_check( trim( $name ), $binding['listed_posts']['post_types'] ) ) : array() );
	}

	/** Looks a field name up in Meta Box's registry; meta_box_explanations() has the text of each `status`. $types: `post_types` of a context. */
	private static function field_check( string $name, ?array $types ): array {
		$active = function_exists( 'rwmb_get_registry' );
		$found  = $active && '' !== $name ? array_filter( array_map( static fn( array $fields ): ?array => $fields[ $name ] ?? null, rwmb_get_registry( 'field' )->get_by_object_type( 'post' ) ) ) : array();
		$absent = array_diff( $types ?? array(), array_keys( $found ) );
		$map    = array();
		foreach ( $found as $type => $field ) { // Another plugin can register any bytes.
			$map[ wp_scrub_utf8( (string) $type ) ] = array( 'type' => wp_scrub_utf8( (string) ( $field['type'] ?? '' ) ), 'clone' => (bool) ( $field['clone'] ?? false ), 'storage' => is_object( $field['storage'] ?? null ) ? wp_scrub_utf8( get_class( $field['storage'] ) ) : '' );
		}
		$status = match ( true ) {
			! $active => 'metabox_inactive',
			'' === $name => 'no_key',
			array() === $types => 'no_post_read',
			! $found => 'not_registered',
			null === $types => 'context_unknown',
			! $absent => 'registered',
			default => count( $absent ) < count( $types ) ? 'registered_for_some' : 'other_types_only',
		};
		return array( 'field' => $name, 'status' => $status, 'registered_for' => (object) $map );
	}

	/** One plain sentence or more for each `status` of field_check(), and for a `registered_for` that is not empty. */
	private static function meta_box_explanations(): array {
		return array(
			'metabox_inactive'    => __( 'Meta Box is not active, so Site Assistant could not look the field up.', 'indigetal-site-assistant' ),
			'no_key'              => __( 'There is no usable field name to look up.', 'indigetal-site-assistant' ),
			'no_post_read'        => __( 'No post is read here, so there is no post type to check the field against.', 'indigetal-site-assistant' ),
			'not_registered'      => __( 'Meta Box has no post field with this name. That is not proof of a mistake: WordPress, a theme or another plugin can own the name. Fields of terms are not checked. A field inside a group is also not found under its own name, because Meta Box registers only the group.', 'indigetal-site-assistant' ),
			'context_unknown'     => __( 'Meta Box has this field, but the post type that is read here is not known. Compare it with `registered_for`.', 'indigetal-site-assistant' ),
			'registered'          => __( 'Meta Box has this field for every post type that is read here.', 'indigetal-site-assistant' ),
			'registered_for_some' => __( 'Meta Box has this field for some of the post types that are read here, but not for all.', 'indigetal-site-assistant' ),
			'other_types_only'    => __( 'Meta Box has this field, but not for a post type that is read here.', 'indigetal-site-assistant' ),
			'registered_for'      => __( 'The post types that have this field in Meta Box. A part of the name in brackets is not checked. GreenShift reads normal post metadata: if `storage` is not `RWMB_Post_Storage`, or `type` is `taxonomy`, the value is normally saved elsewhere and GreenShift may not find it.', 'indigetal-site-assistant' ),
		);
	}

	/** What MB Relationships knows about the relationship id of a binding: `id` as GreenShift passes it on, escaped as by esc_attr() but without callbacks of the site. `context` and `listed_posts` say whether the post types of those contexts fit. relationship_explanations() has the text of each code. */
	private static function relationship( array $binding ): array {
		$id    = _wp_specialchars( (string) $binding['key'], ENT_QUOTES, 'UTF-8' ); // Without a charset it reads an option, which has filters.
		$found = class_exists( 'MB_Relationships_API' ) ? \MB_Relationships_API::get_relationship_settings( $id ) : null;
		if ( ! is_array( $found ) || '' === $id ) {
			return array( 'id' => $id, 'status' => ! class_exists( 'MB_Relationships_API' ) ? 'relationships_inactive' : ( '' === $id ? 'no_id' : 'not_registered' ) );
		}
		$text = static fn( mixed $value ): ?string => is_string( $value ) && '' !== $value ? wp_scrub_utf8( $value ) : null;
		$side = static fn( mixed $side ): array => array( 'object_type' => $text( $side['object_type'] ?? null ) ) + ( 'post' === ( $side['object_type'] ?? null ) ? array( 'post_type' => $text( $side['field']['post_type'] ?? null ) ) : array() );
		$ends = array( 'from' => $side( $found['from'] ?? null ), 'to' => $side( $found['to'] ?? null ) );
		$swap = array( 'from' => 'to', 'to' => 'from' );
		$type = $binding['listed_posts']['post_types'];
		$at   = array( $swap[ $binding['extra']['side'] ] ); // The sides where the listed posts can be; the current post is opposite.
		if ( ! empty( $found['reciprocal'] ) ) { // Both directions count, but each pair still needs one post on each side.
			$fits = array_map( static fn( array $end ): string => self::side_fit( $type, array( $end ) ), $ends );
			$at   = array_keys( $fits, 'type_fits', true ) ?: array_keys( $fits, 'side_unclear', true ) ?: array_keys( array_diff( $fits, array( 'not_posts' ) ) );
		}
		$pick = static fn( array $names ): array => array_values( array_intersect_key( $ends, array_flip( $names ) ) );
		return array( 'id' => $id, 'status' => 'registered', 'reciprocal' => ! empty( $found['reciprocal'] ) ) + $ends
			+ array( 'context' => self::side_fit( $binding['context']['post_types'], $pick( array_diff( $swap, $at ) ?: $swap ) ), 'listed_posts' => self::side_fit( $type, $pick( $at ) ) );
	}

	/** How post types fit the sides of a relationship where these posts can be, taken together. $types: `post_types` of a context. */
	private static function side_fit( ?array $types, array $sides ): string {
		$posts = array_filter( $sides, static fn( array $side ): bool => in_array( $side['object_type'], array( 'post', null ), true ) ); // Null is not known.
		$named = array_filter( array_column( $posts, 'post_type' ), 'is_string' );
		$left  = array_diff( $types ?? array(), $named );
		return match ( true ) {
			! $posts => 'not_posts',
			null === $types => 'type_unknown',
			! $left => 'type_fits',
			count( $named ) < count( $posts ) => 'side_unclear',
			count( $left ) < count( $types ) => 'some_types_fit',
			default => 'other_type',
		};
	}

	/** One plain sentence or more for each `status` of relationship(), and for each code of side_fit(). */
	private static function relationship_explanations(): array {
		return array(
			'relationships_inactive' => __( 'MB Relationships is not active, so nothing uses this setting. The grid then lists posts of its type without this filter.', 'indigetal-site-assistant' ),
			'no_id'                  => __( 'No usable relationship id is saved. When GreenShift runs the query of this grid outside wp-admin, MB Relationships finds no relationship and stops with a PHP error.', 'indigetal-site-assistant' ),
			'not_registered'         => __( 'MB Relationships has no relationship with this id. When GreenShift runs the query of this grid outside wp-admin, it passes this id on, and MB Relationships stops with a PHP error.', 'indigetal-site-assistant' ),
			'registered'             => __( 'MB Relationships has this relationship. `from` and `to` say what it connects. `side` in `extra` says on which side GreenShift puts the current post; the listed posts are on the other. If `reciprocal` is true, both directions count. A `post_type` of null means that the relationship names no usable post type.', 'indigetal-site-assistant' ),
			'type_fits'              => __( 'The relationship connects posts of this type on the side where these posts are. This does not show that any posts are connected.', 'indigetal-site-assistant' ),
			'some_types_fit'         => __( 'The relationship connects some of these post types on the side where these posts are, but not all of them. For the others, no match is expected.', 'indigetal-site-assistant' ),
			'other_type'             => __( 'The relationship connects another post type on the side where these posts are, so no match is expected. MB Relationships compares only id numbers, so a connection saved earlier can still match.', 'indigetal-site-assistant' ),
			'not_posts'              => __( 'The relationship connects something other than posts, such as users or terms, on the side where these posts would have to be. MB Relationships compares only id numbers, so a post it finds there only happens to have the same number.', 'indigetal-site-assistant' ),
			'side_unclear'           => __( 'The relationship does not name a usable type on a side where these posts can be, so Site Assistant cannot say whether they fit.', 'indigetal-site-assistant' ),
			'type_unknown'           => __( 'The type of these posts is not known, so Site Assistant cannot compare it with the relationship. MB Relationships chooses a post type only for a query that has none: the one saved for the side opposite the current post, unchanged even if it is empty or not text, or `any` if none is saved there.', 'indigetal-site-assistant' ),
		);
	}

	/** What GreenShift's own check says about a key. The checks have filters, so a site callback can throw; contain() then keeps the hooks usable. */
	private static function gate( string $gate, ?string $key ): string {
		$check = 'acpt_option' === $gate ? 'gspb_dynamic_acpt_option_db_name' : "gspb_dynamic_can_read_$gate";
		if ( 'none' === $gate || null === $key ) {
			return 'none' === $gate ? 'not_gated' : 'not_checked';
		}
		if ( ! function_exists( $check ) ) {
			return 'greenshift_inactive';
		}
		try {
			return HookIsolation::contain( static fn(): bool => (bool) $check( $key ) ) ? 'allowed' : 'blocked';
		} catch ( \Throwable ) {
			return 'check_failed';
		}
	}
}
