<?php
/**
 * Works out which template file, and which Blocksy content blocks, a simulated front-end request would use.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Support;

defined( 'ABSPATH' ) || exit;

/** Call inside RequestSimulator::with_request(): core's template functions and Blocksy's conditions read the main query. */
final class TemplateResolver {

	/** The types core passes to get_query_template(). Each has a `_template_hierarchy` and a `_template` hook. */
	private const TYPES = array(
		'404', 'archive', 'attachment', 'author', 'category', 'date', 'embed', 'frontpage', 'home', 'index',
		'page', 'privacypolicy', 'search', 'single', 'singular', 'tag', 'taxonomy',
	);

	/** What template-loader.php checks, in its order, and the function that finds each file. */
	private const GETTERS = array(
		'is_embed' => 'get_embed_template', 'is_404' => 'get_404_template', 'is_search' => 'get_search_template',
		'is_front_page' => 'get_front_page_template', 'is_home' => 'get_home_template', 'is_privacy_policy' => 'get_privacy_policy_template',
		'is_post_type_archive' => 'get_post_type_archive_template', 'is_tax' => 'get_taxonomy_template', 'is_attachment' => 'get_attachment_template',
		'is_single' => 'get_single_template', 'is_page' => 'get_page_template', 'is_singular' => 'get_singular_template',
		'is_category' => 'get_category_template', 'is_tag' => 'get_tag_template', 'is_author' => 'get_author_template',
		'is_date' => 'get_date_template', 'is_archive' => 'get_archive_template',
	);

	/** Blocksy's rules that read the current request, and the payload key each one compares. */
	private const REQUEST_RULES = array( 'request_url' => 'url', 'request_referer' => 'referer', 'request_cookie' => 'cookie' );

	/** Blocksy's places that are not hooks: the option that holds each one's number, and the hooks it uses for its output. */
	private const HOOK_PLACES = array(
		'blocksy:single:content:paragraphs-number' => array( 'paragraphs_count', array( 'render_block' ) ),
		'blocksy:single:content:headings-number'   => array( 'headings_count', array( 'render_block' ) ),
		'blocksy:loop:card:cards-number'           => array( 'cards_count', array( 'blocksy:loop:card:after', 'blocksy:woocommerce:product-card:after' ) ),
	);

	/**
	 * The template file core would find for the main query, before `template_include`.
	 *
	 * A robots, favicon, feed or trackback request has a `non_template` name and no file. `tag` is
	 * the conditional that gave the file, null for the index template. Block templates are not
	 * looked up: when `block_templates` is true, `file` is only the PHP fallback. `file` is relative
	 * to ABSPATH, null when there is none or it is outside. `page_template` is the template saved for
	 * a single post or page, with a null slug when the saved value is not text.
	 *
	 * @return array{non_template: ?string, tag: ?string, block_templates: bool, page_template: ?array{slug: ?string, in_theme: bool}, file: ?string, candidates: list<string>, not_simulated: array<string, list<array>>}
	 */
	public static function template( \WP_Query $query ): array {
		$result = array( 'non_template' => null, 'tag' => null, 'block_templates' => current_theme_supports( 'block-templates' ), 'page_template' => null );
		foreach ( array( 'robots', 'favicon', 'feed', 'trackback' ) as $kind ) {
			if ( $query->{"is_$kind"}() ) {
				return array( 'non_template' => $kind, 'file' => null, 'candidates' => array(), 'not_simulated' => array() ) + $result;
			}
		}
		$id   = $query->is_singular() ? $query->get_queried_object_id() : 0;
		$slug = $id ? get_page_template_slug( $id ) : '';
		$text = ! $slug || is_string( $slug );
		if ( $slug ) {
			// Not locate_template(), which also finds core's theme-compat files.
			$in_theme = $text && 0 === validate_file( $slug ) && ( is_file( get_stylesheet_directory() . "/$slug" ) || is_file( get_template_directory() . "/$slug" ) );
			$result['page_template'] = array( 'slug' => $text ? $slug : null, 'in_theme' => $in_theme );
		}
		$found = self::without_callbacks( static function () use ( $query, &$result ): string {
			foreach ( self::GETTERS as $tag => $getter ) {
				$file = $query->$tag() ? $getter() : '';
				if ( $file ) {
					$result['tag'] = $tag;
					return $file;
				}
			}
			return get_index_template();
		}, $text ? 0 : $id );
		$found['file'] = PathGuard::relative( $found['file'] );
		return $result + $found;
	}

