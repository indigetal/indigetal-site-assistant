<?php
/**
 * Base class for Site Assistant abilities.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Abilities;

use Indigetal\SiteAssistant\Capabilities;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Supplies the registration arguments every Site Assistant ability shares:
 * capability gate, read-only annotations, no REST exposure, loose output schema.
 */
abstract class Ability {

	/**
	 * Appended to every description so the AI cites what it read.
	 */
	private const GUIDANCE = 'The output is the site\'s saved configuration, not rendered pages. When answering, cite what you read: post ids, block ids, hooks, or file and line.';

	/**
	 * Default and maximum `limit` for list abilities.
	 */
	public const LIMIT_DEFAULT = 100;
	public const LIMIT_MAX     = 500;

	/**
	 * Ability name, `indigetal/<slug>`.
	 */
	abstract public function name(): string;

	/**
	 * Human-readable label.
	 */
	abstract public function label(): string;

	/**
	 * What the ability returns and when to use it.
	 */
	abstract public function description(): string;

	/**
	 * Runs the ability.
	 *
	 * @param mixed $input Input validated against input_schema().
	 * @return array|WP_Error
	 */
	abstract public function execute( mixed $input = null ): array|WP_Error;

	/**
	 * Input schema. The default takes no input but accepts `{}`.
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'default'              => array(),
		);
	}

	/**
	 * Capability needed to run the ability.
	 */
	public function capability(): string {
		return Capabilities::REVIEW;
	}

	/**
	 * Ability category slug.
	 */
	public function category(): string {
		return Registry::CATEGORY_REVIEW;
	}

	/**
	 * Permission callback.
	 */
	public function permission(): bool {
		return current_user_can( $this->capability() );
	}

	/**
	 * Arguments for wp_register_ability().
	 */
	public function args(): array {
		return array(
			'label'               => $this->label(),
			'description'         => $this->description() . ' ' . self::GUIDANCE,
			'category'            => $this->category(),
			'input_schema'        => $this->input_schema(),
			'output_schema'       => array(
				'type'                 => 'object',
				'additionalProperties' => true,
			),
			'execute_callback'    => array( $this, 'execute' ),
			'permission_callback' => array( $this, 'permission' ),
			'meta'                => array(
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
					'open_world'  => false,
				),
				'show_in_rest' => false,
			),
		);
	}

	/**
	 * Schema for the `limit` input shared by list abilities. Values above LIMIT_MAX are rejected.
	 */
	protected function limit_schema(): array {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => self::LIMIT_MAX,
			'default'     => self::LIMIT_DEFAULT,
			'description' => __( 'Maximum number of items to return (1-500, default 100). The result reports the total and whether it was truncated.', 'indigetal-site-assistant' ),
		);
	}

	/**
	 * Cuts a list to $limit. Keys are dropped, so the items always encode as a JSON list.
	 *
	 * @param array $items Items after any search filter; `total` counts them.
	 * @param int   $limit Maximum number of items to keep.
	 * @return array{total: int, truncated: bool, items: list<mixed>}
	 */
	protected function list_result( array $items, int $limit ): array {
		return array(
			'total'     => count( $items ),
			'truncated' => count( $items ) > $limit,
			'items'     => array_slice( array_values( $items ), 0, $limit ),
		);
	}

	/**
	 * Builds an error whose code carries the `indigetal_assistant_` prefix.
	 *
	 * @param string $code    Code without the prefix.
	 * @param string $message Message for the AI.
	 * @param mixed  $data    Optional error data.
	 */
	protected function error( string $code, string $message, mixed $data = null ): WP_Error {
		return new WP_Error( 'indigetal_assistant_' . $code, $message, $data );
	}
}
