<?php
/** @package Indigetal\SiteAssistant */

namespace Indigetal\SiteAssistant\Abilities\Review;

use Indigetal\SiteAssistant\Abilities\Ability;
use Indigetal\SiteAssistant\Support\BlockParser;
use Indigetal\SiteAssistant\Support\CappedQuery;
use Indigetal\SiteAssistant\Support\GreenShift\BranchNotes;
use Indigetal\SiteAssistant\Support\GreenShift\GridPreparation;
use Indigetal\SiteAssistant\Support\GreenShift\SourceGuard;
use Indigetal\SiteAssistant\Support\HookIsolation;
use Indigetal\SiteAssistant\Support\RequestSimulator;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/** Shows the arguments a saved GreenShift query grid or advanced listing prepares before it builds its query. */
final class GreenShiftQuery extends Ability {

	private const POSTS_DEFAULT = 20;

	/** Hooks whose callbacks can change the query on the real page or in the editor preview. They are listed, never run. */
	private const NOT_APPLIED = array( 'gspb_module_args_query', 'gspb_module_args_query_id', 'wpc_filtered_query_end', 'gspb_after_module_args_query', 'gspb_dynamic_placeholders' );

	/** Those of NOT_APPLIED that an advanced listing never fires (GreenShift Query 5.9.9.2, advanced-listing/block.php:204-209). */
	private const GRID_ONLY = array( 'gspb_module_args_query_id', 'wpc_filtered_query_end' );

	public function name(): string {
		return 'indigetal/greenshift-query';
	}

	public function label(): string {
		return __( 'GreenShift query', 'indigetal-site-assistant' );
	}

