<?php
/** @package Indigetal\SiteAssistant */

namespace Indigetal\SiteAssistant\Support\GreenShift;

defined( 'ABSPATH' ) || exit;

/** Explains which posts each data_source of a GreenShift query grid lists, and how that depends on the page. */
final class BranchNotes {

	/** The data_source values GSPB_Postfilters::extract_filters() tests, in its order. */
	private const SOURCES = array( 'ids', 'cpt', 'auto', 'autoshop', 'auto_no_children', 'wishlist', 'related', 'relatedbyauthor', 'currentuser', 'currentchilds', 'currentsisters', 'currentparent', 'prevpost', 'nextpost', 'itemrelationship', 'relatedbyfield', 'metaboxrelationship', 'query' );

	/**
	 * @param array $args Build args from GridPreparation.
	 * @return array{branch: string, note: string} The branch GreenShift takes, which can differ from the saved data_source.
	 */
	public static function describe( array $args ): array {
		$branch = 'else';
		foreach ( self::SOURCES as $source ) {
			// Loose on purpose, as in GreenShift: a saved `true` matches any source.
			if ( ( $args['data_source'] ?? 'cat' ) == $source && ( 'ids' !== $source || ( $args['ids'] ?? '' ) != '' ) ) {
				$branch = $source;
				break;
			}
		}
		return array( 'branch' => $branch, 'note' => self::note( $branch ) );
	}

	/** The note for a condition whose value is {CURRENT_USER_ID}. */
	public static function user_condition(): string {
		return __( 'A {CURRENT_USER_ID} condition compares the field with the visitor\'s user id. A logged-out visitor compares against 0, so an empty result is not a fault. The editor preview leaves the condition out.', 'indigetal-site-assistant' );
	}

	/** A placeholder that GreenShift fills in from the user or a cookie. Without line breaks, as in GreenShift. A cookie always has a name. */
	public const VISITOR_TOKEN = '/\{\{(?|(CURRENT_USER_ID|CURRENT_USER_NAME)|(USER_META):[^{}<>"\r\n]*|(COOKIE): *[^{}<>"\s][^{}<>"\r\n]*)\}\}/';