	/**
	 * Runs $find, which returns a template path, without template callbacks or block templates.
	 * An author's name in a file name is masked.
	 *
	 * @param int $ignore Post whose saved template $find sees as empty: core fails on one that is not text.
	 * @return array{file: string, candidates: list<string>, not_simulated: array<string, list<array>>}
	 *         The file names tried, in order, and the callbacks left out, by hook.
	 */
	private static function without_callbacks( callable $find, int $ignore = 0 ): array {
		$hooks = array( 'template_include', 'current_theme_supports-block-templates' );
		foreach ( self::TYPES as $type ) {
			array_push( $hooks, "{$type}_template_hierarchy", "{$type}_template" );
		}
		$candidates = array();
		$observe    = static function ( $file, $type, array $templates ) use ( &$candidates ) {
			$templates = array_values( $templates );
			if ( 'author' === $type && count( $templates ) > 1 ) { // The first one has the author's name.
				$mask         = 'author-{nicename}.php';
				$file         = str_ends_with( $file, "/$templates[0]" ) ? dirname( $file ) . "/$mask" : $file;
				$templates[0] = $mask;
			}
			array_push( $candidates, ...$templates );
			return $file;
		};
		$no_template = static fn( $value, $post, $key, $single ) => $single && '_wp_page_template' === $key && $ignore === (int) $post ? array( '' ) : $value;
		$meta_hook   = $GLOBALS['wp_filter']['get_post_metadata'] ?? null;
		$isolation   = HookIsolation::detach( $hooks );
		try {
			if ( $ignore ) {
				add_filter( 'get_post_metadata', $no_template, PHP_INT_MAX, 4 );
			}
			add_filter( 'current_theme_supports-block-templates', '__return_false' ); // Dropped by restore(), like the next ones.
			foreach ( self::TYPES as $type ) {
				add_filter( "{$type}_template", $observe, 10, 3 );
			}
			$file = $find();
		} finally {
			$isolation->restore();
			if ( $ignore ) {
				remove_filter( 'get_post_metadata', $no_template, PHP_INT_MAX );
				if ( $meta_hook ) { // remove_filter() drops a hook object that is left empty.
					$GLOBALS['wp_filter']['get_post_metadata'] = $meta_hook;
				}
			}
		}
		return array( 'file' => $file, 'candidates' => $candidates, 'not_simulated' => array_filter( $isolation->detached ) );
	}

	/**
	 * Finds the Blocksy content block that would replace the request's template.
	 *
	 * @return array As ask_blocksy(); `block` is { id, template_type, subtype } or null. Also `cards`,
	 *         as card_blocks() gives them: empty when there is a block, or when a check throws.
	 */
	public static function blocksy_block( \WP_Query $query ): array {
		$lookups = match ( true ) {
			! self::has_blocksy(),
			$query->is_robots() || $query->is_favicon() || $query->is_feed() || $query->is_trackback() || $query->is_embed() => array(),
			$query->is_404() => array( array( '404', 'card' ) ),
			$query->is_attachment() => array( array( 'single', 'canvas' ) ),
			$query->is_singular() => array( array( 'single', 'canvas' ), array( 'single', 'content' ) ),
			// Not have_posts(), which fires `loop_no_results`.
			! $query->post_count && ( $query->is_home() || $query->is_archive() || $query->is_search() ) => array( array( 'nothing_found', 'card' ), array( 'archive', 'canvas' ) ),
			default => array( array( 'archive', 'canvas' ) ),
		};
		if ( ! $lookups ) {
			return array( 'block' => null, 'failed_block' => null, 'warned_blocks' => array(), 'request_rule_blocks' => array(), 'not_simulated' => array(), 'cards' => array() );
		}
		$cards  = array();
		$result = self::ask_blocksy( static function ( callable $applies ) use ( $query, $lookups, &$cards ): ?array {
			$ids = self::published_blocks();

			$query->in_the_loop = 'single' === $lookups[0][0] && $query->post_count > 0;
			foreach ( $lookups as list( $type, $subtype ) ) {
				foreach ( $ids as $id ) {
					if ( $applies( $id, '404' !== $type, $type, $subtype ) ) {
						return array( 'id' => $id, 'template_type' => $type, 'subtype' => $subtype );
					}
				}
			}
			if ( 'archive' === $lookups[0][0] && $query->post_count ) {
				$cards = self::card_blocks( $applies, $ids, $query );
			}
			return null;
		} );
		return $result + array( 'cards' => $cards );
	}