	public function description(): string {
		return __( 'Finds a saved GreenShift query grid (greenshift-blocks/querygrid) or advanced listing (greenshift-blocks/advanced-listing), also inside synced patterns, and returns build_args: its settings with GreenShift\'s defaults filled in and secret attributes masked. Also returns branch and note, which explain how GreenShift picks the posts, and context: the page at url as a logged-out visitor gets it. final_args is what GreenShift\'s query code makes of the settings on that page; if it is null, refusal says why and what remains unknown. constructor_args is what GreenShift adds to final_args after its filters: for an advanced listing nothing, so it is empty. not_applied lists, by hook, callbacks that were not run and could change the query; callbacks added only while a page is served may be missing. GreenShift\'s own query grid fires wpc_filtered_query_end only for the editor preview; an advanced listing never fires that hook or gspb_module_args_query_id, so they are not listed for it. GreenShift fires gspb_dynamic_placeholders only for the texts in query_filters. flags lists what to keep in mind about this result; a part that is null has a flag there and is unknown, not empty. With run_query, query_run shows the posts that final_args finds, also drafts and private posts. The callbacks in callbacks_not_run were not run, so the page can show other posts. Only status ran confirms posts, also if the list is empty; with any other status message says what remains unknown. truncated means that this page of the query has more posts than limit. � stands for bytes that are not valid UTF-8, or for a NUL byte in a key; a key that would then repeat gets a number, such as (2). [number out of range: INF] stands for an infinite number. A missing post or block returns not_found; any other block type returns unsupported_block.', 'indigetal-site-assistant' );
	}

	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'post_id'    => array( 'type' => 'integer', 'minimum' => 1, 'description' => __( 'Id of the post, template or pattern that holds the block.', 'indigetal-site-assistant' ) ),
				'block_id'   => array( 'type' => 'string', 'minLength' => 1, 'description' => __( 'GreenShift block id.', 'indigetal-site-assistant' ) ),
				'occurrence' => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1, 'description' => __( 'Which block to use when several share the id, counted from 1 in the order inspect-blocks lists them.', 'indigetal-site-assistant' ) ),
				'url'        => array( 'type' => 'string', 'minLength' => 1, 'description' => __( 'Page the block is shown on: a path such as /docs/ or a full URL on this site. Defaults to the post\'s own URL. Required for Content Blocks, patterns and other posts without a page of their own.', 'indigetal-site-assistant' ) ),
				'run_query'  => array( 'type' => 'boolean', 'default' => false, 'description' => __( 'Also run the query and return its posts in query_run.', 'indigetal-site-assistant' ) ),
				'limit'      => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => self::LIMIT_MAX, 'default' => self::POSTS_DEFAULT, 'description' => __( 'Maximum number of posts in query_run (1-500, default 20).', 'indigetal-site-assistant' ) ),
			),
			'required'             => array( 'post_id', 'block_id' ),
			'additionalProperties' => false,
		);
	}

	public function execute( mixed $input = null ): array|WP_Error {
		$post = get_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( ! $post ) {
			return $this->error( 'not_found', __( 'No post with that id.', 'indigetal-site-assistant' ) );
		}
		$node = BlockParser::find_by_id( BlockParser::parse( $post->post_content ), (string) ( $input['block_id'] ?? '' ), (int) ( $input['occurrence'] ?? 1 ) - 1 );
		if ( null === $node ) {
			return $this->error( 'not_found', __( 'No block with that id and occurrence was found in this post or its synced patterns, up to the pattern nesting limit.', 'indigetal-site-assistant' ) );
		}
		$listing = GridPreparation::LISTING === $node['blockName'];
		if ( ! $listing && 'greenshift-blocks/querygrid' !== $node['blockName'] ) {
			/* translators: %s: block type name. */
			return $this->error( 'unsupported_block', sprintf( __( 'That block is %s. Only greenshift-blocks/querygrid and greenshift-blocks/advanced-listing are supported.', 'indigetal-site-assistant' ), $node['blockName'] ) );
		}
		$prepared = GridPreparation::build_args( $node );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		$url = (string) ( $input['url'] ?? '' );
		// Content Blocks are registered as viewable, but they are shown on other pages.
		if ( '' === $url && 'ct_content_block' !== $post->post_type && is_post_type_viewable( $post->post_type ) ) {
			$url = (string) get_permalink( $post );
		}
		if ( '' === $url ) {
			return $this->error( 'url_required', __( 'This post has no page of its own. Pass url: the page the block is shown on.', 'indigetal-site-assistant' ) );
		}
		return RequestSimulator::with_request( $url, function ( array $request, ?\WP_Query $query ) use ( $url, $prepared, $input, $listing ): array|WP_Error {
			if ( null === $query ) {
				return $this->error( 'rest_url', __( 'That is a REST URL, which shows no page. Pass the page the block is shown on.', 'indigetal-site-assistant' ) );
			}
			$context = array(
				'url'               => $url,
				'main_query_status' => $request['main_query_status'],
				'is_404'            => $query->is_404(),
				'is_singular'       => $query->is_singular(),
				'current_post_id'   => $GLOBALS['post']->ID ?? null,
			);
			$places = array();
			$result = array( 'context' => $context ) + BranchNotes::describe( $prepared['build_args'] ) + $prepared + self::extract( $prepared['build_args'], $request['query'], $query, $places );
			$flags  = array();
			// After extract(), like GreenShift: code that runs there can add callbacks.
			$result['constructor_args'] = $listing ? array() : self::report( 'constructor_args', static fn(): array => self::constructor_args( $prepared['build_args'] ), $request['query'], $flags );
			$result['not_applied']      = self::report( 'not_applied', static fn(): array => HookIsolation::callbacks_by_hook( $listing ? array_diff( self::NOT_APPLIED, self::GRID_ONLY ) : self::NOT_APPLIED ), $request['query'], $flags );
			$found  = array();
			$filled = is_array( $result['final_args'] ) ? $places : array();
			foreach ( array(
				'depends_on_visitor'      => static fn(): array => BranchNotes::visitor_flags( $prepared['build_args'], $result['branch'], is_array( $result['final_args'] ) ? $places : null ),
				'depends_on_query_string' => static fn(): array => BranchNotes::query_string_flags( $prepared['build_args'], $result['branch'], is_array( $result['final_args'] ) ? array_keys( $places['GET'] ?? array() ) : null ),
				'placeholder_left_as_text' => static fn(): array => BranchNotes::placeholder_flags( is_array( $result['final_args'] ) ? array_keys( $places['left'] ?? array() ) : array() ),
				'random_sample'           => static fn(): array => BranchNotes::value_flags( 'RANDOM', $filled ),
				'term_meta_by_object_id'  => static fn(): array => BranchNotes::value_flags( 'TERM_META', $filled ),
				'object_name_is_field'    => static fn(): array => BranchNotes::value_flags( 'CURRENT_OBJECT_NAME', $filled ),
				'searches_current_title'  => static fn(): array => BranchNotes::title_flags( $prepared['build_args'], is_array( $result['final_args'] ) ),
				'core_version_unchecked'  => static fn(): array => SourceGuard::version_flags( $result['branch'] ),
			) as $code => $make ) {
				$found[] = self::report( "flags ($code)", $make, $request['query'], $flags ) ?? array();
			}
			if ( rest_sanitize_boolean( $input['run_query'] ?? false ) ) { // The schema also accepts the text "false".
				$result['query_run'] = self::query_run( $result, $request, (int) ( $input['limit'] ?? self::POSTS_DEFAULT ), $flags );
			}
			return self::clean( $result + array( 'flags' => array_merge( $flags, ...$found ) ) );
		} );
	}

	/**
	 * Runs GreenShift's extract_filters() behind SourceGuard. Call it inside with_request().
	 *
	 * @param array $get    What the page finds in $_GET, slashed.
	 * @param array $places Gets what SourceGuard::run() says about placeholders.
	 * @return array{final_args: ?array, refusal: ?array} One of them is null.
	 */
	private static function extract( array $build_args, array $get, \WP_Query $query, array &$places ): array {
		$guarded = static function () use ( $build_args, $query, &$places ): array {
			if ( $query->is_singular() ) { // As the loop would. with_request() sets it only on author archives.
				$GLOBALS['authordata'] = get_userdata( (int) ( $query->post->post_author ?? 0 ) );
			}
			return SourceGuard::run( $build_args, static fn( array $args ): mixed => ( new \GSPB_Postfilters( $args ) )->extract_filters(), $places );
		};
		try {
			$run = RequestSimulator::with_input( $get, static fn(): array => HookIsolation::contain( $guarded ) );
		} catch ( \Throwable ) { // Without its text, which can hold values from the site.
			$run = array(
				'result'  => null,
				'refusal' => array(
					'code'    => 'indigetal_assistant_greenshift_query_failed',
					'reason'  => 'query_failed',
					'setting' => null,
					'message' => __( 'GreenShift, or a check that Site Assistant makes around it, stopped with an error while the query was being prepared. The cause is not known. If GreenShift caused it, the block can fail on the real page too. No query was built, so which posts the block lists on this page is unknown.', 'indigetal-site-assistant' ),
				),
			);
		}
		return array( 'final_args' => $run['result'], 'refusal' => $run['refusal'] );
	}

	/** What gspb_grid_constructor() adds to the args after its filters (GreenShift Query 5.9.9.2, querygrid/block.php:367-373). */
	private static function constructor_args( array $build_args ): array {
		$added = $build_args['enableFacetWP'] ? array( 'facetwp' => true ) : array();
		if ( ! empty( $build_args['gridBuilderId'] ) ) {
			$added['wp_grid_builder'] = esc_attr( $build_args['gridBuilderId'] );
		}
		return $added + array( 'gs_query' => true );
	}

	/** Runs the query of a finished $result. `posts` is null unless they are confirmed. */
	private static function query_run( array $result, array $request, int $limit, array &$flags ): array {
		$run = array( 'status' => 'not_run', 'reason' => 'no_args' );
		if ( is_array( $result['final_args'] ) ) {
			$args = array_replace( $result['final_args'], $result['constructor_args'] ?? array( 'gs_query' => true ) );
			$run  = self::report( 'query_run', static fn(): array => CappedQuery::run( $args, $limit ), $request['query'], $flags ) ?? array( 'status' => 'unknown', 'reason' => 'exception' );
		}
		foreach ( $run['callbacks_not_run'] ?? array() as $hook => $callbacks ) { // with_request() detached these hooks before run() listed them.
			$run['callbacks_not_run'][ $hook ] = in_array( $hook, RequestSimulator::DETACHED_HOOKS, true ) ? array_merge( $request['not_simulated'][ $hook ], $callbacks ) : $callbacks;
		}
		if ( $run['sticky'] ?? false ) {
			$flags[] = array( 'code' => 'sticky_posts_not_applied', 'setting' => 'query_run', 'message' => __( 'WordPress moves sticky posts to the start of a query like this one, and can add sticky posts that the query did not find. query_run does not do that, so the page can show other posts or another order.', 'indigetal-site-assistant' ) );
		}
		$message = match ( $run['reason'] ?? $run['status'] ) {
			'no_args'      => __( 'Not run: there are no final_args. refusal says why. Which posts the block lists is unknown.', 'indigetal-site-assistant' ),
			'relationship' => __( 'Not run: MB Relationships picks these posts through callbacks that Site Assistant does not run. relationship in final_args shows what is configured. Which posts are related is unknown.', 'indigetal-site-assistant' ),
			'comment_feed' => __( 'Not run: final_args ask for a comment feed, which picks posts by their comments. Which posts it finds is unknown.', 'indigetal-site-assistant' ),
			'lookup'       => __( 'A database lookup made around the query failed. It can belong to another plugin, so this does not show that the settings of the grid are wrong. Which posts the query finds is unknown.', 'indigetal-site-assistant' ),
			'query'        => __( 'The database or WordPress rejected the query, so it found no confirmed posts. The cause is not known.', 'indigetal-site-assistant' ),
			'exception'    => __( 'Other code on this site stopped with an error while the query was prepared or run. Which posts the query finds is unknown.', 'indigetal-site-assistant' ),
			'unknown'      => __( 'Not confirmed: either nothing proves that the query ran, or it found posts whose details could not be loaded. This does not mean that it finds nothing.', 'indigetal-site-assistant' ),
			default        => isset( $result['constructor_args'] ) ? null : __( 'The query ran without what GreenShift adds in constructor_args, except gs_query, because that is unknown.', 'indigetal-site-assistant' ),
		};
		return array( 'status' => $run['status'], 'reason' => $run['reason'], 'message' => $message, 'limit' => $limit, 'truncated' => $run['truncated'] ?? null, 'posts' => $run['posts'] ?? null, 'callbacks_not_run' => isset( $run['callbacks_not_run'] ) ? array_filter( $run['callbacks_not_run'] ) : null );
	}

	/** Runs $make like extract() runs GreenShift. If it throws, returns null and adds a flag, so that the rest of the output stays. */
	private static function report( string $key, \Closure $make, array $get, array &$flags ): ?array {
		try {
			return RequestSimulator::with_input( $get, static fn(): array => HookIsolation::contain( $make ) );
		} catch ( \Throwable ) { // Without its text, as in extract().
			/* translators: %s: a key of the output. */
			$flags[] = array( 'code' => 'report_failed', 'setting' => $key, 'message' => sprintf( __( '%s is unknown, not empty: other code on this site, such as a callback on a WordPress filter, stopped with an error while Site Assistant prepared it. This does not change the other parts of the output.', 'indigetal-site-assistant' ), $key ) );
			return null;
		}
	}

	/** Replaces what would make the MCP adapter's JSON encoding or decoding fail. Keeps every array entry, and every key that is already valid. */
	private static function clean( mixed $value ): mixed {
		if ( is_string( $value ) ) {
			return wp_scrub_utf8( $value );
		}
		if ( is_float( $value ) && ! is_finite( $value ) ) {
			return '[number out of range: ' . var_export( $value, true ) . ']';
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$clean = array();
		foreach ( $value as $key => $item ) {
			$name = $base = is_string( $key ) ? str_replace( "\0", "\u{FFFD}", wp_scrub_utf8( $key ) ) : $key;
			for ( $n = 2; $name !== $key && ( array_key_exists( $name, $value ) || array_key_exists( $name, $clean ) ); ++$n ) {
				$name = "$base ($n)";
			}
			$clean[ $name ] = self::clean( $item );
		}
		return $clean;
	}
}
