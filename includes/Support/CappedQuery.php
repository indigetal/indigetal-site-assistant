<?php
/** @package Indigetal\SiteAssistant */

namespace Indigetal\SiteAssistant\Support;

defined( 'ABSPATH' ) || exit;

/**
 * A WP_Query that loads at most $limit post ids, whatever its arguments say. Use run().
 *
 * Core works out the paging. When it stores the finished SQL in $request, __set() shortens the LIMIT and runs the SQL,
 * so no callback can lift the cap.
 */
final class CappedQuery extends \WP_Query {

	/** Null if the SQL did not run, failed, or its result could not be confirmed. */
	private ?array $ids = null;

	/** Why there are no ids, as in run(). Null also if that is not known. */
	private ?string $reason = null;

	private bool $started = false;

	/** Whether core would run its sticky step, which `ids` skips. */
	private bool $sticky = false;

	public function __construct( private int $limit ) {}

	/**
	 * Runs a query with the query hooks detached, and SQL errors neither logged nor printed.
	 *
	 * `not_run`: `relationship` needs callbacks that are detached; `comment_feed` picks posts by their comments. `failed`: the
	 * database or wpdb rejected this `query`, or a `lookup` before it, which can be another plugin's. `unknown`: nothing proves
	 * whether it ran, or a post it found could not be loaded. `truncated`: the page $args ask for has more than $limit posts; it does
	 * not mean that there are more pages. `posts` has the saved values. A single post is left out as for a logged-out visitor.
	 * `sticky`: sticky posts, which are not applied here, can change the result. `callbacks_not_run`: by hook, those registered
	 * when run() starts that the query would run without this class.
	 *
	 * @return array{status: 'ran'|'not_run'|'failed'|'unknown', reason: ?string, posts: ?list<array{id: int, title: string, status: string, post_type: string}>, truncated: ?bool, sticky: ?bool, callbacks_not_run: array<string, list<array>>} `posts`, `truncated` and `sticky` are null unless `ran`.
	 */
	public static function run( array $args, int $limit ): array {
		global $wpdb;
		$hooks = array_merge( RequestSimulator::DETACHED_HOOKS, empty( $args['suppress_filters'] ) ? RequestSimulator::SUPPRESSED_HOOKS : array() );
		$none  = array( 'posts' => null, 'truncated' => null, 'sticky' => null, 'callbacks_not_run' => HookIsolation::callbacks_by_hook( $hooks ) );
		if ( ! empty( $args['relationship'] ) ) {
			return array( 'status' => 'not_run', 'reason' => 'relationship' ) + $none;
		}
		$query     = new self( $limit + 1 ); // The extra row shows that there are more.
		$check     = static function ( $sql ) use ( $query ) {
			$query->note_failed_lookup();
			return $sql;
		};
		$isolation = HookIsolation::detach( RequestSimulator::DETACHED_HOOKS );
		$suppress  = $wpdb->suppress_errors();
		$wpdb->flush(); // An error from before does not count.
		add_filter( 'query', $check, PHP_INT_MIN ); // wpdb clears the last error right after this hook.
		try {
			$query->query( $args );
			$posts = $query->load_posts();
		} catch ( \LogicException $e ) {
			if ( 'comment_feed' !== $query->reason ) {
				throw $e;
			}
		} finally {
			remove_filter( 'query', $check, PHP_INT_MIN );
			$wpdb->suppress_errors( $suppress );
			$isolation->restore();
		}
		if ( ! isset( $posts ) ) {
			$status = array( 'comment_feed' => 'not_run', 'lookup' => 'failed', 'query' => 'failed' )[ $query->reason ?? '' ] ?? 'unknown';
			return array( 'status' => $status, 'reason' => $query->reason ) + $none;
		}
		return array( 'status' => 'ran', 'reason' => null, 'posts' => array_slice( $posts, 0, $limit ), 'truncated' => count( $posts ) > $limit, 'sticky' => $query->sticky ) + $none;
	}

	public function parse_query( $query = '' ) {
		parent::parse_query( $query );
		$this->query_vars = array_replace( $this->query_vars, array( 'fields' => 'ids', 'suppress_filters' => true, 'cache_results' => false, 'no_found_rows' => true ) );
		if ( $this->is_comment_feed && ! $this->is_singular ) {
			$this->reason = 'comment_feed';
			throw new \LogicException(); // The only way to stop get_posts(), which would query the comments first.
		}
	}

	/** Ignores errors while the main SQL has started and is not confirmed: they could be another callback's. */
	private function note_failed_lookup(): void {
		$this->reason ??= ( ! $this->started || null !== $this->ids ) && '' !== $GLOBALS['wpdb']->last_error ? 'lookup' : null;
	}