	/**
	 * The Blocksy hook blocks that apply to the request, newest first. Blocksy attaches them on `wp`,
	 * before the template and for every request but REST, also feeds and robots.txt.
	 *
	 * @return array As ask_blocksy(), with `blocks`, a list of { id, locations }, for `block`: empty when
	 *         a check throws. `locations` is as hook_locations() gives it.
	 */
	public static function blocksy_hooks(): array {
		$result = self::ask_blocksy( static function ( callable $applies ): array {
			$blocks = array();
			foreach ( self::has_blocksy() ? self::published_blocks() : array() as $id ) {
				$locations = array();
				$read      = static function ( array $options ) use ( &$locations ): void {
					$locations = self::hook_locations( $options );
				};
				if ( $applies( $id, true, 'hook', null, $read ) ) {
					$blocks[] = array( 'id' => $id, 'locations' => $locations );
				}
			}
			return $blocks;
		} );
		$blocks = $result['block'] ?? array();
		unset( $result['block'] );
		return array( 'blocks' => $blocks ) + $result;
	}

	/**
	 * Where Blocksy attaches a hook block, in the order it does so. WordPress runs them by priority.
	 * Follows display_hooks(), which fails or warns on the same malformed values.
	 *
	 * @return list<array{location: string, hooks: list<string>, priority: int, count?: int, repeat?: bool}>
	 */
	private static function hook_locations( array $options ): array {
		$main = array( 'location' => '', 'priority' => '10', 'custom_location' => '', 'paragraphs_count' => '5', 'headings_count' => '5', 'cards_count' => '3', 'repeat_for_every_card' => 'no' );
		$main = array_merge( $main, array_intersect_key( $options, $main ) );
		$list = array();
		foreach ( array_merge( array( $main ), blocksy_companion_akg( 'additional_locations', $options, array() ) ) as $place ) {
			$name = 'custom_hook' === $place['location'] && ! empty( $place['custom_location'] ) ? $place['custom_location'] : ( $place['location'] ?? '' );
			if ( empty( $name ) ) {
				continue;
			}
			// WordPress uses the name as an array key: 12.5 becomes 12, and an array or object throws.
			$name = (string) array_key_first( array( ( is_float( $name ) ? (int) $name : $name ) => true ) );
			list( $count, $hooks ) = self::HOOK_PLACES[ $name ] ?? array( null, array( $name ) );

			$list[] = array( 'location' => $name, 'hooks' => $hooks, 'priority' => intval( $place['priority'] ) )
				+ ( $count ? array( 'count' => intval( $place[ $count ] ?? 0 ) ) : array() )
				+ ( 'cards_count' === $count ? array( 'repeat' => 'yes' === ( $place['repeat_for_every_card'] ?? null ) ) : array() );
		}
		return $list;
	}

	private static function has_blocksy(): bool {
		return function_exists( 'blocksy_companion_is_hook_eligible_for_display' ) && function_exists( 'blocksy_get_post_options' ) && function_exists( 'blocksy_companion_akg' );
	}

	/** @return list<int> The published content blocks of every type, in Blocksy's order: newest first. */
	private static function published_blocks(): array {
		return get_posts( array( 'post_type' => 'ct_content_block', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'date', 'order' => 'DESC', 'suppress_filters' => true ) );
	}