	/** A flag for each kind of setting that depends on the visitor, for GreenShiftQuery's `flags`. Skips malformed conditions. $places: as for query_string_flags(), but by token name. */
	public static function visitor_flags( array $args, string $branch, ?array $places ): array {
		$found  = 'currentuser' === $branch ? array( 'data_source' => self::note( $branch ) ) : array();
		$author = in_array( 'current_logged', explode( ',', (string) ( $args['user_id'] ?? '' ) ), true ) ? 'user_id' : null;
		$fields = array();
		foreach ( is_array( $args['conditions_arr'] ?? null ) ? $args['conditions_arr'] : array() as $index => $condition ) {
			$by = is_array( $condition ) ? $condition['query_by'] ?? null : null;
			if ( 'author' === $by && ! empty( $condition['user_id'] ) ) { // Replaces the earlier choice, as in GreenShift.
				$users  = array_map( static fn( mixed $user ): mixed => $user['value'] ?? null, (array) $condition['user_id'] );
				$author = in_array( 'current_logged', $users, true ) ? "user_id in conditions_arr[$index]" : null;
			} elseif ( 'custom_meta' === $by && is_string( $condition['custom_field_value'] ?? null ) && '{CURRENT_USER_ID}' === trim( $condition['custom_field_value'] )
				&& ! in_array( $condition['custom_field_compare'] ?? null, array( 'exist', 'noexist', 'EXISTS', 'NOT EXISTS' ) ) ) { // Loose, as in SourceGuard::conditions().
				$fields[] = "conditions_arr[$index]";
			}
		}
		$found += $author ? array( $author => __( 'GreenShift lists posts by the chosen authors, and one of them is the visitor. For a logged-out visitor it uses author id 0 instead, so a logged-in visitor can see other posts here. Posts by other chosen authors, or by the author of an author archive, can still be listed. The editor preview uses the person who is editing.', 'indigetal-site-assistant' ) ) : array();
		$found += $fields ? array( '{CURRENT_USER_ID} in ' . implode( ', ', $fields ) => self::user_condition() ) : array();
		$intro  = __( 'Depends on the visitor. Site Assistant always evaluates it as a logged-out visitor.', 'indigetal-site-assistant' );
		$flags  = array_map( static fn( string $setting, string $message ): array => array( 'code' => 'depends_on_visitor', 'setting' => $setting, 'message' => "$intro $message" ), array_keys( $found ), $found );
		$saved  = array();
		$texts  = null === $places && 'query' === $branch && is_array( $args['query_filters'] ?? null ) ? $args['query_filters'] : array();
		array_walk_recursive( $texts, static function ( mixed $text ) use ( &$saved ): void { // Cleaning turns line breaks into spaces.
			preg_match_all( self::VISITOR_TOKEN, is_string( $text ) ? strtr( $text, "\r\n", '  ' ) : '', $names );
			$saved += array_fill_keys( $names[1], array( 'query_filters' => true ) );
		} );
		$tokens = array_intersect_key( $places ?? $saved, array_flip( array( 'CURRENT_USER_ID', 'CURRENT_USER_NAME', 'USER_META', 'COOKIE' ) ) );
		if ( $tokens ) {
			$message  = __( 'Can depend on the visitor. Site Assistant always evaluates it as a logged-out visitor without cookies. GreenShift fills in {{CURRENT_USER_ID}}, {{CURRENT_USER_NAME}} and {{USER_META:key}} from the logged-in user, and {{COOKIE:name}} from a cookie, so a logged-out visitor with that cookie can get another query too. It never fills in the cookies it protects, such as WordPress login cookies. Without a user, the user name becomes empty. The other placeholders stay as text when there is nothing to fill in, unless a callback on gspb_dynamic_placeholders replaces them on the real page; not_applied lists those. One also stays as text for every visitor if the value of another placeholder brings it in after GreenShift has looked for it. searchtitle or a by_title condition can replace the search text afterwards.', 'indigetal-site-assistant' );
			$message .= $saved ? ' ' . __( 'No query was built, so this comes from the saved text, which GreenShift cleans before it looks for placeholders.', 'indigetal-site-assistant' ) : '';
			$setting  = implode( '; ', array_map( static fn( string $name, array $in ): string => '{{' . $name . '}} in ' . implode( ', ', array_keys( $in ) ), array_keys( $tokens ), $tokens ) );
			$flags[]  = array( 'code' => 'depends_on_visitor', 'setting' => $setting, 'message' => $message );
		}
		return $flags;
	}

	/** The flag for `{{GET:name}}` in query_filters. $places: where SourceGuard::run() met it, or null if no query was built. Then the saved texts count, as they are: cleaning them again could give another result. */
	public static function query_string_flags( array $args, string $branch, ?array $places ): array {
		$saved = null === $places && 'query' === $branch && is_array( $args['query_filters'] ?? null ) ? $args['query_filters'] : array();
		array_walk_recursive( $saved, static function ( mixed $text ) use ( &$places ): void {
			if ( is_string( $text ) && preg_match( '/\{\{GET:\s*[^{}<>"\s][^{}<>"]*\}\}/', $text ) ) {
				$places = array( 'query_filters' );
			}
		} );
		if ( ! $places ) {
			return array();
		}
		$message = __( 'The query can depend on the query string of the page. GreenShift replaces a {{GET:name}} placeholder with the value of that URL parameter. If url does not have the parameter, the placeholder stays as text, unless a callback on gspb_dynamic_placeholders replaces it on the real page; not_applied lists those. To see a real case, pass url with the parameter. searchtitle or a by_title condition can replace the search text afterwards.', 'indigetal-site-assistant' );
		$message .= $saved ? ' ' . __( 'No query was built, so this comes from the saved text, which GreenShift cleans before it looks for placeholders.', 'indigetal-site-assistant' ) : '';
		return array( array( 'code' => 'depends_on_query_string', 'setting' => '{{GET}} in ' . implode( ', ', $places ), 'message' => $message ) );
	}

