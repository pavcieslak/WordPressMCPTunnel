<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Site health and maintenance overview (needs the full WordPress).
 * Used by MCP tools and by the admin dashboard.
 */
class LucMCP_Site {

    // ── Health summary ────────────────────────────────────────────────────────

    public static function health( array $args = [] ): array {
        global $wpdb;

        $log = self::debug_log_path();
        $db  = self::db_size();

        $updates = self::pending_updates();

        $issues = [];
        if ( version_compare( PHP_VERSION, '8.1', '<' ) )                 $issues[] = 'PHP ' . PHP_VERSION . ' is old; 8.2+ recommended.';
        if ( defined( 'WP_DEBUG_DISPLAY' ) && WP_DEBUG_DISPLAY && WP_DEBUG ) $issues[] = 'WP_DEBUG_DISPLAY is on: errors are shown to visitors.';
        if ( $db['autoload_kb'] > 1024 )                                    $issues[] = "Autoloaded options are {$db['autoload_kb']} KB (over 1 MB slows every request).";
        if ( $updates['plugins'] || $updates['themes'] || $updates['core'] ) $issues[] = "Updates pending: {$updates['plugins']} plugin(s), {$updates['themes']} theme(s)" . ( $updates['core'] ? ', WordPress core' : '' ) . '.';
        $cron = self::cron_summary();
        if ( $cron['overdue'] > 5 )                                         $issues[] = "{$cron['overdue']} cron events are overdue (WP-Cron may not be running).";
        if ( ! is_ssl() && strpos( home_url(), 'https://' ) !== 0 )         $issues[] = 'Site URL is not HTTPS.';
        $free = @disk_free_space( ABSPATH );
        if ( $free !== false && $free < 500 * 1048576 )                     $issues[] = 'Less than 500 MB disk space left.';

        $errors = $log && is_readable( $log ) ? self::count_recent_errors( $log ) : null;
        if ( $errors && $errors['fatal'] ) $issues[] = "{$errors['fatal']} fatal error(s) in the last 24 h of debug.log.";

        return [
            'issues'       => $issues ?: [ 'No issues found.' ],
            'wordpress'    => get_bloginfo( 'version' ),
            'php'          => PHP_VERSION,
            'mysql'        => $wpdb->db_version(),
            'memory_limit' => WP_MEMORY_LIMIT . ' (WP) / ' . ini_get( 'memory_limit' ) . ' (PHP)',
            'https'        => strpos( home_url(), 'https://' ) === 0,
            'debug'        => [
                'WP_DEBUG'         => defined( 'WP_DEBUG' ) && WP_DEBUG,
                'WP_DEBUG_LOG'     => defined( 'WP_DEBUG_LOG' ) ? WP_DEBUG_LOG : false,
                'WP_DEBUG_DISPLAY' => defined( 'WP_DEBUG_DISPLAY' ) ? WP_DEBUG_DISPLAY : null,
                'log_file'         => $log ? self::display_path( $log ) : null,
                'log_size'         => $log && is_file( $log ) ? LucMCP_Tools::human_size( (int) filesize( $log ) ) : null,
                'errors_24h'       => $errors,
            ],
            'updates'      => $updates,
            'cron'         => $cron,
            'database'     => $db,
            'disk_free'    => $free !== false ? LucMCP_Tools::human_size( (int) $free ) : null,
            'object_cache' => wp_using_ext_object_cache() ? 'external' : 'none',
            'plugins'      => [ 'active' => count( (array) get_option( 'active_plugins', [] ) ), 'installed' => count( get_plugins() ) ],
            'theme'        => wp_get_theme()->get( 'Name' ) . ' ' . wp_get_theme()->get( 'Version' ),
            'admins'       => count( get_users( [ 'role' => 'administrator', 'fields' => 'ID' ] ) ),
        ];
    }

    public static function pending_updates(): array {
        if ( ! function_exists( 'get_core_updates' ) ) require_once ABSPATH . 'wp-admin/includes/update.php';
        $p    = get_site_transient( 'update_plugins' );
        $t    = get_site_transient( 'update_themes' );
        $core = get_core_updates( [ 'dismissed' => false ] );
        $core_update = false;
        foreach ( (array) $core as $c ) {
            if ( isset( $c->response ) && $c->response === 'upgrade' ) { $core_update = $c->current ?? true; break; }
        }
        return [
            'plugins'    => is_object( $p ) ? count( (array) ( $p->response ?? [] ) ) : 0,
            'themes'     => is_object( $t ) ? count( (array) ( $t->response ?? [] ) ) : 0,
            'core'       => $core_update,
            'checked_at' => is_object( $p ) && ! empty( $p->last_checked ) ? gmdate( 'Y-m-d H:i', (int) $p->last_checked ) . ' UTC' : null,
        ];
    }

    // ── debug.log ─────────────────────────────────────────────────────────────

