<?php
/**
 * Ability: indigetal/search-usage.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Abilities\Review;

use Indigetal\SiteAssistant\Abilities\Ability;

defined( 'ABSPATH' ) || exit;

/** Searches saved site content for uses of configuration. */
final class SearchUsage extends Ability {

	public function name(): string {
		return 'indigetal/search-usage';
	}

	public function label(): string {
		return __( 'Search usage', 'indigetal-site-assistant' );
	}

	public function description(): string {
		return __( 'Finds where blocks, block ids, shortcodes, meta keys and options are used in saved site content.', 'indigetal-site-assistant' );
	}

	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'kind'              => array(
					'type'        => 'string',
					'enum'        => array( 'block_name', 'block_id', 'shortcode', 'meta_key', 'option' ),
					'description' => __( 'The kind of usage to find.', 'indigetal-site-assistant' ),
				),
				'value'             => array(
					'type'        => 'string',
					'minLength'   => 1,
					'description' => __( 'The name or id to search for.', 'indigetal-site-assistant' ),
				),
				'include_revisions' => array(
					'type'        => 'boolean',
					'default'     => false,
					'description' => __( 'Include revisions and autosaves.', 'indigetal-site-assistant' ),
				),
				'limit'             => $this->limit_schema(),
			),
			'required'             => array( 'kind', 'value' ),
			'additionalProperties' => false,
		);
	}

	public function execute( mixed $input = null ): array|\WP_Error {
		try {
			return $this->search_usage(
				$input['kind'],
				$input['value'],
				(bool) ( $input['include_revisions'] ?? false ),
				(int) ( $input['limit'] ?? self::LIMIT_DEFAULT )
			);
		} catch ( \Throwable $error ) {
			return $this->error( 'query_failed', __( 'Could not search usage.', 'indigetal-site-assistant' ) );
		}
	}

	/** Build the literal content needle for a validated kind and value. */
	private function content_needle( string $kind, string $value ): string {
		if ( 'block_name' === $kind ) {
			$name = str_starts_with( $value, 'core/' ) ? substr( $value, 5 ) : $value;
			return '<!-- wp:' . $name . ' ';
		}
		if ( 'block_id' === $kind ) {
			return '"id":"' . $value . '"';
		}
		if ( 'shortcode' === $kind ) {
			return '[' . $value;
		}
		return '"' . $value . '"';
	}

	/** Count saved mentions; shortcode boundaries follow WordPress tag discovery. */
	private function content_occurrences( string $content, string $kind, string $value ): int {
		$needle = $this->content_needle( $kind, $value );
		if ( 'shortcode' !== $kind ) {
			return substr_count( $content, $needle );
		}
		$pattern = '~' . preg_quote( $needle, '~' ) . '(?=[<>&/\[\]\x00-\x20=]|$)~';
		$count = preg_match_all( $pattern, $content );
		if ( false === $count ) {
			throw new \RuntimeException( 'Could not match shortcode usage.' );
		}
		return $count;
	}

	/**
	 * Find candidate posts containing a literal needle, before confirming matches.
	 *
	 * @return array|\WP_Error Candidate row objects, or an error if the query fails.
	 */
	private function content_candidates( string $needle, bool $include_revisions ): array|\WP_Error {
		global $wpdb;

		$like = '%' . $wpdb->esc_like( $needle ) . '%';
		$sql = $wpdb->prepare(
			"SELECT ID, post_type, post_status, post_title, post_parent, post_content
			FROM {$wpdb->posts}
			WHERE post_content LIKE %s
			AND post_status NOT IN (%s, %s)
			AND ( %d = 1 OR post_type <> %s )
			ORDER BY ID ASC",
			$like,
			'trash',
			'auto-draft',
			$include_revisions ? 1 : 0,
			'revision'
		);
		$previous = $wpdb->suppress_errors( true );
		try {
			$count = $wpdb->query( $sql );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
		if ( false === $count ) {
			return $this->error( 'query_failed', __( 'Could not search post content.', 'indigetal-site-assistant' ) );
		}
		return $wpdb->last_result;
	}

	/** Count exact meta-key rows by post type and retain up to five sample post IDs. */
	private function meta_usage( string $key, bool $include_revisions, int $limit ): array|\WP_Error {
		global $wpdb;
		$sql = $wpdb->prepare(
			"SELECT p.ID, p.post_type FROM {$wpdb->postmeta} m
			INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
			WHERE BINARY m.meta_key = BINARY %s
			AND p.post_status NOT IN (%s, %s)
			AND ( %d = 1 OR p.post_type <> %s )
			ORDER BY p.ID ASC",
			$key,
			'trash',
			'auto-draft',
			$include_revisions ? 1 : 0,
			'revision'
		);
		$previous = $wpdb->suppress_errors( true );
		try {
			$count = $wpdb->query( $sql );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
		if ( false === $count ) {
			return $this->error( 'query_failed', __( 'Could not search post meta.', 'indigetal-site-assistant' ) );
		}
		$groups = array();
		foreach ( $wpdb->last_result as $row ) {
			$type = $row->post_type;
			if ( ! isset( $groups[ $type ] ) ) {
				$groups[ $type ] = array(
					'post_type'       => $type,
					'row_count'       => 0,
					'sample_post_ids' => array(),
				);
			}
			++$groups[ $type ]['row_count'];
			$id = (int) $row->ID;
			$samples = $groups[ $type ]['sample_post_ids'];
			if ( count( $samples ) < 5 && ! in_array( $id, $samples, true ) ) {
				$groups[ $type ]['sample_post_ids'][] = $id;
			}
		}
		ksort( $groups, SORT_STRING );
		return $this->list_result( $groups, $limit );
	}

	/** Read whether an exact option name exists and its stored autoload flag. */
	private function option_usage( string $name ): array|\WP_Error {
		global $wpdb;
		$sql = $wpdb->prepare(
			"SELECT autoload FROM {$wpdb->options} WHERE BINARY option_name = BINARY %s",
			$name
		);
		$previous = $wpdb->suppress_errors( true );
		try {
			$count = $wpdb->query( $sql );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
		if ( false === $count ) {
			return $this->error( 'query_failed', __( 'Could not search options.', 'indigetal-site-assistant' ) );
		}
		return array(
			'exists'   => $count > 0,
			'autoload' => $count > 0 ? $wpdb->last_result[0]->autoload : null,
		);
	}

	/** Combine content hits with the applicable metadata or option results. */
	private function search_usage( string $kind, string $value, bool $include_revisions, int $limit ): array|\WP_Error {
		$needle = $this->content_needle( $kind, $value );
		$candidates = $this->content_candidates( $needle, $include_revisions );
		if ( is_wp_error( $candidates ) ) {
			return $candidates;
		}
		try {
			$content = $this->content_hits(
				$candidates,
				fn( string $text ): int => $this->content_occurrences( $text, $kind, $value ),
				$limit
			);
		} catch ( \RuntimeException $error ) {
			return $this->error( 'match_failed', __( 'Could not confirm content matches.', 'indigetal-site-assistant' ) );
		}
		$result = array(
			'kind'    => $kind,
			'value'   => $value,
			'content' => $content,
		);
		if ( 'meta_key' === $kind ) {
			$meta = $this->meta_usage( $value, $include_revisions, $limit );
			if ( is_wp_error( $meta ) ) {
				return $meta;
			}
			$result['meta'] = $meta;
		}
		if ( 'option' === $kind ) {
			$option = $this->option_usage( $value );
			if ( is_wp_error( $option ) ) {
				return $option;
			}
			$result['option'] = $option;
		}
		return $result;
	}

	/**
	 * Build a limited list of confirmed hits from candidate rows.
	 *
	 * The counter returns a non-negative occurrence count for each content string.
	 */
	private function content_hits( array $candidates, callable $counter, int $limit ): array {
		$hits = array();
		foreach ( $candidates as $row ) {
			$occurrences = $counter( $row->post_content );
			if ( 0 === $occurrences ) {
				continue;
			}
			$hit = array(
				'id'          => (int) $row->ID,
				'post_type'   => $row->post_type,
				'post_status' => $row->post_status,
				'title'       => $row->post_title,
				'occurrences' => (int) $occurrences,
			);
			if ( 'revision' === $row->post_type ) {
				$hit['parent'] = (int) $row->post_parent;
			}
			$hits[] = $hit;
		}
		return $this->list_result( $hits, $limit );
	}
}
