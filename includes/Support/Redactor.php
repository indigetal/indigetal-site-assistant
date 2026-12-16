<?php
/**
 * Secret masking for saved values and block attributes.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Masks values whose key names look secret. Keys are always kept; only values become MASK.
 *
 * Values mode (meta, term meta, options) uses the full key rule. Block-attribute mode uses only
 * the substring list, so settings such as `meta_key` or `custom_field_key` stay visible.
 */
final class Redactor {

	public const MASK = '[redacted]';

	/**
	 * Nesting depth past which a value is masked instead of walked, so a value that refers to itself cannot loop forever.
	 */
	private const MAX_DEPTH = 64;

	/**
	 * Substrings copied from GreenShift Query 5.9.9.2 `gspb_dynamic_is_sensitive_key`
	 * (`includes/dynamic-security.php:42-47`).
	 */
	public const SUBSTRINGS = array(
		'password', 'passwd', 'passphrase', 'secret', 'token', 'apikey', 'api_key', 'api-key',
		'privatekey', 'private_key', 'private-key', 'licensekey', 'license_key', 'licence_key',
		'credential', 'activation_key', 'auth_key', 'authkey', 'session_token', 'bearer', 'oauth',
		'jwt', 'encryption', 'mail_key', 'capabilities', 'user_level', 'user_pass',
		'smtp', 'webhook',
	);

	/**
	 * Whole tokens copied from the same function (`:49`), matched after a non-alphanumeric split.
	 */
	private const WORDS = array( 'pass', 'pwd', 'pw', 'key', 'keys', 'salt', 'nonce', 'hash', 'otp', 'totp', 'mfa', '2fa', 'cookie', 'cvv', 'iban' );

	/**
	 * Values mode: meta, term meta and option values.
	 */
	public static function values( mixed $value ): mixed {
		return self::walk( $value, false );
	}

	/**
	 * Block-attribute mode: one block's saved attributes.
	 */
	public static function block_attributes( array $attrs ): array {
		return self::walk( $attrs, true );
	}

	/**
	 * True when any segment of the key (`name[sub][key]` splits into three) looks secret.
	 */
	public static function is_sensitive_key( string $key, bool $block_mode ): bool {
		foreach ( preg_split( '/[\[\]\'"]+/', strtolower( $key ), -1, PREG_SPLIT_NO_EMPTY ) as $segment ) {
			if ( self::is_sensitive_segment( $segment, $block_mode ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The key rule for one lowercase segment. Block mode stops after the substring list.
	 */
	private static function is_sensitive_segment( string $segment, bool $block_mode ): bool {
		foreach ( self::SUBSTRINGS as $needle ) {
			if ( str_contains( $segment, $needle ) ) {
				return true;
			}
		}
		if ( $block_mode ) {
			return false;
		}
		$tokens = preg_split( '/[^a-z0-9]+/', $segment, -1, PREG_SPLIT_NO_EMPTY );
		return array() !== array_intersect( $tokens, self::WORDS )
			|| str_ends_with( $segment, 'api' )
			|| str_contains( $segment, 'license' )
			|| str_contains( $segment, 'licence' );
	}

	/**
	 * Walks arrays and objects at any depth. Objects come back as arrays of their public properties.
	 */
	private static function walk( mixed $value, bool $block_mode, int $depth = 0 ): mixed {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( $depth > self::MAX_DEPTH ) {
			return self::MASK;
		}
		// A new array, so a PHP reference in the input is never written through.
		$walked = array();
		foreach ( $value as $key => $item ) {
			$walked[ $key ] = self::is_sensitive_key( (string) $key, $block_mode )
				? self::mask( $item )
				: self::connector( (string) $key, self::walk( $item, $block_mode, $depth + 1 ) );
		}
		return $walked;
	}

	/**
	 * MASK, except that empty values stay as they are: they hide nothing and show "not set".
	 */
	private static function mask( mixed $value ): mixed {
		return ( '' === $value || null === $value || array() === $value ) ? $value : self::MASK;
	}

	/**
	 * GreenShift API-connector rules (`api_filters`, `extra_filters`), by key name in both modes.
	 * Runs on the walked value, so it sees plain arrays and never writes through a reference.
	 */
	private static function connector( string $key, mixed $value ): mixed {
		$key = strtolower( $key );
		if ( 'apibody' === $key ) {
			return self::mask( $value );
		}
		if ( 'apiurl' === $key && is_string( $value ) ) {
			return self::redact_url( $value );
		}
		if ( str_ends_with( $key, 'headers' ) ) {
			// An HTTP header collection: header names stay, every value is masked.
			if ( ! is_array( $value ) ) {
				return self::mask( $value );
			}
			foreach ( $value as $index => $member ) {
				if ( ! is_array( $member ) ) {
					$value[ $index ] = self::mask( $member );
					continue;
				}
				foreach ( $member as $field => $item ) {
					$value[ $index ][ $field ] = 'name' === $field ? $item : self::mask( $item );
				}
			}
			return $value;
		}
		if ( str_contains( $key, 'header' ) && is_array( $value ) ) {
			// Only `{name, value}` items, so header layout settings such as `{value, unit}` stay.
			foreach ( $value as $index => $member ) {
				if ( is_array( $member ) && array_key_exists( 'name', $member ) && array_key_exists( 'value', $member ) ) {
					$value[ $index ]['value'] = self::mask( $member['value'] );
				}
			}
		}
		return $value;
	}

	/**
	 * Masks the password in `scheme://user:pass@host` (split at the last `@` before the path) and
	 * the value of each query parameter whose decoded name is sensitive. Order and encoding are kept.
	 */
	private static function redact_url( string $url ): string {
		if ( preg_match( '#^([a-z][a-z0-9+.\-]*://)([^/?\#]*)(.*)$#is', $url, $m ) && false !== strrpos( $m[2], '@' ) ) {
			$at   = strrpos( $m[2], '@' );
			$user = explode( ':', substr( $m[2], 0, $at ), 2 );
			if ( isset( $user[1] ) && '' !== $user[1] ) {
				$url = $m[1] . $user[0] . ':' . self::MASK . substr( $m[2], $at ) . $m[3];
			}
		}
		$hash  = explode( '#', $url, 2 );
		$parts = explode( '?', $hash[0], 2 );
		if ( isset( $parts[1] ) ) {
			$pairs = explode( '&', $parts[1] );
			foreach ( $pairs as $i => $pair ) {
				$pair = explode( '=', $pair, 2 );
				if ( isset( $pair[1] ) && '' !== $pair[1] && self::is_sensitive_key( rawurldecode( $pair[0] ), false ) ) {
					$pairs[ $i ] = $pair[0] . '=' . self::MASK;
				}
			}
			$hash[0] = $parts[0] . '?' . implode( '&', $pairs );
		}
		return implode( '#', $hash );
	}
}
