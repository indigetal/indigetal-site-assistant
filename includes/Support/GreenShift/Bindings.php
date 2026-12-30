<?php
/** @package Indigetal\SiteAssistant */

namespace Indigetal\SiteAssistant\Support\GreenShift;

defined( 'ABSPATH' ) || exit;

/** Lists the fields that a saved GreenShift block reads when it renders. Checked against GreenShift Query 5.9.9.2. */
final class Bindings {

	/** The Meta block types that GreenShift tests before it looks for the field `product_image_gallery_1` (rest.php:613-852). `attributelink` comes later, but is left out like the other product types. */
	private const BEFORE_GALLERY = array( 'custom', 'sitename', 'sitedescription', 'currentyear', 'currentmonth', 'today', 'todayplus1', 'todayplus2', 'todayplus3', 'todayplus7', 'siteoption', 'acfsiteoption', 'querystring', 'transient', 'attribute', 'local', 'swatch', 'checkattribute', 'attributelink', 'vendor', 'taxonomy', 'taxonomylink', 'archivename', 'archivedescription', 'archivecount', 'archivemeta', 'author', 'author_meta', 'currentuser_meta', 'author_name', 'author_name_link', 'author_mail_link', 'author_description', 'currentuser_name', 'currentuser_link', 'currentuser_description', 'post_date', 'comment_count', 'permalink', 'post_parent_title', 'post_parent_link' );

	/**
	 * @return list<array> For one node from BlockParser, without its inner blocks: {path, block, gs_id, kind, key, attribute, extra}. `extra.gate` names the GreenShift check on the key, or `none`.
	 *                     `extra.base_key` is set if GreenShift splits a `name[sub]` key. `key` is null if unusable; `extra.problem` says why. It is always null for the kind `remote_request`.
	 * @param ?array $repeater The path of the nearest repeater around the node, from inner_repeater(). An empty list means none; null means not known, and leaves out the kind `repeater_row`.
	 */
	public static function extract( array $node, ?array $repeater = null ): array {
		$attrs = is_array( $node['attrs'] ?? null ) ? $node['attrs'] : array();
		return match ( $node['blockName'] ?? null ) {
			'greenshift-blocks/meta' => self::meta( $node, $attrs, $repeater ),
			'greenshift-blocks/querygrid', GridPreparation::LISTING => self::grid( $node, $attrs ),
			'greenshift-blocks/visibility-block' => self::visibility( $node, $attrs, $repeater ),
			'greenshift-blocks/pagelist' => self::pagelist( $node, $attrs ),
			'greenshift-blocks/repeater' => self::repeater( $node, $attrs, $repeater ),
			default => self::settings( $node, $attrs, $repeater ),
		};
	}

	/** The `$repeater` argument of extract() for a node's inner blocks. GreenShift puts a row into the saved blocks, so it never enters a pattern, and the nearest repeater's row wins (repeater/block.php:163-190). */
	public static function inner_repeater( array $node, ?array $repeater ): ?array {
		return match ( $node['blockName'] ?? null ) {
			'greenshift-blocks/repeater' => $node['path'],
			'core/block', 'core/pattern' => array(),
			default => $repeater,
		};
	}

	/**
	 * Inside a repeater, the row that a setting reads, and then its own source: GreenShift uses that only if the row is empty, not if the row lacks the field.
	 * `also_read` `before_rows`: WordPress renders inner blocks before the repeater has rows and GreenShift drops that output, so the own source can be read, or its API called, even then.
	 */
	private static function with_row( array $node, string $attribute, mixed $field, ?array $repeater, array $extra, array $own ): array {
		if ( ! $repeater || ! $field ) {
			return $own;
		}
		foreach ( $own as $index => $binding ) {
			$own[ $index ]['extra'] += array( 'used_when' => 'row_empty', 'also_read' => 'before_rows' );
		}
		return array( self::binding( $node, $attribute, $field, array( 'repeater_row', 'none', true ), $extra + array( 'repeater_path' => $repeater, 'used_when' => 'row_not_empty' ) ), ...$own );
	}

