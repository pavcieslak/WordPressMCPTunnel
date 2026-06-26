<?php
/**
 * MCP stdio transport for LucMCP Connector.
 *
 * Invoked over SSH by Claude Code:
 *   php /path/to/wp-content/plugins/lucmcp-connector/mcp-stdio.php
 *
 * Reads newline-delimited JSON-RPC from stdin, writes responses to stdout.
 * No HTTP, no token required — SSH key is the authentication.
 */

// ── Silence everything that could corrupt the JSON-RPC stream ─────────────────

ini_set( 'display_errors', '0' );
ini_set( 'log_errors', '1' );
error_reporting( E_ALL );

// Buffer ALL output from WP boot so nothing leaks to stdout
ob_start();

// ── Bootstrap WordPress ───────────────────────────────────────────────────────

// This file is at: ABSPATH/wp-content/plugins/lucmcp-connector/mcp-stdio.php
// So ABSPATH is 4 levels up: mcp-stdio.php → lucmcp-connector → plugins → wp-content → ABSPATH
$wp_root = dirname( dirname( dirname( dirname( __FILE__ ) ) ) );

if ( ! file_exists( $wp_root . '/wp-load.php' ) ) {
    ob_end_clean();
    fwrite( STDERR, json_encode( [ 'error' => 'Cannot locate wp-load.php at: ' . $wp_root ] ) . "\n" );
    exit( 1 );
}

$_SERVER['HTTP_HOST']      = 'localhost';
$_SERVER['REQUEST_URI']    = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SERVER_NAME']    = 'localhost';

if ( ! defined( 'DOING_CRON' ) )    define( 'DOING_CRON', true );
if ( ! defined( 'WP_USE_THEMES' ) ) define( 'WP_USE_THEMES', false );

require_once $wp_root . '/wp-load.php';

// WordPress has now loaded all active plugins (including lucmcp-connector.php),
// so LUCMCP_VERSION, LUCMCP_DIR, and all our classes are already defined.
// Discard anything WP printed during boot.
ob_end_clean();

// Fix HTTP_HOST from actual site URL now that WP is loaded
$_SERVER['HTTP_HOST'] = parse_url( get_option( 'siteurl', 'http://localhost' ), PHP_URL_HOST ) ?: 'localhost';

// Verify our classes are available
if ( ! class_exists( 'LucMCP_Tools' ) ) {
    send_response( null, [ 'code' => -32603, 'message' => 'LucMCP_Tools class not found — is the plugin active?' ] );
    exit( 1 );
}

// ── MCP stdio loop ────────────────────────────────────────────────────────────

while ( ! feof( STDIN ) ) {
    $line = fgets( STDIN );
    if ( $line === false ) break;
    $line = trim( $line );
    if ( $line === '' ) continue;

    $msg = json_decode( $line, true );
    if ( ! is_array( $msg ) ) continue;

    $method = $msg['method'] ?? '';
    $id     = array_key_exists( 'id', $msg ) ? $msg['id'] : null;

    $response = mcp_dispatch( $method, $msg, $id );

    if ( $response === null ) continue; // notifications get no response

    echo json_encode( $response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
    flush();
}

// ── Dispatcher ────────────────────────────────────────────────────────────────

function mcp_dispatch( string $method, array $msg, $id ): ?array {
    mcp_touch_seen();

    switch ( $method ) {

        case 'initialize':
            return mcp_ok( [
                'protocolVersion' => '2024-11-05',
                'capabilities'    => [ 'tools' => new stdClass() ],
                'serverInfo'      => [ 'name' => 'lucwp-ssh', 'version' => defined( 'LUCMCP_VERSION' ) ? LUCMCP_VERSION : '1.0.0' ],
            ], $id );

        case 'notifications/initialized':
            return null;

        case 'tools/list':
            return mcp_ok( [ 'tools' => LucMCP_Tools::definitions() ], $id );

        case 'tools/call':
            $name = $msg['params']['name']      ?? '';
            $args = $msg['params']['arguments'] ?? [];

            LucMCP_Auth::log( 'TOOL_CALL', [ 'tool' => $name, 'via' => 'ssh' ] );

            try {
                $result = LucMCP_Tools::dispatch( $name, $args );
                return mcp_ok( [
                    'content' => [ [
                        'type' => 'text',
                        'text' => is_string( $result )
                            ? $result
                            : json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
                    ] ],
                    'isError' => false,
                ], $id );
            } catch ( \Exception $e ) {
                LucMCP_Auth::log( 'TOOL_ERROR', [ 'tool' => $name, 'msg' => $e->getMessage(), 'via' => 'ssh' ] );
                return mcp_ok( [
                    'content' => [ [ 'type' => 'text', 'text' => 'Error: ' . $e->getMessage() ] ],
                    'isError' => true,
                ], $id );
            }

        default:
            if ( $id === null ) return null; // unknown notification, no response
            return send_response( $id, [ 'code' => -32601, 'message' => "Unknown method: $method" ] );
    }
}

function mcp_ok( array $result, $id ): array {
    return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => $result ];
}

function send_response( $id, array $error ): array {
    return [ 'jsonrpc' => '2.0', 'id' => $id, 'error' => $error ];
}

function mcp_touch_seen(): void {
    if ( function_exists( 'update_option' ) ) {
        update_option( 'lucmcp_last_seen', time(), false );
    }
}
