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

// ── Bootstrap WordPress ───────────────────────────────────────────────────────

// Suppress any output that might corrupt the JSON-RPC stream
ini_set( 'display_errors', '0' );
error_reporting( 0 );

// Determine ABSPATH: this file lives in wp-content/plugins/lucmcp-connector/
$wp_root = dirname( dirname( dirname( __FILE__ ) ) );
if ( ! file_exists( $wp_root . '/wp-load.php' ) ) {
    // Try one level up (in case plugin is in a subdirectory)
    $wp_root = dirname( $wp_root );
}
if ( ! file_exists( $wp_root . '/wp-load.php' ) ) {
    fwrite( STDERR, "Cannot locate wp-load.php\n" );
    exit( 1 );
}

// Minimal $_SERVER vars WordPress needs to boot without an HTTP request
$_SERVER['HTTP_HOST']   = parse_url( file_get_contents( $wp_root . '/wp-config.php' ) && preg_match( "/table_prefix\s*=\s*'([^']+)'/", file_get_contents( $wp_root . '/wp-config.php' ) ) ? '' : '', PHP_URL_HOST ) ?: 'localhost';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';

// Prevent WordPress from doing redirects or loading unnecessary things
define( 'DOING_CRON', true );
define( 'WP_USE_THEMES', false );

// Capture and discard any output WP might produce during boot
ob_start();
require_once $wp_root . '/wp-load.php';
ob_end_clean();

// Fix HTTP_HOST from actual WP option if needed
if ( empty( $_SERVER['HTTP_HOST'] ) || $_SERVER['HTTP_HOST'] === 'localhost' ) {
    $_SERVER['HTTP_HOST'] = parse_url( get_option( 'siteurl', '' ), PHP_URL_HOST ) ?: 'localhost';
}

// ── Load plugin classes ───────────────────────────────────────────────────────

$plugin_dir = __DIR__;
define( 'LUCMCP_VERSION', '1.0.0' );
define( 'LUCMCP_DIR', $plugin_dir . '/' );

require_once $plugin_dir . '/includes/class-lucmcp-auth.php';
require_once $plugin_dir . '/includes/class-lucmcp-admin.php';
require_once $plugin_dir . '/includes/class-lucmcp-css.php';
require_once $plugin_dir . '/includes/class-lucmcp-git.php';
require_once $plugin_dir . '/includes/class-lucmcp-tools.php';

// ── MCP stdio loop ────────────────────────────────────────────────────────────

while ( ! feof( STDIN ) ) {
    $line = fgets( STDIN );
    if ( $line === false ) break;
    $line = trim( $line );
    if ( $line === '' ) continue;

    $msg = json_decode( $line, true );
    if ( ! is_array( $msg ) ) continue;

    $method = $msg['method'] ?? '';
    $id     = $msg['id']     ?? null;

    $response = dispatch( $method, $msg, $id );

    // Notifications have no id and expect no response
    if ( $response === null ) continue;

    echo json_encode( $response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
    flush();
}

// ── Dispatcher ────────────────────────────────────────────────────────────────

function dispatch( string $method, array $msg, $id ): ?array {
    touch_seen();

    switch ( $method ) {
        case 'initialize':
            return mcp_ok( [
                'protocolVersion' => '2024-11-05',
                'capabilities'    => [ 'tools' => new stdClass() ],
                'serverInfo'      => [ 'name' => 'lucwp', 'version' => LUCMCP_VERSION ],
            ], $id );

        case 'notifications/initialized':
            return null; // notification — no response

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
                LucMCP_Auth::log( 'TOOL_ERROR', [ 'tool' => $name, 'msg' => $e->getMessage() ] );
                return mcp_ok( [
                    'content' => [ [ 'type' => 'text', 'text' => 'Error: ' . $e->getMessage() ] ],
                    'isError' => true,
                ], $id );
            }

        default:
            if ( $id === null ) return null; // unknown notification
            return [
                'jsonrpc' => '2.0',
                'id'      => $id,
                'error'   => [ 'code' => -32601, 'message' => "Unknown method: $method" ],
            ];
    }
}

function mcp_ok( array $result, $id ): array {
    return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => $result ];
}

function touch_seen(): void {
    update_option( 'lucmcp_last_seen', time(), false );
}
