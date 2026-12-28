<?php
/** @package Indigetal\SiteAssistant */

namespace Indigetal\SiteAssistant\Support\GreenShift;

use Indigetal\SiteAssistant\Support\Redactor;
use Indigetal\SiteAssistant\Support\SealedHook;

defined( 'ABSPATH' ) || exit;

/** Checks the metadata a grid's settings make GreenShift read, before it does. Not a full check of a block yet. */
final class SourceGuard {

	/** The GreenShift core versions whose placeholder code (helper.php:1318-1640) was compared with token(). */
	private const CORE_VERSIONS = array( '13.2.5', '13.3.0' );

	/** GreenShift's placeholders in the order in which it fills them in (core 13.2.5, helper.php:1322-1634). Those with a colon take an argument. */
	private const TOKENS = array( 'POST_ID', 'POST_TITLE', 'POST_EXCERPT', 'POST_CONTENT', 'POST_URL', 'NEXT_POST_LINK', 'NEXT_POST_TITLE', 'PREVIOUS_POST_LINK', 'PREVIOUS_POST_TITLE', 'AUTHOR_ID', 'AUTHOR_NAME', 'POST_DATE', 'POST_DATE_MODIFIED', 'THUMBNAIL_URL', 'AUTHOR_AVATAR_URL', 'CURRENT_USER_ID', 'CURRENT_USER_NAME', 'CURRENT_OBJECT_ID', 'CURRENT_OBJECT_NAME', 'INCREMENT:', 'GET:', 'META:', 'TERM_META:', 'TERM_LINKS:', 'CURRENT_DATE_YMD', 'CURRENT_DATE_YMD_HMS', 'TIMESTRING:', 'USER_META:', 'AUTHOR_META:', 'COOKIE:', 'FORM:', 'RANDOM:', 'SITE_URL', 'PLUGIN_URL' );

	/** The branches that ask WooCommerce whether this is a shop page, and which read of `data_source` is the first after GreenShift has chosen the branch (GreenShift Query 5.9.9.2, query.php:573-853). */
	private const SHOP_TESTS = array( 'auto' => 4, 'autoshop' => 5, 'auto_no_children' => 6 );

	/**
	 * Checks a block's settings, then runs $callback with them, sealed. Call it inside RequestSimulator::with_request(). Throws what a check or $callback throws, and if $callback did not run GreenShift's shop test or read all conditions to the end.
	 *
	 * @param callable $callback Gets the args for GSPB_Postfilters. With `{QUERY_OBJ_ID}`, `conditions_arr` is a generator: loop over it once, to the end. In the `query` branch, `query_filters` is an ArrayObject, which GreenShift does not search for placeholders. Return exactly what extract_filters() returns: there also an ArrayObject, so do not declare an `array` return type. Call extract_filters() only once: `data_source` can be an object that counts how often it is read.
	 * @param array    $places   Gets where this call met `{{GET:name}}`, a visitor token or a token that token() noted, after cleaning: by token name such as `GET`, with a setting path such as `query_filters[s]` as each key. `left` has the tokens still in the checked text, such as `{{GET}} in query_filters[s]`. Incomplete unless a query was built.
	 * @return array{refusal: ?array, result: mixed} With a refusal, `result` is null. $callback may have run, or been stopped halfway.
	 */
	public static function run( array $args, callable $callback, array &$places = array() ): array {
		$checked = array();
		$places  = array();
		$check   = self::check( $args, $checked );
		$places  = $checked['places'] ?? array();
		if ( $check['refusal'] ) {
			return array( 'refusal' => $check['refusal'], 'result' => null );
		}
		$state = (object) array( 'query' => null, 'open' => true, 'unread' => false, 'shop' => null, 'testing' => false, 'changed' => null, 'queried' => $checked['queried'] ?? null );
		if ( isset( $checked['query_object'] ) ) {
			$state->unread          = true;
			$args['conditions_arr'] = self::guarded_conditions( $args['conditions_arr'], $checked['query_object'], $state );
		}
		if ( isset( $checked['query_filters'] ) ) {
			$args['query_filters'] = new \ArrayObject( $checked['query_filters'] );
		}
		$branch = BranchNotes::describe( $args )['branch'];
		if ( isset( self::SHOP_TESTS[ $branch ] ) && class_exists( 'WooCommerce' ) ) {
			$state->testing      = true;
			$args['data_source'] = self::shop_test( $branch, $args, $state );
		}
		try {
			$result = SealedHook::run( $check['seals'], static function () use ( $args, $callback, $state ): mixed {
				try {
					return $callback( $args );
				} catch ( \Throwable $e ) {
					return $state->shop ? null : throw $e;
				} finally { // In here: SealedHook and HookIsolation take hooks that are missing afterwards for removed ones.
					self::put_back( $state );
				}
			} );
			if ( $state->shop ) { // First: GreenShift was stopped before it read the conditions.
				return array( 'refusal' => $state->shop, 'result' => null );
			}
			if ( $state->testing ) {
				throw new \RuntimeException( 'GreenShift\'s shop test did not end.' );
			}
			if ( $state->unread ) { // Not valid(): that could start the generator, now without seals.
				throw new \RuntimeException( 'The conditions were not read to the end.' );
			}
			if ( $state->changed ) {
				return array( 'refusal' => array_replace( self::refusal( 'changed_later', $state->changed, false ), array( 'reason' => 'unsupported_placeholder' ) ), 'result' => null );
			}
			return array( 'refusal' => null, 'result' => $result instanceof \ArrayObject ? $result->getArrayCopy() : $result );
		} finally {
			$state->open = false; // Other code may have kept the generator.
		}
	}

