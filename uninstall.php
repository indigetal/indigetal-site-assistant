<?php
/**
 * Removes Site Assistant's role, capabilities and option on uninstall.
 *
 * Users' role assignments are left as they are.
 *
 * @package Indigetal\SiteAssistant
 */

use Indigetal\SiteAssistant\Capabilities;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The main plugin file is not loaded here, but the class may already be loaded
// (for example `wp plugin uninstall --deactivate` on an active plugin).
if ( ! class_exists( Capabilities::class, false ) ) {
	require __DIR__ . '/includes/Capabilities.php';
}

remove_role( Capabilities::ROLE );

foreach ( wp_roles()->role_objects as $indigetal_assistant_role ) {
	$indigetal_assistant_role->remove_cap( Capabilities::REVIEW );
	$indigetal_assistant_role->remove_cap( Capabilities::PROPOSE );
}

delete_option( Capabilities::OPTION );