	/**
	 * The blocks that would draw the cards of a listing's first 20 posts. Blocksy looks again for each
	 * post, so one page can use several. Posts without a block are left out. ask_blocksy() resets the loop flag.
	 *
	 * @return list<array{id: int, post_ids: list<int>}>
	 */
	private static function card_blocks( callable $applies, array $ids, \WP_Query $query ): array {
		$logic = function_exists( 'blocksy_manager' ) ? ( blocksy_manager()->archive ?? null ) : null;
		$flag  = $logic && ! $logic->is_doing_card_output();
		$post  = $GLOBALS['post'] ?? null;
		$cards = array();
		try {
			if ( $flag ) {
				$logic->blocksy_loop_before(); // Not its hook, which would run other callbacks.
			}
			$query->in_the_loop = true;
			foreach ( array_slice( array_filter( $query->posts ), 0, 20 ) as $item ) {
				$GLOBALS['post'] = $item;
				foreach ( $ids as $id ) {
					if ( $applies( $id, true, 'archive', 'card' ) ) {
						$cards[ $id ]['id']         = $id;
						$cards[ $id ]['post_ids'][] = $item->ID;
						break;
					}
				}
			}
		} finally {
			$GLOBALS['post'] = $post;
			if ( $flag ) {
				$logic->blocksy_loop_after();
			}
		}
		return array_values( $cards );
	}

	/**
	 * Runs $find with a function that asks Blocksy whether a block applies: ( int $id, bool $match_conditions = true ).
	 * With $type, the block must also be of that type; with $subtype, of that subtype too.
	 * $read is called with the options of a block that applies, as a part of its check.
	 *
	 * Callbacks on Blocksy's condition filters are left out. When a check throws, as a real page
	 * would, $find stops there. Warnings in a check are recorded by block and not logged, because
	 * saved conditions can be malformed. Conditions with too many entries fail the check unevaluated.
	 *
	 * @return array{block: mixed, failed_block: ?int, warned_blocks: list<int>, request_rule_blocks: list<int>, not_simulated: array<string, list<array>>}
	 *         `block` is what $find returned. `request_rule_blocks` may depend on the current request, not the simulated one.
	 */
	private static function ask_blocksy( callable $find ): array {
		$block   = null;
		$current = null; // The block being checked; stays set when its check throws.
		$warned  = array();
		$request = array();
		$ask     = static function ( int $id, bool $match_conditions = true, string $type = '', ?string $subtype = null, ?callable $read = null ) use ( &$current, &$warned, &$request ): bool {
			$current  = $id;
			$previous = set_error_handler( static function ( int $type, ...$error ) use ( $id, &$warned, &$previous ) {
				if ( $type & ( E_WARNING | E_NOTICE ) & error_reporting() ) {
					$warned[ $id ] = $id;
					return true;
				}
				return $previous ? $previous( $type, ...$error ) : false;
			} );
			try {
				// Blocksy's order: it reads the subtype first but compares it last. All reads stay in here, because any of them can fail.
				$applies = '' === $type || get_post_meta( $id, 'template_type', true ) === $type;
				$options = $applies && $type ? blocksy_get_post_options( $id ) : array();
				$saved   = $applies && null !== $subtype ? blocksy_companion_akg( 'template_subtype', $options, 'single' === $type ? 'canvas' : 'card' ) : $subtype;
				$reads   = $options && $match_conditions && 'yes' === blocksy_companion_akg( 'is_hook_enabled', $options, 'yes' ) ? self::may_read_request( blocksy_companion_akg( 'conditions', $options ) ) : false;
				if ( $reads ) {
					$request[ $id ] = $id;
				}
				// Over the entry limit, only Blocksy's other tests run: endless conditions would crash PHP, which nothing can catch.
				$applies = $applies && blocksy_companion_is_hook_eligible_for_display( array( 'hook_id' => $id, 'match_conditions' => $match_conditions && null !== $reads ) );
				if ( $applies && null === $reads ) {
					throw new \OverflowException( 'Too many condition entries.' );
				}
				$applies = $applies && $saved === $subtype;
				if ( $applies && $read ) {
					$read( $options );
				}
			} finally {
				restore_error_handler();
			}
			$current = null;
			return $applies;
		};
		$query     = $GLOBALS['wp_query'];
		$loop      = $query->in_the_loop;
		$filters   = $GLOBALS['wp_current_filter'];
		$isolation = HookIsolation::detach( array( 'blocksy:pro:content-blocks:condition-match-args', 'blocksy:pro:content-blocks:condition-match', 'blocksy:conditions:rules:resolve' ) );
		try {
			$block = $find( $ask );
		} catch ( \Throwable $e ) {
			if ( null === $current ) {
				throw $e;
			}
			$GLOBALS['wp_current_filter'] = $filters; // Core leaves the names of hooks that threw.
		} finally {
			$isolation->restore();
			$query->in_the_loop = $loop;
		}
		return array( 'block' => $block, 'failed_block' => $current, 'warned_blocks' => array_values( $warned ), 'request_rule_blocks' => array_values( $request ), 'not_simulated' => array_filter( $isolation->detached ) );
	}

