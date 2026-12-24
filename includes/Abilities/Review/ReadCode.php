<?php
/**
 * Ability: indigetal/read-code.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Abilities\Review;

use Indigetal\SiteAssistant\Abilities\Ability;
use Indigetal\SiteAssistant\Support\PathGuard;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/** Returns numbered lines of one installed code file. PathGuard decides which files may be read. */
final class ReadCode extends Ability {

	/**
	 * Lines returned by default, starting at line 1.
	 */
	public const DEFAULT_LINES = 200;

	/**
	 * Most lines returned by one call.
	 */
	public const MAX_LINES = 400;

	/**
	 * Longer lines are cut to this many characters and marked `cut`.
	 */
	public const MAX_LINE_CHARS = 2000;

	/**
	 * Lines stop being added before their text would pass this many bytes.
	 */
	public const MAX_OUTPUT_BYTES = 102400;

	public function name(): string {
		return 'indigetal/read-code';
	}

	public function label(): string {
		return __( 'Read code', 'indigetal-site-assistant' );
	}

	public function description(): string {
		return __( 'Returns numbered lines start_line to end_line of one code file installed on this site, at the version running here. start_line defaults to 1 and end_line to start_line + 199; at most 400 lines and 100 KB of line text come back per call, and truncated is true when either cap stopped before end_line or the end of the file. A line longer than 2,000 characters is cut to 2,000 and carries cut: true. end_line before start_line, or start_line past the end of the file, returns indigetal_assistant_invalid_range. path is relative to the WordPress root, such as the file that indigetal/inspect-hook or indigetal/list-registry reports for a callback. Only .php, .js, .json, .css, .html, .txt and .md files up to 2 MB under wp-content/plugins, wp-content/themes, wp-includes and wp-admin can be read (not must-use plugins); wp-config.php and the uploads folder never are. A refused path returns indigetal_assistant_path_denied with a reason (missing, outside, uploads, directory, wp_config, type, size or unreadable). Returns path, total_lines, start_line, end_line (the last line returned), truncated, lines (each with its line number and text; invalid UTF-8 bytes are replaced with U+FFFD) and package: the plugin or theme the file belongs to (type, slug, name and version from its header), or null.', 'indigetal-site-assistant' );
	}

	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'path' => array(
					'type'        => 'string',
					'minLength'   => 1,
					'description' => __( 'File path relative to the WordPress root, such as wp-content/plugins/greenshiftquery/query.php.', 'indigetal-site-assistant' ),
				),
				'start_line' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'maximum'     => PathGuard::MAX_BYTES,
					'default'     => 1,
					'description' => __( 'First line to return (default 1).', 'indigetal-site-assistant' ),
				),
				'end_line'   => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'maximum'     => PathGuard::MAX_BYTES,
					'description' => __( 'Last line to return (default start_line + 199; at most 400 lines per call).', 'indigetal-site-assistant' ),
				),
			),
			'required'             => array( 'path' ),
			'additionalProperties' => false,
		);
	}

	public function execute( mixed $input = null ): array|WP_Error {
		$file = PathGuard::resolve( (string) ( $input['path'] ?? '' ) );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$start_line = (int) ( $input['start_line'] ?? 1 );
		$end_line   = (int) ( $input['end_line'] ?? $start_line + self::DEFAULT_LINES - 1 );
		if ( $end_line < $start_line ) {
			return $this->error( 'invalid_range', __( 'end_line is before start_line.', 'indigetal-site-assistant' ), compact( 'start_line', 'end_line' ) );
		}
		$lines = file( $file['absolute'], FILE_IGNORE_NEW_LINES );
		if ( false === $lines ) {
			return $this->error( 'read_failed', __( 'The file could not be read.', 'indigetal-site-assistant' ), array( 'path' => $file['path'] ) );
		}
		$total_lines = count( $lines );
		if ( $start_line > 1 && $start_line > $total_lines ) {
			/* translators: %d: number of lines in the file. */
			return $this->error( 'invalid_range', sprintf( __( 'start_line is past the end of the file, which has %d lines.', 'indigetal-site-assistant' ), $total_lines ), compact( 'start_line', 'total_lines' ) );
		}
		$last  = min( $end_line, $start_line + self::MAX_LINES - 1 );
		$items = array();
		$bytes = 0;
		foreach ( array_slice( $lines, $start_line - 1, $last - $start_line + 1, true ) as $index => $text ) {
			$text = wp_scrub_utf8( $text );
			$item = array(
				'line' => $index + 1,
				'text' => mb_substr( $text, 0, self::MAX_LINE_CHARS ),
			);
			if ( mb_strlen( $text ) > self::MAX_LINE_CHARS ) {
				$item['cut'] = true;
			}
			$bytes += strlen( $item['text'] );
			if ( $bytes > self::MAX_OUTPUT_BYTES ) {
				break;
			}
			$items[] = $item;
		}
		return array(
			'path'        => $file['path'],
			'total_lines' => $total_lines,
			'start_line'  => $start_line,
			'end_line'    => $start_line + count( $items ) - 1,
			'truncated'   => $start_line + count( $items ) - 1 < min( $end_line, $total_lines ),
			'lines'       => $items,
			'package'     => self::package( $file['path'] ),
		);
	}

	/**
	 * The plugin or theme a path belongs to, read from its header (no plugin code runs), or null.
	 * A theme folder whose style.css is missing or invalid gives null.
	 */
	private static function package( string $path ): ?array {
		if ( ! preg_match( '#^wp-content/(plugins|themes)/([^/]+)#', $path, $m ) ) {
			return null;
		}
		$header = null;
		if ( 'themes' === $m[1] ) {
			$theme  = wp_get_theme( $m[2] );
			$header = $theme->exists() && ! $theme->errors() ? array( $theme->get( 'Name' ), $theme->get( 'Version' ) ) : null;
		} else {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			foreach ( get_plugins() as $file => $data ) {
				if ( $file === $m[2] || str_starts_with( $file, $m[2] . '/' ) ) {
					$header = array( $data['Name'], $data['Version'] );
					break;
				}
			}
		}
		return null === $header ? null : array(
			'type'    => 'themes' === $m[1] ? 'theme' : 'plugin',
			'slug'    => $m[2],
			'name'    => $header[0],
			'version' => $header[1],
		);
	}
}