	/**
	 * The fields that a grid's data source and conditions read (query.php:1097-1182,1391-1594). `extra.read_from` says whose field it is, in reading order: `current_post` is the post around the grid, `current_term` only counts on a term archive.
	 * `extra.trimmed_key` is set if WordPress trims a condition's key (class-wp-meta-query.php:636,703).
	 */
	private static function grid( array $node, array $attrs ): array {
		$ids    = is_array( $attrs['ids'] ?? null ) && $attrs['ids'] ? 'saved' : ''; // GreenShift ignores an empty list.
		$branch = BranchNotes::describe( array( 'ids' => $ids ) + $attrs )['branch'];
		$grid   = 'greenshift-blocks/querygrid' === $node['blockName']; // It declares both settings below as text, so WordPress empties any other value. The listing does not declare them (querygrid/block.php:149-156).
		list( $field, $side ) = array_map( static fn( string $name ): mixed => $grid && is_scalar( $attrs[ $name ] ?? null ) && ! is_string( $attrs[ $name ] ) ? '' : $attrs[ $name ] ?? '', array( 'additional_field', 'additional_type' ) );
		$source = match ( $branch ) { // Kind, and what `extra` says.
			'itemrelationship' => array( 'post_meta', array( 'read_from' => array( 'current_term', 'current_post' ) ) ),
			'relatedbyfield' => array( 'post_meta', array( 'read_from' => array( 'current_post', 'listed_posts' ) ) ),
			'metaboxrelationship' => array( 'relationship', array( 'read_from' => array( 'current_post' ), 'side' => 'to' == $side ? 'to' : 'from' ) ), // Loose, as in GreenShift.
			default => null,
		};
		$extra  = array( 'data_source' => $branch );
		$found  = $source ? array( self::binding( $node, 'additional_field', $field, array( $source[0], 'none', false ), $extra + $source[1] ) ) : array();
		if ( 'metaboxrelationship' === $branch && is_scalar( $field ) && '0' === (string) $field ) { // GreenShift passes this id on (query.php:1174-1176).
			$found[0]['key'] = '0';
			unset( $found[0]['extra']['problem'] );
		}
		$extra += array( 'read_from' => array( 'listed_posts' ) );
		foreach ( is_array( $attrs['conditions_arr'] ?? null ) ? $attrs['conditions_arr'] : array() as $index => $condition ) {
			$by = is_array( $condition ) ? $condition['query_by'] ?? null : null;
			if ( 'taxonomy' === $by ) {
				$found[] = self::binding( $node, "conditions_arr[$index].tax_name", $condition['tax_name'] ?? '', array( 'taxonomy', 'none', false ), $extra );
			} elseif ( 'custom_meta' === $by ) {
				$key     = $condition['custom_field_key'] ?? '';
				$compare = $condition['custom_field_compare'] ?? '';
				$trimmed = is_string( $key ) && 'noexist' !== $compare && ! ( is_string( $compare ) && 'NOT EXISTS' === strtoupper( $compare ) ) ? trim( $key ) : $key;
				$found[] = self::binding( $node, "conditions_arr[$index].custom_field_key", '' === $trimmed ? '' : $key, array( 'post_meta', 'none', false ), $extra + ( in_array( $trimmed, array( $key, '' ), true ) ? array() : array( 'trimmed_key' => $trimmed ) ) );
			}
		}
		return $found;
	}