    public static function debug_log_path(): ?string {
        if ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) && WP_DEBUG_LOG !== '' && ! in_array( strtolower( WP_DEBUG_LOG ), [ '1', 'true' ], true ) ) {
            return WP_DEBUG_LOG;
        }
        $default = WP_CONTENT_DIR . '/debug.log';
        if ( is_file( $default ) ) return $default;
        $ini = (string) ini_get( 'error_log' );
        return ( $ini !== '' && is_file( $ini ) ) ? $ini : ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ? $default : null );
    }

    /** Last lines of the PHP/WP error log, optionally filtered by level or text. */
    public static function debug_log( array $args ): string {
        $path = self::debug_log_path();
        if ( ! $path || ! is_file( $path ) ) {
            return 'No debug log found. Enable it in wp-config.php: define( \'WP_DEBUG\', true ); define( \'WP_DEBUG_LOG\', true ); define( \'WP_DEBUG_DISPLAY\', false );';
        }

        $lines  = min( 500, max( 1, (int) ( $args['lines'] ?? 50 ) ) );
        $level  = strtolower( (string) ( $args['level'] ?? 'all' ) );
        $filter = (string) ( $args['contains'] ?? '' );

        $tail = self::tail( $path, $level === 'all' && $filter === '' ? $lines : $lines * 20 );
        $out  = [];
        foreach ( $tail as $l ) {
            if ( $level !== 'all' && stripos( $l, self::level_needle( $level ) ) === false ) continue;
            if ( $filter !== '' && stripos( $l, $filter ) === false ) continue;
            $out[] = mb_substr( $l, 0, 600 );
        }
        $out = array_slice( $out, -$lines );

        return sprintf( "# %s (%s), last %d line(s)%s\n%s",
            self::display_path( $path ), LucMCP_Tools::human_size( (int) filesize( $path ) ), count( $out ),
            $level !== 'all' ? ", level: $level" : '',
            $out ? implode( "\n", $out ) : '(no matching lines)' );
    }

    private static function level_needle( string $level ): string {
        return [ 'fatal' => 'Fatal', 'error' => 'error', 'warning' => 'Warning', 'notice' => 'Notice', 'deprecated' => 'Deprecated' ][ $level ] ?? $level;
    }

    /** Read the last $n lines without loading the whole file. */
    private static function tail( string $path, int $n ): array {
        $fp = @fopen( $path, 'rb' );
        if ( ! $fp ) return [];
        $size  = filesize( $path );
        $chunk = 65536;
        $buf   = '';
        $pos   = $size;
        while ( $pos > 0 && substr_count( $buf, "\n" ) <= $n ) {
            $read = min( $chunk, $pos );
            $pos -= $read;
            fseek( $fp, $pos );
            $buf = fread( $fp, $read ) . $buf;
            if ( strlen( $buf ) > 8 * 1048576 ) break;
        }
        fclose( $fp );
        $lines = explode( "\n", rtrim( $buf, "\n" ) );
        return array_slice( $lines, -$n );
    }

    private static function count_recent_errors( string $path ): array {
        $since = time() - DAY_IN_SECONDS;
        $c     = [ 'fatal' => 0, 'warning' => 0, 'other' => 0 ];
        foreach ( self::tail( $path, 3000 ) as $l ) {
            if ( ! preg_match( '/^\[([^\]]+)\]/', $l, $m ) ) continue;
            $ts = strtotime( $m[1] );
            if ( ! $ts || $ts < $since ) continue;
            if ( stripos( $l, 'Fatal' ) !== false )        $c['fatal']++;
            elseif ( stripos( $l, 'Warning' ) !== false )  $c['warning']++;
            else                                            $c['other']++;
        }
        return $c;
    }

    // ── Cron ──────────────────────────────────────────────────────────────────

    public static function cron_summary(): array {
        $events  = self::cron_events();
        $overdue = 0;
        foreach ( $events as $e ) if ( $e['overdue'] ) $overdue++;
        return [
            'events'        => count( $events ),
            'overdue'       => $overdue,
            'wp_cron_off'   => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
        ];
    }

    private static function cron_events(): array {
        $cron = _get_cron_array() ?: [];
        $now  = time();
        $out  = [];
        foreach ( $cron as $ts => $hooks ) {
            foreach ( (array) $hooks as $hook => $items ) {
                foreach ( (array) $items as $item ) {
                    $out[] = [
                        'hook'     => $hook,
                        'next'     => gmdate( 'Y-m-d H:i:s', (int) $ts ) . ' UTC',
                        'in'       => human_time_diff( $now, (int) $ts ) . ( $ts < $now ? ' ago' : '' ),
                        'schedule' => $item['schedule'] ?: 'once',
                        'overdue'  => $ts < $now - 600,
                    ];
                }
            }
        }
        return $out;
    }

    public static function cron_list( array $args ): string {
        $events = self::cron_events();
        $only   = ! empty( $args['overdue_only'] );
        $rows   = [];
        foreach ( $events as $e ) {
            if ( $only && ! $e['overdue'] ) continue;
            $rows[] = sprintf( '%s %-45s next: %s (%s)  [%s]', $e['overdue'] ? '⚠' : ' ', $e['hook'], $e['next'], $e['in'], $e['schedule'] );
        }
        $s = self::cron_summary();
        return sprintf( "%d event(s), %d overdue%s.\n%s", $s['events'], $s['overdue'], $s['wp_cron_off'] ? ', DISABLE_WP_CRON is set (server cron expected)' : '', implode( "\n", array_slice( $rows, 0, 200 ) ) );
    }

    // ── Database size ─────────────────────────────────────────────────────────

    public static function db_size(): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT TABLE_NAME AS t, (DATA_LENGTH + INDEX_LENGTH) AS b, TABLE_ROWS AS r FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s ORDER BY b DESC',
            DB_NAME
        ) );
        $total = 0;
        $top   = [];
        foreach ( (array) $rows as $i => $r ) {
            $total += (int) $r->b;
            if ( $i < 5 ) $top[ $r->t ] = LucMCP_Tools::human_size( (int) $r->b ) . ' (' . number_format( (int) $r->r ) . ' rows)';
        }
        $autoload = (int) $wpdb->get_var( "SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto-on','auto')" );
        $revisions = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'" );
        $transients = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'" );

        return [
            'total'       => LucMCP_Tools::human_size( $total ),
            'tables'      => count( (array) $rows ),
            'largest'     => $top,
            'autoload_kb' => (int) round( $autoload / 1024 ),
            'revisions'   => $revisions,
            'transients'  => $transients,
        ];
    }

    // ── Users ─────────────────────────────────────────────────────────────────

    public static function admins(): array {
        $out = [];
        foreach ( get_users( [ 'role' => 'administrator' ] ) as $u ) {
            $out[] = [
                'login'      => $u->user_login,
                'name'       => $u->display_name,
                'email'      => $u->user_email,
                'registered' => $u->user_registered,
            ];
        }
        return $out;
    }

    // ── Core integrity ────────────────────────────────────────────────────────

    /** Compare WordPress core files with the official checksums. */
    public static function core_verify(): string {
        if ( ! function_exists( 'get_core_checksums' ) ) require_once ABSPATH . 'wp-admin/includes/update.php';
        global $wp_version, $wp_local_package;

        $sums = get_core_checksums( $wp_version, $wp_local_package ?: 'en_US' );
        if ( ! is_array( $sums ) || ! $sums ) {
            $sums = get_core_checksums( $wp_version, 'en_US' );
        }
        if ( ! is_array( $sums ) || ! $sums ) {
            throw new \Exception( 'Could not download checksums from api.wordpress.org.' );
        }

        $changed = [];
        $missing = [];
        foreach ( $sums as $file => $md5 ) {
            if ( strpos( $file, 'wp-content/' ) === 0 ) continue;
            $abs = ABSPATH . $file;
            if ( ! file_exists( $abs ) ) { $missing[] = $file; continue; }
            if ( md5_file( $abs ) !== $md5 ) $changed[] = $file;
        }

        // Unknown PHP files inside wp-admin / wp-includes are a classic malware sign.
        $extra = [];
        foreach ( [ 'wp-admin', 'wp-includes' ] as $dir ) {
            $it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( ABSPATH . $dir, FilesystemIterator::SKIP_DOTS ) );
            foreach ( $it as $f ) {
                if ( strtolower( $f->getExtension() ) !== 'php' ) continue;
                $rel = $dir . '/' . str_replace( '\\', '/', substr( $f->getPathname(), strlen( ABSPATH . $dir ) + 1 ) );
                if ( ! isset( $sums[ $rel ] ) ) $extra[] = $rel;
            }
        }

        $ok = ! $changed && ! $missing && ! $extra;
        return ( $ok ? "✔ WordPress $wp_version core files match the official checksums." : "⚠ WordPress $wp_version core differs from the official release." )
            . ( $changed ? "\n\nModified (" . count( $changed ) . "):\n  " . implode( "\n  ", array_slice( $changed, 0, 100 ) ) : '' )
            . ( $missing ? "\n\nMissing (" . count( $missing ) . "):\n  " . implode( "\n  ", array_slice( $missing, 0, 100 ) ) : '' )
            . ( $extra ? "\n\nUnknown PHP files in wp-admin / wp-includes (" . count( $extra ) . "):\n  " . implode( "\n  ", array_slice( $extra, 0, 100 ) ) : '' );
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private static function display_path( string $abs ): string {
        $rel = LucMCP_Tools::normalize( $abs );
        $root = LucMCP_Tools::root();
        return strpos( $rel, $root . '/' ) === 0 ? substr( $rel, strlen( $root ) + 1 ) : '(outside the web root) ' . basename( $rel );
    }
}
