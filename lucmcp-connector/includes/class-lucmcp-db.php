<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Database tools. Work in light mode ($wpdb and options are available under
 * SHORTINIT).
 *
 * - Read-only SQL runs inside a READ ONLY transaction and is rolled back.
 * - Secrets (API keys, passwords, tokens, password hashes, sessions) are
 *   redacted in every result.
 * - Writes (option set, search & replace) need write access, are logged and
 *   save an undo file that wpmcp_db_undo can apply.
 */
class LucMCP_DB {

    const MAX_ROWS   = 200;
    const SECRET_RX  = '/(pass(word|wd)?|secret|token|api[_-]?key|private[_-]?key|auth[_-]?key|salt|licen[cs]e|credential|smtp|session_tokens)/i';
    const SECRET_COL = [ 'user_pass', 'user_activation_key' ];

    /** Options the AI must not change through wpmcp_option_set. */
    const LOCKED_OPTIONS = [ 'active_plugins', 'template', 'stylesheet', 'lucmcp_token', 'lucmcp_allow_write', 'lucmcp_allow_git', 'lucmcp_allowed_ips', 'db_version', 'initial_db_version' ];
    const CONFIRM_OPTIONS = [ 'siteurl', 'home', 'admin_email', 'users_can_register', 'default_role' ];

    // ── Read-only query ───────────────────────────────────────────────────────

    public static function query( array $args ): string {
        global $wpdb;

        $sql = trim( (string) ( $args['sql'] ?? '' ) );
        $sql = rtrim( $sql, "; \t\n\r" );
        if ( $sql === '' ) throw new \Exception( 'sql must not be empty.' );

        $stripped = self::strip_literals( $sql );
        if ( ! preg_match( '/^\s*(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN)\b/i', $stripped ) ) {
            throw new \Exception( 'Only SELECT, SHOW, DESCRIBE and EXPLAIN are allowed.' );
        }
        if ( strpos( $stripped, ';' ) !== false ) throw new \Exception( 'One statement only.' );
        if ( preg_match( '/\b(INTO\s+(OUT|DUMP)FILE|LOAD_FILE|SLEEP\s*\(|BENCHMARK\s*\(|FOR\s+UPDATE|LOCK\s+IN\s+SHARE)/i', $stripped ) ) {
            throw new \Exception( 'This statement is not allowed.' );
        }

        $limit = min( self::MAX_ROWS, max( 1, (int) ( $args['limit'] ?? 50 ) ) );
        if ( preg_match( '/^\s*SELECT\b/i', $stripped ) && ! preg_match( '/\bLIMIT\s+\d+/i', $stripped ) ) {
            $sql .= ' LIMIT ' . $limit;
        }
        $sql = str_replace( '{prefix}', $wpdb->prefix, $sql );

        $t0 = microtime( true );
        $wpdb->query( 'START TRANSACTION READ ONLY' );
        $ro_ok = $wpdb->last_error === '';
        $rows  = $wpdb->get_results( $sql, ARRAY_A );
        $err   = $wpdb->last_error;
        $wpdb->query( 'ROLLBACK' );
        $ms = (int) round( ( microtime( true ) - $t0 ) * 1000 );

        if ( $err !== '' ) throw new \Exception( "SQL error: $err" );
        $rows = array_slice( (array) $rows, 0, $limit );

        return sprintf( "%d row(s), %d ms%s.\n%s", count( $rows ), $ms, $ro_ok ? '' : ' (READ ONLY transaction not supported, statement validated instead)',
            self::table( self::redact_rows( $rows ) ) );
    }

    // ── Options ───────────────────────────────────────────────────────────────

