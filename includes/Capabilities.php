<?php
/**
 * Capabilities and the reviewer role, synced by version.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant;

defined( 'ABSPATH' ) || exit;

/**
 * Defines Site Assistant's capabilities and keeps roles in step with them.
 *
 * To change what a role gets, edit map() and bump VERSION. The next request
 * runs sync() once.
 */
final class Capabilities {

	public const REVIEW     = 'indigetal_assistant_review';
	public const PROPOSE    = 'indigetal_assistant_propose';
	public const ROLE       = 'indigetal_assistant';
	public const ROLE_LABEL = 'Indigetal Site Assistant';
	public const VERSION    = 1;
	public const OPTION     = 'indigetal_assistant_caps_version';

	/**
	 * Capabilities each role gets at VERSION.
	 *
	 * @return array<string, string[]> Role name => capability names.
	 */
	public static function map(): array {
		return array(
			self::ROLE      => array( 'read', self::REVIEW ),
			'administrator' => array( self::REVIEW ),
		);
	}

	/**
	 * Creates the reviewer role, adds missing capabilities, and stores the version.
	 */
	public static function sync(): void {
		foreach ( self::map() as $role_name => $caps ) {
			$role = get_role( $role_name );
			if ( null === $role ) {
				if ( self::ROLE === $role_name ) {
					add_role( self::ROLE, self::ROLE_LABEL, array_fill_keys( $caps, true ) );
				}
				continue;
			}
			foreach ( $caps as $cap ) {
				if ( ! $role->has_cap( $cap ) ) {
					$role->add_cap( $cap );
				}
			}
		}
		update_option( self::OPTION, self::VERSION, true );
	}

	/**
	 * Runs sync() when the stored version differs from VERSION.
	 */
	public static function maybe_sync(): void {
		if ( (int) get_option( self::OPTION, 0 ) !== self::VERSION ) {
			self::sync();
		}
	}
}
