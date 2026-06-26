<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Registers /wp-json/lucmcp/v1/* endpoints.
 *
 * Claude Code registers the server with:
 *   claude mcp add-json lucwp '{"type":"http","url":"https://SITE/wp-json/lucmcp/v1/","headers":{"X-LucMCP-Token":"TOKEN"}}'
 */
class LucMCP_REST {

    const NS = 'lucmcp/v1';

    public static function register_routes(): void {

        // Single route, both GET and POST combined — WordPress requires this
        // when registering multiple methods on the same path.
        register_rest_route( self::NS, '/', [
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
    }

    // ── Auth ──────────────────────────────────────────────────────────────────

    public static function check_auth( WP_REST_Request $request ) {
        // Allow initialize handshake through without token so Claude Code
        // can discover the server — token is still checked for all tool calls.
        $body   = $request->get_json_params() ?? [];
        $method = $body['method'] ?? '';

        if ( $method === 'initialize' ) {
            return true;
        }

        return LucMCP_Auth::validate( $request );
    }

    // ── GET handler — tool list / initialize ──────────────────────────────────

    public static function handle_get( WP_REST_Request $req ): WP_REST_Response {
        return self::ok( [
            'protocolVersion' => '2024-11-05',
            'capabilities'    => [ 'tools' => new stdClass() ],
            'serverInfo'      => [ 'name' => 'lucwp', 'version' => LUCMCP_VERSION ],
        ] );
    }

    // ── POST handler — initialize + tool calls ────────────────────────────────

    public static function handle_post( WP_REST_Request $req ): WP_REST_Response {
        $body   = $req->get_json_params() ?? [];
        $method = $body['method'] ?? '';
        $id     = $body['id']     ?? 1;

        // MCP initialize handshake
        if ( $method === 'initialize' ) {
            return self::ok( [
                'protocolVersion' => '2024-11-05',
                'capabilities'    => [ 'tools' => new stdClass() ],
                'serverInfo'      => [ 'name' => 'lucwp', 'version' => LUCMCP_VERSION ],
            ], $id );
        }

        // Tool list
        if ( $method === 'tools/list' ) {
            return self::ok( [ 'tools' => LucMCP_Tools::definitions() ], $id );
        }

        // Tool call
        if ( $method === 'tools/call' ) {
            $name = $body['params']['name']      ?? '';
            $args = $body['params']['arguments'] ?? [];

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
            } catch ( \Exception $e ) {
                LucMCP_Auth::log( 'TOOL_ERROR', [ 'tool' => $name, 'msg' => $e->getMessage() ] );
                return self::ok( [
                    'content' => [ [ 'type' => 'text', 'text' => 'Error: ' . $e->getMessage() ] ],
                    'isError' => true,
                ], $id );
            }
        }

        // notifications/initialized — Claude Code sends this after handshake, just acknowledge
        if ( $method === 'notifications/initialized' ) {
            return new WP_REST_Response( null, 204 );
        }

        return self::err( "Unknown method: $method", $id );
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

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