	/** What a visibility block tests: its main settings, then its extra conditions, where GreenShift ignores `user` (visibility-block/block.php:215-296,541-638). `extra.read_from` is as in grid(). */
	private static function visibility( array $node, array $attrs, ?array $repeater ): array {
		$items = array( '' => $attrs );
		foreach ( is_array( $attrs['conditions_arr'] ?? null ) ? $attrs['conditions_arr'] : array() as $index => $condition ) {
			$items[ "conditions_arr[$index]." ] = is_array( $condition ) ? $condition : array();
		}
		$found = 'repeater' === ( $attrs['query_by'] ?? null ) ? self::row_only( $node, 'custom_field_key', $attrs['custom_field_key'] ?? '', $repeater, 'main_condition_true' ) : array(); // An extra condition of this type counts as true.
		foreach ( $items as $prefix => $item ) {
			$main   = '' === $prefix;
			$by     = $item['query_by'] ?? null;
			$text   = $item['url_path_field'] ?? '';
			$source = match ( true ) { // As in meta(), then the setting with the key, and `extra`.
				'custom_meta' === $by => array( 'post_meta', 'post_meta', true, 'custom_field_key', array( 'read_from' => array( 'current_post' ) ) ),
				'taxonomy_meta' === $by => array( 'term_meta', 'none', false, 'custom_field_key', array( 'read_from' => array( 'current_term' ) ) ),
				'taxonomy' === $by => array( 'taxonomy', 'none', false, 'tax_name', array( 'read_from' => array( 'current_term', 'current_post' ) ) ),
				'user' === $by && $main && ! empty( $item['custom_field_key'] ) && ! empty( $item['custom_field_value'] ) => array( 'user_meta', 'none', false, 'custom_field_key', array( 'read_from' => array( empty( $item['use_author_data'] ) ? 'visitor' : 'post_author' ) ) ),
				'url_path' === $by && ( ! $main || empty( $item['is_pagination'] ) ) => array( 'query_string', 'none', false, 'url_path_field', array( 'match' => is_string( $text ) && str_starts_with( $text, 'REGEX' ) ? 'regex' : 'contains' ) ), // The key is searched for in the whole query string.
				default => null,
			};
			if ( $source ) {
				$found[] = self::binding( $node, $prefix . $source[3], $item[ $source[3] ] ?? '', $source, $source[4] );
			}
		}
		return $found;
	}

	/** The first {CUSTOM:key} in each link text, the only one that GreenShift fills in (pagelist/block.php:134-171). It reads the key from every listed page. */
	private static function pagelist( array $node, array $attrs ): array {
		$found = array();
		foreach ( array( 'link_before', 'link_after' ) as $name ) {
			if ( is_string( $attrs[ $name ] ?? null ) && preg_match( '/{CUSTOM:(.*?)}/', $attrs[ $name ], $match ) ) {
				$found[] = self::binding( $node, $name, $match[1], array( 'post_meta', 'none', false ), array( 'read_from' => array( 'listed_posts' ), 'post_type' => ( $attrs['postType'] ?? '' ) ?: 'page' ) );
			}
		}
		return $found;
	}

