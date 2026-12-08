<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Safe file changes: search/replace, line patch, full write, backups,
 * restore, conflict check, atomic write, health check with auto-rollback.
 *
 * Every write goes through commit():
 *   guards → conflict check → PHP lint → backup → atomic write
 *   → opcache invalidate → health check (PHP only) → auto-rollback on failure
 * Works in light mode (SHORTINIT): no pluggable or HTTP API functions needed.
 */
class LucMCP_Edit {

    /**
     * Set only by the admin dashboard (a logged-in administrator restoring a
     * backup). Never derived from MCP arguments.
     */
    public static $admin_override = false;

    // ── Public tools ─────────────────────────────────────────────────────────

    public static function search_replace( array $args ): string {
        LucMCP_Tools::check_write_enabled();
        $path = LucMCP_Tools::resolve( $args['path'] ?? '' );
        LucMCP_Tools::check_protected( $path );
        if ( ! is_file( $path ) ) throw new \Exception( "File not found: {$args['path']}" );

        $old = (string) ( $args['old_text'] ?? '' );
        $new = (string) ( $args['new_text'] ?? '' );
        if ( $old === '' ) throw new \Exception( 'old_text must not be empty.' );
        if ( $old === $new ) throw new \Exception( 'old_text and new_text are identical.' );

        $content = self::read( $path );
        $count   = substr_count( $content, $old );
        $all     = ! empty( $args['replace_all'] );

        if ( $count === 0 ) {
            $hint = self::near_miss( $content, $old );
            throw new \Exception( "old_text not found in {$args['path']}." . $hint );
        }
        if ( $count > 1 && ! $all ) {
            throw new \Exception( "old_text occurs $count times in {$args['path']}. Add surrounding lines to make it unique, or set replace_all." );
        }

        $updated = $all ? str_replace( $old, $new, $content ) : self::replace_once( $content, $old, $new );
        return self::commit( $path, $args, $content, $updated, $all ? "$count replacements" : '1 replacement' );
    }

    public static function patch_lines( array $args ): string {
        LucMCP_Tools::check_write_enabled();
        $path = LucMCP_Tools::resolve( $args['path'] ?? '' );
        LucMCP_Tools::check_protected( $path );
        if ( ! is_file( $path ) ) throw new \Exception( "File not found: {$args['path']}" );

        $content = self::read( $path );
        $lines   = preg_split( '/(?<=\n)/', $content );
        if ( end( $lines ) === '' ) array_pop( $lines );
        $total   = count( $lines );

        $start = max( 1, (int) ( $args['start_line'] ?? 0 ) );
        $end   = max( $start, (int) ( $args['end_line'] ?? $start ) );
        if ( $start > $total ) throw new \Exception( "start_line ($start) exceeds file length ($total lines)." );

        $replacement = (string) ( $args['content'] ?? '' );
        if ( $replacement !== '' && substr( $replacement, -1 ) !== "\n" ) $replacement .= "\n";

        $updated = implode( '', array_slice( $lines, 0, $start - 1 ) ) . $replacement . implode( '', array_slice( $lines, $end ) );
        return self::commit( $path, $args, $content, $updated, "lines {$start}–{$end} replaced" );
    }

    public static function write( array $args ): string {
        LucMCP_Tools::check_write_enabled();
        $path = LucMCP_Tools::resolve( $args['path'] ?? '' );
        LucMCP_Tools::check_protected( $path );
        if ( is_dir( $path ) ) throw new \Exception( "Is a directory: {$args['path']}" );

        $before = is_file( $path ) ? self::read( $path ) : null;
        return self::commit( $path, $args, $before, (string) ( $args['content'] ?? '' ), $before === null ? 'created' : 'overwritten' );
    }

    public static function list_backups( array $args ): string {
        $path = LucMCP_Tools::resolve( $args['path'] ?? '' );
        $baks = self::backups_of( $path );
        if ( ! $baks ) return 'No backups for ' . LucMCP_Tools::relative( $path ) . '.';

        $out = [];
        foreach ( array_reverse( $baks ) as $b ) {
            $out[] = sprintf( '%s  %s  %s', basename( $b ), self::stamp_of( $b ), LucMCP_Tools::human_size( (int) filesize( $b ) ) );
        }
        return count( $baks ) . " backup(s), newest first:\n" . implode( "\n", $out );
    }

