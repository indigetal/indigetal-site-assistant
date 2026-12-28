<?php
/** @package Indigetal\SiteAssistant */

namespace Indigetal\SiteAssistant\Support\GreenShift;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/** Prepares the attributes of a saved query grid or advanced listing the way GreenShift Query does before it builds the query. */
final class GridPreparation {

	public const LISTING = 'greenshift-blocks/advanced-listing';

	/**
	 * @param array $node A node from BlockParser. The caller checks the block name: any other than LISTING counts as the query grid.
	 * @return array|WP_Error build_args, plus GridDefaults::version_check()'s keys on a version mismatch.
	 */
	public static function build_args( array $node ): array|WP_Error {
		list( $name, $class, $defaults ) = self::LISTING === ( $node['blockName'] ?? '' )
			? array( self::LISTING, 'greenshiftquery\Blocks\ListingQuery', GridDefaults::ADVANCED_LISTING )
			: array( 'greenshift-blocks/querygrid', 'greenshiftquery\Blocks\GridQuery', GridDefaults::QUERYGRID );
		$type    = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
		$missing = match ( true ) {
			! class_exists( $class ) => $class,
			! method_exists( $class, 'normalize_arrays' ) => $class . '::normalize_arrays',
			! $type => $name,
			default => null,
		};
		if ( null !== $missing ) {
			return self::changed( $missing );
		}
		// Trial call without saved values, so that a failure here is GreenShift's and not the block's.
		try {
			$grid   = ( new \ReflectionClass( $class ) )->newInstanceWithoutConstructor();
			$method = new \ReflectionMethod( $grid, 'normalize_arrays' );
			$trial  = array();
			$method->invokeArgs( $grid, array( &$trial ) );
		} catch ( \Throwable ) {
			$trial = array();
		}
		if ( array() === $trial ) {
			return self::changed( $class . '::normalize_arrays' );
		}
		// GreenShift declares this class only if no other code has. SourceGuard's checks fit only GreenShift's own.
		$own = defined( 'GREENSHIFTQUERY_DIR_PATH' ) ? realpath( GREENSHIFTQUERY_DIR_PATH . 'query.php' ) : false;
		if ( ! method_exists( 'GSPB_Postfilters', 'extract_filters' ) || ( new \ReflectionMethod( 'GSPB_Postfilters', 'extract_filters' ) )->getFileName() !== $own ) {
			return self::changed( 'GSPB_Postfilters::extract_filters' );
		}
		$attrs = $type->prepare_attributes_for_render( $node['attrs'] ?? array() );
		try {
			$method->invokeArgs( $grid, array( &$attrs ) );
		} catch ( \Throwable ) {
			return new WP_Error( 'indigetal_assistant_greenshift_prepare_failed', __( "GreenShift's normalize_arrays could not process this block's saved values.", 'indigetal-site-assistant' ) );
		}
		return array( 'build_args' => wp_parse_args( $attrs, $defaults ) ) + GridDefaults::version_check();
	}

	private static function changed( string $name ): WP_Error {
		/* translators: %s: a GreenShift Query class, method or block name. */
		return new WP_Error( 'indigetal_assistant_greenshift_internal_changed', sprintf( __( 'GreenShift Query is inactive or has changed: %s is missing or does not work as expected.', 'indigetal-site-assistant' ), $name ) );
	}
}
