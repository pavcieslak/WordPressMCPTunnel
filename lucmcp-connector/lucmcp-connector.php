<?php
/**
 * Plugin Name: WP MCP Tunnel
 * Plugin URI:  https://github.com/pavcieslak/WordPressMCPTunnel
 * Description: Connects Claude Code to your WordPress site via a secure SSH stdio MCP tunnel. Read, search, and write theme/plugin files and commit via Git.
 * Version:     1.3.0
 * Author:      Lucmedia
 * Author URI:  https://lucmedia.pl
 * License:     GPL-2.0+
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'LUCMCP_VERSION', '1.3.0' );
define( 'LUCMCP_DIR',     plugin_dir_path( __FILE__ ) );

require_once LUCMCP_DIR . 'includes/class-lucmcp-auth.php';
require_once LUCMCP_DIR . 'includes/class-lucmcp-tools.php';
require_once LUCMCP_DIR . 'includes/class-lucmcp-rest.php';
require_once LUCMCP_DIR . 'includes/class-lucmcp-admin.php';
require_once LUCMCP_DIR . 'includes/class-lucmcp-git.php';
require_once LUCMCP_DIR . 'includes/class-lucmcp-css.php';

add_action( 'rest_api_init',  [ 'LucMCP_REST', 'register_routes' ] );
add_action( 'admin_menu',     [ 'LucMCP_Admin', 'register' ] );
add_action( 'admin_init',     [ 'LucMCP_Admin', 'settings' ] );

// Admin bar + status assets fire on both admin and front-end (when bar is visible)
add_action( 'admin_bar_menu',       [ 'LucMCP_Admin', 'admin_bar_node' ], 999 );
add_action( 'admin_enqueue_scripts', [ 'LucMCP_Admin', 'enqueue_status_assets' ] );
add_action( 'wp_enqueue_scripts',    [ 'LucMCP_Admin', 'enqueue_status_assets' ] );

register_activation_hook( __FILE__, function () {
    if ( ! get_option( 'lucmcp_token' ) ) {
        update_option( 'lucmcp_token', wp_generate_password( 48, false ) );
    }
} );