	/**
	 * Where a repeater gets its rows (repeater/block.php:207-1057). Other types, such as `comments`, read no named field. `extra.repeater_field` is set if an outer repeater's row can replace this source.
	 * `extra.source` and `post_id`, `newest_of` (newest published post of that type) or `fallback_post_id` (used without a current post) say whose field it is; `extra.fallback` is used if `newest_of` finds nothing.
	 */
	private static function repeater( array $node, array $attrs, ?array $repeater ): array {
		$type    = is_string( $attrs['repeaterType'] ?? null ) ? $attrs['repeaterType'] : 'acf'; // WordPress puts the default in place of an invalid value.
		$saved   = $attrs['dynamicField'] ?? '';
		$field   = is_string( $saved ) ? $saved : array();
		$extra   = array( 'type' => $type ) + ( ! $field && is_string( $attrs['repeaterField'] ?? null ) && $attrs['repeaterField'] ? array( 'repeater_field' => $attrs['repeaterField'] ) : array() );
		$filters = is_array( $attrs['extra_filters'] ?? null ) ? $attrs['extra_filters'] : array();
		$clean   = static fn( string $name ): mixed => ( is_array( $filters[ $name ] ?? '' ) ? $filters[ $name ] : sanitize_text_field( (string) ( $filters[ $name ] ?? '' ) ) ) ?: ''; // As GreenShift cleans them (query.php:21-32).
		$from    = is_string( $attrs['sourceType'] ?? null ) ? $attrs['sourceType'] : 'latest_item';
		$id      = is_numeric( $attrs['postId'] ?? null ) ? max( 0, (int) $attrs['postId'] ) : 0;
		$newest  = is_string( $attrs['post_type'] ?? null ) && $attrs['post_type'] ? $attrs['post_type'] : 'post';
		$post    = array( 'source' => $from ) + ( 'latest_item' === $from ? array_filter( array( 'fallback_post_id' => $id ) ) : ( $id ? array( 'post_id' => $id ) : array( 'newest_of' => $newest ) ) );
		$near    = $post + ( isset( $post['newest_of'] ) ? array( 'fallback' => 'current_post' ) : array() );
		$acf     = function_exists( 'get_field' );
		$missing = ( 'acfsiteoption' === $type && ! $acf ) || ( in_array( $type, array( 'ase', 'aseoptionrepeater' ), true ) && ! function_exists( 'get_cf' ) );
		$option  = array( $clean( 'option_name' ), 'extra_filters.option_name' );
		$shown   = $clean( 'show_current' ) ? $clean( 'get_current_data' ) : null;
		$terms   = null === $shown ? array( 'terms' => 'top_level' ) : array( 'terms' => 'post' ) + ( 'loop' === $shown ? array() : array( 'terms_on_term_archive' => 'term' === $shown ? 'queried_term' : 'queried_term_children' ) ) + $near;
		$source  = match ( true ) { // As in meta(), then the key, the setting that holds it, and `extra`.
			'api_request' === $type => self::api_request( $attrs ),
			'taxonomy' === $type => array( 'taxonomy', 'none', false, $clean( 'taxonomy' ) ?: 'category', 'extra_filters.taxonomy', $terms ),
			'users' === $type && 'field' === $clean( 'source' ) => array( 'post_meta', 'post_meta', true, $clean( 'field' ), 'extra_filters.field', $near ),
			in_array( $type, array( 'users', 'comments', 'ce' ), true ), 'query_args' === $type && ( ! $field || ( is_array( $attrs['query_filters'] ?? null ) && $attrs['query_filters'] ) ) => null,
			'site_data' === $type => array( 'option', 'option', false, ...$option, array() ),
			'transient' === $type => array( 'transient', 'transient', false, ...$option, array() ),
			'acptoptionrepeater' === $type => array( 'option', 'acpt_option', false, ...$option, array() ), // Not an option name yet: gspb_dynamic_acpt_option_db_name() finds it.
			in_array( $type, array( 'acfsiteoption', 'aseoptionrepeater' ), true ) && ! ( $missing && $field ) => array( 'option', 'none', false, ...$option, $missing ? array( 'problem' => 'plugin_missing' ) : array() ),
			'taxonomymeta' === $type => array( 'term_meta', 'post_meta', true, $clean( 'taxonomy_meta_field' ), 'extra_filters.taxonomy_meta_field', array( 'read_from' => array( 'current_term' ) ) ),
			'metajson' === $type => array( 'post_meta', 'post_meta', true, $attrs['field'] ?? '', 'field', $post ),
			in_array( $type, array( 'relationpostids', 'relationpostobj' ), true ) => array( 'post_meta', $acf ? 'none' : 'post_meta', ! $acf, $field, 'dynamicField', $post ),
			default => array( 'post_meta', 'post_meta', 'acpt' !== $type && ! ( 'acf' === $type && $acf ) && ! ( 'ase' === $type && ! $missing ), $field, 'dynamicField', $post ), // Also the option types without their plugin.
		};
		$own     = $source ? array( array_replace( self::binding( $node, $source[4], $source[3], $source, $extra + $source[5] ), 'api_request' === $type ? array( 'key' => null ) : array() ) ) : array();
		$link    = null === $repeater || empty( $attrs['container_link'] ) ? array() : self::row_only( $node, 'linkTypeField', $attrs['linkTypeField'] ?? '', $node['path'], 'no_link', true );
		if ( $link && $link[0]['key'] && ! empty( $attrs['linkTitleField'] ) ) { // GreenShift reads the title only if the row has a link (repeater/block.php:1113-1115).
			$link[] = array_merge_recursive( self::row_only( $node, 'linkTitleField', $attrs['linkTitleField'], $node['path'], 'no_title', true )[0], array( 'extra' => array( 'depends_on' => 'linkTypeField' ) ) );
		}
		return array_merge( self::with_row( $node, 'repeaterField', $extra['repeater_field'] ?? '', $repeater, array( 'type' => $type, 'without_row' => 'own_source' ), $own ), $link );
	}

