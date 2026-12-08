<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class LucMCP_Auth {

    /**
     * Validate the X-WPMCPTunnel-Token header against the stored token.
     * Returns WP_Error on failure, true on success.
     */
    public static function validate( WP_REST_Request $request ) {
        $err = self::check( (string) $request->get_header( 'X-WPMCPTunnel-Token' ) );
        return $err === null ? true : new WP_Error( 'lucmcp_auth', $err[1], [ 'status' => $err[0] ] );
    }

    /**
     * Transport-independent check (works in light mode).
     *
     * @return array{0:int,1:string}|null [HTTP status, message] on failure, null when OK.
     */
    public static function check( string $given ): ?array {
        $stored = (string) get_option( 'lucmcp_token', '' );
        if ( $stored === '' ) {
            return [ 500, 'No token configured.' ];
        }

        if ( ! hash_equals( $stored, $given ) ) {
            self::log( 'AUTH_FAIL', [ 'ip' => $_SERVER['REMOTE_ADDR'] ?? '' ] );
            return [ 401, 'Invalid or missing token.' ];
        }

        $allowed_ips = (string) get_option( 'lucmcp_allowed_ips', '' );
        if ( $allowed_ips !== '' ) {
            $ips    = array_filter( array_map( 'trim', explode( "\n", $allowed_ips ) ) );
            $remote = $_SERVER['REMOTE_ADDR'] ?? '';
            if ( $ips && ! in_array( $remote, $ips, true ) ) {
                return [ 403, 'IP not allowed.' ];
            }
        }
        return null;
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
        // Not autoloaded: the log must not be read on every page view.
        update_option( 'lucmcp_log', $log, false );
    }
}
