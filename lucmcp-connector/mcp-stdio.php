<?php
/**
 * MCP stdio transport for WP MCP Tunnel.
 *
 * Invoked over SSH by Claude Code:
 *   php /path/to/wp-content/plugins/lucmcp-connector/mcp-stdio.php
 *
 * initialize and tools/list answer without WordPress. WordPress is loaded
 * once, on the first tool call, and stays loaded for the session.
 */

ini_set( 'display_errors', '0' );
ini_set( 'log_errors', '1' );
error_reporting( 0 );

define( 'LUCMCP_PLUGIN_DIR', __DIR__ . '/' );

// Find wp-load.php by walking up from the plugin folder.
$lucmcp_wp_root = '';
for ( $d = __DIR__, $i = 0; $i < 6; $i++, $d = dirname( $d ) ) {
    if ( is_file( $d . '/wp-load.php' ) ) { $lucmcp_wp_root = $d; break; }
}
define( 'LUCMCP_WP_ROOT', $lucmcp_wp_root ?: dirname( __DIR__, 3 ) );

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', LUCMCP_WP_ROOT . '/' );
}
if ( ! defined( 'LUCMCP_VERSION' ) ) {
    $head = file_get_contents( __DIR__ . '/lucmcp-connector.php', false, null, 0, 2048 );
    define( 'LUCMCP_VERSION', preg_match( '/Version:\s*([0-9.]+)/', (string) $head, $m ) ? $m[1] : '0' );
}

// Pure-PHP classes: enough for initialize and tools/list.
foreach ( [ 'shell', 'tools', 'server' ] as $c ) {
    require_once LUCMCP_PLUGIN_DIR . "includes/class-lucmcp-$c.php";
}

$wp_loaded = false;

while ( ! feof( STDIN ) ) {
    $line = fgets( STDIN );
    if ( $line === false ) break;
    $line = trim( $line );
    if ( $line === '' ) continue;

    $msg = json_decode( $line, true );
    if ( ! is_array( $msg ) ) {
        lucmcp_stdio_send( LucMCP_Server::error( null, -32700, 'Parse error.' ) );
        continue;
    }

    if ( ( $msg['method'] ?? '' ) === 'tools/call' && array_key_exists( 'id', $msg ) ) {
        try {
            lucmcp_ensure_wp( $wp_loaded );
            $result = LucMCP_Server::call( $msg['params'] ?? [], 'ssh' );
        } catch ( \Throwable $e ) {
            $result = [ 'content' => [ [ 'type' => 'text', 'text' => 'Error: ' . $e->getMessage() ] ], 'isError' => true ];
        }
        lucmcp_stdio_send( LucMCP_Server::result( $msg['id'], $result ) );
        continue;
    }

    [ , $body ] = LucMCP_Server::handle( $msg, 'ssh' );
    if ( $body !== null ) {
        lucmcp_stdio_send( $body );
    }
}

// ── Helpers ───────────────────────────────────────────────────────────────────

function lucmcp_stdio_send( array $body ): void {
    echo json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) . "\n";
    flush();
}

function lucmcp_ensure_wp( bool &$loaded ): void {
    if ( $loaded ) return;

    if ( ! is_file( LUCMCP_WP_ROOT . '/wp-load.php' ) ) {
        throw new \Exception( 'Cannot locate wp-load.php at: ' . LUCMCP_WP_ROOT );
    }

    $_SERVER['HTTP_HOST']      = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $_SERVER['REQUEST_URI']    = '/';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SERVER_NAME']    = $_SERVER['SERVER_NAME'] ?? 'localhost';

    if ( ! defined( 'DOING_CRON' ) )    define( 'DOING_CRON', true );
    if ( ! defined( 'WP_USE_THEMES' ) ) define( 'WP_USE_THEMES', false );

    ob_start();
    require_once LUCMCP_WP_ROOT . '/wp-load.php';
    ob_end_clean();

    // Classes the plugin did not load (e.g. plugin inactive): load them now.
    foreach ( [ 'auth', 'edit', 'css', 'git', 'cache', 'site', 'db', 'extensions' ] as $c ) {
        require_once LUCMCP_PLUGIN_DIR . "includes/class-lucmcp-$c.php";
    }

    $loaded = true;
}