	/**
	 * Whether saved conditions hold a rule that Blocksy would evaluate against the current request.
	 *
	 * Null when there are more than 1000 entries, nested ones included: the groups can be malformed,
	 * even refer to themselves. So the search goes on to the end after a match.
	 */
	private static function may_read_request( mixed $conditions ): ?bool {
		$found  = false;
		$groups = array( $conditions );
		$left   = 1000;
		while ( $groups ) {
			$rules = array_pop( $groups );
			$rules = is_array( $rules ) && isset( $rules['relation'] ) ? ( $rules['conditions'] ?? null ) : $rules;
			foreach ( is_array( $rules ) ? $rules : array() as $rule ) {
				if ( --$left < 0 ) {
					return null;
				}
				$rule = is_array( $rule ) ? $rule : array();
				$type = $rule['type'] ?? null;
				$name = $rule['rule'] ?? null;
				$key  = is_string( $name ) ? ( self::REQUEST_RULES[ $name ] ?? '' ) : '';
				if ( isset( $rule['conditions'] ) && ( null === $type || 'include' === $type ) ) {
					$groups[] = $rule;
				} elseif ( $key && in_array( $type, array( 'include', 'exclude' ), true ) && is_array( $rule['payload'] ?? null ) && ! empty( $rule['payload'][ $key ] ) ) {
					$found = true;
				}
			}
		}
		return $found;
	}

	/**
	 * Whether GreenShift's Template Builder would replace the theme's template, if the request gets as far
	 * as its callback on `template_redirect`. Nothing is written.
	 *
	 * `active` is false when that callback is not attached; the option is then not read. `option_status` is
	 * `read`, `warned` or `failed`, null when inactive. `entries` counts the saved entries, null when they
	 * are unknown or not a list. `replaces_theme_template` is null when it is unknown. `block` is the post
	 * that would be shown. `stale` lists the entries before it that GreenShift would delete.
	 *
	 * An entry is { position, id }: its place, from 1, and its key, null when that is not an integer.
	 * When a check throws, as a real page would, the walk stops there. Warnings are recorded and not logged.
	 *
	 * @return array{active: bool, option_status: ?string, entries: ?int, replaces_theme_template: ?bool, block: ?int, stale: list<array>, failed_entry: ?array, warned_entries: list<array>}
	 */
	public static function greenshift_template( \WP_Query $query ): array {
		$active = false !== has_action( 'template_redirect', 'gspb_reusable_block_change_template' ); // The priority can be 0.
		$result = array( 'active' => $active, 'option_status' => $active ? 'read' : null, 'entries' => null, 'replaces_theme_template' => false, 'block' => null, 'stale' => array(), 'failed_entry' => null, 'warned_entries' => array() );
		if ( ! $active ) {
			return $result;
		}
		$at       = null; // The entry being checked; null while the option is read.
		$filters  = $GLOBALS['wp_current_filter'];
		$previous = set_error_handler( static function ( int $type, ...$error ) use ( &$result, &$previous, &$at ) {
			if ( $type & ( E_WARNING | E_NOTICE ) & error_reporting() ) {
				if ( $at ) {
					$result['warned_entries'][ $at['position'] ] = $at;
				} else {
					$result['option_status'] = 'warned';
				}
				return true;
			}
			return $previous ? $previous( $type, ...$error ) : false;
		} );
		try {
			$saved = get_option( 'gspb_template_replace' );
			if ( is_array( $saved ) || false === $saved ) {
				$result['entries'] = $saved ? count( $saved ) : 0;
			}
			foreach ( is_array( $saved ) ? $saved : array() as $key => $entry ) {
				$at = array( 'position' => ( $at['position'] ?? 0 ) + 1, 'id' => is_int( $key ) ? $key : null );
				if ( ! self::greenshift_entry_matches( $entry, $query ) ) {
					continue;
				}
				$post   = get_post( $key ); // As in GreenShift, the global post for an empty key, whose meta is then false.
				$reason = match ( true ) {
					! $post => 'missing',
					'publish' !== $post->post_status => 'not_published',
					! get_post_meta( $key, 'gspb_overwrite_archive_by_this_template', true ) => 'not_enabled',
					default => null,
				};
				if ( ! $reason ) {
					$result['block'] = $post->ID;
					break;
				}
				$result['stale'][] = $at + array( 'reason' => $reason );
			}
			// GreenShift would loop over an object's properties.
			$result['replaces_theme_template'] = is_object( $saved ) ? null : null !== $result['block'];
		} catch ( \Throwable ) {
			$GLOBALS['wp_current_filter']      = $filters;
			$result['replaces_theme_template'] = null;
			$result['failed_entry']            = $at;
			$result['option_status']           = $at ? $result['option_status'] : 'failed';
		} finally {
			restore_error_handler();
		}
		$result['warned_entries'] = array_values( $result['warned_entries'] );
		return $result;
	}

