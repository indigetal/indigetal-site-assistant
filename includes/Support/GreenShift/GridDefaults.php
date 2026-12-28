<?php
/**
 * Copies of GreenShift Query's render defaults.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Support\GreenShift;

defined( 'ABSPATH' ) || exit;

/**
 * GreenShift Query keeps these defaults in local variables, so they cannot be read
 * at runtime. The copies are only known to be right for SOURCE_VERSION.
 */
final class GridDefaults {

	/**
	 * GreenShift Query version the copies were taken from.
	 */
	public const SOURCE_VERSION = '5.9.9.2';

	/**
	 * Query grid defaults, word for word from GridQuery::gspb_grid_constructor().
	 *
	 * GreenShift Query lists filter_enable_pagination twice. The repeat is kept on
	 * purpose, so that the entries can be compared with the source line by line.
	 */
	public const QUERYGRID = array(
		'data_source' => 'cat',
		'cat' => '',
		'cat_name' => '',
		'tag' => '',
		'cat_exclude' => '',
		'tag_exclude' => '',
		'ids' => '',
		'orderby' => '',
		'order' => 'DESC',
		'meta_key' => '',
		'show' => 10,
		'user_id' => '',
		'type' => '',
		'offset' => '',
		'show_date' => '',
		'post_type' => '',
		'tax_name' => '',
		'tax_slug' => '',
		'tax_slug_exclude' => '',
		'enable_pagination' => '',
		'filter_enable_pagination' => '',
		'price_range' => '',
		'filterpanel' => '',
		'filterheading' => '',
		'taxdrop' => '',
		'taxdroplabel' => '',
		'alldroplabel' => '',
		'taxdropids' => '',
		'listargs' => '',
		'is_enable_custom_code' => '',
		'htmlCode' => '',
		'additional_field' => '',
		'additional_type' => '',
		'enableSearchFilters' => '',
		'searchQueryId' => '',
		'filter_enable_pagination' => '',
		'enableFacetWP' => '',
		'gridBuilderId' => '',
	);

	/** Advanced listing defaults, word for word from ListingQuery::gspb_list_constructor(). */
	public const ADVANCED_LISTING = array(
		'data_source' => 'cat',
		'cat' => '',
		'cat_name' => '',
		'tag' => '',
		'cat_exclude' => '',
		'tag_exclude' => '',
		'ids' => '',
		'orderby' => '',
		'order' => 'DESC',
		'meta_key' => '',
		'show' => 10,
		'user_id' => '',
		'type' => '',
		'offset' => '',
		'show_date' => '',
		'post_type' => '',
		'tax_name' => '',
		'tax_slug' => '',
		'tax_slug_exclude' => '',
		'enable_pagination' => '',
		'filter_enable_pagination' => '',
		'price_range' => '',
		'filterpanel' => '',
		'filterheading' => '',
		'taxdrop' => '',
		'taxdroplabel' => '',
		'alldroplabel' => '',
		'taxdropids' => '',
		'listargs' => '',
	);

	/**
	 * Compares the installed GreenShift Query version with the copied one.
	 *
	 * @param string|null $installed Installed version. Null reads GreenShift Query's constant.
	 * @return array Empty on an exact match. Otherwise defaults_unverified (true),
	 *               defaults_copied_from and defaults_installed ('' when not known).
	 */
	public static function version_check( ?string $installed = null ): array {
		$installed ??= defined( 'GREENSHIFTQUERY_PLUGIN_VER' ) ? (string) GREENSHIFTQUERY_PLUGIN_VER : '';
		if ( self::SOURCE_VERSION === $installed ) {
			return array();
		}
		return array(
			'defaults_unverified'  => true,
			'defaults_copied_from' => self::SOURCE_VERSION,
			'defaults_installed'   => $installed,
		);
	}
}