	/** The flag for placeholders still in the checked query_filters, if a callback could replace them on the real page. $left: which ones, from SourceGuard::run(). Asks the hook itself, because the list in not_applied can have failed. */
	public static function placeholder_flags( array $left ): array {
		if ( ! $left || ! has_filter( 'gspb_dynamic_placeholders' ) ) {
			return array();
		}
		return array( array( 'code' => 'placeholder_left_as_text', 'setting' => implode( ', ', $left ), 'message' => __( 'The checked query_filters text still contains this placeholder after everything that GreenShift fills in for a logged-out visitor without cookies. At least one callback was registered on gspb_dynamic_placeholders in this request, and Site Assistant does not run those. On the real page one of them could replace the placeholder, so the effective query may differ. A registered callback alone does not mean that final_args is wrong. not_applied lists these callbacks, but it was prepared a moment earlier: it can differ from what was registered when this flag was made, and it is null if the list could not be prepared. Known case: if the callback that GreenShift 13.3.0 brings is registered, it empties {{POST_DATE}} when there is no current post, unless another callback changes the result. searchtitle or a by_title condition can replace the search text afterwards.', 'indigetal-site-assistant' ) ) );
	}

	/** The flag for a value that SourceGuard filled in for $token and that can mislead. $places: from SourceGuard::run(), or empty if no query was built. */
	public static function value_flags( string $token, array $places ): array {
		if ( empty( $places[ $token ] ) ) {
			return array();
		}
		list( $code, $message ) = match ( $token ) {
			'RANDOM' => array( 'random_sample', __( 'The value of {{RANDOM:…}} in the checked query_filters text is one sample. GreenShift picks a new one each time it builds the query, so the real page can use another value. For a range it gives a decimal number that can go past the end of the range, by about the width of the range: 1-5 can give slightly more than 9. For a list it picks one of the choices.', 'indigetal-site-assistant' ) ),
			'TERM_META' => array( 'term_meta_by_object_id', __( 'This {{TERM_META:key}} in the checked query_filters text has no taxonomy, so GreenShift uses the ID of the page\'s main object as a term ID. Here that object is not a term but, for example, a post or a user. So the value comes from whichever term has the same number, and is empty if there is no such term or it does not have the field. On a term page the placeholder reads that term. {{TERM_META:key|taxonomy}} reads the terms of the current post instead.', 'indigetal-site-assistant' ) ),
			'CURRENT_OBJECT_NAME' => array( 'object_name_is_field', __( 'The value of {{CURRENT_OBJECT_NAME}} in the checked query_filters text is a custom field, not the title. The main object of this page is a post. A post has no name of its own, so WordPress reads its custom field called name, which can be empty. On a single post or page, {{POST_TITLE}} normally gives the title. On a term page or a post type archive, {{CURRENT_OBJECT_NAME}} gives the name of the term or post type.', 'indigetal-site-assistant' ) ),
		};
		$message .= ' ' . __( 'searchtitle or a by_title condition can replace the search text afterwards.', 'indigetal-site-assistant' );
		return array( array( 'code' => $code, 'setting' => implode( ', ', array_map( static fn( string $in ): string => '{{' . $token . '}} in ' . $in, array_keys( $places[ $token ] ) ) ), 'message' => $message ) );
	}

	/** The flag for a grid that searches for the current post's title. $built: whether there are final args; without them, nothing is known about the search. */
	public static function title_flags( array $args, bool $built ): array {
		// Loose, as in GreenShift: a saved `true` counts too.
		if ( ! $built || 'CURRENTPAGE' != ( $args['searchtitle'] ?? '' ) ) {
			return array();
		}
		foreach ( is_array( $args['conditions_arr'] ?? null ) ? $args['conditions_arr'] : array() as $condition ) {
			if ( is_array( $condition ) && 'by_title' === ( $condition['query_by'] ?? null ) && ! empty( $condition['by_title_field'] ) ) {
				return array(); // This condition's text replaces the title.
			}
		}
		return array( array( 'code' => 'searches_current_title', 'setting' => 'searchtitle', 'message' => __( 'The grid searches for the title of the current post, as filters on WordPress titles leave it. On an archive that is the first post of the main query. Without a current post the title is empty, unless a filter changes it, and with an empty title there is no search limit. GreenShift URL-encodes the title, and WordPress does not decode it for a grid. So characters such as an accented letter or an apostrophe are searched in their encoded form, and a post with that title may not be found. Spaces normally still separate the search words, but WordPress searches for the whole encoded title as one text if no search word is left after it drops common words and single letters, or if more than nine are left.', 'indigetal-site-assistant' ) ) );
	}