	/**
	 * Whether Blocksy's canvas filter would show the block that blocksy_block() found, given what
	 * greenshift_template() returned. Null when a lookup that decides it failed or is unknown.
	 */
	public static function blocksy_canvas_runs( array $blocksy, array $greenshift ): ?bool {
		$block = $blocksy['block'];
		return match ( true ) {
			true === $greenshift['replaces_theme_template'] => false,
			null !== $blocksy['failed_block'] => null,
			! $block || ( 'canvas' !== $block['subtype'] && 'nothing_found' !== $block['template_type'] ) => false,
			default => null === $greenshift['replaces_theme_template'] ? null : true,
		};
	}

	/**
	 * Whether the own test of a saved Template Builder entry matches the request. $entry is one value of the
	 * `gspb_template_replace` option. The block it names is not checked.
	 *
	 * Follows gspb_reusable_block_change_template(), with its loose comparisons and its order, and throws on the
	 * same malformed entries. The author's roles are only compared: never report them.
	 */
	private static function greenshift_entry_matches( mixed $entry, \WP_Query $query ): bool {
		$get      = static fn( string $name ) => empty( $entry[ $name ] ) ? '' : $entry[ $name ];
		$column   = static fn( string $name, string $key ): array => $get( $name ) ? array_column( $get( $name ), $key ) : array();
		$type     = $get( 'type' );
		$taxonomy = $get( 'gspb_taxonomy_value' );
		if ( ( 'errorpage' == $type && $query->is_404() ) || ( 'search' == $type && $query->is_search() ) ) {
			return true;
		}
		if ( 'singular' == $type && $get( 'gspb_singular' ) && $query->is_singular( $get( 'gspb_singular' ) ) ) {
			$filter = $get( 'gspb_singular_filter_by' );
			if ( 'by_taxonomy' !== $filter ) {
				return 'manual_select' !== $filter || in_array( $GLOBALS['post']->ID, $column( 'gspb_singular_ids', 'id' ) );
			}
			$terms = get_the_terms( $GLOBALS['post'], $taxonomy );
			if ( ! $terms ) {
				return false;
			}
			$terms   = array_column( $terms, 'term_id' );
			$include = $column( 'gspb_tax_slug', 'value' );
			$exclude = $column( 'gspb_tax_slug_exclude', 'value' );
			return ! array_intersect( $exclude, $terms ) && ( ! $include || array_intersect( $include, $terms ) );
		}
		if ( 'taxonomy' == $type && $taxonomy && ( $query->is_tax() || $query->is_category() || $query->is_tag() ) ) {
			$term = $query->get_queried_object();
			if ( ! $term || $term->taxonomy != $taxonomy ) {
				return false;
			}
			$include = $column( 'gspb_tax_slug', 'value' );
			$exclude = $column( 'gspb_tax_slug_exclude', 'value' );
			return ! in_array( $term->term_id, $exclude ) && ( ! $include || in_array( $term->term_id, $include ) );
		}
		if ( 'user' == $type && $query->is_author() ) {
			$roles = $column( 'gspb_roles_list', 'id' );
			return ! $roles || ! array_diff( $query->get_queried_object()?->roles, $roles );
		}
		return 'posttype' == $type && $get( 'gspb_posttype_archive' ) && $query->is_post_type_archive( $get( 'gspb_posttype_archive' ) );
	}
}
