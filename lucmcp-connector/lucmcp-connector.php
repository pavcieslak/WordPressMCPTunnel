<?php
/**
 * Plugin Name:       WP MCP Tunnel
 * Plugin URI:        https://github.com/pavcieslak/WordPressMCPTunnel
 * Description:       Fast, safe MCP access for Claude Code: read, search and edit theme/plugin files, roll back changes, run Git. Light HTTP endpoint, REST and SSH transports.
 * Version:           1.5.1
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            Lucmedia
 * Author URI:        https://lucmedia.pl
 * License:           GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! defined( 'LUCMCP_VERSION' ) ) define( 'LUCMCP_VERSION', '1.5.1' );
if ( ! defined( 'LUCMCP_DIR' ) )     define( 'LUCMCP_DIR', plugin_dir_path( __FILE__ ) );

// Classes load on first use only: public page views load nothing.
spl_autoload_register( function ( $class ) {
    if ( strpos( $class, 'LucMCP_' ) !== 0 ) return;
    $file = LUCMCP_DIR . 'includes/class-lucmcp-' . str_replace( '_', '-', strtolower( substr( $class, 7 ) ) ) . '.php';
    if ( is_file( $file ) ) require_once $file;
} );

add_action( 'rest_api_init', [ 'LucMCP_REST', 'register_routes' ] );

if ( is_admin() ) {
    add_action( 'admin_menu', [ 'LucMCP_Admin', 'register' ] );
    add_action( 'admin_init', [ 'LucMCP_Admin', 'settings' ] );
}

// Admin bar indicator: only for logged-in users who see the admin bar.
add_action( 'admin_bar_menu', function ( $bar ) {
    LucMCP_Admin::admin_bar_node( $bar );
}, 999 );
$lucmcp_status_assets = function () {
    if ( is_admin_bar_showing() ) LucMCP_Admin::enqueue_status_assets();
};
add_action( 'admin_enqueue_scripts', $lucmcp_status_assets );
add_action( 'wp_enqueue_scripts', $lucmcp_status_assets );

register_activation_hook( __FILE__, function () {
    if ( ! get_option( 'lucmcp_token' ) ) {
        update_option( 'lucmcp_token', wp_generate_password( 48, false ) );
    }
    lucmcp_install_fast_lane();
} );

register_deactivation_hook( __FILE__, function () {
    @unlink( WPMU_PLUGIN_DIR . '/wpmcp-fast-lane.php' );
} );

/**
 * Install the must-use loader for fast-lane.php (MCP over the REST URL
 * without loading other plugins or the theme). Also runs after a manual
 * upgrade, because upgrades do not fire the activation hook.
 */
function lucmcp_install_fast_lane(): void {
    $loader = WPMU_PLUGIN_DIR . '/wpmcp-fast-lane.php';
    $code   = "<?php\n/**\n * Plugin Name: WP MCP Tunnel fast lane\n * Description: Auto-installed by WP MCP Tunnel. Answers MCP calls before other plugins load. Removed when WP MCP Tunnel is deactivated.\n */\n"
        . '$wpmcp_fast_lane = WP_PLUGIN_DIR . ' . var_export( '/' . basename( LUCMCP_DIR ) . '/fast-lane.php', true ) . ";\n"
        . "if ( is_file( \$wpmcp_fast_lane ) ) include \$wpmcp_fast_lane;\n";

    if ( is_file( $loader ) && file_get_contents( $loader ) === $code ) return;
    if ( ! is_dir( WPMU_PLUGIN_DIR ) && ! wp_mkdir_p( WPMU_PLUGIN_DIR ) ) return;
    @file_put_contents( $loader, $code, LOCK_EX );
}

add_action( 'admin_init', function () {
    if ( get_option( 'lucmcp_fast_lane_ver' ) !== LUCMCP_VERSION ) {
        lucmcp_install_fast_lane();
        update_option( 'lucmcp_fast_lane_ver', LUCMCP_VERSION, false );
    }
} );