    public static function restore( array $args ): string {
        if ( ! self::$admin_override ) LucMCP_Tools::check_write_enabled();
        $path = LucMCP_Tools::resolve( $args['path'] ?? '' );
        LucMCP_Tools::check_protected( $path );

        $baks = self::backups_of( $path );
        if ( ! $baks ) throw new \Exception( 'No backups for ' . LucMCP_Tools::relative( $path ) . '.' );

        $want = (string) ( $args['backup'] ?? '' );
        $bak  = end( $baks );
        if ( $want !== '' ) {
            $bak = null;
            foreach ( $baks as $b ) {
                if ( basename( $b ) === basename( $want ) ) { $bak = $b; break; }
            }
            if ( ! $bak ) throw new \Exception( "Backup not found: $want. Use wpmcp_list_backups." );
        }

        $before = is_file( $path ) ? self::read( $path ) : null;
        $data   = self::read( $bak );
        $args['expected_sha1'] = null; // restoring is an explicit override
        return self::commit( $path, $args, $before, $data, 'restored from ' . basename( $bak ) );
    }

    // ── Commit pipeline ──────────────────────────────────────────────────────

    private static function commit( string $path, array $args, ?string $before, string $after, string $what ): string {
        $rel = LucMCP_Tools::relative( $path );

        // Conflict check: refuse if the file changed since the client read it.
        $expected = $args['expected_sha1'] ?? null;
        if ( $expected ) {
            $current = $before === null ? '' : sha1( $before );
            if ( ! hash_equals( strtolower( (string) $expected ), $current ) ) {
                throw new \Exception( "Conflict: $rel changed since it was read (sha1 is now " . ( $current ?: 'none, file missing' ) . '). Read it again and retry.' );
            }
        }

        if ( $before === $after ) {
            return "No change: $rel already has this content.";
        }

        LucMCP_Tools::validate_php( $after, $rel );

        $diff = self::diff( (string) $before, $after );

        if ( ! empty( $args['dry_run'] ) ) {
            return "DRY RUN — nothing written ($what).\n$diff";
        }

        $bak = $before !== null ? self::backup( $path ) : '';
        self::atomic_write( $path, $after );
        self::after_write( $path );

        $log = [ 'path' => $rel, 'what' => $what ];
        $msg = "Saved $rel ($what). sha1: " . sha1( $after ) . ( $bak ? '. Backup: ' . basename( $bak ) : '' ) . '.';

        // Health check for PHP files: auto-rollback if the site breaks.
        $is_php = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) === 'php';
        if ( $is_php && ( $args['health_check'] ?? true ) !== false ) {
            $health = self::health_check( [ $path ] );
            if ( ! $health['ok'] ) {
                if ( $before === null ) {
                    @unlink( $path );
                } else {
                    self::atomic_write( $path, $before );
                }
                self::after_write( $path );
                $again = self::health_check( [ $path ] );
                LucMCP_Auth::log( 'AUTO_ROLLBACK', $log + [ 'reason' => $health['reason'] ] );

                throw new \Exception(
                    "Site broke after saving $rel ({$health['reason']}). The change was rolled back automatically. "
                    . ( $again['ok'] ? 'Site is OK again.' : "Site still failing after rollback ({$again['reason']}): it was probably broken before this change." )
                );
            }
            $msg .= ! empty( $health['skipped'] )
                ? " Health check skipped ({$health['reason']}): verify the site manually."
                : " Health check OK ({$health['ms']} ms).";
        }

        LucMCP_Auth::log( 'WRITE', $log );
        return $msg . "\n" . $diff;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private static function read( string $path ): string {
        $c = @file_get_contents( $path );
        if ( $c === false ) throw new \Exception( 'Cannot read file: ' . LucMCP_Tools::relative( $path ) );
        return $c;
    }

    private static function replace_once( string $hay, string $old, string $new ): string {
        $pos = strpos( $hay, $old );
        return substr( $hay, 0, $pos ) . $new . substr( $hay, $pos + strlen( $old ) );
    }

    /** Hint when old_text was not found: same text with different whitespace/line endings. */
    private static function near_miss( string $content, string $old ): string {
        $norm = function ( $s ) { return preg_replace( '/\s+/', ' ', trim( $s ) ); };
        if ( strpos( $norm( $content ), $norm( $old ) ) !== false ) {
            return ' The text exists with different whitespace or line endings; copy it exactly from wpmcp_read_file.';
        }
        return '';
    }

    /** Write via temp file + rename, keeping the original permissions. */
    private static function atomic_write( string $path, string $data ): void {
        $dir = dirname( $path );
        if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
            throw new \Exception( 'Cannot create directory: ' . LucMCP_Tools::relative( $dir ) );
        }

        $perms = is_file( $path ) ? ( fileperms( $path ) & 0777 ) : 0644;
        $tmp   = $dir . '/.wpmcp-' . bin2hex( random_bytes( 6 ) ) . '.tmp';

        if ( @file_put_contents( $tmp, $data, LOCK_EX ) !== strlen( $data ) ) {
            @unlink( $tmp );
            throw new \Exception( 'Write failed: ' . LucMCP_Tools::relative( $path ) . ' (disk full or no permission).' );
        }
        @chmod( $tmp, $perms );

