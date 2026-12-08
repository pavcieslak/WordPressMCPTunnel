<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * REST transport: /wp-json/wpmcp/v1/mcp
 *
 * Kept for hosts that block direct requests to plugin files. The light
 * endpoint (mcp-http.php) is faster because it skips plugins and the theme.
 */
class LucMCP_REST {

    const NS = 'wpmcp/v1';

    public static function register_routes(): void {

        register_rest_route( self::NS, '/mcp', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ __CLASS__, 'handle_get' ],
                'permission_callback' => '__return_true',
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [ __CLASS__, 'handle_post' ],
                'permission_callback' => [ __CLASS__, 'check_auth' ],
            ],
        ] );

        // Read-only key in the URL, for clients that cannot send headers (ChatGPT connectors).
        register_rest_route( self::NS, '/mcp/k/(?P<key>[A-Za-z0-9]{32,64})', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ __CLASS__, 'handle_get' ],
                'permission_callback' => '__return_true',
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [ __CLASS__, 'handle_post_readonly' ],
                'permission_callback' => [ __CLASS__, 'check_readonly' ],
            ],
        ] );

        // Admin bar indicator (cookie + nonce auth, admins only).
        register_rest_route( self::NS, '/status', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ __CLASS__, 'handle_status' ],
            'permission_callback' => function () {
                return current_user_can( 'manage_options' );
            },
        ] );
    }

    public static function check_auth( WP_REST_Request $request ) {
        $body = $request->get_json_params() ?? [];
        if ( ( $body['method'] ?? '' ) === 'initialize' ) {
            return true;
        }
        return LucMCP_Auth::validate( $request );
    }

    // No server-initiated SSE stream: MCP clients treat 405 as "not supported".
    public static function handle_get( WP_REST_Request $req ): WP_REST_Response {
        $res = new WP_REST_Response( [ 'error' => 'SSE stream not supported. Use POST.' ], 405 );
        $res->header( 'Allow', 'POST' );
        return $res;
    }

    public static function handle_post( WP_REST_Request $req ): WP_REST_Response {
        [ $status, $body ] = LucMCP_Server::handle( $req->get_json_params(), 'rest' );
        return new WP_REST_Response( $body, $status );
    }

    public static function check_readonly( WP_REST_Request $request ) {
        $body = $request->get_json_params() ?? [];
        if ( ( $body['method'] ?? '' ) === 'initialize' ) {
            return true;
        }
        $err = LucMCP_Auth::check_readonly_key( (string) $request['key'] );
        return $err === null ? true : new WP_Error( 'lucmcp_auth', $err[1], [ 'status' => $err[0] ] );
    }

    public static function handle_post_readonly( WP_REST_Request $req ): WP_REST_Response {
        [ $status, $body ] = LucMCP_Server::handle( $req->get_json_params(), 'readonly-key', true );
        return new WP_REST_Response( $body, $status );
    }

    public static function handle_status( WP_REST_Request $req ): WP_REST_Response {
        $last_seen   = (int) get_option( 'lucmcp_last_seen', 0 );
        $seconds_ago = $last_seen ? ( time() - $last_seen ) : null;

        return new WP_REST_Response( [
            'connected'   => $last_seen && $seconds_ago <= 30,
            'last_seen'   => $last_seen,
            'seconds_ago' => $seconds_ago,
        ], 200 );
    }
}
