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
		return __( 'Works out how WordPress reads a front-end URL on this site, without serving it: the path, the saved rewrite rule that matches (matched_rule, matched_query) and the resulting query_vars. matched_rule and matched_query are null when no rule matches: that is normal for the home page (and for /0/, which WordPress treats the same way), and if the site has saved rules any other unmatched path gets error 404 in query_vars. Values are shown as WordPress holds them, with quotes backslash-escaped, before the request filter; bytes that are not valid UTF-8 are shown as � (U+FFFD). This is a simulation: applied.query_vars lists the callbacks attached when that filter was applied, and not_simulated lists, by hook, callbacks that were not run and could change the result, serve something else (a sitemap, for example) or end a real request: always do_parse_request, request and parse_request, and the main query, 404, template_redirect, template and Blocksy condition hooks that have callbacks. template_redirect callbacks are listed in the order they run, before the template is chosen, also for a feed or robots.txt: any of them may redirect or exit, and a sitemap URL can still become a 404 there. Callbacks on ordinary term, meta and option reads do run and are not listed. conditionals gives the template conditionals (is_404, is_single and so on) for a logged-out visitor, in the order WordPress checks them; several can be true, and they stay as WordPress sets them even when the main query failed. queried_object is what the page is about (type, id, name): null when there is none; a post type has no id, and an author has no name. main_query gives the SQL WordPress generated for the page, post_count (posts on this page of results, not the total) and the first 20 post_ids. Its status says what happened to exactly that SQL: ok, failed, or unknown when a plugin changed the SQL or its result could not be seen; the count and ids may then come from other SQL. When it failed, post_count is null and post_ids is empty, but global_post_id can still be set, because WordPress adds sticky posts with a separate query. For a comment feed, status does not cover the separate comments query. global_post_id is the post WordPress starts the template with, or null. template is the file WordPress finds for the page before the template_include filter, which can replace it: tag is the conditional that gave it (null for the index template), candidates are the file names in the order WordPress looks for them (it stops at the first one that exists, so later ones may not have been checked), and file is null when there is none or it is outside the WordPress folder. An author\'s name in a file name is shown as {nicename}. page_template is the template saved for a single post or page, or null when none is saved. Its in_theme says whether slug is a valid file name that exists in the active theme or its parent; when it is false, a plugin may supply the file, so check the template_include callbacks. slug is null when the saved value is not text: it was ignored here, but a real request may log a warning or fail. When block_templates is true, the theme supports block templates, which were not looked up, and file is only the PHP fallback. Callbacks on current_theme_supports-block-templates may run when support is detected, but did not run during the template lookup. For a robots.txt, favicon, feed or trackback request, non_template names it and there is no file. template.blocksy tells which Blocksy content blocks apply. block and cards are those that would replace parts of the theme\'s template. They apply only when the Blocksy theme\'s own template is used: a template from a child theme or plugin may never ask for them. block is the block for the whole page, the single post content, the 404 page or an empty listing (id, template_type, subtype), or null. When a listing with posts has no such block, cards lists the blocks that would draw its post cards, each with its post_ids. Only the first 20 posts are checked, so a missing later post does not mean that it uses the normal card. failed_block is a block whose check did not finish: the lookup stopped there, so block is null, cards is empty and later blocks were not checked. A block with more than 1,000 condition entries is reported this way too, without testing its conditions, unless Blocksy would not test them either (the block is disabled, for example, or it is a template block for a 404 page); that number is fixed and separate from limit. warned_blocks caused PHP warnings or notices while they were checked. request_rule_blocks may depend on the current request: they have conditions on its URL, referer or cookies. Blocksy tests those against this request, not the URL you asked about, so the result may differ for a real visitor. hooks is a separate lookup of hook blocks, with its own failed_block, warned_blocks and request_rule_blocks. hooks.blocks are the hook blocks that are eligible for this URL, newest first, also for a feed or robots.txt; their conditions are tested on a 404 page too. locations says where Blocksy attaches each one, before the template is chosen: an empty list means nowhere. Attached does not mean displayed: the hook must fire, and for an ordinary location Blocksy then tests the block\'s card conditions again. location is the place chosen in Blocksy, hooks (always complete) are the hooks its output is attached to, and priority is the priority on them. Locations are in the order Blocksy attaches them, not the order in which they run. count is the number of the content block, heading or card at which the block is placed, and repeat means after every count cards. A count of 0 never matches, and with repeat it causes a PHP error when cards are drawn. When hooks.failed_block is set, hooks.blocks is empty but the template is still worked out; if the check fails on a real page too, the page ends before the template. Popup blocks are not listed. All of these are empty when the Blocksy theme or Companion Pro is not active. template.greenshift tells whether a GreenShift Template Builder entry would replace the theme\'s template, or the output of a feed or embed, if the request gets as far as GreenShift\'s template_redirect callback. active is false when that callback is not attached: the entries are then not read. option_status says how reading the saved entries went: read, warned (a PHP warning or notice) or failed. entries counts them all, and is null when they were not read or are not a list. replaces_theme_template is true when an entry wins, and block is then the id of the post whose content GreenShift uses instead; it is null when the answer is unknown. Entries are named by position (from 1, in saved order) and id (the saved key, null when it is not an integer). stale lists entries that match this URL and come before the winner, but whose post is missing, not_published or not_enabled as a template: GreenShift would delete them on a real request. Nothing is deleted here, and callbacks on that update are not listed. failed_entry is the entry whose check failed: a real page would probably end there, and later entries were not checked. warned_entries caused PHP warnings or notices. blocksy_canvas_runs says whether Blocksy shows a block in place of the theme\'s template content (a canvas or nothing_found block): false when GreenShift replaces the template or no such block applies, null when unknown. True assumes that the reported file loads Blocksy\'s own template part. note is present when the random query variable is set. Each callback has priority, kind, name, file, start line and owner. Only callbacks attached in this request are visible; callbacks added only on front-end requests may be missing. A REST URL also has stopped, because WordPress would serve REST instead of a page. Files that exist on the server, such as wp-login.php, are not detected. Has a limit for each callback list, the template candidates, the Blocksy lists and the GreenShift lists (default 100, max 500) and reports total and truncated.', 'indigetal-site-assistant' );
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
		if ( isset( $request['query_vars']['random'] ) ) {
			$result['note'] = __( 'The random query variable is set. WordPress may redirect to a random post or return a 404 instead, or redirect a search to the same search without random. This step (handle_random) was not simulated. WordPress ignores random for robots.txt, favicon, sitemap, feed and trackback URLs, and when random redirects are turned off.', 'indigetal-site-assistant' );
		}
		return $result;
	}
}
