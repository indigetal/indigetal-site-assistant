<?php
/**
 * Ability: indigetal/describe-url.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Abilities\Review;

use Indigetal\SiteAssistant\Abilities\Ability;
use Indigetal\SiteAssistant\Support\HookIsolation;
use Indigetal\SiteAssistant\Support\RequestSimulator;
use Indigetal\SiteAssistant\Support\TemplateResolver;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/** Reports how WordPress would read a front-end URL. Simulates the request; serves nothing. */
final class DescribeUrl extends Ability {

	/** What template-loader.php checks, in its order. */
	private const CONDITIONALS = array(
		'is_robots', 'is_favicon', 'is_feed', 'is_trackback', 'is_embed', 'is_404', 'is_search',
		'is_front_page', 'is_home', 'is_privacy_policy', 'is_post_type_archive', 'is_tax', 'is_attachment',
		'is_single', 'is_page', 'is_singular', 'is_category', 'is_tag', 'is_author', 'is_date', 'is_archive',
	);

	public function name(): string {
		return 'indigetal/describe-url';
	}

	public function label(): string {
		return __( 'Describe URL', 'indigetal-site-assistant' );
	}

	public function description(): string {
		return __( 'Works out how WordPress reads a front-end URL on this site, without serving it: rewrite rule, query_vars, conditionals, queried_object, main query, template file, and the Blocksy content blocks and GreenShift template that apply, for a logged-out visitor. This is a simulation: not_simulated lists, by hook, callbacks that were not run and could change the result, redirect, end the request or serve something else, such as a sitemap. Callbacks on ordinary term, meta and option reads do run and are not listed. Callbacks added only on front-end requests may be missing. matched_rule is null when no rule matches (normal for the home page). Values are shown before the request filter, with quotes backslash-escaped. Files that exist on the server, such as wp-login.php, are not detected. A REST URL gives stopped, not a page. main_query.status is about exactly the SQL shown: ok, failed, or unknown when a plugin changed it or its result could not be seen; the count and ids may then come from other SQL. When it failed, post_count is null and post_ids is empty, but global_post_id can still be set, because WordPress adds sticky posts with a separate query. post_count is for this page of results; post_ids has the first 20 posts. template is the file WordPress finds before the template_include filter, which can replace it: tag is the conditional that gave it, candidates the names in search order. file is null when there is none, it is outside the WordPress folder, or non_template names a robots.txt, favicon, feed or trackback request. page_template is the saved template (slug, in_theme); when in_theme is false, a plugin may supply it. When block_templates is true, block templates were not looked up and file is only the PHP fallback; current_theme_supports-block-templates callbacks may have run. template.blocksy: block is the content block (id, template_type, subtype) for the whole page, single post content, 404 page or empty listing; cards are those that draw a listing\'s posts, checked for the first 20 posts only. Both apply only if the Blocksy theme\'s own template is used. failed_block is a block whose check did not finish: block null and cards empty then mean unknown, not none. A block with more than 1,000 condition entries is reported so too (separate from limit), unless Blocksy would skip it (disabled, for example). warned_blocks caused PHP warnings or notices. request_rule_blocks may depend on the visitor\'s URL, referer or cookies, tested here against this request instead. hooks is a separate lookup with its own failed_block, warned_blocks and request_rule_blocks; if it fails, blocks is empty and the template is still worked out, but a real page failing there would end before the template. hooks.blocks are eligible hook blocks, with locations (location, hooks, priority, count, repeat). Attached does not mean displayed: the hook must fire, and Blocksy may test card conditions again. Popup blocks are not listed. template.greenshift: when replaces_theme_template is true, GreenShift shows the post in block instead of the theme\'s template, feed or embed, if the request reaches its template_redirect callback; null means unknown. active false means entries were not read and option_status is null; otherwise it is read, warned or failed. stale entries (position, id, reason: missing, not_published, not_enabled) would be deleted on a real request, not here; callbacks on that update are not listed. At failed_entry a real page would probably end; later entries were not checked. warned_entries caused PHP warnings or notices. blocksy_canvas_runs: whether a Blocksy block replaces the template\'s content; true assumes that the file loads Blocksy\'s own template part, null is unknown. limit applies to each callback list, the template candidates, the Blocksy lists and the GreenShift lists (default 100, max 500), with total and truncated.', 'indigetal-site-assistant' );
	}

	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'url'   => array(
					'type'        => 'string',
					'minLength'   => 1,
					'description' => __( 'Path starting with /, such as /docs/, or a full URL on this site. A bare host such as example.com/docs/ is read as a path. A query string is used; a #fragment is ignored.', 'indigetal-site-assistant' ),
				),
				'limit' => $this->limit_schema(),
			),
			'required'             => array( 'url' ),
			'additionalProperties' => false,
		);
	}

	public function execute( mixed $input = null ): array|WP_Error {
		$limit = (int) ( $input['limit'] ?? self::LIMIT_DEFAULT );
		// Listed first: core applies do_parse_request before the query_vars filter runs.
		$early = HookIsolation::callbacks( 'do_parse_request' );
		return RequestSimulator::with_request(
			(string) ( $input['url'] ?? '' ),
			fn( array $request, ?\WP_Query $query ): array => $this->result( $request, $query, $early, $limit )
		);
	}

	/** The output for a simulated request. $query is null for a REST URL. */
	private function result( array $request, ?\WP_Query $query, array $early, int $limit ): array {
		global $wpdb;
		$list = fn( array $callbacks ): array => $this->list_result( $callbacks, $limit );
		// Bytes that are not valid UTF-8 would make the MCP response fail.
		$scrub  = static fn( $value ) => is_string( $value ) ? wp_scrub_utf8( $value ) : $value;
		$result = array(
			'path'          => $request['path'],
			'matched_rule'  => $request['matched_rule'],
			'matched_query' => $request['matched_query'],
			'query_vars'    => (object) map_deep( $request['query_vars'], $scrub ),
			'applied'       => array( 'query_vars' => $list( $request['query_vars_callbacks'] ) ),
			'not_simulated' => array(
				'do_parse_request' => $list( $early ),
				'request'          => $list( $request['request_callbacks']['request'] ),
				'parse_request'    => $list( $request['request_callbacks']['parse_request'] ),
			),
		);
		if ( $request['rest'] ) {
			$result['stopped'] = __( 'REST request: WordPress would serve REST and exit', 'indigetal-site-assistant' );
			return $result;
		}
		$result['not_simulated'] += array_map( $list, array_filter( $request['not_simulated'] ) );
		foreach ( self::CONDITIONALS as $name ) {
			$result['conditionals'][ $name ] = $query->$name();
		}
		$object = $query->get_queried_object();

		$result['queried_object'] = null;
		if ( $object ) {
			$result['queried_object'] = array( 'type' => get_class( $object ), 'id' => $query->get_queried_object_id() ?: null );
			if ( ! $object instanceof \WP_User ) { // Of a user, only the id is reported.
				$result['queried_object']['name'] = $scrub( $object->post_name ?? $object->slug ?? $object->name ?? null );
			}
		}
		$failed = 'failed' === $request['main_query_status'];
		// Without null entries, which core leaves when a row is not a post.
		$ids = $failed ? array() : wp_list_pluck( array_filter( $query->posts ), 'ID' );

		$result['main_query']     = array(
			'sql'        => $scrub( $wpdb->remove_placeholder_escape( (string) $query->request ) ),
			'status'     => $request['main_query_status'],
			'post_count' => $failed ? null : $query->post_count,
			'post_ids'   => array_slice( $ids, 0, 20 ),
		);
		$result['global_post_id'] = $GLOBALS['post']->ID ?? null;

		$redirect                 = array_filter( array( 'template_redirect' => HookIsolation::callbacks( 'template_redirect' ) ) );
		$template                 = TemplateResolver::template( $query );
		$template['candidates']   = $list( $template['candidates'] );
		$template['blocksy']      = TemplateResolver::blocksy_block( $query );
		$hooks                    = TemplateResolver::blocksy_hooks();
		$result['not_simulated'] += array_map( $list, $redirect + $template['not_simulated'] + $template['blocksy']['not_simulated'] + $hooks['not_simulated'] );
		unset( $template['not_simulated'], $template['blocksy']['not_simulated'], $hooks['not_simulated'] );
		foreach ( array( 'warned_blocks', 'request_rule_blocks', 'cards' ) as $key ) { // The post_ids of a card stay whole: 20 at most.
			$template['blocksy'][ $key ] = $list( $template['blocksy'][ $key ] );
		}
		foreach ( $hooks['blocks'] as $i => $block ) { // The hooks of a location stay whole: 2 at most.
			$hooks['blocks'][ $i ]['locations'] = $list( $block['locations'] );
		}
		foreach ( array( 'blocks', 'warned_blocks', 'request_rule_blocks' ) as $key ) {
			$hooks[ $key ] = $list( $hooks[ $key ] );
		}
		$template['blocksy']['hooks']    = $hooks;
		$template['greenshift']          = TemplateResolver::greenshift_template( $query );
		$template['blocksy_canvas_runs'] = TemplateResolver::blocksy_canvas_runs( $template['blocksy'], $template['greenshift'] );
		foreach ( array( 'stale', 'warned_entries' ) as $key ) {
			$template['greenshift'][ $key ] = $list( $template['greenshift'][ $key ] );
		}
		$result['template'] = map_deep( $template, $scrub );
		$notes              = array();
		if ( isset( $request['query_vars']['random'] ) ) {
			$notes[] = __( 'The random query variable is set. WordPress may redirect to a random post or return a 404 instead, or redirect a search to the same search without random. This step (handle_random) was not simulated. WordPress ignores random for robots.txt, favicon, sitemap, feed and trackback URLs, and when random redirects are turned off.', 'indigetal-site-assistant' );
		}
		// The whole list, not the one that limit shortens. The key is missing when the hook has no callbacks.
		if ( $result['conditionals']['is_404'] && in_array( 'redirect_canonical', array_column( $redirect['template_redirect'] ?? array(), 'name' ), true ) ) {
			$notes[] = __( 'WordPress may redirect this address instead of showing a 404, for example /?p=ID to the address of that post, or an address whose end is missing to one that it guesses. This step (redirect_canonical) was not simulated. Open the real address to be sure.', 'indigetal-site-assistant' );
		}
		if ( $notes ) {
			$result['note'] = implode( ' ', $notes );
		}
		return $result;
	}
}