	/**
	 * Checks a block's settings, inside RequestSimulator::with_request(). Covers only `itemrelationship`, `relatedbyfield`, page_source(), `query_filters`, `{CUSTOM:…}` and `{QUERY_OBJ_ID}` conditions yet: otherwise, no refusal does not mean safe.
	 *
	 * @param array $args    Build args from GridPreparation.
	 * @param array $checked Pass an empty array to get what the checks read. With `{QUERY_OBJ_ID}` and no refusal, `query_object` is the object for guarded_conditions(). `query_filters` has the checked and filled-in texts, which GreenShift must get instead of its own.
	 * @return array{refusal: ?array, seals: array<string, \Closure>} The seals are for SealedHook::run() around extract_filters().
	 */
	public static function check( array $args, array &$checked = array() ): array {
		$branch = BranchNotes::describe( $args )['branch'];
		list( $reason, $setting ) = self::page_source( $branch, $args );
		if ( ! $reason && is_array( $args['conditions_arr'] ?? null ) && array_filter( $args['conditions_arr'], self::reads_queried_object( ... ) ) ) {
			$checked['queried'] = self::queried(); // Before the checks: they can run code that changes it.
		}
		$name   = (string) ( $args['additional_field'] ?? '' ); // Advanced listing has no default for it.
		$key    = $name;
		$escape = array();
		if ( 'itemrelationship' === $branch ) {
			$reason = self::field( $key, is_tax() || is_category() || is_tag(), $checked );
		} elseif ( 'relatedbyfield' === $branch ) {
			// GreenShift reads the escaped name. It escapes again, and a callback could then answer differently.
			$key    = (string) esc_attr( $name );
			$reason = self::field( $key, false, $checked );
			$escape = array( 'attribute_escape' => static fn( mixed $value, array $given ): mixed => $name === $given[1] ? $key : $value );
		} elseif ( 'query' === $branch && is_array( $args['query_filters'] ?? null ) ) {
			$checked['query_filters'] = $args['query_filters'];
			$checked['places']        = array();
			$page                     = self::page();
			list( $reason, $setting ) = self::placeholders( $checked['query_filters'], 'query_filters', $page, $checked['places'] );
			if ( ! $reason && self::page() !== $page ) { // The conditions read the current post too.
				list( $reason, $setting ) = array( 'changed_page', 'query_filters' );
			}
		}
		$renamed = $reason && $key !== $name;
		if ( ! $reason ) {
			list( $reason, $setting ) = self::conditions( $args, $checked );
		}
		if ( ! $reason ) { // Again: the checks can run code that changes the page.
			list( $reason, $setting ) = self::page_source( $branch, $args );
		}
		return array(
			'refusal' => $reason ? self::refusal( $reason, $setting, $renamed ) : null,
			'seals'   => $escape + array(
				'get_post_metadata' => self::metadata_seal( $checked['post'] ?? array() ),
				'get_term_metadata' => self::metadata_seal( $checked['term'] ?? array() ),
			),
		);
	}

	/** The flag for a GreenShift core version that token() was not compared with. Only the `query` branch fills in core's placeholders. Core has no version constant, so this reads the header of its main file, or of $file. */
	public static function version_flags( string $branch, ?string $file = null ): array {
		$file    ??= defined( 'GREENSHIFT_DIR_PATH' ) ? GREENSHIFT_DIR_PATH . 'plugin.php' : '';
		$installed = 'query' === $branch && is_file( $file ) && is_readable( $file ) ? get_file_data( $file, array( 'v' => 'Version' ) )['v'] : '';
		if ( 'query' !== $branch || in_array( $installed, self::CORE_VERSIONS, true ) ) {
			return array();
		}
		return array( array( 'code' => 'core_version_unchecked', 'setting' => 'query_filters', 'message' => sprintf(
			/* translators: 1: installed version, or "unknown". 2: list of versions. */
			__( 'The installed version of the GreenShift plugin is %1$s. Site Assistant fills in the placeholders in query_filters with its own copy of GreenShift\'s rules, which was only compared with %2$s. In another version a placeholder may mean something else, or be new. So values that come from placeholders, or a refusal because of one, may not match the real page.', 'indigetal-site-assistant' ),
			$installed ?: __( 'unknown', 'indigetal-site-assistant' ),
			implode( ', ', self::CORE_VERSIONS )
		) ) );
	}

