<?php
/**
 * Ability: indigetal/grep-code.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Abilities\Review;

use Indigetal\SiteAssistant\Abilities\Ability;
use FilesystemIterator;
use Indigetal\SiteAssistant\Support\PathGuard;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use UnexpectedValueException;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/** Searches installed code for a literal string. PathGuard decides which files may be read; no shell is used. */
final class GrepCode extends Ability {

	/**
	 * Most files searched in one call.
	 */
	public const MAX_FILES = 20000;

	/**
	 * Characters kept before the first match on a line, of the match itself, and after it.
	 */
	public const EXCERPT_CHARS = 200;

	public function name(): string {
		return 'indigetal/grep-code';
	}

	public function label(): string {
		return __( 'Search code', 'indigetal-site-assistant' );
	}

	public function description(): string {
		return __( 'Searches code installed on this site for a literal, case-sensitive string, or with regex true for a regular expression: a bare PCRE pattern without delimiters or flags (/foo/i would search for the slashes as text); write (?i) at the start for a case-insensitive search. A regular expression matches bytes, so (?i), \w and . cover ASCII only. An invalid regular expression returns indigetal_assistant_invalid_regex with the reason; one that fails while searching, for example by exceeding the PCRE backtrack limit, returns indigetal_assistant_regex_failed with the file and line, never an empty result. path is a file or a folder, relative to the WordPress root, with the same rules as indigetal/read-code: only .php, .js, .json, .css, .html, .txt and .md files up to 2 MB under wp-content/plugins, wp-content/themes, wp-includes and wp-admin (not must-use plugins); wp-config.php and the uploads folder never. A folder is searched recursively, file by file in sorted path order; symlinked folders are not entered. The search stops after 20,000 files and then reports file_limit_reached true: search a narrower folder. A refused path returns indigetal_assistant_path_denied with a reason (missing, outside, uploads, directory, wp_config, type, size or unreadable); inside a folder, a refused or unreadable file is not searched and is counted in files_skipped, and files_searched counts the files searched. Each match is file, line and text, one per matching line, with line numbers as indigetal/read-code counts them. text is an excerpt around the first match on the line: up to 200 characters before it, the match (cut at 200 characters) and up to 200 after it, with cut: true when anything was left out. context (0 to 3, default 0) adds before and after: the lines around the match, each with its line number and text, cut at 2,000 characters with cut: true. Read more of the code with indigetal/read-code. Has a limit (default 100, max 500) and reports truncated when more matches exist; there is no total. The returned text (excerpts and context lines) stops at 100 KB, and then truncated is true even with fewer than limit matches.', 'indigetal-site-assistant' );
	}

	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'pattern' => array(
					'type'        => 'string',
					'minLength'   => 1,
					'description' => __( 'Text to find, matched literally and case-sensitively unless regex is true, such as gspb_module_args_query_id.', 'indigetal-site-assistant' ),
				),
				'regex'   => array(
					'type'        => 'boolean',
					'default'     => false,
					'description' => __( 'Treat pattern as a regular expression: a bare PCRE pattern without delimiters or flags, matched against bytes; (?i) at the start makes it case-insensitive for ASCII letters. Default false.', 'indigetal-site-assistant' ),
				),
				'path'    => array(
					'type'        => 'string',
					'minLength'   => 1,
					'description' => __( 'File or folder to search, relative to the WordPress root, such as wp-content/plugins/greenshiftquery or wp-content/plugins/greenshiftquery/query.php.', 'indigetal-site-assistant' ),
				),
				'context' => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'maximum'     => 3,
					'default'     => 0,
					'description' => __( 'Lines to return before and after each match, 0 to 3. Default 0.', 'indigetal-site-assistant' ),
				),
				// grep-code has no total, so it replaces the shared limit description; the bounds stay.
				'limit'   => array( 'description' => __( 'Maximum number of matches to return (1-500, default 100). The result reports whether it was truncated; there is no total.', 'indigetal-site-assistant' ) ) + $this->limit_schema(),
			),
			'required'             => array( 'pattern', 'path' ),
			'additionalProperties' => false,
		);
	}

	public function execute( mixed $input = null ): array|WP_Error {
		$context = PathGuard::context();
		$target  = PathGuard::resolve( (string) ( $input['path'] ?? '' ), true, $context );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$pattern  = (string) ( $input['pattern'] ?? '' );
		$limit    = (int) ( $input['limit'] ?? self::LIMIT_DEFAULT );
		$around   = (int) ( $input['context'] ?? 0 );
		$bytes    = 0;
		$full     = false;
		$regex    = true === ( $input['regex'] ?? false ) ? "\x01" . $pattern . "\x01" : null;
		if ( null !== $regex ) {
			$warning = '';
			set_error_handler(
				static function ( int $errno, string $message ) use ( &$warning ): bool {
					$warning = $message;
					return true;
				}
			);
			$valid = preg_match( $regex, '' );
			$last  = preg_last_error_msg();
			restore_error_handler();
			if ( false === $valid ) {
				$reason = '' !== $warning ? str_replace( 'preg_match(): ', '', $warning ) : $last;
				/* translators: %s: why the pattern does not compile. */
				return $this->error( 'invalid_regex', sprintf( __( 'The pattern is not a valid regular expression: %s', 'indigetal-site-assistant' ), $reason ), array( 'error' => $reason ) );
			}
		}
		$files    = is_dir( $target['absolute'] ) ? $this->walk( $target['absolute'], $context['root'] ) : array( $target['path'] );
		$searched = 0;
		$skipped  = 0;
		$matches  = array();
		foreach ( array_slice( $files, 0, self::MAX_FILES ) as $relative ) {
			if ( $full || count( $matches ) > $limit ) {
				break;
			}
			$file  = PathGuard::resolve( $relative, false, $context );
			$lines = is_wp_error( $file ) ? false : file( $file['absolute'], FILE_IGNORE_NEW_LINES );
			if ( false === $lines ) {
				++$skipped;
				continue;
			}
			++$searched;
			foreach ( $lines as $index => $text ) {
				$found = $this->find( $text, $pattern, $regex );
				if ( null === $found ) {
					continue;
				}
				if ( is_string( $found ) ) {
					$data = array(
						'file'  => $file['path'],
						'line'  => $index + 1,
						'error' => $found,
					);
					/* translators: 1: file path, 2: line number, 3: PCRE error message. */
					return $this->error( 'regex_failed', sprintf( __( 'The regular expression failed on %1$s line %2$d (%3$s); simplify it.', 'indigetal-site-assistant' ), $data['file'], $data['line'], $found ), $data );
				}
				$match  = array(
					'file' => $file['path'],
					'line' => $index + 1,
				) + $this->excerpt( $text, $found[0], $found[1] );
				$bytes += strlen( $match['text'] );
				if ( $around > 0 ) {
					$match['before'] = $this->context_lines( $lines, max( 0, $index - $around ), $index, $bytes );
					$match['after']  = $this->context_lines( $lines, $index + 1, min( count( $lines ), $index + 1 + $around ), $bytes );
				}
				if ( $bytes > ReadCode::MAX_OUTPUT_BYTES ) {
					$full = true;
					break;
				}
				$matches[] = $match;
				if ( count( $matches ) > $limit ) {
					break;
				}
			}
		}
		return array(
			'path'               => $target['path'],
			'files_searched'     => $searched,
			'files_skipped'      => $skipped,
			'file_limit_reached' => count( $files ) > self::MAX_FILES,
			'truncated'          => $full || count( $matches ) > $limit,
			'matches'            => array_slice( $matches, 0, $limit ),
		);
	}

	/**
	 * First match on a line as [byte offset, byte length], or null when there is none. When the
	 * regular expression fails at run time, the PCRE error message, read at once (N32: any later
	 * preg_* call resets it).
	 *
	 * @return array{0: int, 1: int}|string|null
	 */
	private function find( string $text, string $pattern, ?string $regex ): array|string|null {
		if ( null === $regex ) {
			$offset = strpos( $text, $pattern );
			return false === $offset ? null : array( $offset, strlen( $pattern ) );
		}
		$hit = preg_match( $regex, $text, $found, PREG_OFFSET_CAPTURE );
		if ( false === $hit ) {
			return preg_last_error_msg();
		}
		return 1 === $hit ? array( $found[0][1], strlen( $found[0][0] ) ) : null;
	}

	/**
	 * Excerpt of a line around a match at a byte offset: up to EXCERPT_CHARS characters before it,
	 * of it and after it, each part scrubbed to valid UTF-8 first; `cut` when anything was left out.
	 *
	 * @return array{text: string, cut?: true}
	 */
	private function excerpt( string $text, int $offset, int $length ): array {
		$before = wp_scrub_utf8( substr( $text, 0, $offset ) );
		$match  = wp_scrub_utf8( substr( $text, $offset, $length ) );
		$after  = wp_scrub_utf8( substr( $text, $offset + $length ) );
		$item   = array( 'text' => mb_substr( $before, -self::EXCERPT_CHARS ) . mb_substr( $match, 0, self::EXCERPT_CHARS ) . mb_substr( $after, 0, self::EXCERPT_CHARS ) );
		if ( max( mb_strlen( $before ), mb_strlen( $match ), mb_strlen( $after ) ) > self::EXCERPT_CHARS ) {
			$item['cut'] = true;
		}
		return $item;
	}

	/**
	 * Lines $from to $to - 1 (zero-based) as {line, text}, cut like read-code lines; adds their
	 * text bytes to $bytes.
	 *
	 * @return array<int, array{line: int, text: string, cut?: true}>
	 */
	private function context_lines( array $lines, int $from, int $to, int &$bytes ): array {
		$items = array();
		for ( $i = $from; $i < $to; $i++ ) {
			$text = wp_scrub_utf8( $lines[ $i ] );
			$item = array(
				'line' => $i + 1,
				'text' => mb_substr( $text, 0, ReadCode::MAX_LINE_CHARS ),
			);
			if ( mb_strlen( $text ) > ReadCode::MAX_LINE_CHARS ) {
				$item['cut'] = true;
			}
			$bytes  += strlen( $item['text'] );
			$items[] = $item;
		}
		return $items;
	}

	/**
	 * Paths of the files under a folder, relative to the root, sorted by byte value. Symlinked
	 * folders are not entered (they come back as entries for the guard to refuse), subfolders that
	 * cannot be opened are passed over, and collecting stops after MAX_FILES + 1 entries.
	 *
	 * @return string[]
	 */
	private function walk( string $dir, string $root ): array {
		$paths = array();
		try {
			$items = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::LEAVES_ONLY,
				RecursiveIteratorIterator::CATCH_GET_CHILD
			);
			foreach ( $items as $item ) {
				$paths[] = substr( wp_normalize_path( $item->getPathname() ), strlen( $root ) + 1 );
				if ( count( $paths ) > self::MAX_FILES ) {
					break;
				}
			}
		} catch ( UnexpectedValueException $e ) {
			return array();
		}
		sort( $paths, SORT_STRING );
		return $paths;
	}
}
