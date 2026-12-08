<?php
/**
 * Light MCP HTTP endpoint for WP MCP Tunnel (recommended transport).
 *
 *   POST https://SITE/wp-content/plugins/lucmcp-connector/mcp-http.php
 *   Header: X-WPMCPTunnel-Token: TOKEN
 *
 * File tools run with WordPress in SHORTINIT mode (options + database only,
 * no plugins or theme), which is typically 10–20× faster than the REST route.
 * Tools that need the full WordPress (wp_info, cache_flush) load it on demand.
 */

// ── Request basics (before WordPress loads) ──────────────────────────────────

ini_set( 'display_errors', '0' );

if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) {
    http_response_code( 405 );
    header( 'Allow: POST' );
    header( 'Content-Type: application/json' );
    echo '{"error":"Use POST."}';
    exit;
}

$raw = file_get_contents( 'php://input', false, null, 0, 16 * 1024 * 1024 );
$msg = json_decode( (string) $raw, true );

// ── Decide how much of WordPress to load ─────────────────────────────────────

$tool = '';
$targ = [];
if ( is_array( $msg ) && ( $msg['method'] ?? '' ) === 'tools/call' ) {
    $tool = (string) ( $msg['params']['name'] ?? '' );
    $targ = is_array( $msg['params']['arguments'] ?? null ) ? $msg['params']['arguments'] : [];
}

$dir = __DIR__;
require_once $dir . '/includes/class-lucmcp-full-wp-tools.php';
$full = LucMCP_Full_WP_Tools::needed( $tool, $targ );

if ( ! $full ) {
    define( 'SHORTINIT', true );
}
if ( ! defined( 'WP_USE_THEMES' ) ) {
    define( 'WP_USE_THEMES', false );
}

// Find wp-load.php by walking up from the plugin folder.
$wp_load = '';
for ( $d = $dir, $i = 0; $i < 6; $i++, $d = dirname( $d ) ) {
    if ( is_file( $d . '/wp-load.php' ) ) { $wp_load = $d . '/wp-load.php'; break; }
}
if ( $wp_load === '' ) {
    http_response_code( 500 );
    header( 'Content-Type: application/json' );
    echo '{"error":"wp-load.php not found."}';
    exit;
}

ob_start();
require_once $wp_load;
ob_end_clean();

// ── Plugin must be active ────────────────────────────────────────────────────

$plugin_file = basename( $dir ) . '/lucmcp-connector.php';
if ( ! in_array( $plugin_file, (array) get_option( 'active_plugins', [] ), true ) ) {
    http_response_code( 404 );
    exit;
}

if ( ! defined( 'LUCMCP_VERSION' ) ) {
    // Light mode: plugins were not loaded, so load our classes directly.
    $data = file_get_contents( $dir . '/lucmcp-connector.php', false, null, 0, 2048 );
    define( 'LUCMCP_VERSION', preg_match( '/Version:\s*([0-9.]+)/', (string) $data, $m ) ? $m[1] : '0' );
    foreach ( [ 'auth', 'shell', 'tools', 'edit', 'css', 'git', 'cache', 'server', 'site', 'db', 'extensions' ] as $c ) {
        require_once $dir . "/includes/class-lucmcp-$c.php";
    }
}

// ── Respond ──────────────────────────────────────────────────────────────────

function lucmcp_http_send( int $status, ?array $body ): void {
    http_response_code( $status );
    header( 'Cache-Control: no-store' );
    header( 'X-Robots-Tag: noindex' );
    if ( $body !== null ) {
        header( 'Content-Type: application/json; charset=utf-8' );
        echo json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
    }
    exit;
}

if ( ! is_array( $msg ) ) {
    lucmcp_http_send( 400, LucMCP_Server::error( null, -32700, 'Parse error.' ) );
}

// initialize needs no token (it returns no site data); everything else does.
if ( ( $msg['method'] ?? '' ) !== 'initialize' ) {
    $err = LucMCP_Auth::check( (string) ( $_SERVER['HTTP_X_WPMCPTUNNEL_TOKEN'] ?? '' ) );
    if ( $err !== null ) {
        lucmcp_http_send( $err[0], LucMCP_Server::error( $msg['id'] ?? null, -32001, $err[1] ) );
    }
}

[ $status, $body ] = LucMCP_Server::handle( $msg, $full ? 'http-full' : 'http-light' );
lucmcp_http_send( $status, $body );
