<?php
/**
 * Which tools need the full WordPress. Pure data, no side effects: it is
 * loaded by mcp-http.php before WordPress, to choose between SHORTINIT and
 * a full load.
 */
if ( ! class_exists( 'LucMCP_Full_WP_Tools' ) ) {
    class LucMCP_Full_WP_Tools {

        const TOOLS = [
            'wpmcp_wp_info',
            'wpmcp_cache_flush',
            'wpmcp_site_health',
            'wpmcp_cron_list',
            'wpmcp_admins',
            'wpmcp_core_verify',
            'wpmcp_extensions_list',
            'wpmcp_extensions_update',
            'wpmcp_plugin_toggle',
        ];

        public static function needed( string $tool, array $args = [] ): bool {
            if ( $tool === 'wpmcp_batch' ) {
                foreach ( (array) ( $args['calls'] ?? [] ) as $c ) {
                    if ( is_array( $c ) && in_array( $c['tool'] ?? '', self::TOOLS, true ) ) return true;
                }
                return false;
            }
            return in_array( $tool, self::TOOLS, true );
        }
    }
}