	private static function note( string $branch ): string {
		return match ( $branch ) {
			'ids' => __( 'Limits the list to the saved ids, with post_type any. The same on every page and in the editor preview.', 'indigetal-site-assistant' ),
			'cpt' => __( 'Lists the saved post_type on every page and in the editor preview. Only product grids can depend on the page or visitor: related and upsell need a singular product, and recentviews reads a cookie.', 'indigetal-site-assistant' ),
			'auto', 'autoshop', 'auto_no_children' => __( 'Follows the page. A post-type archive lists that post type at every level, child posts included. Other archives and search results add the page\'s term, date, author or search limit. A singular page lists the saved post_type, and so does the editor preview, which does not know the archive. auto_no_children only sets include_children to false for the terms of tag and taxonomy archives; it never hides child posts. autoshop lists products when WooCommerce is active.', 'indigetal-site-assistant' ),
			'wishlist' => __( 'On a singular page, lists the visitor\'s wishlist: user meta _wished_posts, or a transient for guests. On an archive and in the editor preview the list is not limited to the wishlist.', 'indigetal-site-assistant' ),
			'related' => __( 'On a singular page, leaves out the current post and lists posts that share its terms in the saved tax_name, if it has any. On an archive and in the editor preview neither limit applies.', 'indigetal-site-assistant' ),
			'relatedbyauthor' => __( 'On a singular page, lists other posts by the same author. On an archive and in the editor preview that limit does not apply.', 'indigetal-site-assistant' ),
			'currentuser' => __( 'Lists the logged-in user\'s own posts, on any page. For a logged-out visitor GreenShift sets post_type to noexisted, so an empty result is not a fault. The editor preview uses the person who is editing.', 'indigetal-site-assistant' ),
			'currentchilds' => __( 'Sets post_parent to the current post: the page\'s own post on a singular page, the first post of the main query on an archive. With no current post there is no parent limit, so every level is listed. The editor preview does not set the current post, so do not rely on it.', 'indigetal-site-assistant' ),
			'currentsisters' => __( 'Lists the siblings of the current post, without that post. On an archive the current post is the first one of the main query. The editor preview does not set the current post, so do not rely on it.', 'indigetal-site-assistant' ),
			'currentparent' => __( 'Lists the parent post of the current post. If there is none, this limit is missing and other posts are listed. On an archive the current post is the first one of the main query. The editor preview does not set the current post, so do not rely on it.', 'indigetal-site-assistant' ),
			'prevpost' => __( 'On a singular page, lists the previous post, or nothing when there is none. On an archive and in the editor preview that limit is missing, so one post of the saved post_type is listed.', 'indigetal-site-assistant' ),
			'nextpost' => __( 'On a singular page, lists the next post, or nothing when there is none. On an archive and in the editor preview it uses offset 1 instead, so one post of the saved post_type is listed. A saved offset replaces that value.', 'indigetal-site-assistant' ),
			'itemrelationship' => __( 'Limits the list to the ids stored in the current post\'s additional_field; a taxonomy archive reads term meta first. On other archives the current post is the first one of the main query. The editor preview skips this limit.', 'indigetal-site-assistant' ),
			'relatedbyfield' => __( 'Adds a meta_query: additional_field must equal the current post\'s value. On an archive the current post is the first one of the main query. The editor preview skips this limit.', 'indigetal-site-assistant' ),
			'metaboxrelationship' => __( 'Limits the list to posts connected to the current post through the Meta Box relationship named in additional_field. On an archive the current post is the first one of the main query. The editor preview skips this limit, so it can list every post.', 'indigetal-site-assistant' ),
			'query' => __( 'Uses the saved query_filters as the query. Placeholders in double braces follow the page: the current post is the page\'s own post on a singular page and the first post of the main query on an archive. The editor preview does not set it.', 'indigetal-site-assistant' ),
			default => __( 'Lists posts of type post, limited by the saved category and tag settings. Used for cat, for an unknown data_source, and for ids when no ids are saved. The same on every page and in the editor preview.', 'indigetal-site-assistant' ),
		};
	}
}
