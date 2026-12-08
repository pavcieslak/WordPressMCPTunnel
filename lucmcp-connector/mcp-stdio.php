<?php
/**
 * MCP stdio transport for WP MCP Tunnel.
 *
 * Invoked over SSH by Claude Code:
 *   php /path/to/wp-content/plugins/lucmcp-connector/mcp-stdio.php
 *
 * WordPress is loaded lazily — only when a tool is actually called.
 * This makes the initialize + tools/list handshake near-instant.
 */

ini_set( 'display_errors', '0' );
ini_set( 'log_errors', '1' );
error_reporting( 0 );

define( 'LUCMCP_PLUGIN_DIR', __DIR__ . '/' );
define( 'LUCMCP_WP_ROOT', dirname( dirname( dirname( dirname( __FILE__ ) ) ) ) );
define( 'LUCMCP_VERSION', '1.3.0' );

// Define ABSPATH so class files (which check for it) can be included
if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', LUCMCP_WP_ROOT . '/' );
}

// Load tool definitions immediately — definitions() is pure PHP, no WP needed
require_once LUCMCP_PLUGIN_DIR . 'includes/class-lucmcp-tools.php';

$wp_loaded = false;

// ── stdio loop ────────────────────────────────────────────────────────────────

while ( ! feof( STDIN ) ) {
    $line = fgets( STDIN );
    if ( $line === false ) break;
    $line = trim( $line );
    if ( $line === '' ) continue;

    $msg = json_decode( $line, true );
    if ( ! is_array( $msg ) ) continue;

    $method = $msg['method'] ?? '';
    $id     = array_key_exists( 'id', $msg ) ? $msg['id'] : null;

    switch ( $method ) {

        case 'initialize':
            // Respond immediately — no WP needed
            mcp_write( $id, [
                'protocolVersion' => '2024-11-05',
                'capabilities'    => [ 'tools' => new stdClass() ],
                'serverInfo'      => [ 'name' => 'wpmcp-ssh', 'version' => LUCMCP_VERSION ],
            ] );
            break;

        case 'notifications/initialized':
            // Notification — no response
            break;

        case 'tools/list':
            // Respond immediately — definitions() needs no WP
            mcp_write( $id, [ 'tools' => LucMCP_Tools::definitions() ] );
            break;

        case 'tools/call':
            $name = $msg['params']['name']      ?? '';
            $args = $msg['params']['arguments'] ?? [];
            if ( ! is_array( $args ) ) $args = [];

            try {
                // Load WordPress now (only on first tool call)
                ensure_wp( $wp_loaded );

                if ( function_exists( 'update_option' ) ) {
                    update_option( 'lucmcp_last_seen', time(), false );
                }

                if ( class_exists( 'LucMCP_Auth' ) ) {
                    LucMCP_Auth::log( 'TOOL_CALL', [ 'tool' => $name, 'via' => 'ssh' ] );
                }

                $result = LucMCP_Tools::dispatch( $name, $args );
                mcp_write( $id, [
                    'content' => [ [
                        'type' => 'text',
                        'text' => is_string( $result )
                            ? $result
                            : json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
                    ] ],
                    'isError' => false,
                ] );
            } catch ( \Throwable $e ) {
                // \Throwable also catches PHP Errors (TypeError, undefined function…),
                // so one bad call can no longer kill the whole SSH session.
                if ( class_exists( 'LucMCP_Auth' ) && function_exists( 'update_option' ) ) {
                    LucMCP_Auth::log( 'TOOL_ERROR', [ 'tool' => $name, 'msg' => $e->getMessage(), 'via' => 'ssh' ] );
                }
                mcp_write( $id, [
                    'content' => [ [ 'type' => 'text', 'text' => 'Error: ' . $e->getMessage() ] ],
                    'isError' => true,
                ] );
            }
            break;

        default:
            if ( $id !== null ) {
                mcp_error( $id, -32601, "Unknown method: $method" );
            }
            break;
    }
}

// ── Helpers ───────────────────────────────────────────────────────────────────

function mcp_write( $id, array $result ): void {
    echo json_encode(
        [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => $result ],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    ) . "\n";
    flush();
}

function mcp_error( $id, int $code, string $message ): void {
    echo json_encode(
        [ 'jsonrpc' => '2.0', 'id' => $id, 'error' => [ 'code' => $code, 'message' => $message ] ],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    ) . "\n";
    flush();
}

function ensure_wp( bool &$loaded ): void {
    if ( $loaded ) return;

    $wp_root = LUCMCP_WP_ROOT;

    if ( ! file_exists( $wp_root . '/wp-load.php' ) ) {
        throw new \Exception( 'Cannot locate wp-load.php at: ' . $wp_root );
    }

    $_SERVER['HTTP_HOST']      = 'localhost';
    $_SERVER['REQUEST_URI']    = '/';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SERVER_NAME']    = 'localhost';

    if ( ! defined( 'DOING_CRON' ) )    define( 'DOING_CRON', true );
    if ( ! defined( 'WP_USE_THEMES' ) ) define( 'WP_USE_THEMES', false );

    ob_start();
    require_once $wp_root . '/wp-load.php';
    ob_end_clean();

    if ( function_exists( 'get_option' ) ) {
        $_SERVER['HTTP_HOST'] = parse_url( get_option( 'siteurl', 'http://localhost' ), PHP_URL_HOST ) ?: 'localhost';
    }

    // Load remaining plugin classes (tools already loaded; auth/git/css/admin need WP)
    $dir = LUCMCP_PLUGIN_DIR . 'includes/';
    foreach ( [ 'class-lucmcp-auth.php', 'class-lucmcp-admin.php', 'class-lucmcp-git.php', 'class-lucmcp-css.php' ] as $f ) {
        if ( ! class_exists( str_replace( [ 'class-lucmcp-', '.php', '-' ], [ 'LucMCP_', '', '_' ], ucwords( $f, '-' ) ) ) ) {
            require_once $dir . $f;
        }
    }

    $loaded = true;
}