	/** An API request, without its address, headers, body or cache name, which can hold secrets. `possible` means that GreenShift may call WordPress's HTTP functions, not that a request leaves the site (repeater/block.php:730-750). */
	private static function api_request( array $attrs ): array {
		$state = static function ( string $name ) use ( $attrs ): string {
			$value = is_array( $attrs['api_filters'] ?? null ) ? $attrs['api_filters'][ $name ] ?? '' : '';
			$text  = is_array( $value ) ? '' : sanitize_text_field( (string) $value );
			return match ( true ) { is_array( $value ) && array() !== $value => 'invalid', ! $text => 'missing', str_contains( $text, '{{' ) => 'placeholders', default => 'saved' };
		};
		$url   = $state( 'apiUrl' );
		$both  = array( $state( 'apiUrlcache' ), $state( 'apiUrltransient' ) );
		$cache = in_array( 'missing', $both, true ) ? 'off' : ( in_array( 'placeholders', $both, true ) ? 'depends' : 'on' );
		$extra = array( 'remote_http_at_render' => 'invalid' === $url || ( 'missing' === $url && 'off' === $cache ) ? 'no' : 'possible', 'url' => $url, 'cache' => $cache );
		return array( 'remote_request', 'none', false, 'not shown', 'api_filters', $extra + match ( $url ) { 'missing' => array( 'problem' => 'no_url' ), 'invalid' => array( 'problem' => 'invalid_url' ), default => array() } );
	}

	/**
	 * A setting that reads only a row. `without_row`: `permalink` is where the link points if the block prints, `main_condition_true` does not promise that the block shows.
	 * GreenShift passes the row only to a block with a saved `repeaterField`, even an empty one (repeater/block.php:163-173). With `$own_rows`, it is the link of a repeater around its own rows, which always has them and does not split the key.
	 */
	private static function row_only( array $node, string $attribute, mixed $key, ?array $repeater, string $without, bool $own_rows = false ): array {
		$used  = $own_rows || isset( $node['attrs']['repeaterField'] ) ? array( 'used_when' => 'row_not_empty' ) : array( 'problem' => 'row_not_passed' );
		$extra = array( 'without_row' => $without ) + ( $repeater ? array( 'repeater_path' => $repeater ) + $used : array( 'problem' => 'no_repeater' ) );
		return null === $repeater ? array() : array( self::binding( $node, $attribute, $key, array( 'repeater_row', 'none', ! $own_rows ), $extra ) );
	}

