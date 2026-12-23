<?php
/**
 * Ability: indigetal/list-registry.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Abilities\Review;

use Indigetal\SiteAssistant\Abilities\Ability;
use Indigetal\SiteAssistant\Support\PathGuard;
use Indigetal\SiteAssistant\Support\Patterns;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Lists one kind of registered item (post types, ...) with the settings that matter for troubleshooting.
 */
final class ListRegistry extends Ability {

	/**
	 * Kind => method that returns its items. The `kind` enum is built from these keys.
	 */
	private const KINDS = array(
		'post_types'       => 'post_types',
		'taxonomies'       => 'taxonomies',
		'block_types'      => 'block_types',
		'block_variations' => 'block_variations',
		'patterns'         => 'patterns',
		'shortcodes'       => 'shortcodes',
		'rest_routes'      => 'rest_routes',
		'rewrite_rules'    => 'rewrite_rules',
		'image_sizes'      => 'image_sizes',
		'roles'            => 'roles',
		'menus'            => 'menus',
		'sidebars'         => 'sidebars',
		'cron'             => 'cron',
	);

	/**
	 * Post type properties returned. Labels, capability maps and callbacks are left out.
	 */
	private const POST_TYPE_FIELDS = array( 'name', 'label', 'public', 'hierarchical', 'has_archive', 'rewrite', 'query_var', 'show_in_rest', 'rest_base', 'capability_type', 'map_meta_cap', '_builtin' );

	/**
	 * Taxonomy properties returned.
	 */
	private const TAXONOMY_FIELDS = array( 'name', 'label', 'public', 'hierarchical', 'rewrite', 'query_var', 'show_in_rest', 'rest_base', 'object_type', '_builtin' );

	/**
	 * Block variation keys returned. Icons, inner blocks and examples are left out.
	 */
	private const VARIATION_FIELDS = array( 'name', 'title', 'description', 'scope', 'isDefault', 'isActive', 'attributes' );

	/**
	 * Most block types a `search` may match and still get full entries; more give names only.
	 */
	private const BLOCK_DETAIL_MAX = 10;

	/**
	 * Registered pattern keys returned besides `name` and `filePath`. Content is never returned.
	 */
	private const PATTERN_FIELDS = array( 'title', 'source', 'categories', 'inserter', 'blockTypes', 'postTypes', 'templateTypes' );

	public function name(): string {
		return 'indigetal/list-registry';
	}

	public function label(): string {
		return __( 'List registry', 'indigetal-site-assistant' );
	}

