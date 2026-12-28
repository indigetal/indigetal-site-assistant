<?php
/**
 * Works out what WordPress would do with a front-end URL, without serving it.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Support;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/** Repeats WP::parse_request() for a given URL. Superglobals are not written. */
final class RequestSimulator {

	/** Globals as_visitor() puts back: the main query, its post, what setup_userdata() sets, what template lookups set, and what Blocksy's conditions set. */
	private const RESTORED_GLOBALS = array(
		'wp_query', 'wp_the_query', 'post', 'authordata', 'current_user', 'user_login',
		'userdata', 'user_level', 'user_ID', 'user_email', 'user_url', 'user_identity',
		'_wp_current_template_id', '_wp_current_template_content', 'wp_stylesheet_path', 'wp_template_path',
		'blocksy_is_quick_view',
	);

	/** Hooks WP_Query fires even with `suppress_filters`. */
	public const DETACHED_HOOKS = array(
		'parse_query', 'parse_tax_query', 'pre_get_posts', 'posts_pre_query', 'set_404', 'posts_selection',
		'wp_allow_query_attachment_by_filename', 'post_search_columns', 'wp_query_search_exclusion_prefix',
		'wp_search_stopwords', 'split_the_query', 'posts_request_ids', 'found_posts_query', 'found_posts', 'the_preview',
		'comment_feed_join', 'comment_feed_where', 'comment_feed_groupby', 'comment_feed_orderby', 'comment_feed_limits',
	);

	/** Hooks WP_Query skips with `suppress_filters`. */
	public const SUPPRESSED_HOOKS = array(
		'posts_search', 'posts_search_orderby', 'posts_where', 'posts_join', 'posts_where_paged',
		'posts_groupby', 'posts_join_paged', 'posts_orderby', 'posts_distinct', 'post_limits', 'posts_fields',
		'posts_clauses', 'posts_where_request', 'posts_groupby_request', 'posts_join_request', 'posts_orderby_request',
		'posts_distinct_request', 'posts_fields_request', 'post_limits_request', 'posts_clauses_request',
		'posts_request', 'posts_results', 'the_posts',
	);

	/** Hooks a real request applies and with_request() does not. */
	private const SKIPPED_HOOKS = array( 'query_string', 'pre_handle_404', ...self::SUPPRESSED_HOOKS );