	/** The enabled dynamic settings that GreenShift reads in an element, heading or text block (core 13.3.0, element/block.php:590-690 and init.php:1515-1528). */
	private static function settings( array $node, array $attrs, ?array $repeater ): array {
		$name     = $node['blockName'] ?? null;
		$element  = 'greenshift-blocks/element' === $name;
		$tag      = $element ? $attrs['tag'] ?? null : null;
		$settings = array(
			'dynamictext'  => $element || 'greenshift-blocks/heading' === $name || ( 'greenshift-blocks/text' === $name && ! empty( $attrs['textContent'] ) ) ? $attrs['dynamictext'] ?? null : null,
			'dynamiclink'  => in_array( $tag, array( 'img', 'video', 'audio', 'a' ), true ) ? $attrs['dynamiclink'] ?? null : null,
			'dynamicextra' => 'video' === $tag ? $attrs['dynamicextra'] ?? null : null,
		);
		foreach ( $element && is_array( $attrs['dynamicAttributes'] ?? null ) ? $attrs['dynamicAttributes'] : array() as $index => $setting ) {
			$settings[ "dynamicAttributes[$index]" ] = $setting;
		}
		$settings = array_filter( $settings, static fn( mixed $setting ): bool => is_array( $setting ) && ! empty( $setting['dynamicEnable'] ) );
		return array_merge( array(), ...array_values( array_map( static fn( string $place, array $setting ): array => self::dynamic( $node, $place, $setting, $repeater ), array_keys( $settings ), $settings ) ) );
	}

	/** One enabled setting, as GSPB_make_dynamic_text() treats it (rest.php:2878-3138). */
	private static function dynamic( array $node, string $place, array $setting, ?array $repeater ): array {
		$type   = $setting['dynamicType'] ?? null;
		$data   = $setting['dynamicPostData'] ?? '';
		$source = match ( true ) { // As in meta(), with the key always given.
			'custom' === $type => array( 'post_meta', 'post_meta', true, $setting['dynamicField'] ?? '' ),
			'postdata' !== $type => self::other_type( $type, $setting ),
			'post_image' === $data => array( 'post_meta', 'none', false, '_thumbnail_id' ),
			'product_image_gallery_1' === $data => array( 'post_meta', 'none', false, '_product_image_gallery' ),
			'post_author' === $data => array( 'user_field', 'none', false, 'display_name' ),
			in_array( $data, array( 'post_date', 'post_modified', 'permalink' ), true ) => array( 'post_field', 'none', false, $data ),
			in_array( $data, array( 'post_parent_title', 'post_parent_link' ), true ) => array( 'post_field', 'none', false, 'post_parent' ),
			in_array( $data, array( 'fullcontent', 'fullcontentfilters' ), true ) => array( 'post_field', 'none', false, 'post_content' ),
			default => array( 'post_field', 'post_field', false, $data ),
		};
		$choice = match ( $type ) { 'postdata' => 'dynamicPostData', 'sitedata' => 'dynamicSiteData', 'authordata', 'user_data' => 'dynamicAuthorData', default => null };
		$extra  = array( 'type' => $type ) + ( $choice ? array( 'data' => $setting[ $choice ] ?? '' ) : array() ) + array( 'source' => $setting['dynamicSource'] ?? '' );
		$object = 'taxonomy' === $type ? 'term' : 'post';
		$id     = (int) ( $setting[ 'term' === $object ? 'dynamicTaxonomyId' : 'dynamicPostId' ] ?? 0 );
		if ( in_array( $type, array( 'sitedata', 'user_data' ), true ) ) { // These ignore the saved post. Without ACF, an ACF option is read as a field of post 0.
			$extra += 'post_meta' === ( $source[0] ?? null ) ? array( 'problem' => 'no_post' ) : array();
		} elseif ( 'definite_item' === $extra['source'] ) {
			$extra += $id ? array( "{$object}_id" => $id ) : array( 'problem' => "no_$object" );
		}
		$extra += empty( $setting['repeaterField'] ) ? array() : array( 'repeater_field' => $setting['repeaterField'] );
		$own    = $source ? array( self::binding( $node, "$place." . ( $source[4] ?? ( 'custom' === $type ? 'dynamicField' : 'dynamicPostData' ) ), $source[3], $source, $extra ) ) : array();
		return self::with_row( $node, "$place.repeaterField", $setting['repeaterField'] ?? '', $repeater, array( 'without_row' => 'saved_type' ), $own );
	}

