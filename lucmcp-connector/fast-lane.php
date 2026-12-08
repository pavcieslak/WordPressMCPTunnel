<?php
/**
 * Fast lane for the REST URL /wp-json/wpmcp/v1/mcp.
 *
 * Loaded by a tiny must-use plugin (wp-content/mu-plugins/wpmcp-fast-lane.php)
 * that the main plugin installs. MU plugins run before regular plugins and the
 * theme, so MCP calls for light tools are answered here without loading
 * WooCommerce, page builders or the theme. Tools that need the full WordPress
 * fall through to the normal REST route.
 *
 * Works behind CDNs that block direct requests to plugin PHP files.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

( function () {
    if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) return;

    $uri   = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
    $route = (string) ( $_GET['rest_route'] ?? '' );

    // /wpmcp/v1/mcp (token header) or /wpmcp/v1/mcp/k/<read-only key> (key in URL).
    $ro_key = null;
    if ( preg_match( '#/wp-json/wpmcp/v1/mcp/k/([A-Za-z0-9]{32,64})/?(\?|$)#', $uri, $m ) || preg_match( '#^/wpmcp/v1/mcp/k/([A-Za-z0-9]{32,64})/?$#', $route, $m ) ) {
        $ro_key = $m[1];
    } elseif ( ! preg_match( '#/wp-json/wpmcp/v1/mcp/?(\?|$)#', $uri ) && rtrim( $route, '/' ) !== '/wpmcp/v1/mcp' ) {
        return;
    }

    $dir         = __DIR__;
    $plugin_file = basename( $dir ) . '/lucmcp-connector.php';
    if ( ! in_array( $plugin_file, (array) get_option( 'active_plugins', [] ), true ) ) return;

    $msg = json_decode( (string) file_get_contents( 'php://input', false, null, 0, 16 * 1048576 ), true );
    if ( ! is_array( $msg ) ) return; // let REST answer with its own error

    require_once $dir . '/includes/class-lucmcp-full-wp-tools.php';
    if ( ( $msg['method'] ?? '' ) === 'tools/call' ) {
        $args = is_array( $msg['params']['arguments'] ?? null ) ? $msg['params']['arguments'] : [];
        if ( LucMCP_Full_WP_Tools::needed( (string) ( $msg['params']['name'] ?? '' ), $args ) ) return;
    }

    if ( ! defined( 'LUCMCP_VERSION' ) ) {
        $head = file_get_contents( $dir . '/lucmcp-connector.php', false, null, 0, 2048 );
        define( 'LUCMCP_VERSION', preg_match( '/Version:\s*([0-9.]+)/', (string) $head, $m ) ? $m[1] : '0' );
    }
    foreach ( [ 'auth', 'shell', 'tools', 'edit', 'css', 'git', 'server', 'site', 'db' ] as $c ) {
        require_once $dir . "/includes/class-lucmcp-$c.php";
    }

    $send = function ( int $status, ?array $body ) {
        while ( ob_get_level() ) ob_end_clean();
        http_response_code( $status );
        header( 'Cache-Control: no-store' );
        header( 'X-WPMCP-Lane: fast' );
        if ( $body !== null ) {
            header( 'Content-Type: application/json; charset=utf-8' );
            echo json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
        }
        exit;
    };

    if ( ( $msg['method'] ?? '' ) !== 'initialize' ) {
        $err = $ro_key !== null
            ? LucMCP_Auth::check_readonly_key( $ro_key )
            : LucMCP_Auth::check( (string) ( $_SERVER['HTTP_X_WPMCPTUNNEL_TOKEN'] ?? '' ) );
        if ( $err !== null ) {
            $send( $err[0], LucMCP_Server::error( $msg['id'] ?? null, -32001, $err[1] ) );
        }
    }

    [ $status, $body ] = LucMCP_Server::handle( $msg, $ro_key !== null ? 'readonly-key' : 'rest-fast', $ro_key !== null );
    $send( $status, $body );
} )();
