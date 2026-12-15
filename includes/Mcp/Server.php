<?php
/**
 * Site Assistant's MCP server, created through the WordPress MCP Adapter.
 *
 * @package Indigetal\SiteAssistant
 */

namespace Indigetal\SiteAssistant\Mcp;

use Indigetal\SiteAssistant\Abilities\Registry;
use Indigetal\SiteAssistant\Capabilities;
use WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler;
use WP\MCP\Transport\HttpTransport;

defined( 'ABSPATH' ) || exit;

/**
 * Exposes exactly Site Assistant's abilities as MCP tools at
 * `/wp-json/indigetal-site-assistant/mcp`.
 */
final class Server {

	public const ID    = 'indigetal-site-assistant';
	public const ROUTE = 'mcp';

	/**
	 * Creates the server. Runs on `mcp_adapter_init`; does nothing if the adapter's classes are absent.
	 *
	 * @param object $adapter The `WP\MCP\Core\McpAdapter` instance.
	 */
	public static function register( $adapter ): void {
		if ( ! is_object( $adapter ) || ! method_exists( $adapter, 'create_server' )
			|| ! class_exists( HttpTransport::class ) || ! class_exists( ErrorLogMcpErrorHandler::class ) ) {
			return;
		}

		$result = $adapter->create_server(
			self::ID,
			self::ID,
			self::ROUTE,
			__( 'Indigetal Site Assistant', 'indigetal-site-assistant' ),
			__( 'Read-only tools that describe how this WordPress site is configured.', 'indigetal-site-assistant' ),
			INDIGETAL_ASSISTANT_VERSION,
			array( HttpTransport::class ),
			ErrorLogMcpErrorHandler::class,
			null,
			Registry::names(),
			array(),
			array(),
			array( self::class, 'can_access' )
		);

		// create_server() reports some failures only through its return value.
		if ( is_wp_error( $result ) && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'Indigetal Site Assistant: MCP server not created: ' . $result->get_error_code() . ': ' . $result->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Transport permission: only users who may run the review abilities reach the server.
	 */
	public static function can_access(): bool {
		return current_user_can( Capabilities::REVIEW );
	}
}