	/**
	 * The path WordPress would match against its rewrite rules, and the query-string values.
	 *
	 * `path` has no outer slashes and no home path, and stays percent-encoded; '' is the home
	 * page. `query` is slashed, as core slashes $_GET.
	 *
	 * @return array{path: string, query: array}|WP_Error
	 */
	public static function parse_url( string $url ): array|WP_Error {
		// Encode what a browser would: core treats a raw and an encoded accent differently.
		$url   = preg_replace_callback( '/[^\x21-\x7E]/', static fn( array $m ): string => rawurlencode( $m[0] ), trim( $url ) );
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url() );
		$local = is_array( $parts ) && ! isset( $parts['scheme'] ) && ! isset( $parts['host'] );
		if ( ! $local && 0 !== strcasecmp( $parts['host'] ?? '', $home['host'] ) ) {
			/* translators: %s: the site's host name. */
			$message = sprintf( __( 'The URL is not on this site. Pass a path such as /docs/ or a full URL on %s.', 'indigetal-site-assistant' ), $home['host'] );
			return new WP_Error( 'indigetal_assistant_foreign_url', $message );
		}
		$path      = trim( $parts['path'] ?? '', '/' );
		$home_path = trim( $home['path'] ?? '', '/' );
		if ( '' !== $home_path ) {
			$path = trim( preg_replace( '|^' . preg_quote( $home_path, '|' ) . '|i', '', $path ), '/' );
		}
		parse_str( $parts['query'] ?? '', $query );
		return array(
			'path'  => $GLOBALS['wp_rewrite']->index === $path ? '' : $path,
			'query' => wp_slash( $query ),
		);
	}

	/**
	 * The saved rewrite rule that matches a path from parse_url(). Rules are never regenerated.
	 *
	 * `vars` are the values parsed from `matched_query`. `not_found` is true where core would set
	 * error=404: rules exist, the path is not empty and none matched.
	 *
	 * @return array{matched_rule: ?string, matched_query: ?string, vars: array, not_found: bool}|WP_Error
	 */
	public static function match_rule( string $path ): array|WP_Error {
		$rules = get_option( 'rewrite_rules' );
		if ( empty( $rules ) && get_option( 'permalink_structure' ) ) {
			return new WP_Error( 'indigetal_assistant_rewrite_rules_empty', __( 'The site uses pretty permalinks but has no saved rewrite rules. WordPress rebuilds them on the next front-end request; ask the site owner to visit the site, then try again.', 'indigetal-site-assistant' ) );
		}
		$rules  = empty( $rules ) ? array() : (array) $rules;
		$result = array(
			'matched_rule'  => null,
			'matched_query' => null,
			'vars'          => array(),
			'not_found'     => $rules && ! empty( $path ),
		);
		if ( empty( $path ) ) { // Also '0', as in core. Only the `$` rule can match.
			$path  = '';
			$rules = array_intersect_key( $rules, array( '$' => true ) );
		}
		foreach ( $rules as $rule => $query ) {
			if ( ! preg_match( "#^$rule#", $path, $matches ) && ! preg_match( "#^$rule#", urldecode( $path ), $matches ) ) {
				continue;
			}
			if ( $GLOBALS['wp_rewrite']->use_verbose_page_rules && preg_match( '/pagename=\$matches\[([0-9]+)\]/', $query, $capture ) ) {
				$page   = get_page_by_path( $matches[ $capture[1] ] );
				$status = $page ? get_post_status_object( $page->post_status ) : null;
				if ( ! $page || ( $status && ! $status->public && ! $status->protected && ! $status->private && $status->exclude_from_search ) ) {
					continue;
				}
			}
			$result['matched_rule']  = (string) $rule;
			$result['matched_query'] = addslashes( \WP_MatchesMapRegex::apply( preg_replace( '!^.+\?!', '', $query ), $matches ) );
			$result['not_found']     = false;
			parse_str( $result['matched_query'], $result['vars'] );
			break;
		}
		return $result;
	}

	/**
	 * The query vars core would build from parse_url()'s `query` and match_rule()'s result.
	 *
	 * Runs the `query_vars` filter on a copy of the site's list. The `request` filter is not
	 * applied. `rest` is true when WordPress would serve a REST request instead of a page.
	 *
	 * @return array{query_vars: array, rest: bool}|WP_Error
	 */
	public static function query_vars( array $query, array $match ): array|WP_Error {
		$public = array_unique( (array) apply_filters( 'query_vars', $GLOBALS['wp']->public_query_vars ) );
		$types  = array();
		$vars   = array();
		if ( get_option( 'rewrite_rules' ) ) {
			unset( $query['error'] ); // Core unsets $_GET['error'] when it has rules.
		}
		foreach ( get_post_types( array(), 'objects' ) as $type ) {
			if ( $type->query_var && is_post_type_viewable( $type ) ) {
				$types[ $type->query_var ] = $type->name;
			}
		}
		// Variables core uses as one value: a list of these ends in a PHP error or matches nothing.
		$single = array( 'year', 'monthnum', 'day', 'rest_route', 'feed', 'author_name', 'attachment', 'taxonomy', 'term', 'page' );
		$single = array_merge( $single, array_keys( $types ) );
		foreach ( $public as $name ) {
			$value = $query[ $name ] ?? $match['vars'][ $name ] ?? null;
			if ( null === $value ) {
				continue;
			}
			// Refused before core functions that only take strings see them.
			// A key with invalid UTF-8 could not be reported without hiding another one.
			$bad_key = static fn( $key ): bool => ! wp_is_valid_utf8( (string) $key );
			if ( is_array( $value ) && ( in_array( $name, $single, true ) || array_filter( $value, 'is_array' ) || array_filter( array_keys( $value ), $bad_key ) ) ) {
				/* translators: %s: query variable name. */
				$message = sprintf( __( 'The value of the query variable "%s" is a list this ability cannot simulate. Pass a single value.', 'indigetal-site-assistant' ), $name );
				return new WP_Error( 'indigetal_assistant_invalid_query_var', $message, array( 'name' => $name ) );
			}
			$vars[ $name ] = $value;
			if ( ! empty( $value ) && isset( $types[ $name ] ) ) {
				$vars['post_type'] = $types[ $name ];
				$vars['name']      = $value;
			}
		}
		foreach ( get_taxonomies( array(), 'objects' ) as $tax ) {
			if ( $tax->query_var && isset( $vars[ $tax->query_var ] ) ) {
				$vars[ $tax->query_var ] = str_replace( ' ', '+', $vars[ $tax->query_var ] );
			}
			if ( ! $tax->publicly_queryable && ( $vars['taxonomy'] ?? null ) === $tax->name ) {
				unset( $vars['taxonomy'], $vars['term'] );
			}
		}
		if ( isset( $vars['post_type'] ) ) {
			$queryable = get_post_types( array( 'publicly_queryable' => true ) );
			if ( is_array( $vars['post_type'] ) ) {
				$vars['post_type'] = array_intersect( $vars['post_type'], $queryable );
			} elseif ( ! in_array( $vars['post_type'], $queryable, true ) ) {
				unset( $vars['post_type'] );
			}
		}
		$vars = wp_resolve_numeric_slug_conflicts( $vars );
		if ( $match['not_found'] ) {
			$vars['error'] = '404';
		}
		return array(
			'query_vars' => $vars,
			'rest'       => ! empty( $vars['rest_route'] ),
		);
	}

	/**
	 * Runs parse_url(), match_rule() and query_vars() for a URL and returns the first error.
	 *
	 * `query_vars_callbacks` lists what was attached when the `query_vars` filter was applied. It
	 * is taken first, because a callback can remove itself or another one while the filter runs.
	 * `query` is what the page would find in $_GET, slashed.
	 *
	 * @return array{path: string, matched_rule: ?string, matched_query: ?string, query_vars: array, rest: bool, query_vars_callbacks: list<array>, query: array}|WP_Error
	 */
	public static function parse_request( string $url ): array|WP_Error {
		$parsed = self::parse_url( $url );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		$match = self::match_rule( $parsed['path'] );
		if ( is_wp_error( $match ) ) {
			return $match;
		}
		$callbacks = HookIsolation::callbacks( 'query_vars' );
		$vars      = self::query_vars( $parsed['query'], $match );
		if ( is_wp_error( $vars ) ) {
			return $vars;
		}
		if ( get_option( 'rewrite_rules' ) && ! $match['not_found'] ) {
			unset( $parsed['query']['error'] ); // As core does for the home page and when a rule matches.
		}
		return array(
			'path'                 => $parsed['path'],
			'matched_rule'         => $match['matched_rule'],
			'matched_query'        => $match['matched_query'],
			'query_vars'           => $vars['query_vars'],
			'rest'                 => $vars['rest'],
			'query_vars_callbacks' => $callbacks,
			'query'                => $parsed['query'],
		);
	}

	/**
	 * Runs the main query for the vars from query_vars() and returns it, without installing it.
	 *
	 * Detach the query hooks before every call. While it runs, the query is not the main query,
	 * because in a REST request core never treats the main query as the home page. Core URL-decodes
	 * `s` only for the main query, so $decode_search does that here: pass true when the URL's
	 * query string has no `s`.
	 */
	public static function main_query( array $vars, bool $decode_search ): \WP_Query {
		$query = new \WP_Query();
		$setup = static function ( $current ) use ( $query, $decode_search ): void {
			if ( $current !== $query ) {
				return;
			}
			// Set here, not in $vars: an extra key would stop core finding a static front page.
			$query->set( 'suppress_filters', true );
			$query->set( 'cache_results', false ); // A cached result runs no SQL to observe.
			if ( $decode_search ) {
				$query->set( 's', wp_slash( urldecode( wp_unslash( $query->get( 's' ) ) ) ) );
			}
		};
		add_action( 'pre_get_posts', $setup );
		try {
			$query->query( $vars );
		} finally {
			remove_action( 'pre_get_posts', $setup );
		}
		if ( is_array( $query->get( 'category_name' ) ) ) {
			$query->set( 'category_name', 'Array' ); // What get_queried_object() looks up, without PHP's warning.
		}
		return $query;
	}

	/**
	 * Runs $callback as a logged-out visitor and returns its result.
	 *
	 * Puts RESTORED_GLOBALS back afterwards, also after an exception. Objects come back by
	 * identity: changes made to their properties stay. The user is not changed through
	 * wp_set_current_user(), so `set_current_user` callbacks do not run.
	 */
	public static function as_visitor( callable $callback ): mixed {
		$saved = array();
		foreach ( self::RESTORED_GLOBALS as $name ) {
			if ( array_key_exists( $name, $GLOBALS ) ) {
				$saved[ $name ] = $GLOBALS[ $name ];
			}
		}
		try {
			$GLOBALS['current_user'] = new \WP_User( 0 );
			setup_userdata();
			return $callback();
		} finally {
			foreach ( self::RESTORED_GLOBALS as $name ) {
				if ( array_key_exists( $name, $saved ) ) {
					$GLOBALS[ $name ] = $saved[ $name ]; // In place: other code may hold a reference.
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
		}
	}

	/**
	 * Runs $callback with $get as $_GET and without cookies, and returns its result.
	 *
	 * Puts both back afterwards, also after an exception.
	 *
	 * @param array $get Already slashed, like `query` from parse_url().
	 */
	public static function with_input( array $get, callable $callback ): mixed {
		$saved = array( $_GET, $_COOKIE );
		try {
			$_GET    = $get;
			$_COOKIE = array();
			return $callback();
		} finally {
			list( $_GET, $_COOKIE ) = $saved;
		}
	}

	/**
	 * Runs $callback( $request, $query ) with a URL's main query in place, as a logged-out
	 * visitor, and returns its result.
	 *
	 * $request is what parse_request() returns plus `request_callbacks`: the callbacks on `request`
	 * and `parse_request` before the query ran; and `not_simulated`: the callbacks, by hook, that
	 * a real request would have run; and `main_query_status`, see observe_main_query(). The query
	 * hooks stay detached while $callback runs. For a REST URL $query is null, the last two keys
	 * are missing, and nothing is detached or installed.
	 * Of the globals WP::register_globals() sets, only $post and $authordata are set.
	 *
	 * @return mixed|WP_Error The error from parsing the URL, in which case $callback is not called.
	 */
	public static function with_request( string $url, callable $callback ): mixed {
		return self::as_visitor( static function () use ( $url, $callback ): mixed {
			// Two parses, either of which can fail: `home_url` is filterable.
			$parsed  = self::parse_url( $url );
			$request = is_wp_error( $parsed ) ? $parsed : self::parse_request( $url );
			if ( is_wp_error( $request ) ) {
				return $request;
			}
			$request['request_callbacks'] = HookIsolation::callbacks_by_hook( array( 'request', 'parse_request' ) );
			if ( $request['rest'] ) {
				return $callback( $request, null );
			}
			// Core asks this filter first when `random` is set, even if empty (WP::handle_random()).
			$random    = isset( $request['query_vars']['random'] ) ? array( 'wp_enable_random_content_redirect' ) : array();
			$skipped   = HookIsolation::callbacks_by_hook( array_merge( $random, self::SKIPPED_HOOKS ) );
			$isolation = HookIsolation::detach( self::DETACHED_HOOKS );
			try {
				list( $query, $status ) = self::observe_main_query( $request['query_vars'], empty( $parsed['query']['s'] ) );

				$request['main_query_status'] = $status;
				// Installed only now: see main_query().
				$GLOBALS['wp_the_query'] = $query;
				$GLOBALS['wp_query']     = $query;
				if ( self::is_not_found( $request['query_vars'], $query ) ) {
					$query->set_404();
				}
				$GLOBALS['post']         = $query->post ?? null;
				// False when the author does not exist: their feed, or posts they left behind.
				$GLOBALS['authordata']    = $query->is_author() ? get_userdata( $query->get_queried_object_id() ) : null;
				$request['not_simulated'] = $isolation->detached + $skipped;
				return $callback( $request, $query );
			} finally {
				$isolation->restore();
			}
		} );
	}

	/**
	 * Runs main_query() and returns the query and what happened to its SQL: `ok`, `failed`, or
	 * `unknown` when the database object did not record that exact SQL (a `query` filter changed
	 * it, for example). Posts can come from other SQL, so they say nothing about the status.
	 */
	private static function observe_main_query( array $vars, bool $decode_search ): array {
		global $wpdb;
		$outcomes = array();
		// Core applies `query` before it clears the previous statement's state.
		$observe = static function ( $sql = '' ) use ( $wpdb, &$outcomes ) {
			if ( null !== $wpdb->last_query ) {
				$ended = $wpdb->result instanceof \mysqli_result ? 'ok' : 'unknown';

				$outcomes[ $wpdb->last_query ] = '' !== $wpdb->last_error ? 'failed' : $ended;
			}
			return $sql;
		};
		$previous = $wpdb->last_query;

		$wpdb->last_query = null; // An earlier run of the same SQL must not count.
		add_filter( 'query', $observe, PHP_INT_MIN );
		try {
			$query = self::main_query( $vars, $decode_search );
			$observe();
		} finally {
			remove_filter( 'query', $observe, PHP_INT_MIN );
			$wpdb->last_query ??= $previous;
		}
		$sql = $wpdb->remove_placeholder_escape( (string) $query->request );
		return array( $query, $outcomes[ $sql ] ?? 'unknown' );
	}

	/**
	 * Whether WP::handle_404() would turn this request into a 404. $vars are the request's, not
	 * the query's: on a static front page the query moves `paged` into its own `page`.
	 */
	private static function is_not_found( array $vars, \WP_Query $query ): bool {
		if ( $query->is_404() || $query->is_robots() || $query->is_favicon() || $query->is_sitemap() ) {
			return false; // Already a 404, or never one here.
		}
		if ( $query->posts ) {
			if ( empty( $vars['page'] ) || $query->is_posts_page ) {
				return ! empty( $vars['page'] );
			}
			if ( ! $query->is_singular() || empty( $query->post ) ) {
				return false;
			}
			$breaks = substr_count( $query->post->post_content, '<!--nextpage-->' );
			return ! $breaks || (int) trim( (string) $vars['page'], '/' ) > $breaks + 1;
		}
		if ( $query->is_paged() ) {
			return true;
		}
		$author = $query->get( 'author' );
		if ( $query->is_author() && is_numeric( $author ) && $author > 0 && is_user_member_of_blog( $author ) ) {
			return false;
		}
		$has_object = $query->is_tag() || $query->is_category() || $query->is_tax() || $query->is_post_type_archive();
		return ! ( $has_object && $query->get_queried_object() || $query->is_home() || $query->is_search() || $query->is_feed() );
	}
}
