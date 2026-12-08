<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Transport-independent MCP JSON-RPC handling, shared by the light HTTP
 * endpoint (mcp-http.php), the REST route and the SSH stdio transport.
 * Authentication is done by the caller.
 */
class LucMCP_Server {

    const PROTOCOLS = [ '2025-06-18', '2025-03-26', '2024-11-05' ];

    const READ_TOOLS = [
        'wpmcp_read_file', 'wpmcp_list_dir', 'wpmcp_search_files', 'wpmcp_css_search',
        'wpmcp_list_backups', 'wpmcp_wp_info', 'wpmcp_active_theme',
        'wpmcp_git_status', 'wpmcp_git_diff', 'wpmcp_git_log',
        'wpmcp_site_health', 'wpmcp_debug_log', 'wpmcp_cron_list', 'wpmcp_admins', 'wpmcp_core_verify',
        'wpmcp_extensions_list', 'wpmcp_db_query', 'wpmcp_option_get',
    ];

    /**
     * Tools available through a read-only URL key (e.g. ChatGPT connectors).
     * No SQL and no admin list: those could send customers' personal data
     * to a third-party AI service.
     */
    const READONLY_KEY_TOOLS = [
        'wpmcp_read_file', 'wpmcp_list_dir', 'wpmcp_search_files', 'wpmcp_css_search',
        'wpmcp_wp_info', 'wpmcp_active_theme',
        'wpmcp_site_health', 'wpmcp_debug_log', 'wpmcp_cron_list', 'wpmcp_core_verify',
        'wpmcp_extensions_list', 'wpmcp_option_get',
    ];

    const INSTRUCTIONS_READONLY = 'Read-only WordPress site tools (files, site health, plugins, cron, error log). '
        . 'Paths are relative to the WordPress root. wpmcp_search_files searches the active theme by default; pass path "/" for the whole site. '
        . 'Nothing can be changed through this connection.';

    const INSTRUCTIONS ='WordPress file and site tools. Paths are relative to the WordPress root. '
        . 'Workflow: wpmcp_read_file (note the sha1) → wpmcp_search_replace with expected_sha1 → check the returned diff. '
        . 'Use wpmcp_batch to read or edit several files in one call. '
        . 'PHP edits are syntax-checked, backed up and rolled back automatically if the site breaks; wpmcp_restore_backup undoes any edit. '
        . 'wpmcp_search_files searches the active theme by default; pass path "/" for the whole site.';

    /**
     * @param mixed  $msg Decoded JSON-RPC message.
     * @param string $via Transport name for the log.
     * @return array{0:int,1:?array} HTTP status and response body (null = no body).
     */
    public static function handle( $msg, string $via, bool $readonly = false ): array {
        if ( ! is_array( $msg ) || isset( $msg[0] ) ) {
            return [ 400, self::error( null, -32600, 'Invalid request: send one JSON-RPC object.' ) ];
        }

        $method = (string) ( $msg['method'] ?? '' );
        $has_id = array_key_exists( 'id', $msg );
        $id     = $msg['id'] ?? null;

        // Notifications and responses from the client: acknowledge, no body.
        if ( ! $has_id ) {
            self::touch();
            return [ 202, null ];
        }

        switch ( $method ) {
            case 'initialize':
                $asked = (string) ( $msg['params']['protocolVersion'] ?? '' );
                return [ 200, self::result( $id, [
                    'protocolVersion' => in_array( $asked, self::PROTOCOLS, true ) ? $asked : self::PROTOCOLS[0],
                    'capabilities'    => [ 'tools' => [ 'listChanged' => false ] ],
                    'serverInfo'      => [ 'name' => 'wp-mcp-tunnel', 'version' => LUCMCP_VERSION ],
                    'instructions'    => $readonly ? self::INSTRUCTIONS_READONLY : self::INSTRUCTIONS,
                ] ) ];

            case 'ping':
                return [ 200, self::result( $id, new stdClass() ) ];

            // Internal: lets the SSH transport clear the web server's OPcache.
            case 'wpmcp/opcache_invalidate':
                if ( $readonly ) return [ 200, self::error( $id, -32601, "Unknown method: $method" ) ];
                try {
                    return [ 200, self::result( $id, LucMCP_Edit::invalidate( (array) ( $msg['params']['paths'] ?? [] ) ) ) ];
                } catch ( \Throwable $e ) {
                    return [ 200, self::error( $id, -32602, $e->getMessage() ) ];
                }

            case 'tools/list':
                self::touch();
                $tools = LucMCP_Tools::definitions();
                if ( $readonly ) {
                    $tools = array_values( array_filter( $tools, fn( $t ) => in_array( $t['name'], self::READONLY_KEY_TOOLS, true ) ) );
                }
                return [ 200, self::result( $id, [ 'tools' => $tools ] ) ];

            case 'tools/call':
                return [ 200, self::result( $id, self::call( $msg['params'] ?? [], $via, $readonly ) ) ];

            default:
                return [ 200, self::error( $id, -32601, "Unknown method: $method" ) ];
        }
    }

    /** Run one tool call and wrap the result as MCP content. */
    public static function call( $params, string $via, bool $readonly = false ): array {
        $name = (string) ( $params['name'] ?? '' );
        $args = is_array( $params['arguments'] ?? null ) ? $params['arguments'] : [];

        self::touch();
        $t0 = microtime( true );

        try {
            if ( $readonly && ! in_array( $name, self::READONLY_KEY_TOOLS, true ) ) {
                throw new \Exception( "$name is not available with a read-only key." );
            }
            $result = LucMCP_Tools::dispatch( $name, $args );
            $text   = is_string( $result ) ? $result : json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
            $error  = false;
        } catch ( \Throwable $e ) {
            $text  = 'Error: ' . $e->getMessage();
            $error = true;
        }

        // Log changes and errors only: reads stay free of database writes.
        $read_only = in_array( $name, self::READ_TOOLS, true );
        if ( ( $error || ! $read_only ) && class_exists( 'LucMCP_Auth' ) && function_exists( 'update_option' ) ) {
            LucMCP_Auth::log( $error ? 'TOOL_ERROR' : 'TOOL_CALL', [
                'tool' => $name,
                'via'  => $via,
                'ms'   => (int) round( ( microtime( true ) - $t0 ) * 1000 ),
            ] + ( $error ? [ 'msg' => mb_substr( $text, 0, 200 ) ] : [] ) );
        }

        return [
            'content' => [ [ 'type' => 'text', 'text' => $text ] ],
            'isError' => $error,
        ];
    }

    /** Record activity for the admin bar indicator, at most every 10 s. */
    private static function touch(): void {
        if ( ! function_exists( 'update_option' ) ) return;
        $last = (int) get_option( 'lucmcp_last_seen', 0 );
        if ( time() - $last >= 10 ) {
            update_option( 'lucmcp_last_seen', time(), false );
        }
    }

    public static function result( $id, $result ): array {
        return [ 'jsonrpc' => '2.0', 'id' => $id, 'result' => $result ];
    }

    public static function error( $id, int $code, string $message ): array {
        return [ 'jsonrpc' => '2.0', 'id' => $id, 'error' => [ 'code' => $code, 'message' => $message ] ];
    }
}
