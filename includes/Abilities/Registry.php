<?php
/**
 * Ability category and the list of Site Assistant abilities.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Registers Site Assistant's ability category and abilities, and lists their names.
 */
final class Registry {

	public const CATEGORY_REVIEW = 'indigetal-assistant-review';

	/**
	 * Ability classes, in registration order.
	 *
	 * @return array<class-string<Ability>>
	 */
	private static function classes(): array {
		return array(
			Review\GetEnvironment::class,
			Review\ListRegistry::class,
			Review\GetObject::class,
			Review\BlocksyContentBlocks::class,
			Review\MetaboxContentModel::class,
			Review\InspectBlocks::class,
			Review\SearchUsage::class,
			Review\InspectHook::class,
			Review\ReadCode::class,
			Review\GrepCode::class,
			Review\DescribeUrl::class,
			Review\GreenShiftQuery::class,
			Review\GreenShiftBindings::class,
		);
	}

	/**
	 * Registers the review category. Runs on `wp_abilities_api_categories_init`.
	 */
	public static function register_categories(): void {
		if ( wp_has_ability_category( self::CATEGORY_REVIEW ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY_REVIEW,
			array(
				'label'       => __( 'Indigetal Site Assistant: review', 'indigetal-site-assistant' ),
				'description' => __( 'Read-only abilities that describe how this site is configured.', 'indigetal-site-assistant' ),
			)
		);
	}

	/**
	 * Registers every ability in classes(). Runs on `wp_abilities_api_init`.
	 */
	public static function register_abilities(): void {
		foreach ( self::classes() as $class ) {
			$ability = new $class();
			wp_register_ability( $ability->name(), $ability->args() );
		}
	}

	/**
	 * Names of every Site Assistant ability, for the MCP server's tool list.
	 *
	 * @return string[]
	 */
	public static function names(): array {
		return array_map( static fn( string $class ): string => ( new $class() )->name(), self::classes() );
	}
}