	/** Cleans the texts in $value and fills in their `{{…}}` placeholders, as GreenShift does. $page is page() before the first text. Returns null, or the reason and the setting of the first problem. */
	private static function placeholders( mixed &$value, string $setting, array $page, array &$places ): ?array {
		foreach ( is_array( $value ) ? array_keys( $value ) : array() as $key ) {
			$problem = self::placeholders( $value[ $key ], "{$setting}[$key]", $page, $places );
			if ( $problem ) {
				return $problem;
			}
		}
		if ( is_array( $value ) ) {
			return null;
		}
		if ( is_string( $value ) && str_contains( $value, Redactor::MASK ) ) { // BlockParser masked it, or it was saved like this: the two look the same.
			return array( 'masked_setting', $setting );
		}
		$value = sanitize_text_field( $value );
		$fill  = $scan = array();
		preg_match_all( '/\{\{([A-Z][A-Z0-9_]*(?::|(?=\}\})))([^{}<>"]*)\}\}/', $value, $found, PREG_SET_ORDER );
		// In GreenShift's order, and a repeated token with an argument again, because filters on the values can count their calls.
		usort( $found, static fn( array $a, array $b ): int => array_search( $a[1], self::TOKENS, true ) <=> array_search( $b[1], self::TOKENS, true ) );
		foreach ( $found as list( $token, $name, $arg ) ) {
			// GreenShift cleans these arguments and then looks for the cleaned token: `{{META:Price}}` stays as it is, and `{{META:price}}` gets its value. It cleans a META name only if there is a current post.
			$arg = 'META:' === $name && is_object( $GLOBALS['post'] ?? null ) ? (string) sanitize_key( $arg ) : ( in_array( $name, array( 'TERM_META:', 'RANDOM:' ), true ) ? trim( $arg ) : $arg );
			if ( self::page() !== $page ) { // Before the token reads it: a callback can put it back afterwards.
				return array( 'changed_page', $setting );
			}
			if ( 'GET:' === $name && '' !== trim( $arg ) ) { // Only the place, as for a refusal below. No URL can fill in an empty name.
				$places['GET'][ $setting ] = true;
			}
			$noted = false;
			$text  = isset( $fill[ $token ] ) && ! str_ends_with( $name, ':' ) ? null : self::token( $name, $arg, $noted );
			if ( is_array( $text ) ) {
				// Only the name: the argument may come from a filter instead of the saved block.
				return array( $text[0], in_array( $text[0], array( 'unknown_placeholder', 'changed_page' ), true ) ? $setting : '{{' . rtrim( $name, ':' ) . "}} in $setting" );
			}
			$target = '{{' . $name . $arg . '}}';
			if ( $noted && $target === $token ) { // Otherwise the text stays as it is.
				$places[ rtrim( $name, ':' ) ][ $setting ] = true;
			}
			$fill[ $target ] ??= $text ?? $target;
			$scan[ $target ] ??= $text ?? ' ';
		}
		$scan += array_fill_keys( array_column( $found, 0 ), ' ' ); // After the loop: a later token can still give an earlier one its value.
		// GreenShift leaves these as they are for a guest without cookies. A space, so that the text around them cannot join.
		$rest = preg_replace( '/\{\{(CURRENT_USER_ID|(USER_META|COOKIE):[^{}]*)\}\}/', ' ', strtr( $value, $scan ) ) ?? $value;
		$before = $value;
		$value  = strtr( $value, $fill );
		// Before too: a guest has no name, so that token is gone afterwards. Afterwards too: a filled-in value can bring in a token.
		preg_match_all( BranchNotes::VISITOR_TOKEN, "$before\n$value", $visitor );
		foreach ( $visitor[1] as $name ) {
			$places[ $name ][ $setting ] = true;
		}
		preg_match_all( '/\{\{([A-Z][A-Z0-9_]*)(?::[^{}]*)?\}\}/', $value, $left );
		foreach ( $left[1] as $name ) {
			$places['left'][ '{{' . $name . "}} in $setting" ] = true;
		}
		// Only capitals: GreenShift has no other names, so `{{mustache}}` is plain text.
		return preg_match( '/\{\{[A-Z][A-Z0-9_]*(:|\}\})/', $rest ) ? array( 'unknown_placeholder', $setting ) : null;
	}

	/** What placeholders read of the page: the current post's own fields, without properties that plugins add, and the queried object's ID. */
	private static function page(): array {
		$post = $GLOBALS['post'] ?? null;
		return array( is_object( $post ) ? array_intersect_key( get_object_vars( $post ), get_class_vars( 'WP_Post' ) ) : null, get_queried_object_id() );
	}

