<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Registers /wp-json/wpmcp/v1/* endpoints.
 *
 * Claude Code registers the server with:
 *   claude mcp add-json wpmcp '{"type":"http","url":"https://SITE/wp-json/wpmcp/v1/mcp","headers":{"X-WPMCPTunnel-Token":"TOKEN"}}'
 *
 * v1.3.0: the MCP endpoint moved from "/" to "/mcp". WordPress strips the
 * trailing slash from REST routes, so "wpmcp/v1/" was never reachable.
 */
class LucMCP_REST {

    const NS = 'wpmcp/v1';

    public static function register_routes(): void {

        // Main MCP endpoint (GET + POST)
        register_rest_route( self::NS, '/mcp', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ __CLASS__, 'handle_get' ],
                'permission_callback' => [ __CLASS__, 'check_auth' ],
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [ __CLASS__, 'handle_post' ],
                'permission_callback' => [ __CLASS__, 'check_auth' ],
            ],
        ] );

        // Status endpoint — for the admin bar live indicator (WP nonce auth, logged-in only)
        register_rest_route( self::NS, '/status', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ __CLASS__, 'handle_status' ],
            'permission_callback' => function() {
                return current_user_can( 'manage_options' );
            },
        ] );
    }

    // ── Auth ──────────────────────────────────────────────────────────────────

    public static function check_auth( WP_REST_Request $request ) {
        $body   = $request->get_json_params() ?? [];
        $method = $body['method'] ?? '';

        // Allow initialize handshake without token
        if ( $method === 'initialize' ) {
            return true;
        }

        return LucMCP_Auth::validate( $request );
    }

    // ── GET handler ───────────────────────────────────────────────────────────

    // No server-initiated SSE stream: MCP clients treat 405 as "not supported".
    public static function handle_get( WP_REST_Request $req ): WP_REST_Response {
        $res = new WP_REST_Response( [ 'error' => 'SSE stream not supported. Use POST.' ], 405 );
        $res->header( 'Allow', 'POST' );
        return $res;
    }

    // ── POST handler ──────────────────────────────────────────────────────────

    public static function handle_post( WP_REST_Request $req ): WP_REST_Response {
        $body   = $req->get_json_params() ?? [];
        $method = $body['method'] ?? '';
        $id     = $body['id']     ?? 1;

        // MCP initialize handshake
        if ( $method === 'initialize' ) {
            // Record that a client connected
            self::touch_last_seen();
            return self::ok( [
                'protocolVersion' => '2024-11-05',
                'capabilities'    => [ 'tools' => new stdClass() ],
                'serverInfo'      => [ 'name' => 'wpmcp', 'version' => LUCMCP_VERSION ],
            ], $id );
        }

        // Tool list
        if ( $method === 'tools/list' ) {
            self::touch_last_seen();
            return self::ok( [ 'tools' => LucMCP_Tools::definitions() ], $id );
        }

        // Tool call
        if ( $method === 'tools/call' ) {
            $name = $body['params']['name']      ?? '';
            $args = $body['params']['arguments'] ?? [];
            if ( ! is_array( $args ) ) $args = [];

            self::touch_last_seen();
            LucMCP_Auth::log( 'TOOL_CALL', [ 'tool' => $name ] );

            try {
                $result = LucMCP_Tools::dispatch( $name, $args );
                return self::ok( [
                    'content' => [ [
                        'type' => 'text',
                        'text' => is_string( $result )
                            ? $result
                            : wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
                    ] ],
                    'isError' => false,
                ], $id );
            } catch ( \Throwable $e ) {
                LucMCP_Auth::log( 'TOOL_ERROR', [ 'tool' => $name, 'msg' => $e->getMessage() ] );
                return self::ok( [
                    'content' => [ [ 'type' => 'text', 'text' => 'Error: ' . $e->getMessage() ] ],
                    'isError' => true,
                ], $id );
            }
        }

        // notifications/initialized — Claude Code sends this after handshake
        // Notifications (no "id") get 202 Accepted with no body, per MCP HTTP transport.
        if ( strpos( $method, 'notifications/' ) === 0 ) {
            self::touch_last_seen();
            return new WP_REST_Response( null, 202 );
        }

        return self::err( "Unknown method: $method", $id );
    }

    // ── Status endpoint ───────────────────────────────────────────────────────

    public static function handle_status( WP_REST_Request $req ): WP_REST_Response {
        $last_seen   = (int) get_option( 'lucmcp_last_seen', 0 );
        $now         = time();
        $seconds_ago = $last_seen ? ( $now - $last_seen ) : null;

        // "connected" = last activity within 30 seconds
        $connected = $last_seen && $seconds_ago <= 30;

        return new WP_REST_Response( [
            'connected'   => $connected,
            'last_seen'   => $last_seen,
            'seconds_ago' => $seconds_ago,
        ], 200 );
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private static function touch_last_seen(): void {
        update_option( 'lucmcp_last_seen', time(), false );
    }

    private static function ok( array $data, $id = 1 ): WP_REST_Response {
        return new WP_REST_Response( [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'result'  => $data,
        ], 200 );
    }

    private static function err( string $msg, $id = 1 ): WP_REST_Response {
        return new WP_REST_Response( [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'error'   => [ 'code' => -32601, 'message' => $msg ],
        ], 400 );
    }
}