        if ( ! @rename( $tmp, $path ) ) {
            @unlink( $tmp );
            throw new \Exception( 'Write failed: could not replace ' . LucMCP_Tools::relative( $path ) . '.' );
        }
    }

    private static function after_write( string $path ): void {
        clearstatcache( true, $path );
        if ( function_exists( 'opcache_invalidate' ) ) {
            @opcache_invalidate( $path, true );
        }
    }

    /**
     * Request the home page with a cache-busting query and look for PHP fatals.
     *
     * @return array{ok:bool,reason:string,ms:int}
     */
    public static function health_check( array $changed = [] ): array {
        $home = rtrim( (string) get_option( 'home', get_option( 'siteurl', '' ) ), '/' );
        if ( strpos( $home, 'http' ) !== 0 ) return [ 'ok' => true, 'skipped' => true, 'reason' => 'no site URL', 'ms' => 0 ];

        // From the CLI (SSH transport) our opcache_invalidate() does not reach
        // the web server's OPcache. Ask the site to invalidate, or wait it out.
        if ( $changed && PHP_SAPI === 'cli' ) {
            self::sync_web_opcache( $home, $changed );
        }

        $t0 = microtime( true );
        $r  = self::http( 'GET', $home . '/?wpmcp_health=' . bin2hex( random_bytes( 4 ) ), null,
            [ 'Cache-Control: no-cache', 'Pragma: no-cache' ], 15 );
        $ms = (int) round( ( microtime( true ) - $t0 ) * 1000 );

        if ( $r['status'] === 0 ) {
            // Loopback not possible on this host: do not block or roll back.
            return [ 'ok' => true, 'skipped' => true, 'reason' => 'loopback unavailable: ' . $r['error'], 'ms' => 0 ];
        }
        if ( $r['status'] >= 500 ) {
            return [ 'ok' => false, 'reason' => "HTTP {$r['status']}", 'ms' => $ms ];
        }
        // display_errors output is often wrapped in <b>…</b>: compare plain text.
        $text = strip_tags( substr( $r['body'], 0, 300000 ) );
        foreach ( [ 'There has been a critical error', 'Fatal error:', 'Parse error:' ] as $needle ) {
            if ( stripos( $text, $needle ) !== false ) {
                return [ 'ok' => false, 'reason' => "page shows '$needle'", 'ms' => $ms ];
            }
        }
        return [ 'ok' => true, 'reason' => "HTTP {$r['status']}", 'ms' => $ms ];
    }

    /**
     * Minimal HTTP client that works in light mode: cURL when available,
     * otherwise PHP streams.
     *
     * @return array{status:int,body:string,error:string}
     */
    private static function http( string $method, string $url, ?string $body, array $headers, int $timeout ): array {
        $headers[] = 'User-Agent: WP-MCP-Tunnel/' . ( defined( 'LUCMCP_VERSION' ) ? LUCMCP_VERSION : '1' );

        if ( function_exists( 'curl_init' ) ) {
            $ch = curl_init( $url );
            curl_setopt_array( $ch, [
                CURLOPT_CUSTOMREQUEST  => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 3,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_HTTPHEADER     => $headers,
            ] + ( $body !== null ? [ CURLOPT_POSTFIELDS => $body ] : [] ) );
            $out    = (string) curl_exec( $ch );
            $status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
            $err    = curl_error( $ch );
            curl_close( $ch );
            return [ 'status' => $status, 'body' => $out, 'error' => $err ];
        }

        $ctx = stream_context_create( [
            'http' => [
                'method'        => $method,
                'header'        => implode( "\r\n", $headers ),
                'content'       => $body ?? '',
                'timeout'       => $timeout,
                'ignore_errors' => true,
                'max_redirects' => 3,
            ],
        ] );
        $out    = @file_get_contents( $url, false, $ctx );
        $status = 0;
        // Last status line wins (after redirects).
        foreach ( (array) ( $http_response_header ?? [] ) as $h ) {
            if ( preg_match( '#^HTTP/\S+\s+(\d{3})#', $h, $m ) ) $status = (int) $m[1];
        }
        $err = $out === false ? ( error_get_last()['message'] ?? 'request failed' ) : '';
        return [ 'status' => $status, 'body' => (string) $out, 'error' => $err ];
    }

    /**
     * Make the web server's OPcache see the new files: ask our light endpoint
     * to invalidate them (it runs inside the web PHP pool). If that fails,
     * wait for OPcache's timestamp revalidation window instead.
     */
    private static function sync_web_opcache( string $home, array $paths ): void {
        $endpoint = function_exists( 'plugins_url' )
            ? plugins_url( 'mcp-http.php', dirname( __DIR__ ) . '/lucmcp-connector.php' )
            : $home . '/wp-content/plugins/' . basename( dirname( __DIR__ ) ) . '/mcp-http.php';

        $r = self::http( 'POST', $endpoint, json_encode( [
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'wpmcp/opcache_invalidate',
            'params'  => [ 'paths' => array_map( [ 'LucMCP_Tools', 'relative' ], $paths ) ],
        ] ), [ 'Content-Type: application/json', 'X-WPMCPTunnel-Token: ' . get_option( 'lucmcp_token', '' ) ], 10 );

        if ( $r['status'] === 200 && strpos( $r['body'], '"invalidated"' ) !== false ) {
            return;
        }

        // Fallback: OPcache rechecks timestamps every revalidate_freq seconds.
        $freq = (int) ( ini_get( 'opcache.revalidate_freq' ) ?: 2 );
        sleep( min( 5, max( 1, $freq + 1 ) ) );
    }

    /** Server side of sync_web_opcache(): runs inside the web PHP pool. */
    public static function invalidate( array $rel_paths ): array {
        $n = 0;
        foreach ( array_slice( $rel_paths, 0, 50 ) as $rel ) {
            $abs = LucMCP_Tools::resolve( (string) $rel );
            clearstatcache( true, $abs );
            if ( function_exists( 'opcache_invalidate' ) && @opcache_invalidate( $abs, true ) ) $n++;
        }
        return [ 'invalidated' => $n, 'opcache' => function_exists( 'opcache_invalidate' ) ];
    }

    // ── Backups ──────────────────────────────────────────────────────────────

    private static function backup_name( string $abs ): string {
        return str_replace( '/', '__', LucMCP_Tools::relative( $abs ) );
    }

    /** Backups of one file, oldest first. */
    private static function backups_of( string $abs ): array {
        $dir  = LucMCP_Tools::backup_dir();
        $baks = glob( $dir . '/' . addcslashes( self::backup_name( $abs ), '*?[]' ) . '.*.bak' ) ?: [];
        sort( $baks );
        return $baks;
    }

    private static function stamp_of( string $bak ): string {
        if ( preg_match( '/\.(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})(?:-\d+)?\.bak$/', $bak, $m ) ) {
            return "{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:{$m[6]}";
        }
        return '';
    }

    private static function backup( string $abs ): string {
        if ( ! is_file( $abs ) ) return '';

        $dir  = LucMCP_Tools::backup_dir();
        $base = $dir . '/' . self::backup_name( $abs ) . '.' . date( 'Ymd-His' );
        $bak  = $base . '.bak';
        for ( $i = 2; file_exists( $bak ); $i++ ) {
            $bak = "$base-$i.bak";
        }

        if ( ! @copy( $abs, $bak ) ) {
            throw new \Exception( 'Backup failed — file NOT written. Check that the backup directory is writable.' );
        }

        $keep = max( 1, (int) get_option( 'lucmcp_backups_keep', 10 ) );
        $baks = self::backups_of( $abs );
        if ( count( $baks ) > $keep ) {
            foreach ( array_slice( $baks, 0, count( $baks ) - $keep ) as $old ) {
                @unlink( $old );
            }
        }
        return $bak;
    }

    // ── Diff ─────────────────────────────────────────────────────────────────

    /**
     * Compact diff: the changed block with 2 lines of context.
     * Prefix+suffix trimming is O(n) and enough for single-region edits.
     */
    public static function diff( string $a, string $b, int $ctx = 2, int $max_lines = 80 ): string {
        $la = $a === '' ? [] : explode( "\n", $a );
        $lb = $b === '' ? [] : explode( "\n", $b );

        $p = 0;
        $na = count( $la );
        $nb = count( $lb );
        while ( $p < $na && $p < $nb && $la[ $p ] === $lb[ $p ] ) $p++;
        $s = 0;
        while ( $s < $na - $p && $s < $nb - $p && $la[ $na - 1 - $s ] === $lb[ $nb - 1 - $s ] ) $s++;

        $from = max( 0, $p - $ctx );
        $out  = [ sprintf( '@@ line %d: -%d +%d @@', $p + 1, $na - $p - $s, $nb - $p - $s ) ];

        for ( $i = $from; $i < $p; $i++ )            $out[] = '  ' . $la[ $i ];
        for ( $i = $p; $i < $na - $s; $i++ )         $out[] = '- ' . $la[ $i ];
        for ( $i = $p; $i < $nb - $s; $i++ )         $out[] = '+ ' . $lb[ $i ];
        for ( $i = $nb - $s; $i < min( $nb, $nb - $s + $ctx ); $i++ ) $out[] = '  ' . $lb[ $i ];

        if ( count( $out ) > $max_lines ) {
            $hidden = count( $out ) - $max_lines;
            $out    = array_slice( $out, 0, $max_lines );
            $out[]  = "… ($hidden more diff lines)";
        }
        return implode( "\n", $out );
    }
}