	/** The Meta block, as gspb_query_get_custom_value() treats its `type` (rest.php:570-1012). */
	private static function meta( array $node, array $attrs, ?array $repeater ): array {
		$type   = $attrs['type'] ?? 'custom';
		$acf    = function_exists( 'get_field' );
		$source = match ( $type ) { // Kind, gate, and whether GreenShift splits a `name[sub]` key, and the key if the type sets it.
			'checkmeta' => array( 'post_meta', 'none', false ),
			'acfmulti', 'acf_file', 'acf_file_title', 'acfimage', 'acfrepeater', 'acfrepeatertable' => array( 'post_meta', $acf ? 'none' : 'post_meta', ! $acf ),
			'acfsiteoption' => array( $acf ? 'option' : 'post_meta', 'post_meta', true ),
			'siteoption' => array( 'option', 'option', true ),
			'transient' => array( 'transient', 'transient', true ),
			'querystring' => array( 'query_string', 'none', true ),
			'vendor', 'author', 'author_meta', 'currentuser_meta' => array( 'user_meta', 'user_meta', false ),
			'archivemeta' => array( 'term_meta', 'none', false ),
			'taxonomy', 'taxonomylink' => array( 'taxonomy', 'none', false ),
			'sitename', 'sitedescription', 'currentyear', 'currentmonth', 'date', 'today', 'todayplus1', 'todayplus2', 'todayplus3', 'todayplus7', 'archivename', 'archivedescription', 'archivecount', 'repeater', 'attribute', 'local', 'swatch', 'checkattribute', 'attributelink' => null, // No stored key, or a product attribute.
			'author_name', 'author_name_link', 'currentuser_name', 'currentuser_link' => array( 'user_field', 'none', false, 'display_name' ),
			'author_mail_link' => array( 'user_field', 'none', false, 'user_email' ),
			'author_description', 'currentuser_description' => array( 'user_field', 'none', false, 'user_description' ),
			'post_title', 'post_date', 'post_modified', 'comment_count', 'permalink' => array( 'post_field', 'none', false, $type ),
			'excerpt' => array( 'post_field', 'none', false, 'post_excerpt' ),
			'fullcontent', 'fullcontentfilters' => array( 'post_field', 'none', false, 'post_content' ),
			'post_id' => array( 'post_field', 'none', false, 'ID' ),
			'post_parent_title', 'post_parent_link' => array( 'post_field', 'none', false, 'post_parent' ),
			default => array( 'post_meta', 'post_meta', true ), // `custom`, and GreenShift's own fallback.
		};
		$name   = empty( $attrs['repeaterField'] ) ? 'field' : 'repeaterField';
		$field  = is_string( $attrs[ $name ] ?? '' ) ? trim( $attrs[ $name ] ?? '' ) : $attrs[ $name ]; // GreenShift trims only this field.
		$extra  = array( 'source' => $attrs['source'] ?? 'latest_item' );
		$extra += 'definite_item' === $extra['source'] && ! empty( $attrs['selectedPostId'] ) && is_numeric( $attrs['selectedPostId'] ) ? array( 'post_id' => (int) $attrs['selectedPostId'] ) : array(); // WordPress drops other values. 0.5 becomes 0, as in GreenShift.
		$found  = array();
		if ( 'product_image_gallery_1' === $field && ! in_array( $type, self::BEFORE_GALLERY, true ) ) { // GreenShift reads this without a post id.
			$found[] = self::binding( $node, $name, '_product_image_gallery', array( 'post_meta', 'none', false ), array( 'type' => $type ) + $extra + array( 'problem' => 'no_post' ) );
		} elseif ( $source ) {
			$found[] = self::binding( $node, isset( $source[3] ) ? 'type' : $name, $source[3] ?? $field, $source, array( 'type' => $type ) + $extra );
		} elseif ( 'repeater' === $type ) {
			$found = self::row_only( $node, $name, $field, $repeater, empty( $attrs['show_empty'] ) ? 'prints_nothing' : 'prints_empty_marker' );
		}
		return array_merge( $found, self::meta_link( $node, $attrs, $extra, $repeater ) );
	}