	/** What GreenShift fills in for one placeholder, for a guest: null if it leaves the text as it is, or an array with the reason if Site Assistant does not fill it in. Copied, because GreenShift's own function also runs other code's callbacks. $noted becomes true if the value needs a flag (BranchNotes::value_flags()). */
	private static function token( string $name, string $arg, bool &$noted ): string|int|float|array|null {
		$post = is_object( $GLOBALS['post'] ?? null ) ? $GLOBALS['post'] : null;
		return match ( $name ) {
			'POST_ID' => $post?->ID,
			'POST_TITLE' => $post ? esc_html( $post->post_title ) : null,
			'POST_EXCERPT' => $post ? esc_html( $post->post_excerpt ) : null,
			'POST_CONTENT' => $post ? array( 'renders_content' ) : null,
			'POST_URL' => $post ? (string) get_permalink( $post->ID ) : null,
			'NEXT_POST_LINK' => ( $near = get_next_post() ) ? esc_url( get_permalink( $near->ID ) ) : '',
			'NEXT_POST_TITLE' => ( $near = get_next_post() ) ? esc_html( get_the_title( $near->ID ) ) : '',
			'PREVIOUS_POST_LINK' => ( $near = get_previous_post() ) ? esc_url( get_permalink( $near->ID ) ) : '',
			'PREVIOUS_POST_TITLE' => ( $near = get_previous_post() ) ? esc_html( get_the_title( $near->ID ) ) : '',
			'AUTHOR_ID' => $post?->post_author,
			'AUTHOR_NAME', 'AUTHOR_AVATAR_URL', 'AUTHOR_META:' => $post ? array( 'author_data' ) : null,
			'POST_DATE' => $post ? esc_html( get_the_date( '', $post ) ) : null,
			'POST_DATE_MODIFIED' => $post ? esc_html( get_the_modified_date( '', $post ) ) : null,
			// Without the first test, core would read attachment 0 as the current post.
			'THUMBNAIL_URL' => $post ? ( ( $image = get_post_thumbnail_id( $post->ID ) ) ? esc_url( wp_get_attachment_image_url( $image, 'full' ) ) : '' ) : null,
			'TERM_LINKS:' => '' === $arg ? null : ( $post && is_string( $links = get_the_term_list( $post->ID, $arg, '', ', ', '' ) ) ? $links : '' ),
			'CURRENT_USER_ID', 'USER_META:', 'COOKIE:' => null,
			'CURRENT_USER_NAME' => esc_html( wp_get_current_user()->display_name ),
			'CURRENT_OBJECT_ID' => get_queried_object_id() ?: null,
			'META:' => $post ? self::meta( $arg ) : null,
			'TERM_META:' => self::term_meta( $arg, $noted ),
			'CURRENT_OBJECT_NAME' => self::object_name( $noted ),
			'INCREMENT:' => is_numeric( $arg ) ? 0 * $arg : null, // The run index is always 0 here.
			'GET:' => isset( $_GET[ $arg ] ) ? esc_html( str_replace( array( '{', '}' ), '', sanitize_text_field( wp_unslash( $_GET[ $arg ] ) ) ) ) : null,
			'CURRENT_DATE_YMD' => gmdate( 'Y-m-d' ),
			'CURRENT_DATE_YMD_HMS' => gmdate( 'Y-m-d H:i:s' ),
			'TIMESTRING:' => (string) strtotime( $arg ),
			'FORM:' => preg_match( '/^[^|]+(?:\|(.+))?$/', $arg, $match ) ? ( isset( $match[1] ) ? esc_html( $match[1] ) : '' ) : null,
			'RANDOM:' => self::random( trim( $arg ), $noted ),
			'SITE_URL' => home_url(),
			'PLUGIN_URL' => GREENSHIFT_DIR_URL,
			default => array( 'unknown_placeholder' ),
		};
	}

	/** Reads and checks a field of the current post for `{{META:…}}`. Not shared with other checks and not sealed: GreenShift reads the field again for each token, and a {CUSTOM:…} condition does so later. */
	private static function meta( string $key ): string|array {
		$own    = array();
		$reason = self::field( $key, false, $own );
		if ( $reason ) {
			return array( 'all_metadata' === $reason ? 'all_metadata_name' : 'sensitive_meta' );
		}
		$value = current( $own['post'][ $key ] ); // False without a post ID, as in core.
		return esc_html( is_array( $value ) ? 'Array' : $value ); // What PHP makes of a list, but without a warning.
	}