    public static function option_get( array $args ): string {
        global $wpdb;
        $name = (string) ( $args['name'] ?? '' );
        if ( $name === '' ) throw new \Exception( 'name must not be empty. Use % as a wildcard, e.g. woocommerce_%.' );

        if ( strpos( $name, '%' ) !== false ) {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT option_name, LEFT(option_value, 300) AS option_value, autoload, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name LIMIT 200",
                $name
            ), ARRAY_A );
            return count( $rows ) . " option(s).\n" . self::table( self::redact_rows( (array) $rows ) );
        }

        $row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $name ), ARRAY_A );
        if ( ! $row ) return "Option $name does not exist.";

        $value = maybe_unserialize( $row['option_value'] );
        if ( preg_match( self::SECRET_RX, $name ) ) $value = '[redacted]';
        $json  = is_scalar( $value ) || $value === null ? (string) $value : json_encode( self::redact_value( $value ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        if ( strlen( $json ) > 20000 ) $json = substr( $json, 0, 20000 ) . "\n… (truncated)";

        return "# $name (autoload: {$row['autoload']}, " . LucMCP_Tools::human_size( strlen( $row['option_value'] ) ) . ")\n$json";
    }

    public static function option_set( array $args ): string {
        LucMCP_Tools::check_write_enabled();
        $name = (string) ( $args['name'] ?? '' );
        if ( $name === '' || strlen( $name ) > 191 ) throw new \Exception( 'Invalid option name.' );
        if ( in_array( $name, self::LOCKED_OPTIONS, true ) || strpos( $name, 'lucmcp_' ) === 0 ) {
            throw new \Exception( "Option $name is locked. Use the dedicated tool or wp-admin." );
        }
        if ( in_array( $name, self::CONFIRM_OPTIONS, true ) && empty( $args['confirm'] ) ) {
            throw new \Exception( "Changing $name can lock you out of the site. Repeat with confirm: true if this is intended." );
        }

        $value = $args['value'] ?? null;
        if ( ! empty( $args['json'] ) && is_string( $value ) ) {
            $value = json_decode( $value, true );
            if ( json_last_error() !== JSON_ERROR_NONE ) throw new \Exception( 'value is not valid JSON.' );
        }

        $exists = get_option( $name, null ) !== null;
        $old    = get_option( $name, null );
        $undo   = self::save_undo( [ [ 'type' => 'option', 'name' => $name, 'existed' => $exists, 'value' => $old ] ], "option $name" );

        if ( isset( $args['autoload'] ) ) {
            update_option( $name, $value, (bool) $args['autoload'] );
        } else {
            update_option( $name, $value );
        }
        LucMCP_Auth::log( 'OPTION_SET', [ 'name' => $name ] );
        return "Option $name " . ( $exists ? 'updated' : 'created' ) . ". Undo file: $undo";
    }

    // ── Search & replace (serialized-safe) ───────────────────────────────────

    public static function search_replace( array $args ): string {
        global $wpdb;

        $search  = (string) ( $args['search'] ?? '' );
        $replace = (string) ( $args['replace'] ?? '' );
        $dry     = ! array_key_exists( 'dry_run', $args ) || ! empty( $args['dry_run'] );
        if ( strlen( $search ) < 3 ) throw new \Exception( 'search must be at least 3 characters.' );
        if ( $search === $replace ) throw new \Exception( 'search and replace are identical.' );
        if ( ! $dry ) LucMCP_Tools::check_write_enabled();

        $default = [ 'posts', 'postmeta', 'options', 'termmeta', 'comments', 'commentmeta' ];
        $tables  = array_map( 'strval', (array) ( $args['tables'] ?? $default ) );
        $map     = [];
        foreach ( $tables as $t ) {
            $t = preg_replace( '/[^A-Za-z0-9_]/', '', $t );
            if ( in_array( $t, [ 'users', 'usermeta' ], true ) ) throw new \Exception( "Table $t is excluded (passwords, capabilities, sessions)." );
            $full = strpos( $t, $wpdb->prefix ) === 0 ? $t : $wpdb->prefix . $t;
            $map[ $t ] = $full;
        }

        $t0      = microtime( true );
        $report  = [];
        $undo    = [];
        $changed = 0;

        foreach ( $map as $short => $table ) {
            $cols = $wpdb->get_results( "SHOW COLUMNS FROM `$table`", ARRAY_A );
            if ( ! $cols ) { $report[] = "$short: table not found"; continue; }

            $pk = null;
            $text_cols = [];
            foreach ( $cols as $c ) {
                if ( $c['Key'] === 'PRI' && $pk === null ) $pk = $c['Field'];
                if ( preg_match( '/char|text|blob/i', $c['Type'] ) && ! in_array( $c['Field'], [ 'guid', 'option_name', 'meta_key', 'post_type', 'post_status', 'post_mime_type' ], true ) ) {
                    $text_cols[] = $c['Field'];
                }
            }
            if ( ! $pk || ! $text_cols ) continue;

            // JSON-escaped form too (Elementor stores "https:\/\/site" in _elementor_data).
            $esc_search = self::json_esc( $search );

            foreach ( $text_cols as $col ) {
                $like  = '%' . $wpdb->esc_like( $search ) . '%';
                $like2 = '%' . $wpdb->esc_like( $esc_search ) . '%';
                $rows = $wpdb->get_results( $wpdb->prepare( "SELECT `$pk` AS pk, `$col` AS v" . ( $short === 'options' ? ', option_name AS n' : '' ) . " FROM `$table` WHERE `$col` LIKE BINARY %s OR `$col` LIKE BINARY %s LIMIT 5000", $like, $like2 ), ARRAY_A );
                $n = 0;
                foreach ( (array) $rows as $r ) {
                    if ( $short === 'options' && ( strpos( $r['n'], 'lucmcp_' ) === 0 || strpos( $r['n'], '_transient' ) !== false ) ) continue;
                    $new = self::replace_value( $r['v'], $search, $replace );
                    if ( $new === $r['v'] ) continue;
                    $n++;
                    if ( ! $dry ) {
                        $undo[] = [ 'type' => 'row', 'table' => $table, 'pk' => $pk, 'id' => $r['pk'], 'col' => $col, 'value' => $r['v'] ];
                        $wpdb->update( $table, [ $col => $new ], [ $pk => $r['pk'] ] );
                    }
                }
                if ( $n ) {
                    $report[] = "$short.$col: $n row(s)" . ( count( (array) $rows ) >= 5000 ? ' (first 5000 checked, run again)' : '' );
                    $changed += $n;
                }
            }
        }

        $ms   = (int) round( ( microtime( true ) - $t0 ) * 1000 );
        $file = '';
        if ( ! $dry && $undo ) {
            $file = self::save_undo( $undo, "search_replace '$search' → '$replace'" );
            if ( function_exists( 'wp_cache_flush' ) ) wp_cache_flush();
            LucMCP_Auth::log( 'DB_SEARCH_REPLACE', [ 'search' => $search, 'rows' => $changed ] );
        }

        return ( $dry ? 'DRY RUN — nothing changed. ' : '' )
            . "$changed value(s) " . ( $dry ? 'would change' : 'changed' ) . " in {$ms} ms (serialized data handled safely).\n"
            . ( $report ? implode( "\n", $report ) : '(no matches)' )
            . ( $file ? "\nUndo file: $file" : '' )
            . ( $dry && $changed ? "\nRun again with dry_run: false to apply." : '' );
    }

    /** Replace inside strings, including serialized PHP and JSON-like nested data. */
    private static function replace_value( $value, string $s, string $r ) {
        if ( is_string( $value ) && is_serialized( $value ) ) {
            $data = @unserialize( $value, [ 'allowed_classes' => false ] );
            if ( $data !== false || $value === 'b:0;' ) {
                if ( self::has_incomplete_object( $data ) ) return $value; // never break unknown objects
                return serialize( self::replace_deep( $data, $s, $r ) );
            }
        }
        if ( ! is_string( $value ) ) return $value;
        $value = str_replace( $s, $r, $value );
        $es    = self::json_esc( $s );
        return $es !== $s ? str_replace( $es, self::json_esc( $r ), $value ) : $value;
    }

    /** "https://a.pl" → "https:\/\/a.pl" (how JSON-encoded data stores it). */
    private static function json_esc( string $s ): string {
        return substr( (string) json_encode( $s, JSON_UNESCAPED_UNICODE ), 1, -1 );
    }

    private static function replace_deep( $data, string $s, string $r ) {
        if ( is_string( $data ) ) return self::replace_value( $data, $s, $r );
        if ( is_array( $data ) ) {
            $out = [];
            foreach ( $data as $k => $v ) $out[ $k ] = self::replace_deep( $v, $s, $r );
            return $out;
        }
        return $data;
    }

    private static function has_incomplete_object( $data ): bool {
        if ( $data instanceof __PHP_Incomplete_Class || is_object( $data ) ) return true;
        if ( is_array( $data ) ) foreach ( $data as $v ) if ( self::has_incomplete_object( $v ) ) return true;
        return false;
    }

    // ── Undo ──────────────────────────────────────────────────────────────────

    private static function undo_dir(): string {
        $d = LucMCP_Tools::backup_dir() . '/db';
        if ( ! is_dir( $d ) ) wp_mkdir_p( $d );
        return $d;
    }

    private static function save_undo( array $entries, string $label ): string {
        $name = 'undo-' . date( 'Ymd-His' ) . '-' . bin2hex( random_bytes( 3 ) ) . '.json';
        $ok   = file_put_contents( self::undo_dir() . '/' . $name, json_encode( [ 'label' => $label, 'time' => time(), 'entries' => $entries ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
        if ( ! $ok ) throw new \Exception( 'Could not save the undo file; nothing was changed.' );
        return $name;
    }

    public static function undo( array $args ): string {
        global $wpdb;
        LucMCP_Tools::check_write_enabled();

        $dir = self::undo_dir();
        if ( empty( $args['file'] ) ) {
            $files = array_reverse( glob( "$dir/undo-*.json" ) ?: [] );
            if ( ! $files ) return 'No undo files.';
            $list = [];
            foreach ( array_slice( $files, 0, 20 ) as $f ) {
                $d      = json_decode( (string) file_get_contents( $f ), true );
                $list[] = basename( $f ) . '  ' . ( $d['label'] ?? '' ) . '  (' . count( $d['entries'] ?? [] ) . ' change(s))';
            }
            return "Undo files, newest first. Pass file to apply one:\n" . implode( "\n", $list );
        }

        $file = $dir . '/' . basename( (string) $args['file'] );
        if ( ! is_file( $file ) ) throw new \Exception( 'Undo file not found.' );
        $data = json_decode( (string) file_get_contents( $file ), true );

        $n = 0;
        foreach ( array_reverse( (array) ( $data['entries'] ?? [] ) ) as $e ) {
            if ( $e['type'] === 'option' ) {
                $e['existed'] ? update_option( $e['name'], $e['value'] ) : delete_option( $e['name'] );
                $n++;
            } elseif ( $e['type'] === 'row' && preg_match( '/^[A-Za-z0-9_]+$/', $e['table'] . $e['pk'] . $e['col'] ) ) {
                $wpdb->update( $e['table'], [ $e['col'] => $e['value'] ], [ $e['pk'] => $e['id'] ] );
                $n++;
            }
        }
        rename( $file, $file . '.applied' );
        if ( function_exists( 'wp_cache_flush' ) ) wp_cache_flush();
        LucMCP_Auth::log( 'DB_UNDO', [ 'file' => basename( $file ), 'changes' => $n ] );
        return "Undone: {$data['label']} ($n change(s) restored).";
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** Remove quoted strings and comments so validation sees only SQL keywords. */
    private static function strip_literals( string $sql ): string {
        $sql = preg_replace( "/'(?:[^'\\\\]|\\\\.)*'|\"(?:[^\"\\\\]|\\\\.)*\"|`[^`]*`/s", "''", $sql );
        $sql = preg_replace( '#/\*.*?\*/|--[^\n]*|\#[^\n]*#s', ' ', $sql );
        return (string) $sql;
    }

    private static function redact_rows( array $rows ): array {
        foreach ( $rows as &$row ) {
            $label = (string) ( $row['option_name'] ?? $row['meta_key'] ?? $row['name'] ?? '' );
            foreach ( $row as $col => &$v ) {
                if ( in_array( strtolower( (string) $col ), self::SECRET_COL, true ) ) { $v = '[redacted]'; continue; }
                if ( in_array( $col, [ 'option_value', 'meta_value', 'value' ], true ) && $label !== '' && preg_match( self::SECRET_RX, $label ) ) {
                    $v = '[redacted]';
                }
            }
        }
        return $rows;
    }

    private static function redact_value( $value ) {
        if ( ! is_array( $value ) ) return $value;
        foreach ( $value as $k => $v ) {
            $value[ $k ] = ( is_string( $k ) && preg_match( self::SECRET_RX, $k ) ) ? '[redacted]' : self::redact_value( $v );
        }
        return $value;
    }

    /** Plain-text table, cells cut at 200 characters. */
    private static function table( array $rows ): string {
        if ( ! $rows ) return '(no rows)';
        $cols = array_keys( $rows[0] );
        $out  = [ implode( ' | ', $cols ) ];
        foreach ( $rows as $r ) {
            $cells = [];
            foreach ( $cols as $c ) {
                $v = $r[ $c ] ?? 'NULL';
                $v = str_replace( [ "\r", "\n", '|' ], [ ' ', ' ', '¦' ], (string) $v );
                $cells[] = mb_strlen( $v ) > 200 ? mb_substr( $v, 0, 200 ) . '…' : $v;
            }
            $out[] = implode( ' | ', $cells );
        }
        return implode( "\n", $out );
    }
}