	/** The link around a Meta block (meta/block.php:174-184). Other link types use the permalink. */
	private static function meta_link( array $node, array $attrs, array $extra, ?array $repeater ): array {
		if ( ! empty( $attrs['link_enable'] ) && 'repeater' === ( $attrs['linkType'] ?? null ) ) {
			return self::row_only( $node, 'linkTypeField', $attrs['linkTypeField'] ?? '', $repeater, 'permalink' );
		}
		$source = match ( empty( $attrs['link_enable'] ) ? null : $attrs['linkType'] ?? null ) {
			'field' => array( 'post_meta', 'post_meta', true ),
			'authormeta', 'currentusermeta' => array( 'user_meta', 'user_meta', true ),
			'taxonomymeta' => array( 'term_meta', 'post_meta', true ),
			default => null,
		};
		return $source ? array( self::binding( $node, 'linkTypeField', $attrs['linkTypeField'] ?? '', $source, array( 'type' => $attrs['linkType'] ) + $extra ) ) : array();
	}

	/** The source for the types other than `custom` and `postdata`, with the key and the setting that holds it. Null if no stored key is read. */
	private static function other_type( mixed $type, array $setting ): ?array {
		$acf  = function_exists( 'get_field' );
		$user = in_array( $type, array( 'authordata', 'user_data' ), true ) ? $setting['dynamicAuthorData'] ?? '' : null;
		$term = $setting['dynamicTaxonomyField'] ?? '';
		$site = match ( 'sitedata' === $type ? $setting['dynamicSiteData'] ?? null : null ) {
			'siteoption' => array( 'option', 'option' ),
			'transient' => array( 'transient', 'transient' ),
			'querystring' => array( 'query_string', 'none' ),
			'acfsiteoption' => array( $acf ? 'option' : 'post_meta', 'post_meta' ),
			default => null,
		};
		return match ( true ) {
			null !== $site => array( ...$site, true, $setting['dynamicField'] ?? '', 'dynamicField' ),
			'meta' === $user => array( 'user_meta', 'user_meta', false, $setting['dynamicAuthorField'] ?? '', 'dynamicAuthorField' ),
			null !== $user => array( 'user_field', 'user_avatar_url' === $user ? 'none' : 'user_field', false, $user, 'dynamicAuthorData' ),
			'taxonomyvalue' === $type => array( 'taxonomy', 'none', false, $setting['dynamicTaxonomyValue'] ?? '', 'dynamicTaxonomyValue' ),
			'taxonomy' === $type && ! in_array( $term, array( 'name', 'description' ), true ) => array( 'term_meta', 'post_meta', true, $term, 'dynamicTaxonomyField' ),
			default => null,
		};
	}

	/** @param array $source Kind, gate, and whether GreenShift splits a `name[sub]` key. */
	private static function binding( array $node, string $attribute, mixed $saved, array $source, array $extra ): array {
		list( $kind, $gate, $splits ) = $source;
		$key    = is_scalar( $saved ) ? (string) $saved : null;
		$extra += array( 'gate' => $gate );
		if ( ! $key ) { // GreenShift counts '0' as empty too.
			$extra['problem'] = null === $key ? 'invalid_key' : 'no_key';
		} elseif ( $splits && str_contains( $key, '[' ) ) {
			$extra['base_key'] = strstr( $key, '[', true );
		}
		return array( 'path' => $node['path'] ?? array(), 'block' => $node['blockName'], 'gs_id' => $node['attrs']['id'] ?? null, 'kind' => $kind, 'key' => $key ?: null, 'attribute' => $attribute, 'extra' => $extra );
	}
}