	/** Reads and checks what `{{TERM_META:key}}` (the queried object's ID, even if it is not a term) or `{{TERM_META:key|taxonomy}}` (all terms of the current post) stands for. Not through field(), which makes null an empty text: GreenShift keeps a null in its list. */
	private static function term_meta( string $arg, bool &$noted ): string|array|null {
		$page  = self::page();
		$names = array_map( static fn( string $part ): string => (string) sanitize_key( trim( $part ) ), explode( '|', $arg, 2 ) );
		if ( self::page() !== $page ) { // Cleaning runs filters, and the post is read only now.
			return array( 'changed_page' );
		}
		if ( isset( $names[1] ) ) {
			$terms = is_object( $GLOBALS['post'] ?? null ) ? get_the_terms( $GLOBALS['post']->ID, $names[1] ) : array();
		} elseif ( $page[1] ) {
			$terms = array( (object) array( 'term_id' => $page[1] ) );
			$noted = ! get_queried_object() instanceof \WP_Term;
		} else {
			return null;
		}
		$values = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( ! $names[0] ) {
				return array( 'all_term_metadata' );
			}
			$copy = Redactor::is_sensitive_key( $names[0], false ) ? null : self::copy( $names[0], get_term_meta( $term->term_id ?? 0, $names[0], true ) );
			if ( ! $copy ) {
				return array( 'sensitive_term_meta' );
			}
			if ( '' !== $copy[0] && false !== $copy[0] ) {
				$values[] = is_array( $copy[0] ) ? 'Array' : $copy[0];
			}
		}
		return esc_html( implode( ', ', $values ) );
	}

	/** Reads and checks what `{{CURRENT_OBJECT_NAME}}` stands for: the queried object's `name` property, or a post's saved field `name`. Core reads the field, so that a filter on it gets what it gets in GreenShift. */
	private static function object_name( bool &$noted ): string|array|null {
		$object = get_queried_object();
		if ( ! is_object( $object ) || $object instanceof \WP_User ) { // First: even isset() on a user looks into user metadata.
			return is_object( $object ) ? array( 'object_author' ) : null;
		}
		$real = array_key_exists( 'name', get_object_vars( $object ) );
		if ( ! $real && ! $object instanceof \WP_Post ) {
			return property_exists( $object, 'name' ) || method_exists( $object, '__get' ) ? array( 'object_unknown' ) : esc_html( '' );
		}
		$noted = ! $real;
		$copy  = self::copy( 'name', $object->name );
		if ( ! $copy ) {
			return array( $real ? 'object_property' : 'object_field' );
		}
		return esc_html( is_array( $copy[0] ) ? 'Array' : $copy[0] );
	}

	/** One sample for `{{RANDOM:…}}`, as GreenShift takes it: `-` comes before `|`, and what is not a numeric range stays as it is. Can go past the end of a range. */
	private static function random( string $arg, bool &$noted ): string {
		$text = $arg;
		if ( str_contains( $arg, '-' ) ) {
			$range = array_map( 'trim', explode( '-', $arg ) );
			if ( 2 === count( $range ) && is_numeric( $range[0] ) && is_numeric( $range[1] ) ) {
				// Not wp_rand(), which has the same default range: if random_int() fails, it writes a transient. Here the exception goes to the caller.
				$text = (float) $range[0] + ( random_int( 0, 4294967295 ) / mt_getrandmax() ) * ( (float) $range[1] - (float) $range[0] );
				$noted = (float) $range[0] !== (float) $range[1];
			}
		} elseif ( str_contains( $arg, '|' ) ) {
			$choices = array_map( 'trim', explode( '|', $arg ) );
			$text = $choices[ array_rand( $choices ) ];
			$noted = count( array_unique( $choices ) ) > 1;
		}
		return esc_html( $text );
	}

	/** Checks what the branch itself does on this page: write to the database, or use data that WooCommerce sets up only for a real page view. Returns the reason and the setting. */
	private static function page_source( string $branch, array $args ): array {
		if ( 'wishlist' === $branch && is_singular() ) {
			return array( 'writes_wishlist', 'data_source' );
		}
		if ( isset( self::SHOP_TESTS[ $branch ] ) && class_exists( 'WooCommerce' ) ) {
			if ( is_shop() || is_product_taxonomy() ) {
				return array( 'needs_woocommerce', 'data_source' );
			}
			// WooCommerce lets other code replace both. Such a function could give GreenShift another answer than this one.
			$own = defined( 'WC_ABSPATH' ) ? realpath( WC_ABSPATH . 'includes/wc-conditional-functions.php' ) : null;
			foreach ( array( 'is_shop', 'is_product_taxonomy' ) as $test ) {
				if ( ( new \ReflectionFunction( $test ) )->getFileName() !== $own ) {
					return array( 'replaced_shop_test', 'data_source' );
				}
			}
		}
		// `post_type` is loose, as in GreenShift. `type` is strict: GreenShift tests `featured` first, so `true` never reaches these.
		$reason = 'cpt' === $branch && 'product' == ( $args['post_type'] ?? '' ) ? match ( $args['type'] ?? '' ) {
			'sale' => 'writes_cache',
			'related' => is_singular( 'product' ) ? 'writes_cache' : null,
			'upsell' => is_singular( 'product' ) ? 'needs_woocommerce' : null,
			default => null,
		} : null;
		return array( $reason, $reason ? 'type' : 'additional_field' );
	}

	/** Stands in for `data_source`. Repeats page_source() directly before GreenShift's shop test, because filters that run after check() can change the page. If it is a shop page now, stores the refusal in $state->shop and throws, to stop GreenShift. Otherwise it also stands in for $wp_query and hides all hooks until the test ends, so that no filter can change the answer. */
	private static function shop_test( string $branch, array $args, \stdClass $state ): \Stringable {
		$start = static function ( object $stand_in ) use ( $branch, $args, $state ): void {
			if ( ! $state->open ) { // Other code may have kept the object.
				return;
			}
			list( $reason, $setting ) = self::page_source( $branch, $args );
			if ( $reason ) {
				$state->shop = self::refusal( $reason, $setting, false );
				throw new \RuntimeException( 'The page has become a shop page.' );
			}
			$state->query         = $GLOBALS['wp_query'];
			$state->hooks         = $GLOBALS['wp_filter'];
			$GLOBALS['wp_query']  = $stand_in;
			$GLOBALS['wp_filter'] = array();
		};
		$end = static function () use ( $state ): void {
			self::put_back( $state );
			$state->testing = false;
		};
		return new class( $branch, self::SHOP_TESTS[ $branch ], $start, $end ) {
			public function __construct( private string $source, private int $reads, private \Closure $start, private \Closure $end ) {}
			public function __toString(): string {
				if ( 0 === --$this->reads ) {
					( $this->start )( $this );
				}
				return $this->source;
			}
			public function is_post_type_archive(): bool {
				return false;
			}
			public function is_page(): bool {
				return false;
			}
			public function is_tax(): bool { // The last call of the test.
				( $this->end )();
				return false;
			}
		};
	}

	/**
	 * Checks the `{CUSTOM:key}` and `{QUERY_OBJ_ID}` conditions, which GreenShift reads after every branch. Skips only what it cannot read either; missing settings do not stop it.
	 *
	 * @return array{?string, string} The reason and the setting of the first problem.
	 */
	private static function conditions( array $args, array &$checked ): array {
		$setting = '';
		foreach ( is_array( $args['conditions_arr'] ?? null ) ? $args['conditions_arr'] : array() as $index => $condition ) {
			if ( ! is_array( $condition ) || 'custom_meta' !== ( $condition['query_by'] ?? null ) || ! is_string( $condition['custom_field_value'] ?? null ) ) {
				continue;
			}
			// Loose on purpose, as in GreenShift's switch: a saved `true` counts as `exist`.
			if ( in_array( $condition['custom_field_compare'] ?? null, array( 'exist', 'noexist', 'EXISTS', 'NOT EXISTS' ) ) ) {
				continue;
			}
			if ( '{QUERY_OBJ_ID}' === trim( $condition['custom_field_value'] ) ) {
				$setting = $setting ?: "{QUERY_OBJ_ID} (term_id) in conditions_arr[$index]";
			}
			if ( ! str_contains( $condition['custom_field_value'], '{CUSTOM:' ) ) {
				continue;
			}
			$reason = self::field( str_replace( '}', '', explode( ':', trim( $condition['custom_field_value'] ) )[1] ), false, $checked );
			if ( $reason ) {
				return array( $reason, "{CUSTOM} in conditions_arr[$index]" );
			}
		}
		return array( $setting ? self::query_object( $checked ) : null, $setting );
	}

	/** Whether GreenShift reads the queried object for this condition. The comparison is loose, as in conditions(). */
	private static function reads_queried_object( mixed $condition ): bool {
		return is_array( $condition ) && 'custom_meta' === ( $condition['query_by'] ?? null ) && is_string( $condition['custom_field_value'] ?? null ) && '{QUERY_OBJ_ID}' === trim( $condition['custom_field_value'] )
			&& ! in_array( $condition['custom_field_compare'] ?? null, array( 'exist', 'noexist', 'EXISTS', 'NOT EXISTS' ) );
	}

	/** The queried object and, through copy(), its real properties that GreenShift reads: `term_id` and, if that has no value, `ID`. Never looks into a user. */
	private static function queried(): array {
		$object = get_queried_object();
		$state  = array( 'object' => $object );
		foreach ( $object && ! $object instanceof \WP_User ? array( 'term_id', 'ID' ) : array() as $name ) {
			if ( empty( $state['term_id'][0] ) && property_exists( $object, $name ) ) {
				$state[ $name ] = self::copy( $name, $object->$name );
			}
		}
		return $state;
	}

	/** Checks what `{QUERY_OBJ_ID}` reads: `term_id` of the queried object. A real property hides the saved field. Call it after all other checks: it seals a missing field as empty, but {CUSTOM:term_id} must get a registered default. */
	private static function query_object( array &$checked ): ?string {
		$object = get_queried_object();
		if ( $object instanceof \WP_User ) {
			return 'user_data';
		}
		$start = $checked['queried'];
		if ( array_key_exists( 'term_id', $start ) ) {
			$reason = $start['term_id'] ? null : 'sensitive_property';
			$value  = $start['term_id'][0] ?? null;
		} elseif ( $object instanceof \WP_Post ) {
			$saved   = metadata_exists( 'post', $object->ID, 'term_id' );
			$changed = self::queried() !== $start; // The next read can undo a change.
			$reason  = $saved ? self::field( 'term_id', false, $checked, $object ) : null;
			$value   = $saved ? $checked['post']['term_id'][ $object->ID ] ?? null : null; // Never a default that another check stored: GreenShift uses the ID then.
		}
		$reason ??= ( $changed ?? false ) || self::queried() !== $start ? 'unsupported_placeholder' : null;
		$reason ??= empty( $value ) && array_key_exists( 'ID', $start ) && ! $start['ID'] ? 'sensitive_property' : null;
		if ( ! $reason ) {
			if ( isset( $saved ) ) {
				$checked['post']['term_id'][ $object->ID ] ??= '';
			}
			$checked['query_object'] = (object) array( 'ID' => ( $value ?? null ) ?: ( $start['ID'][0] ?? null ) );
		}
		return $reason;
	}

	/** Yields the conditions for GreenShift's loop. While it handles a `{QUERY_OBJ_ID}` one, get_queried_object() gives only $object and no hook runs, so that other code cannot change the value. $state has `open`, `unread` until the end, `query`: the real query while it is replaced, `queried`: queried() before the checks, and `changed`: the first setting for which that differs. */
	private static function guarded_conditions( array $conditions, ?object $object, \stdClass $state ): \Generator {
		foreach ( $conditions as $index => $condition ) {
			if ( ! $state->open ) {
				return;
			}
			if ( self::reads_queried_object( $condition ) ) {
				if ( self::queried() !== $state->queried ) {
					$state->changed ??= "{QUERY_OBJ_ID} (term_id) in conditions_arr[$index]";
				}
				// What PHP uses for a missing key, but without a warning, which could run an error handler.
				$condition          += array( 'custom_field_compare' => null, 'custom_field_key' => null );
				$state->query        = $GLOBALS['wp_query'];
				$GLOBALS['wp_query'] = new class( $object ) {
					public function __construct( private ?object $object ) {}
					public function get_queried_object(): ?object {
						return $this->object;
					}
				};
			}
			yield $index => $condition;
			self::put_back( $state );
		}
		$state->unread = false;
	}

	/** Puts back the real query, and the hooks, if guarded_conditions() or shop_test() has replaced them. */
	private static function put_back( \stdClass $state ): void {
		if ( $state->query ) {
			$GLOBALS['wp_query'] = $state->query;
			$state->query        = null;
		}
		if ( isset( $state->hooks ) ) {
			$GLOBALS['wp_filter'] = $state->hooks;
			$state->hooks         = null;
		}
	}

	/**
	 * Checks one field on $post, by default the current post, inside RequestSimulator::with_request(). With $term_first, on the queried term, then on the post only if the term's value is empty, as GreenShift does.
	 *
	 * @param array $checked Gets the checked values by type, key and object id. Share it between all checks of a block: a value already in it is not read again.
	 * @param \WP_Post|null $post Another post to check instead of the current one.
	 * @return string|null Why GreenShift must not read the field.
	 */
	private static function field( string $key, bool $term_first, array &$checked, ?\WP_Post $post = null ): ?string {
		$post  ??= $GLOBALS['post'] ?? null;
		$objects = array(
			'term' => $term_first ? absint( get_queried_object_id() ) : 0,
			'post' => is_object( $post ) ? absint( $post->ID ) : 0,
		);
		// Under both types, so that the key also counts as guarded where nothing was read.
		$checked['term'][ $key ] ??= array();
		$checked['post'][ $key ] ??= array();
		foreach ( array_filter( $objects ) as $type => $id ) {
			if ( ! $key ) {
				return 'all_metadata';
			}
			if ( Redactor::is_sensitive_key( $key, false ) ) {
				return 'sensitive_field';
			}
			if ( ! array_key_exists( $id, $checked[ $type ][ $key ] ) ) {
				// Null would make core look for a default again.
				$copy = self::copy( $key, get_metadata( $type, $id, $key, true ) ?? '' );
				if ( ! $copy ) {
					return 'sensitive_field';
				}
				$checked[ $type ][ $key ][ $id ] = $copy[0];
			}
			if ( ! empty( $checked[ $type ][ $key ][ $id ] ) ) {
				break;
			}
		}
		return null;
	}

	/** Returns array( a copy of $value ), or null if it looks secret or cannot be checked, such as an object or a resource. The copy has no references that other code can still change. */
	private static function copy( string $key, mixed $value ): ?array {
		$pair = array( $key => $value );
		$safe = Redactor::values( $pair );
		return $safe === $pair && false !== json_encode( $safe, JSON_INVALID_UTF8_SUBSTITUTE ) ? array( $safe[ $key ] ) : null;
	}

	/** Gives a checked key its checked value. metadata_exists() is then true for that key, even if the field is missing. */
	private static function metadata_seal( array $checked ): \Closure {
		return static function ( mixed $value, array $args ) use ( $checked ): mixed {
			list( , $id, $key ) = $args;
			if ( ! isset( $checked[ $key ] ) ) {
				return $value;
			}
			if ( ! array_key_exists( $id, $checked[ $key ] ) ) {
				throw new \RuntimeException( 'A checked field was read from an object that was not checked.' );
			}
			return array( $checked[ $key ][ $id ] );
		};
	}

	private static function refusal( string $reason, string $setting, bool $renamed ): array {
		return array(
			'code'    => 'writes_wishlist' === $reason ? 'indigetal_assistant_greenshift_wishlist_writes' : 'indigetal_assistant_greenshift_unsafe_source',
			'reason'  => match ( $reason ) {
				'unknown_placeholder', 'changed_page' => 'unsupported_placeholder',
				'author_data' => 'user_data',
				'all_metadata_name' => 'all_metadata',
				'sensitive_meta' => 'sensitive_field',
				'all_term_metadata' => 'all_metadata',
				'sensitive_term_meta' => 'sensitive_field',
				'object_author' => 'user_data',
				'object_unknown', 'object_property' => 'sensitive_property',
				'object_field' => 'sensitive_field',
				'replaced_shop_test' => 'needs_woocommerce',
				default => $reason,
			},
			'setting' => $setting,
			'message' => match ( $renamed ? 'renamed' : $reason ) {
				'renamed' => __( 'GreenShift escapes the name in additional_field before it reads the field, and plugins can filter the result. Here the resulting name differs from the saved one. With it, GreenShift would read all metadata of the current post (reason all_metadata), or a field that looks secret or cannot be checked (reason sensitive_field). The query was not built, so which posts the block lists on this page is unknown. This does not mean the saved name is wrong.', 'indigetal-site-assistant' ),
				/* translators: %s: a block setting. */
				'all_metadata' => sprintf( __( '%s is empty or 0, so GreenShift would read all metadata of the current post or term instead of one field. The query was not built, so which posts the block lists on this page is unknown. Check whether a field name is missing in the block.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'sensitive_field' => sprintf( __( 'The field named in %s looks secret by its name or content, or holds a value that cannot be checked, such as a PHP object. Its value was not used, and the query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'user_data' => sprintf( __( '%s makes GreenShift look for a field named term_id on the page\'s queried object, and use the object\'s ID if that field is missing or empty. On this page the object is an author, so GreenShift would read user metadata, which Site Assistant does not do. The query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'unsupported_placeholder' => sprintf( __( '%s makes GreenShift use a term_id on the page\'s queried object, or the object\'s ID if that is missing or empty. While Site Assistant checked the block, other code changed the queried object, its ID or a term_id property on it. GreenShift could then use different values within one block, so no single value can be given. The query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'changed_later' => sprintf( __( '%s makes GreenShift use a term_id on the page\'s queried object, or the object\'s ID if that is missing or empty. While GreenShift built the query, other code changed the queried object, its ID or a term_id property on it. GreenShift could then use different values within one block, so no single value can be given. The result was discarded, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'sensitive_property' => sprintf( __( '%s makes GreenShift use the term_id property of the page\'s queried object, or its ID if that is empty. Other code set that property in memory; it is not a saved field. It looks secret by its content, or holds a value that cannot be checked, such as a PHP object. Its value was not used, and the query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'unknown_placeholder' => sprintf( __( '%s contains a placeholder in double braces that Site Assistant cannot fill in: it does not support it, or the text around it or a value filled in forms a new one. This does not mean that the placeholder is unsafe or wrong. The query was not built, so which posts the block lists on this page is unknown.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'masked_setting' => sprintf( __( '%s contains the text [redacted]. Site Assistant puts it in place of a saved value that may be secret, or that is nested too deeply to check. The saved text may also contain it itself. GreenShift would build another query with this text than with the saved value, so the effective value cannot be given. The query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'changed_page' => sprintf( __( 'While Site Assistant cleaned and filled in the texts in %s, other code changed the current post or the ID of the page\'s queried object. GreenShift could then use different posts within one block, so no single value can be given. The query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'renders_content' => sprintf( __( '%s makes GreenShift run the current post\'s content through the site\'s content filters and blocks. That can run any plugin\'s code, so Site Assistant does not do it. GreenShift looks for placeholders after it has cleaned the text, so the saved block may not contain this one. The query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'author_data' => sprintf( __( '%s makes GreenShift read data of the current post\'s author, such as the name, the avatar or user metadata, which Site Assistant does not do. GreenShift looks for placeholders after it has cleaned the text, so the saved block may not contain this one. The query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'all_metadata_name' => sprintf( __( '%s has no usable field name. GreenShift keeps only letters from a to z, digits, _ and - of the name, and plugins can filter the result. What is left here is empty or 0, so GreenShift would read all metadata of the current post instead of one field. GreenShift looks for placeholders after it has cleaned the text, so the saved block may not contain this one. The query was not built, so which posts the block lists on this page is unknown. Check the field name in the block.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'sensitive_meta' => sprintf( __( '%s makes GreenShift read a field of the current post that looks secret by its name or content, or holds a value that cannot be checked, such as a PHP object. Its value was not used. GreenShift looks for placeholders after it has cleaned the text, so the saved block may not contain this one. The query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'all_term_metadata' => sprintf( __( '%s has no usable field name. GreenShift keeps only letters from a to z, digits, _ and - of the name, and plugins can filter the result. What is left here is empty or 0, so GreenShift would read all metadata of a term instead of one field. GreenShift looks for placeholders after it has cleaned the text, so the saved block may not contain this one. The query was not built, so which posts the block lists on this page is unknown. Check the field name in the block.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'sensitive_term_meta' => sprintf( __( '%s makes GreenShift read a term field that looks secret by its name or content, or holds a value that cannot be checked, such as a PHP object. GreenShift reads it from the terms of the current post or, without a taxonomy in the placeholder, from the term with the ID of the page\'s queried object. The value was not used. GreenShift looks for placeholders after it has cleaned the text, so the saved block may not contain this one. The query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'object_author' => sprintf( __( '%s makes GreenShift use the name of the page\'s queried object. On this page that object is an author, so GreenShift would look into user metadata, which Site Assistant does not do. GreenShift looks for placeholders after it has cleaned the text, so the saved block may not contain this one. The query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'object_unknown' => sprintf( __( '%s makes GreenShift use the name of the page\'s queried object. Other code put an object there whose name is not a public property. Site Assistant cannot tell where such a name comes from, so it did not read it. GreenShift looks for placeholders after it has cleaned the text, so the saved block may not contain this one. The query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'object_property' => sprintf( __( '%s makes GreenShift use the name of the page\'s queried object. Other code set that name in memory; it is not a saved field. It looks secret by its content, or is a value that cannot be checked, such as a PHP object. It was not used. GreenShift looks for placeholders after it has cleaned the text, so the saved block may not contain this one. The query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'object_field' => sprintf( __( '%s makes GreenShift read the custom field called name of the post that is the page\'s queried object, which can be another post than the current one. The field\'s value, or what a plugin\'s filter made of it, looks secret by its content or cannot be checked, such as a PHP object. It was not used. GreenShift looks for placeholders after it has cleaned the text, so the saved block may not contain this one. The query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'writes_wishlist' => sprintf( __( '%s is wishlist. On a single post or page, GreenShift then lists the ids in the wishlistids URL parameter or, without it, the visitor\'s stored wishlist. It can also remove posts that are not published from the stored list and save it, and Site Assistant must not write to the site. The query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'writes_cache' => sprintf( __( '%s makes GreenShift ask WooCommerce for the products on sale, or for those related to the current product. WooCommerce can store that list in the database as a transient, and Site Assistant must not write to the site. If WooCommerce is not active, GreenShift fails here instead. The query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'needs_woocommerce' => sprintf( __( '%s makes GreenShift use what WooCommerce sets up while it shows a product or shop page, such as the current product or the chosen filters. That is not available here, because Site Assistant does not show the page. The query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
				/* translators: %s: a block setting. */
				'replaced_shop_test' => sprintf( __( '%s makes GreenShift ask WooCommerce whether this is a shop or product archive page. The functions for that, is_shop() and is_product_taxonomy(), do not both come from WooCommerce\'s own file here: a theme or plugin can replace them. Site Assistant can then not make sure that GreenShift gets the answer it has checked, and on a shop page GreenShift would use data that WooCommerce sets up only while it shows the page. The query was not built, so which posts the block lists on this page is unknown. This does not mean the block is faulty.', 'indigetal-site-assistant' ), $setting ),
			},
		);
	}
}