	/**
	 * The posts found, from the database: a damaged cache entry would look like an untitled, published post. Null if any is
	 * missing or a statement failed. Repeats core's test for a single post, which `ids` skips; core reads an attachment's
	 * parent from the cache.
	 */
	private function load_posts(): ?array {
		global $wpdb;
		$vars = $this->query_vars;
		$page = empty( $vars['nopaging'] ) && ! $this->is_singular ? absint( $vars['paged'] ) : 1;
		// Core's test. Its sticky step is not reached if $args ask for ids.
		$this->sticky = null !== $this->ids && $this->is_home && $page <= 1 && ! $vars['ignore_sticky_posts'] && ! in_array( $this->query['fields'] ?? '', array( 'ids', 'id=>parent' ), true )
			&& is_array( $sticky = get_option( 'sticky_posts' ) ) && $sticky;
		$this->note_failed_lookup(); // `posts_pre_query` runs after the main SQL.
		if ( ! $this->ids || $this->reason ) {
			return $this->reason ? null : $this->ids;
		}
		$wpdb->flush(); // If the SQL never runs, get_results() returns the rows of the statement before it.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $wpdb->posts WHERE ID IN (" . implode( ',', array_fill( 0, count( $this->ids ), '%d' ) ) . ')', $this->ids ), OBJECT_K );
		$posts = array();
		foreach ( $this->ids as $id ) {
			if ( ! isset( $rows[ $id ]->post_title, $rows[ $id ]->post_status, $rows[ $id ]->post_type, $rows[ $id ]->post_parent ) ) {
				$posts = null;
				break;
			}
			$posts[] = array( 'id' => $id, 'title' => $rows[ $id ]->post_title, 'status' => $rows[ $id ]->post_status, 'post_type' => $rows[ $id ]->post_type );
		}
		if ( $posts && ( $this->is_single || $this->is_page ) ) {
			$asked  = empty( $this->query_vars['post_status'] ) ? array() : $this->query_vars['post_status'];
			$status = get_post_status( get_post( $rows[ $this->ids[0] ] ) ); // get_post() makes a row a raw post, which is not loaded again.
			if ( ! in_array( $status, is_array( $asked ) ? $asked : explode( ',', $asked ), true ) && ! get_post_status_object( $status )?->public ) {
				$posts = array();
			}
		}
		$this->note_failed_lookup();
		return $this->reason ? null : $posts;
	}

	/** PHP calls this when core assigns $request and other properties that its init() unset, and when other code assigns a private one. */
	public function __set( string $name, mixed $value ): void {
		global $wpdb;
		if ( 'request' !== $name ) {
			if ( ! property_exists( self::class, $name ) || property_exists( parent::class, $name ) ) { // Never this class's own.
				$this->$name = $value;
			}
			return;
		}
		$trace = debug_backtrace( DEBUG_BACKTRACE_PROVIDE_OBJECT, 2 );
		$core  = ( new \ReflectionClass( \WP_Query::class ) )->getFileName();
		if ( $this->started || ( $trace[0]['file'] ?? '' ) !== $core || 'get_posts' !== ( $trace[1]['function'] ?? '' ) || ( $trace[1]['object'] ?? null ) !== $this ) {
			return; // Not the SQL that core assembled for this query.
		}
		$this->note_failed_lookup();
		if ( $this->reason ) {
			return;
		}
		$this->started = true;
		$sql   = preg_match( '/\sLIMIT (\d+), (-?\d+)\s*\z/', $value, $found ) ? substr( $value, 0, -strlen( $found[0] ) ) . " LIMIT $found[1], " . min( (int) $found[2], $this->limit ) : "$value LIMIT $this->limit";
		$sql   = $wpdb->remove_placeholder_escape( $sql ); // Normally done by a callback on `query`.
		$hooks = $GLOBALS['wp_filter'];
		$wpdb->flush(); // If the SQL never runs, get_col() returns the rows of the statement before it.
		try {
			$GLOBALS['wp_filter'] = array(); // Any callback could add one on `query`, which can change the SQL.
			$rows = $wpdb->get_col( $sql );
		} finally {
			$GLOBALS['wp_filter'] = $hooks;
		}
		$this->reason = '' !== $wpdb->last_error ? 'query' : null; // Of this SQL: flush() cleared it, and no callback ran since.
		if ( $wpdb->last_query === $sql && '' === $wpdb->last_error && $wpdb->result instanceof \mysqli_result ) {
			$this->ids = array_map( 'intval', $rows );
		}
	}

	public function __get( $name ) {
		return 'request' === $name ? '' : parent::__get( $name ); // Core never gets the SQL back, so it cannot run it without the cap.
	}
}