	public function description(): string {
		return __( 'Lists what is registered on the site, one kind at a time: post types and taxonomies with their registration settings (archive, hierarchy, rewrite slug, query var, REST exposure, attached taxonomies or object types); block types (names only unless `search` matches 10 or fewer blocks: search a block name, such as `greenshift-blocks/querygrid`, to get its attribute schemas, defaults and render callback); and block variations registered in PHP (variations registered only in editor JavaScript are not visible); and registered block patterns (name, title, source, categories, inserter, block, post and template types, and file path when registered from a file; never content; a missing `inserter` means true) and user patterns (`wp_block` posts in any status except trash and auto-draft, matched on title) with sync status, overridable blocks and whether partially synced (synced with at least one overridable block); with `include_usage`, each listed pattern also gets `usage`: its uses (blocks, as `indigetal/search-usage` classifies them) as synced uses, marked copies and pattern blocks in post content without revisions, plus uses in stored block widgets (`widget_block`; not whether the widget is shown), and a pattern with no uses is flagged `unused_in_scanned_content`, because copies inserted without a patternName marker cannot be found; `usage_scope` reports block widget entries that were malformed or skipped and so not counted; shortcodes with their callbacks; REST routes with namespace and methods; saved rewrite rules (read from the stored option, never regenerated); image sizes; roles with granted capabilities; nav menus with their theme locations; sidebars with their widget ids; and cron events (hook, next run in UTC, schedule; no arguments). Filter by name with `search`.', 'indigetal-site-assistant' );
	}

	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'kind'          => array(
					'type'        => 'string',
					'enum'        => array_keys( self::KINDS ),
					'description' => __( 'Which registry to list.', 'indigetal-site-assistant' ),
				),
				'search'        => array(
					'type'        => 'string',
					'description' => __( 'Case-insensitive text the item name must contain.', 'indigetal-site-assistant' ),
				),
				'limit'         => $this->limit_schema(),
				'include_usage' => array(
					'type'        => 'boolean',
					'default'     => false,
					'description' => __( 'Kind patterns only: adds use counts to each listed pattern (post content without revisions, and stored block widgets). Ignored for other kinds.', 'indigetal-site-assistant' ),
				),
			),
			'required'             => array( 'kind' ),
			'additionalProperties' => false,
		);
	}

	public function execute( mixed $input = null ): array|WP_Error {
		$kind   = (string) ( $input['kind'] ?? '' );
		$method = self::KINDS[ $kind ] ?? null;
		if ( null === $method ) {
			/* translators: %s: requested kind. */
			return $this->error( 'unknown_kind', sprintf( __( 'Unknown kind "%s".', 'indigetal-site-assistant' ), $kind ) );
		}
		$search = (string) ( $input['search'] ?? '' );
		$limit  = (int) ( $input['limit'] ?? self::LIMIT_DEFAULT );
		if ( 'block_types' === $kind ) {
			return array( 'kind' => $kind ) + $this->block_types( $search, $limit );
		}
		if ( 'patterns' === $kind ) {
			$result = $this->patterns( $search, $limit );
			$result = empty( $input['include_usage'] ) ? $result : $this->with_usage( $result );
			return is_wp_error( $result ) ? $result : array( 'kind' => $kind ) + $result;
		}

		return array( 'kind' => $kind ) + $this->list_result( $this->$method( $search ), $limit );
	}

	/**
	 * Patterns come as separate lists, each with its own total and truncation.
	 */
	private function patterns( string $search, int $limit ): array {
		$registered = $this->registered_patterns( $search );
		return array(
			'registered'    => null === $registered ? array( 'unavailable' => true ) : $this->list_result( $registered, $limit ),
			'user_patterns' => $this->user_patterns( $search, $limit ),
		);
	}

	/**
	 * Adds `usage` to each listed pattern from one scan (Patterns::usage_contents(), then usage_counts()). An all-zero
	 * pattern also gets `unused_in_scanned_content` and `usage_note`. A failed read or match is an error, never zero counts.
	 */
	private function with_usage( array $result ): array|WP_Error {
		$failed = $this->error( 'query_failed', __( 'Could not read pattern usage.', 'indigetal-site-assistant' ) );
		try {
			$contents = Patterns::usage_contents();
		} catch ( \Throwable $error ) {
			return $failed;
		}
		if ( null === $contents ) {
			return $failed;
		}
		try {
			$counts = Patterns::usage_counts(
				array_column( $result['user_patterns']['items'], 'id' ),
				array_column( $result['registered']['items'] ?? array(), 'name' ),
				$contents['posts'],
				$contents['widgets']['contents']
			);
		} catch ( \RuntimeException $error ) {
			return $this->error( 'match_failed', __( 'Could not confirm pattern uses.', 'indigetal-site-assistant' ) );
		} catch ( \Throwable $error ) {
			return $failed;
		}
		$scope = array_diff_key( $contents['widgets'], array( 'contents' => true ) );
		$note  = __( 'Copies inserted without a patternName marker (multi-block inserts, some insert paths) cannot be found.', 'indigetal-site-assistant' );
		if ( $scope['malformed'] || $scope['skipped'] > 0 ) {
			$note .= ' ' . __( 'Some stored block widget entries were malformed or skipped, so uses in them are not counted.', 'indigetal-site-assistant' );
		}
		foreach ( array( 'user_patterns' => array( 'ids', 'id' ), 'registered' => array( 'slugs', 'name' ) ) as $list => [ $map, $key ] ) {
			foreach ( $result[ $list ]['items'] ?? array() as $index => $item ) {
				$usage = $counts[ $map ][ $item[ $key ] ];
				$result[ $list ]['items'][ $index ]['usage'] = $usage;
				if ( ! array_filter( $usage ) ) {
					$result[ $list ]['items'][ $index ] += array(
						'unused_in_scanned_content' => true,
						'usage_note'                => $note,
					);
				}
			}
		}
		$result['usage_scope'] = array( 'widgets' => $scope );
		return $result;
	}

	/**
	 * User patterns (`wp_block` posts in any status but trash or auto-draft), filtered on title before the
	 * limit is applied, so `total` counts every match. Content is parsed only for kept posts.
	 */
	private function user_patterns( string $search, int $limit ): array {
		$posts = get_posts(
			array(
				'post_type'        => 'wp_block',
				'post_status'      => 'any',
				'posts_per_page'   => -1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => true,
			)
		);
		$posts  = array_filter( $posts, fn( \WP_Post $post ): bool => $this->matches( $search, $post->post_title ) );
		$result = $this->list_result( $posts, $limit );

		$result['items'] = array_map( array( $this, 'user_pattern' ), $result['items'] );
		return $result;
	}

	/**
	 * One user pattern: never its content or password. `status` is the post status;
	 * `partially_synced` uses the sync status.
	 */
	private function user_pattern( \WP_Post $post ): array {
		$sync_status = Patterns::sync_status( $post->ID );
		$overridable = Patterns::overridable_blocks( $post->post_content );
		$categories  = wp_get_post_terms( $post->ID, 'wp_pattern_category', array( 'fields' => 'slugs' ) );
		return array(
			'id'                 => $post->ID,
			'title'              => $post->post_title,
			'status'             => $post->post_status,
			'has_password'       => '' !== $post->post_password,
			'sync_status'        => $sync_status,
			'overridable_blocks' => $overridable,
			'partially_synced'   => Patterns::is_synced( $sync_status ) && array() !== $overridable,
			'categories'         => is_array( $categories ) ? $categories : array(),
		);
	}

	/**
	 * Registered patterns read from the registry's stored arrays, so no pattern file is
	 * included and `filePath` is still present. Null when the registry cannot be read.
	 */
	private function registered_patterns( string $search ): ?array {
		$registry = \WP_Block_Patterns_Registry::get_instance();
		if ( ! property_exists( $registry, 'registered_patterns' ) ) {
			return null;
		}
		$patterns = ( new \ReflectionProperty( $registry, 'registered_patterns' ) )->getValue( $registry );
		$fields   = array_flip( self::PATTERN_FIELDS );
		$items    = array();
		foreach ( is_array( $patterns ) ? $patterns : array() as $name => $pattern ) {
			if ( ! is_array( $pattern ) || ! $this->matches( $search, (string) $name ) ) {
				continue;
			}
			$file    = $pattern['filePath'] ?? null;
			$items[] = array( 'name' => (string) $name ) + array_intersect_key( $pattern, $fields )
				+ array( 'filePath' => is_string( $file ) ? PathGuard::relative( $file ) : null );
		}
		return $items;
	}

	/**
	 * Registered post types, with the taxonomies attached to each.
	 */
	private function post_types( string $search ): array {
		$items = array();
		foreach ( get_post_types( array(), 'objects' ) as $name => $object ) {
			if ( $this->matches( $search, $name ) ) {
				$items[] = $this->pick( $object, self::POST_TYPE_FIELDS ) + array( 'taxonomies' => get_object_taxonomies( $name ) );
			}
		}
		return $items;
	}

	/**
	 * Registered taxonomies, with the object types each is attached to.
	 */
	private function taxonomies( string $search ): array {
		$items = array();
		foreach ( get_taxonomies( array(), 'objects' ) as $name => $object ) {
			if ( $this->matches( $search, $name ) ) {
				$items[] = $this->pick( $object, self::TAXONOMY_FIELDS );
			}
		}
		return $items;
	}

	/**
	 * Block types. Names only until `search` narrows the match to BLOCK_DETAIL_MAX blocks or
	 * fewer; then each entry has its attribute schemas (types and defaults) and render callback.
	 */
	private function block_types( string $search, int $limit ): array {
		$matched = array();
		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $block_type ) {
			if ( $this->matches( $search, $name ) ) {
				$matched[ $name ] = $block_type;
			}
		}
		if ( '' === $search || count( $matched ) > self::BLOCK_DETAIL_MAX ) {
			return array( 'detail' => 'names' ) + $this->list_result( array_keys( $matched ), $limit );
		}
		$items = array();
		foreach ( $matched as $name => $block_type ) {
			$item = array( 'name' => $name );
			if ( '' !== (string) $block_type->title ) {
				$item['title'] = $block_type->title;
			}
			$items[] = $item + array(
				'attributes'      => $block_type->get_attributes(),
				'render_callback' => self::callable_string( $block_type->render_callback ),
			);
		}
		return array( 'detail' => 'full' ) + $this->list_result( $items, $limit );
	}

	/**
	 * PHP-registered variations of each matching block type that has any. This runs the
	 * block's variation_callback and the get_block_type_variations filter.
	 */
	private function block_variations( string $search ): array {
		$items  = array();
		$fields = array_flip( self::VARIATION_FIELDS );
		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $block_type ) {
			if ( ! $this->matches( $search, $name ) ) {
				continue;
			}
			$variations = array();
			foreach ( (array) $block_type->get_variations() as $variation ) {
				$variations[] = array_intersect_key( (array) $variation, $fields );
			}
			if ( $variations ) {
				$items[] = array(
					'block'      => $name,
					'variations' => $variations,
				);
			}
		}
		return $items;
	}

	/**
	 * Names a callback as text until Step 9's CallbackResolver adds file and line.
	 * Blocks rendered from a block.json `render` file report 'Closure'.
	 */
	private static function callable_string( mixed $callback ): ?string {
		if ( null === $callback || is_string( $callback ) ) {
			return $callback;
		}
		if ( $callback instanceof \Closure ) {
			return 'Closure';
		}
		if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) ) {
			return ( is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0] ) . '::' . $callback[1];
		}
		return is_object( $callback ) ? get_class( $callback ) . '::__invoke' : gettype( $callback );
	}

	/**
	 * Registered shortcode tags with their callbacks.
	 */
	private function shortcodes( string $search ): array {
		global $shortcode_tags;
		$items = array();
		foreach ( (array) $shortcode_tags as $tag => $callback ) {
			if ( $this->matches( $search, (string) $tag ) ) {
				$items[] = array(
					'tag'      => (string) $tag,
					'callback' => self::callable_string( $callback ),
				);
			}
		}
		return $items;
	}

	/**
	 * REST routes with their namespace and HTTP methods. Under WP-CLI this builds the
	 * REST server, which fires `rest_api_init` (accepted in the plan's Risks).
	 */
	private function rest_routes( string $search ): array {
		$server = rest_get_server();
		$items  = array();
		foreach ( $server->get_routes() as $route => $handlers ) {
			if ( ! $this->matches( $search, (string) $route ) ) {
				continue;
			}
			$methods = array();
			foreach ( (array) $handlers as $handler ) {
				$methods = array_merge( $methods, array_keys( (array) ( $handler['methods'] ?? array() ) ) );
			}
			$methods = array_values( array_unique( $methods ) );
			sort( $methods );
			$items[] = array(
				'route'     => (string) $route,
				'namespace' => $server->get_route_options( $route )['namespace'] ?? null,
				'methods'   => $methods,
			);
		}
		return $items;
	}

	/**
	 * Saved rewrite rules, read from the option. Never calls wp_rewrite_rules(), which
	 * regenerates and saves the option when it is empty.
	 */
	private function rewrite_rules( string $search ): array {
		$rules = get_option( 'rewrite_rules' );
		$items = array();
		foreach ( is_array( $rules ) ? $rules : array() as $regex => $query ) {
			if ( $this->matches( $search, (string) $regex ) ) {
				$items[] = array(
					'regex' => (string) $regex,
					'query' => $query,
				);
			}
		}
		return $items;
	}

	/**
	 * Registered image sizes with width, height and crop.
	 */
	private function image_sizes( string $search ): array {
		$items = array();
		foreach ( wp_get_registered_image_subsizes() as $name => $size ) {
			if ( $this->matches( $search, (string) $name ) ) {
				$items[] = array( 'name' => (string) $name ) + (array) $size;
			}
		}
		return $items;
	}

	/**
	 * Roles with the capabilities they grant. Capabilities stored as false are left out.
	 */
	private function roles( string $search ): array {
		$items = array();
		foreach ( wp_roles()->roles as $role => $data ) {
			if ( $this->matches( $search, (string) $role ) ) {
				$items[] = array(
					'role'         => (string) $role,
					'name'         => $data['name'] ?? '',
					'capabilities' => array_keys( array_filter( (array) ( $data['capabilities'] ?? array() ) ) ),
				);
			}
		}
		return $items;
	}

	/**
	 * Nav menus with the theme locations assigned to each. A location whose label is null
	 * is assigned but no longer registered by the theme. Menu items are not listed.
	 */
	private function menus( string $search ): array {
		$locations  = (array) get_nav_menu_locations();
		$registered = get_registered_nav_menus();
		$items      = array();
		foreach ( wp_get_nav_menus() as $menu ) {
			if ( ! $this->matches( $search, $menu->name ) ) {
				continue;
			}
			$assigned = array_keys( array_filter( $locations, fn( $id ): bool => (int) $id === (int) $menu->term_id ) );
			$items[]  = array(
				'id'        => (int) $menu->term_id,
				'name'      => $menu->name,
				'slug'      => $menu->slug,
				'count'     => (int) $menu->count,
				'locations' => array_map( fn( $location ): array => array( 'location' => (string) $location, 'label' => $registered[ $location ] ?? null ), $assigned ),
			);
		}
		return $items;
	}

	/**
	 * Registered sidebars with the widget ids assigned to each. Widget settings are not read.
	 */
	private function sidebars( string $search ): array {
		global $wp_registered_sidebars;
		$widgets = wp_get_sidebars_widgets();
		$items   = array();
		foreach ( (array) $wp_registered_sidebars as $id => $sidebar ) {
			if ( $this->matches( $search, (string) $id ) ) {
				$items[] = array(
					'id'      => (string) $id,
					'name'    => $sidebar['name'] ?? '',
					'widgets' => array_values( (array) ( $widgets[ $id ] ?? array() ) ),
				);
			}
		}
		return $items;
	}

	/**
	 * Scheduled cron events, one item per event. Arguments are not returned: they can hold
	 * personal data. A schedule of 'single' is a one-off event.
	 */
	private function cron( string $search ): array {
		$items = array();
		foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
			foreach ( (array) $hooks as $hook => $events ) {
				if ( ! $this->matches( $search, (string) $hook ) ) {
					continue;
				}
				foreach ( (array) $events as $event ) {
					$items[] = array(
						'hook'         => (string) $hook,
						'next_run_utc' => gmdate( 'Y-m-d H:i:s', (int) $timestamp ),
						'schedule'     => empty( $event['schedule'] ) ? 'single' : (string) $event['schedule'],
						'interval'     => $event['interval'] ?? null,
					);
				}
			}
		}
		return $items;
	}

	/**
	 * Reads only the listed public properties of a registry object.
	 */
	private function pick( object $item, array $fields ): array {
		return array_intersect_key( get_object_vars( $item ), array_flip( $fields ) );
	}

	/**
	 * Whether $name contains $search, ignoring case. An empty search matches everything.
	 */
	private function matches( string $search, string $name ): bool {
		return '' === $search || false !== stripos( $name, $search );
	}
}
