<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class LucMCP_Auth {

    /**
     * Validate the X-WPMCPTunnel-Token header against the stored token.
     * Returns WP_Error on failure, true on success.
     */
    public static function validate( WP_REST_Request $request ) {
        $stored = get_option( 'lucmcp_token', '' );
        $given  = $request->get_header( 'X-WPMCPTunnel-Token' );

        if ( empty( $stored ) ) {
            return new WP_Error( 'lucmcp_no_token', 'No token configured.', [ 'status' => 500 ] );
        }

        if ( ! hash_equals( $stored, (string) $given ) ) {
            self::log( 'AUTH_FAIL', [ 'ip' => $_SERVER['REMOTE_ADDR'] ?? '' ] );
            return new WP_Error( 'lucmcp_unauthorized', 'Invalid or missing token.', [ 'status' => 401 ] );
        }

        // Check allowed IP list (optional)
        $allowed_ips = get_option( 'lucmcp_allowed_ips', '' );
        if ( $allowed_ips ) {
            $ips = array_map( 'trim', explode( "\n", $allowed_ips ) );
            $ips = array_filter( $ips );
            $remote = $_SERVER['REMOTE_ADDR'] ?? '';
            if ( $ips && ! in_array( $remote, $ips, true ) ) {
                return new WP_Error( 'lucmcp_ip_blocked', 'IP not allowed.', [ 'status' => 403 ] );
            }
        }

        return true;
    }

    public static function log( string $event, array $ctx = [] ): void {
        $log   = get_option( 'lucmcp_log', [] );
        $log[] = [
            'time'  => current_time( 'mysql' ),
            'event' => $event,
            'ctx'   => $ctx,
        ];
        // Keep last 200 entries
        if ( count( $log ) > 200 ) {
            $log = array_slice( $log, -200 );
        }
        update_option( 'lucmcp_log', $log );
    }
}
