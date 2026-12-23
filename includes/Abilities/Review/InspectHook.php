<?php
/**
 * Ability: indigetal/inspect-hook.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Abilities\Review;

use Indigetal\SiteAssistant\Abilities\Ability;
use Indigetal\SiteAssistant\Support\CallbackResolver;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/** Lists the callbacks on one hook, with the source of each. Reads $wp_filter; calls nothing. */
final class InspectHook extends Ability {

	public function name(): string {
		return 'indigetal/inspect-hook';
	}

	public function label(): string {
		return __( 'Inspect hook', 'indigetal-site-assistant' );
	}

	public function description(): string {
		return __( 'Lists the callbacks attached to one action or filter hook, in the order WordPress runs them (priority ascending, then the order they were added). Each item has priority, the unique id WordPress stores it under, accepted_args, and the callback as kind (function, closure, static_method, instance_method, invokable or unknown), name, file, start line and owner (plugin:<slug>, theme:<slug>, mu-plugin, core or other). A closure is named Closure: cite its file and line. Optional priority lists only the callbacks at that priority. Only callbacks attached in this request are visible; callbacks added only on front-end, admin or later hooks may be missing, and an empty result carries a note saying so. Has a limit (default 100, max 500) and reports total and truncated.', 'indigetal-site-assistant' );
	}

	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'hook'     => array(
					'type'        => 'string',
					'minLength'   => 1,
					'description' => __( 'Hook name, such as pre_get_posts or template_redirect.', 'indigetal-site-assistant' ),
				),
				'priority' => array(
					'type'        => 'integer',
					'description' => __( 'Only list callbacks at this priority.', 'indigetal-site-assistant' ),
				),
				'limit'    => $this->limit_schema(),
			),
			'required'             => array( 'hook' ),
			'additionalProperties' => false,
		);
	}

	public function execute( mixed $input = null ): array|WP_Error {
		$name  = (string) ( $input['hook'] ?? '' );
		$hook  = $GLOBALS['wp_filter'][ $name ] ?? null;
		$items = array();
		foreach ( $hook instanceof \WP_Hook ? $hook->callbacks : array() as $priority => $callbacks ) {
			if ( isset( $input['priority'] ) && (int) $input['priority'] !== $priority ) {
				continue;
			}
			foreach ( $callbacks as $id => $callback ) {
				$items[] = array(
					'priority'      => $priority,
					'id'            => (string) $id,
					'accepted_args' => (int) $callback['accepted_args'],
				) + CallbackResolver::resolve( $callback['function'] );
			}
		}
		$result = array( 'hook' => $name ) + $this->list_result( $items, (int) ( $input['limit'] ?? self::LIMIT_DEFAULT ) );
		if ( ! $items ) {
			$result['note'] = __( 'No callbacks are attached to this hook (at this priority, if one was given) in this request. Callbacks that are added only on front-end or admin requests, or on hooks that run later, are not visible when an ability runs through the REST API or WP-CLI, so an empty list does not prove the hook is unused.', 'indigetal-site-assistant' );
		}
		return $result;
	}
}
