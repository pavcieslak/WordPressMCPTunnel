<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Tool definitions, dispatcher, path guards and read-only file tools.
 *
 * Light vs full tools
 *   Light tools work with WordPress loaded in SHORTINIT mode (options and
 *   $wpdb only, ~50 ms). Full tools need the whole WordPress (plugins, theme,
 *   HTTP API). Entry points use needs_full_wp() to load only what is needed.
 *
 * Writes live in LucMCP_Edit, git in LucMCP_Git, cache in LucMCP_Cache.
 */
class LucMCP_Tools {

    // ── Protected paths — never writable ─────────────────────────────────────
    // Entries without "/" match the file name anywhere ("*" = name prefix).
    // Entries ending in "/" match a directory prefix from the WP root.

    private static $protected = [
        'wp-config.php',
        'wp-config-sample.php',
        '.htaccess',
        'wp-includes/',
        'wp-admin/includes/',
        'wp-admin/load-scripts.php',
        'wp-admin/load-styles.php',
        '.user.ini',
        'php.ini',
        '.git/',
    ];

    // ── Secret paths — never readable or searchable ──────────────────────────

    private static $secret = [
        'wp-config*',
        '.env*',
        '.htpasswd',
        '.user.ini',
        'php.ini',
        '.git/',
    ];

    const MAX_READ_LINES  = 600;
    const MAX_READ_BYTES  = 200000;
    const MAX_LIST        = 500;
    const SEARCH_SECONDS  = 8;
    const MAX_BATCH       = 20;

    public static function needs_full_wp( string $tool, array $args = [] ): bool {
        require_once __DIR__ . '/class-lucmcp-full-wp-tools.php';
        return LucMCP_Full_WP_Tools::needed( $tool, $args );
    }

    // ── Definitions ───────────────────────────────────────────────────────────

    private static function obj( array $props, array $required = [] ): array {
        $s = [ 'type' => 'object', 'properties' => $props ?: new stdClass() ];
        if ( $required ) $s['required'] = $required;
        return $s;
    }

    private static function tool( string $name, string $desc, array $schema, bool $read_only, bool $destructive = false ): array {
        return [
            'name'        => $name,
            'description' => $desc,
            'inputSchema' => $schema,
            'annotations' => [
                'readOnlyHint'    => $read_only,
                'destructiveHint' => $destructive,
            ],
        ];
    }

    public static function definitions(): array {
        $path   = [ 'type' => 'string', 'description' => 'Path relative to the WordPress root, e.g. wp-content/themes/mytheme/style.css' ];
        $sha    = [ 'type' => 'string', 'description' => 'Optional sha1 from wpmcp_read_file. The write is refused if the file changed since.' ];
        $dry    = [ 'type' => 'boolean', 'description' => 'Preview the diff without writing' ];
        $health = [ 'type' => 'boolean', 'description' => 'PHP files only: request the site after saving and roll back automatically on a fatal error (default true)' ];

        return [
            // --- Read ---
            self::tool( 'wpmcp_read_file',
                'Read a file with line numbers. The first line shows sha1 and total lines; pass the sha1 as expected_sha1 when editing. Long files are cut at ' . self::MAX_READ_LINES . ' lines: continue with start_line. Secret files (wp-config*, .env*, .htpasswd, .git/) are blocked.',
                self::obj( [
                    'path'       => $path,
                    'start_line' => [ 'type' => 'integer', 'description' => 'First line (1-based)' ],
                    'end_line'   => [ 'type' => 'integer', 'description' => 'Last line (1-based)' ],
                ], [ 'path' ] ), true ),

            self::tool( 'wpmcp_list_dir',
                'List files and folders. Max ' . self::MAX_LIST . ' entries.',
                self::obj( [
                    'path'      => [ 'type' => 'string',  'description' => 'Folder relative to the WordPress root (empty = root)' ],
                    'recursive' => [ 'type' => 'boolean', 'description' => 'Include subfolders (max depth 8)' ],
                    'ext'       => [ 'type' => 'string',  'description' => 'Only this extension, e.g. "php"' ],
                ] ), true ),

            self::tool( 'wpmcp_search_files',
                'Search file contents (text or regex). Default folder: the active theme; pass path "/" for the whole site. Uses grep when the host allows it, otherwise a time-limited PHP scan.',
                self::obj( [
                    'query'     => [ 'type' => 'string',  'description' => 'Text or regex' ],
                    'path'      => [ 'type' => 'string',  'description' => 'Folder relative to the root. Default: active theme. "/" = whole site' ],
                    'ext'       => [ 'type' => 'string',  'description' => 'Only this extension, e.g. "php"' ],
                    'is_regex'  => [ 'type' => 'boolean', 'description' => 'Treat query as a regex' ],
                    'max_files' => [ 'type' => 'integer', 'description' => 'Max matching files (default 50)' ],
                ], [ 'query' ] ), true ),

            self::tool( 'wpmcp_css_search',
                'Search CSS files for a selector, property, value or regex.',
                self::obj( [
                    'query' => [ 'type' => 'string', 'description' => 'Selector, property, value or regex' ],
                    'mode'  => [ 'type' => 'string', 'enum' => [ 'contains', 'selector', 'property', 'regex' ] ],
                    'scope' => [ 'type' => 'string', 'enum' => [ 'both', 'theme', 'wp' ], 'description' => 'theme = themes + plugins, wp = core' ],
                ], [ 'query' ] ), true ),

            // --- Edit ---
            self::tool( 'wpmcp_search_replace',
                'Preferred edit tool. Replace an exact text block (must be unique unless replace_all). Returns a diff. Backup, atomic write, PHP syntax check and auto-rollback included.',
                self::obj( [
                    'path'          => $path,
                    'old_text'      => [ 'type' => 'string', 'description' => 'Exact text to replace, copied from wpmcp_read_file without line numbers' ],
                    'new_text'      => [ 'type' => 'string', 'description' => 'Replacement text' ],
                    'replace_all'   => [ 'type' => 'boolean', 'description' => 'Replace every occurrence' ],
                    'expected_sha1' => $sha,
                    'dry_run'       => $dry,
                    'health_check'  => $health,
                ], [ 'path', 'old_text', 'new_text' ] ), false, true ),

            self::tool( 'wpmcp_patch_file',
                'Replace a line range. Prefer wpmcp_search_replace. Returns a diff.',
                self::obj( [
                    'path'          => $path,
                    'start_line'    => [ 'type' => 'integer', 'description' => 'First line to replace (1-based)' ],
                    'end_line'      => [ 'type' => 'integer', 'description' => 'Last line to replace (inclusive)' ],
                    'content'       => [ 'type' => 'string',  'description' => 'New content for the range' ],
                    'expected_sha1' => $sha,
                    'dry_run'       => $dry,
                    'health_check'  => $health,
                ], [ 'path', 'start_line', 'end_line', 'content' ] ), false, true ),

            self::tool( 'wpmcp_write_file',
                'Create or overwrite a whole file. Returns a diff.',
                self::obj( [
                    'path'          => $path,
                    'content'       => [ 'type' => 'string', 'description' => 'Full file content' ],
                    'expected_sha1' => $sha,
                    'dry_run'       => $dry,
                    'health_check'  => $health,
                ], [ 'path', 'content' ] ), false, true ),

            self::tool( 'wpmcp_list_backups',
                'List backups of a file, newest first.',
                self::obj( [ 'path' => $path ], [ 'path' ] ), true ),

            self::tool( 'wpmcp_restore_backup',
                'Restore a file from a backup (default: newest). The current version is backed up first.',
                self::obj( [
                    'path'         => $path,
                    'backup'       => [ 'type' => 'string', 'description' => 'Backup file name from wpmcp_list_backups (default: newest)' ],
                    'dry_run'      => $dry,
                    'health_check' => $health,
                ], [ 'path' ] ), false, true ),

            // --- Batch ---
            self::tool( 'wpmcp_batch',
                'Run up to ' . self::MAX_BATCH . ' tool calls in one request, in order (e.g. read several files, or several edits). Each result is reported separately. stop_on_error stops at the first failure.',
                self::obj( [
                    'calls' => [
                        'type'  => 'array',
                        'items' => self::obj( [
                            'tool'      => [ 'type' => 'string', 'description' => 'Tool name, e.g. wpmcp_read_file' ],
                            'arguments' => [ 'type' => 'object', 'description' => 'Arguments for that tool' ],
                        ], [ 'tool' ] ),
                    ],
                    'stop_on_error' => [ 'type' => 'boolean', 'description' => 'Stop at the first error (default false)' ],
                ], [ 'calls' ] ), false, true ),

            // --- Site ---
            self::tool( 'wpmcp_cache_flush',
                'Clear caches: OPcache, LiteSpeed Cache, Elementor CSS, WordPress object cache.',
                self::obj( [
                    'targets' => [
                        'type'  => 'array',
                        'items' => [ 'type' => 'string', 'enum' => [ 'all', 'opcache', 'litespeed', 'elementor', 'object' ] ],
                        'description' => 'Default: all',
                    ],
                ] ), false ),

            self::tool( 'wpmcp_wp_info',
                'WordPress version, site URL, active theme, active plugins, PHP version, shell availability.',
                self::obj( [] ), true ),

            self::tool( 'wpmcp_active_theme',
                'Active theme folder, relative to the WordPress root.',
                self::obj( [] ), true ),

            // --- Site administration ---
            self::tool( 'wpmcp_site_health',
                'One-call site check: issues found, versions, pending updates, debug.log errors (24 h), cron, database size, autoload size, disk space.',
                self::obj( [] ), true ),

            self::tool( 'wpmcp_debug_log',
                'Last lines of debug.log / PHP error log, optionally filtered.',
                self::obj( [
                    'lines'    => [ 'type' => 'integer', 'description' => 'Lines to return (default 50, max 500)' ],
                    'level'    => [ 'type' => 'string', 'enum' => [ 'all', 'fatal', 'error', 'warning', 'notice', 'deprecated' ] ],
                    'contains' => [ 'type' => 'string', 'description' => 'Only lines containing this text, e.g. a plugin folder' ],
                ] ), true ),

            self::tool( 'wpmcp_cron_list', 'WP-Cron events with next run; flags overdue ones.',
                self::obj( [ 'overdue_only' => [ 'type' => 'boolean' ] ] ), true ),

            self::tool( 'wpmcp_admins', 'Administrator accounts (login, name, email, registered).',
                self::obj( [] ), true ),

            self::tool( 'wpmcp_core_verify', 'Compare WordPress core files with official checksums; lists modified, missing and unknown PHP files (malware check).',
                self::obj( [] ), true ),

            self::tool( 'wpmcp_extensions_list', 'Installed plugins and themes with versions, active state and available updates.',
                self::obj( [
                    'type'    => [ 'type' => 'string', 'enum' => [ 'all', 'plugins', 'themes' ] ],
                    'refresh' => [ 'type' => 'boolean', 'description' => 'Ask wordpress.org for updates first (slower)' ],
                ] ), true ),

            self::tool( 'wpmcp_extensions_update',
                'Update plugins or themes. Each one is copied to the backup area first; if the site breaks after the update it is restored automatically.',
                self::obj( [
                    'type'  => [ 'type' => 'string', 'enum' => [ 'plugin', 'theme' ] ],
                    'items' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Plugin files (akismet/akismet.php) or theme slugs, or ["all"]' ],
                ], [ 'items' ] ), false, true ),

            self::tool( 'wpmcp_plugin_toggle', 'Activate or deactivate a plugin; reverted automatically if the site breaks.',
                self::obj( [
                    'plugin' => [ 'type' => 'string', 'description' => 'Plugin file, e.g. akismet/akismet.php' ],
                    'active' => [ 'type' => 'boolean' ],
                ], [ 'plugin', 'active' ] ), false, true ),

            // --- Database ---
            self::tool( 'wpmcp_db_query',
                'Read-only SQL (SELECT, SHOW, DESCRIBE, EXPLAIN) in a READ ONLY transaction. Use {prefix} for the table prefix. Secrets are redacted.',
                self::obj( [
                    'sql'   => [ 'type' => 'string', 'description' => 'e.g. SELECT ID, post_title FROM {prefix}posts WHERE post_status = \'publish\'' ],
                    'limit' => [ 'type' => 'integer', 'description' => 'Max rows (default 50, max 200)' ],
                ], [ 'sql' ] ), true ),

            self::tool( 'wpmcp_option_get', 'Read an option (or many with % wildcard). Secrets are redacted.',
                self::obj( [ 'name' => [ 'type' => 'string', 'description' => 'Option name, or pattern like woocommerce_%' ] ], [ 'name' ] ), true ),

            self::tool( 'wpmcp_option_set', 'Create or update an option. Saves an undo file. siteurl/home/admin_email need confirm: true.',
                self::obj( [
                    'name'     => [ 'type' => 'string' ],
                    'value'    => [ 'description' => 'New value (string, number, boolean, or JSON with json: true)' ],
                    'json'     => [ 'type' => 'boolean', 'description' => 'value is a JSON string to decode into an array' ],
                    'autoload' => [ 'type' => 'boolean' ],
                    'confirm'  => [ 'type' => 'boolean' ],
                ], [ 'name', 'value' ] ), false, true ),

            self::tool( 'wpmcp_db_search_replace',
                'Search and replace in the database, safe for serialized and JSON (Elementor) data. Dry run by default; set dry_run: false to apply (saves an undo file). Excludes users, usermeta, guid and transients.',
                self::obj( [
                    'search'  => [ 'type' => 'string' ],
                    'replace' => [ 'type' => 'string' ],
                    'tables'  => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Without prefix. Default: posts, postmeta, options, termmeta, comments, commentmeta' ],
                    'dry_run' => [ 'type' => 'boolean', 'description' => 'Default true' ],
                ], [ 'search', 'replace' ] ), false, true ),

            self::tool( 'wpmcp_db_undo', 'List undo files, or apply one (reverts an option change or a search & replace).',
                self::obj( [ 'file' => [ 'type' => 'string', 'description' => 'Undo file name; omit to list' ] ] ), false, true ),

            // --- Git ---
            self::tool( 'wpmcp_git_status', 'git status.',
                self::obj( [ 'path' => [ 'type' => 'string', 'description' => 'Repo folder relative to the root (default: root)' ] ] ), true ),

            self::tool( 'wpmcp_git_diff', 'git diff, optionally for one file.',
                self::obj( [
                    'file'   => [ 'type' => 'string',  'description' => 'File relative to the root' ],
                    'staged' => [ 'type' => 'boolean', 'description' => 'Staged changes (--cached)' ],
                ] ), true ),

            self::tool( 'wpmcp_git_log', 'Recent commits.',
                self::obj( [ 'count' => [ 'type' => 'integer', 'description' => 'Number of commits (default 10, max 200)' ] ] ), true ),

            self::tool( 'wpmcp_git_pull', 'git pull --ff-only.',
                self::obj( self::git_remote_props( 'Branch to pull (default: current)' ) ), false ),

            self::tool( 'wpmcp_git_commit', 'Stage and commit. Without paths, stages everything.',
                self::obj( [
                    'message' => [ 'type' => 'string', 'description' => 'Commit message' ],
                    'paths'   => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Paths to stage (relative to the root)' ],
                ], [ 'message' ] ), false ),

            self::tool( 'wpmcp_git_push', 'git push.',
                self::obj( self::git_remote_props( 'Branch (default: current)' ) ), false ),

            self::tool( 'wpmcp_git_branch', 'Create or switch branch.',
                self::obj( [
                    'name'   => [ 'type' => 'string',  'description' => 'Branch name' ],
                    'create' => [ 'type' => 'boolean', 'description' => 'Create it' ],
                ], [ 'name' ] ), false ),

            self::tool( 'wpmcp_git_init', 'Initialise a repo (safe on an existing repo) and optionally set origin.',
                self::obj( [
                    'path'       => [ 'type' => 'string', 'description' => 'Folder relative to the root (default: root)' ],
                    'remote_url' => [ 'type' => 'string', 'description' => 'Origin URL without credentials' ],
                    'branch'     => [ 'type' => 'string', 'description' => 'Default branch (default: main)' ],
                ] ), false ),

            self::tool( 'wpmcp_git_remote_setup', 'Set origin to a clean URL (no credentials stored). Pass `pat` to pull/push per call.',
                self::obj( [
                    'repo_url' => [ 'type' => 'string', 'description' => 'Repo URL without credentials' ],
                    'username' => [ 'type' => 'string', 'description' => 'Username (shown in admin only)' ],
                ], [ 'repo_url' ] ), false ),
        ];
    }

    private static function git_remote_props( string $branch_desc ): array {
        return [
            'remote'   => [ 'type' => 'string', 'description' => 'Remote (default: origin)' ],
            'branch'   => [ 'type' => 'string', 'description' => $branch_desc ],
            'pat'      => [ 'type' => 'string', 'description' => 'Optional token for this call only (never stored)' ],
            'username' => [ 'type' => 'string', 'description' => 'Optional token username (default: x-access-token)' ],
        ];
    }

    // ── Dispatcher ────────────────────────────────────────────────────────────

    public static function dispatch( string $name, array $args ) {
        switch ( $name ) {
            case 'wpmcp_read_file':        return self::read_file( $args );
            case 'wpmcp_list_dir':         return self::list_dir( $args );
            case 'wpmcp_search_files':     return self::search_files( $args );
            case 'wpmcp_css_search':       return LucMCP_CSS::search( (string) ( $args['query'] ?? '' ), (string) ( $args['scope'] ?? 'both' ), (string) ( $args['mode'] ?? 'contains' ) );
            case 'wpmcp_search_replace':   return LucMCP_Edit::search_replace( $args );
            case 'wpmcp_patch_file':       return LucMCP_Edit::patch_lines( $args );
            case 'wpmcp_write_file':       return LucMCP_Edit::write( $args );
            case 'wpmcp_list_backups':     return LucMCP_Edit::list_backups( $args );
            case 'wpmcp_restore_backup':   return LucMCP_Edit::restore( $args );
            case 'wpmcp_batch':            return self::batch( $args );
            case 'wpmcp_cache_flush':      return LucMCP_Cache::flush( $args );
            case 'wpmcp_wp_info':          return self::wp_info();
            case 'wpmcp_active_theme':     return self::relative( self::active_theme_dir() );
            case 'wpmcp_site_health':      return LucMCP_Site::health( $args );
            case 'wpmcp_debug_log':        return LucMCP_Site::debug_log( $args );
            case 'wpmcp_cron_list':        return LucMCP_Site::cron_list( $args );
            case 'wpmcp_admins':           return LucMCP_Site::admins();
            case 'wpmcp_core_verify':      return LucMCP_Site::core_verify();
            case 'wpmcp_extensions_list':  return LucMCP_Extensions::list( $args );
            case 'wpmcp_extensions_update':return LucMCP_Extensions::update( $args );
            case 'wpmcp_plugin_toggle':    return LucMCP_Extensions::toggle( $args );
            case 'wpmcp_db_query':         return LucMCP_DB::query( $args );
            case 'wpmcp_option_get':       return LucMCP_DB::option_get( $args );
            case 'wpmcp_option_set':       return LucMCP_DB::option_set( $args );
            case 'wpmcp_db_search_replace':return LucMCP_DB::search_replace( $args );
            case 'wpmcp_db_undo':          return LucMCP_DB::undo( $args );
            case 'wpmcp_git_status':       return LucMCP_Git::status( $args );
            case 'wpmcp_git_diff':         return LucMCP_Git::diff( $args );
            case 'wpmcp_git_pull':         return LucMCP_Git::pull( $args );
            case 'wpmcp_git_commit':       return LucMCP_Git::commit( $args );
            case 'wpmcp_git_push':         return LucMCP_Git::push( $args );
            case 'wpmcp_git_log':          return LucMCP_Git::log( $args );
            case 'wpmcp_git_branch':       return LucMCP_Git::branch( $args );
            case 'wpmcp_git_init':         return LucMCP_Git::init( $args );
            case 'wpmcp_git_remote_setup': return LucMCP_Git::remote_setup( $args );
            default:                       throw new \Exception( "Unknown tool: $name" );
        }
    }

    private static function batch( array $args ): string {
        $calls = array_values( (array) ( $args['calls'] ?? [] ) );
        if ( ! $calls ) throw new \Exception( 'calls must not be empty.' );
        if ( count( $calls ) > self::MAX_BATCH ) throw new \Exception( 'Max ' . self::MAX_BATCH . ' calls per batch.' );

        $stop = ! empty( $args['stop_on_error'] );
        $out  = [];
        $ok   = 0;

        foreach ( $calls as $i => $call ) {
            $tool = (string) ( $call['tool'] ?? '' );
            $targ = is_array( $call['arguments'] ?? null ) ? $call['arguments'] : [];
            $head = '### [' . ( $i + 1 ) . "] $tool";

            if ( $tool === 'wpmcp_batch' ) {
                $out[] = "$head\nError: nested batch is not allowed.";
                if ( $stop ) break;
                continue;
            }
            try {
                $r     = self::dispatch( $tool, $targ );
                $out[] = $head . "\n" . ( is_string( $r ) ? $r : json_encode( $r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
                $ok++;
            } catch ( \Throwable $e ) {
                $out[] = "$head\nError: " . $e->getMessage();
                if ( $stop ) break;
            }
        }

        return "$ok/" . count( $calls ) . " calls succeeded.\n\n" . implode( "\n\n", $out );
    }

    // ── Path resolution + guards ──────────────────────────────────────────────

    /** Collapse "." / ".." segments and unify separators, without touching the filesystem. */
    public static function normalize( string $path ): string {
        $path  = str_replace( '\\', '/', $path );
        $lead  = ( substr( $path, 0, 1 ) === '/' ) ? '/' : '';
        $parts = [];
        foreach ( explode( '/', $path ) as $seg ) {
            if ( $seg === '' || $seg === '.' ) continue;
            if ( $seg === '..' ) { array_pop( $parts ); continue; }
            $parts[] = $seg;
        }
        return $lead . implode( '/', $parts );
    }

    /** Normalised absolute WP root, without trailing slash. */
    public static function root(): string {
        static $root = null;
        return $root ?? ( $root = self::normalize( realpath( ABSPATH ) ?: ABSPATH ) );
    }

    /**
     * Resolve a path relative to the WP root and make sure it stays inside it.
     * Symlinks are resolved for the existing part of the path.
     */
    public static function resolve( string $rel ): string {
        if ( strpos( $rel, "\0" ) !== false ) throw new \Exception( 'Invalid path.' );

        $root = self::root();
        $abs  = self::normalize( $root . '/' . ltrim( str_replace( '\\', '/', $rel ), '/' ) );

        $real = realpath( $abs );
        if ( $real !== false ) {
            $real = self::normalize( $real );
        } else {
            $parent = $abs;
            do {
                $parent = dirname( $parent );
            } while ( strlen( $parent ) > 1 && realpath( $parent ) === false && $parent !== dirname( $parent ) );

            $rp   = realpath( $parent );
            $real = ( $rp === false ) ? $abs : self::normalize( $rp ) . substr( $abs, strlen( self::normalize( $parent ) ) );
        }

        if ( $real !== $root && strpos( $real, $root . '/' ) !== 0 ) {
            throw new \Exception( "Path outside the WordPress root blocked: $rel" );
        }
        return $real;
    }

    /** Path relative to the WP root ('' for the root itself). */
    public static function relative( string $abs ): string {
        $root = self::root();
        $abs  = self::normalize( $abs );
        return $abs === $root ? '' : substr( $abs, strlen( $root ) + 1 );
    }

    private static function match_guard( string $rel, array $list ): ?string {
        $rel  = strtolower( ltrim( self::normalize( $rel ), '/' ) );
        $base = basename( $rel );

        foreach ( $list as $guard ) {
            $g = strtolower( $guard );
            if ( substr( $g, -1 ) === '/' ) {
                if ( strpos( $rel . '/', $g ) === 0 || strpos( $rel, '/' . $g ) !== false ) return $guard;
            } elseif ( substr( $g, -1 ) === '*' ) {
                if ( strpos( $base, substr( $g, 0, -1 ) ) === 0 ) return $guard;
            } elseif ( strpos( $g, '/' ) !== false ) {
                if ( $rel === $g ) return $guard;
            } elseif ( $base === $g ) {
                return $guard;
            }
        }
        return null;
    }

    public static function check_write_enabled(): void {
        if ( ! get_option( 'lucmcp_allow_write', false ) ) {
            throw new \Exception( 'Write operations are disabled. Enable them in Tools → WP MCP Tunnel → Settings.' );
        }
    }

    /** $abs must come from resolve(). */
    public static function check_protected( string $abs ): void {
        $rel = self::relative( $abs );
        if ( self::in_backup_dir( $abs ) ) {
            throw new \Exception( "Write blocked: '$rel' is inside the backup directory." );
        }
        $guard = self::match_guard( $rel, self::$protected );
        if ( $guard !== null ) {
            throw new \Exception( "Write blocked: '$rel' is protected ($guard)." );
        }
    }

    /** $abs must come from resolve(). */
    public static function check_secret( string $abs ): void {
        $rel   = self::relative( $abs );
        $guard = self::match_guard( $rel, self::$secret );
        if ( $guard !== null ) {
            throw new \Exception( "Read blocked: '$rel' may contain secrets ($guard)." );
        }
    }

    public static function is_secret( string $abs ): bool {
        return self::match_guard( self::relative( $abs ), self::$secret ) !== null || self::in_backup_dir( $abs );
    }

    private static function in_backup_dir( string $abs ): bool {
        return (bool) preg_match( '#(^|/)lucmcp-backups(-[^/]*)?(/|$)#i', self::relative( $abs ) );
    }

    // ── Backup folder ─────────────────────────────────────────────────────────

    /**
     * One level above the WP root when writable (not web-reachable),
     * otherwise wp-content/lucmcp-backups-<random>/ with deny rules.
     */
    public static function backup_dir(): string {
        static $dir = null;
        if ( $dir !== null ) return $dir;

        $outside = dirname( self::root() ) . '/lucmcp-backups';
        if ( ( @is_dir( $outside ) || @mkdir( $outside, 0750, true ) ) && @is_writable( $outside ) ) {
            return $dir = $outside;
        }

        $key = get_option( 'lucmcp_backup_key', '' );
        if ( ! $key ) {
            $key = bin2hex( random_bytes( 10 ) );
            update_option( 'lucmcp_backup_key', $key, false );
        }

        $dir = self::normalize( WP_CONTENT_DIR ) . '/lucmcp-backups-' . $key;
        if ( ! is_dir( $dir ) ) wp_mkdir_p( $dir );
        if ( ! file_exists( "$dir/.htaccess" ) ) {
            file_put_contents( "$dir/.htaccess",
                "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
        }
        if ( ! file_exists( "$dir/index.php" ) ) file_put_contents( "$dir/index.php", "<?php\n// Silence is golden.\n" );

        return $dir;
    }

    // ── PHP syntax check ──────────────────────────────────────────────────────

    /** Kept for compatibility with older callers. */
    public static function can_exec(): bool {
        return LucMCP_Shell::available();
    }

    public static function validate_php( string $content, string $path ): void {
        if ( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) !== 'php' ) return;

        // Fast in-process parse first: catches syntax errors without a shell.
        try {
            token_get_all( $content, TOKEN_PARSE );
        } catch ( \ParseError $e ) {
            throw new \Exception( "PHP syntax error — file NOT written.\n$path line {$e->getLine()}: {$e->getMessage()}" );
        }

        // Full lint (compile errors) when a shell is available.
        if ( ! LucMCP_Shell::available() || ! defined( 'PHP_BINARY' ) || PHP_BINARY === '' ) return;
        if ( stripos( basename( PHP_BINARY ), 'php' ) === false || stripos( basename( PHP_BINARY ), 'fpm' ) !== false ) return;

        $tmp = tempnam( sys_get_temp_dir(), 'wpmcp_php_' );
        file_put_contents( $tmp, $content );
        try {
            $r = LucMCP_Shell::run( escapeshellarg( PHP_BINARY ) . ' -n -l ' . escapeshellarg( $tmp ), '', 10 );
        } finally {
            @unlink( $tmp );
        }
        if ( $r['code'] !== 0 && ! $r['timed_out'] && stripos( $r['output'], 'error' ) !== false ) {
            throw new \Exception( "PHP error — file NOT written.\n" . str_replace( $tmp, $path, $r['output'] ) );
        }
    }

    // ── Read ──────────────────────────────────────────────────────────────────

    private static function read_file( array $args ): string {
        $path = self::resolve( $args['path'] ?? '' );
        self::check_secret( $path );
        if ( ! is_file( $path ) ) throw new \Exception( "File not found: {$args['path']}" );

        $content = @file_get_contents( $path );
        if ( $content === false ) throw new \Exception( "Cannot read file: {$args['path']}" );

        $lines = explode( "\n", $content );
        if ( end( $lines ) === '' ) array_pop( $lines );
        $total = count( $lines );

        $start = isset( $args['start_line'] ) ? max( 1, (int) $args['start_line'] ) : 1;
        $end   = isset( $args['end_line'] ) ? min( $total, (int) $args['end_line'] ) : $total;
        $end   = min( $end, $start + self::MAX_READ_LINES - 1 );

        $out   = [];
        $bytes = 0;
        for ( $i = $start; $i <= $end; $i++ ) {
            $line   = rtrim( $lines[ $i - 1 ], "\r" );
            $bytes += strlen( $line );
            if ( $bytes > self::MAX_READ_BYTES ) { $end = $i - 1; break; }
            $out[] = sprintf( '%5d  %s', $i, $line );
        }

        $head = sprintf( '# %s | sha1: %s | lines: %d | %s', self::relative( $path ), sha1( $content ), $total, self::human_size( strlen( $content ) ) );
        if ( $end < $total && ( ! isset( $args['end_line'] ) || $end < (int) $args['end_line'] ) ) {
            $head .= sprintf( ' | showing %d–%d, continue with start_line=%d', $start, $end, $end + 1 );
        }
        return $head . "\n" . implode( "\n", $out );
    }

    private static function list_dir( array $args ): string {
        $rel  = (string) ( $args['path'] ?? '' );
        $base = self::resolve( $rel );
        if ( ! is_dir( $base ) ) throw new \Exception( "Not a directory: $rel" );

        $ext = isset( $args['ext'] ) ? strtolower( ltrim( (string) $args['ext'], '.' ) ) : null;
        $out = [];
        self::scan_dir( $base, ! empty( $args['recursive'] ), $ext, $out, 0 );

        if ( count( $out ) >= self::MAX_LIST ) {
            $out   = array_slice( $out, 0, self::MAX_LIST );
            $out[] = '… (list cut at ' . self::MAX_LIST . ' entries; narrow the path or use ext)';
        }
        return implode( "\n", $out ) ?: '(empty directory)';
    }

    private static function scan_dir( string $dir, bool $recursive, ?string $ext, array &$out, int $depth ): void {
        static $skip = [ 'node_modules', '.git', 'vendor', '.svn', '__pycache__' ];
        if ( $depth > 8 || count( $out ) >= self::MAX_LIST ) return;

        $items = @scandir( $dir ) ?: [];
        foreach ( $items as $item ) {
            if ( $item === '.' || $item === '..' ) continue;
            if ( count( $out ) >= self::MAX_LIST ) return;
            $abs = $dir . '/' . $item;

            if ( is_dir( $abs ) ) {
                if ( in_array( $item, $skip, true ) || stripos( $item, 'lucmcp-backups' ) === 0 ) continue;
                $out[] = str_repeat( '  ', $depth ) . "$item/";
                if ( $recursive ) self::scan_dir( $abs, true, $ext, $out, $depth + 1 );
            } else {
                if ( $ext && strtolower( pathinfo( $item, PATHINFO_EXTENSION ) ) !== $ext ) continue;
                if ( preg_match( '/\.\d{8}-\d{6}(-\d+)?\.bak$/', $item ) || strpos( $item, '.wpmcp-' ) === 0 ) continue;
                $out[] = str_repeat( '  ', $depth ) . $item . '  (' . self::human_size( (int) @filesize( $abs ) ) . ')';
            }
        }
    }

    // ── Search ────────────────────────────────────────────────────────────────

    private static function search_files( array $args ): string {
        $query    = (string) ( $args['query'] ?? '' );
        $is_regex = ! empty( $args['is_regex'] );
        $ext      = isset( $args['ext'] ) ? strtolower( ltrim( (string) $args['ext'], '.' ) ) : null;
        $max      = min( 200, max( 1, (int) ( $args['max_files'] ?? 50 ) ) );
        if ( $query === '' ) throw new \Exception( 'query must not be empty.' );
        if ( $ext !== null && ! preg_match( '/^[a-z0-9]{1,10}$/', $ext ) ) throw new \Exception( "Invalid ext: $ext" );

        $rel  = (string) ( $args['path'] ?? '' );
        $base = $rel === '' ? self::active_theme_dir() : self::resolve( $rel === '/' ? '' : $rel );
        if ( ! is_dir( $base ) ) throw new \Exception( "Not a directory: $rel" );

        $pattern = null;
        if ( $is_regex ) {
            $pattern = '~' . str_replace( '~', '\~', $query ) . '~i';
            if ( @preg_match( $pattern, '' ) === false ) throw new \Exception( "Invalid regex: $query" );
        }

        $t0      = microtime( true );
        $results = null;
        $engine  = 'php';
        $partial = false;
        if ( LucMCP_Shell::which( 'grep' ) !== '' ) {
            $results = self::grep( $base, $query, $is_regex, $ext, $max );
            if ( $results !== null ) {
                $engine  = 'grep';
                $partial = ( microtime( true ) - $t0 ) >= self::SEARCH_SECONDS - 0.3;
            }
        }
        if ( $results === null ) {
            [ $results, $partial ] = self::php_search( $base, $query, $pattern, $ext, $max );
        }

        $ms    = (int) round( ( microtime( true ) - $t0 ) * 1000 );
        $scope = '/' . self::relative( $base );
        if ( ! $results ) return "No matches for \"$query\" in $scope ($engine, {$ms} ms)." . ( $partial ? ' Time limit reached: narrow the path.' : '' );

        $out = [];
        foreach ( $results as $file => $hits ) {
            $out[] = "\n── /" . self::relative( $file ) . ' ──';
            foreach ( array_slice( $hits, 0, 10 ) as $h ) $out[] = '  ' . $h;
            if ( count( $hits ) > 10 ) $out[] = '  … (more matches in this file)';
        }

        return count( $results ) . " file(s) matched in $scope ($engine, {$ms} ms)"
            . ( count( $results ) >= $max ? ", stopped at $max files" : '' )
            . ( $partial ? ', time limit reached (partial results)' : '' )
            . '.' . implode( "\n", $out );
    }

    /** grep fast path. Returns null when grep cannot be used. */
    private static function grep( string $base, string $query, bool $is_regex, ?string $ext, int $max ): ?array {
        $grep = escapeshellarg( LucMCP_Shell::which( 'grep' ) ) . ' -rnIi --max-count=11'
            . ( $is_regex ? ' -E' : ' -F' )
            . ' --exclude-dir=node_modules --exclude-dir=.git --exclude-dir=vendor --exclude-dir=.svn --exclude-dir=' . escapeshellarg( 'lucmcp-backups*' )
            . ' --exclude=' . escapeshellarg( '*.bak' ) . ' --exclude=' . escapeshellarg( 'wp-config*' ) . ' --exclude=' . escapeshellarg( '.env*' )
            . ( $ext ? ' --include=' . escapeshellarg( '*.' . $ext ) : '' )
            . ' -e ' . escapeshellarg( $query ) . ' -- ' . escapeshellarg( $base );

        // head stops grep as soon as there are enough lines (no full-site scan
        // for a handful of results). The marker line carries grep's exit code.
        $limit = $max * 11 + 1;
        $cmd   = "sh -c " . escapeshellarg( "( $grep 2>/dev/null; echo __WPMCP_RC=\$? ) | head -n $limit" );

        try {
            $r = LucMCP_Shell::run( $cmd, '', self::SEARCH_SECONDS, 4194304 );
        } catch ( \Throwable $e ) {
            return null;
        }
        if ( preg_match( '/__WPMCP_RC=(\d+)/', $r['output'], $rc ) && (int) $rc[1] > 1 ) {
            return null; // grep error (e.g. regex it cannot parse): fall back to PHP
        }

        $results = [];
        foreach ( explode( "\n", $r['output'] ) as $line ) {
            if ( ! preg_match( '/^(.+?):(\d+):(.*)$/', $line, $m ) ) continue;
            $file = $m[1];
            if ( self::is_secret( $file ) ) continue;
            if ( ! isset( $results[ $file ] ) && count( $results ) >= $max ) break;
            $results[ $file ][] = $m[2] . ': ' . mb_substr( trim( $m[3] ), 0, 300 );
        }
        return $results;
    }

    /** @return array{0:array,1:bool} results, partial */
    private static function php_search( string $base, string $query, ?string $pattern, ?string $ext, int $max ): array {
        $deadline = microtime( true ) + self::SEARCH_SECONDS;
        $results  = [];
        $partial  = false;
        $skip     = [ 'node_modules', '.git', 'vendor', '.svn' ];

        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ),
                    function ( $c, $k, $it ) use ( $skip, $ext ) {
                        if ( $it->hasChildren() ) {
                            return ! in_array( $c->getFilename(), $skip, true ) && stripos( $c->getFilename(), 'lucmcp-backups' ) !== 0;
                        }
                        if ( ! $c->isFile() || $c->getSize() > 3 * 1024 * 1024 ) return false;
                        if ( preg_match( '/\.bak$/', $c->getFilename() ) ) return false;
                        if ( $ext && strtolower( $c->getExtension() ) !== $ext ) return false;
                        return ! self::is_secret( $c->getPathname() );
                    }
                ),
                RecursiveIteratorIterator::LEAVES_ONLY
            );

            foreach ( $it as $f ) {
                if ( microtime( true ) > $deadline ) { $partial = true; break; }
                if ( count( $results ) >= $max ) break;

                $content = @file_get_contents( $f->getPathname() );
                if ( $content === false || strpos( $content, "\0" ) !== false ) continue; // binary
                if ( $pattern === null && stripos( $content, $query ) === false ) continue;

                foreach ( explode( "\n", $content ) as $i => $line ) {
                    $hit = $pattern ? @preg_match( $pattern, $line ) : ( stripos( $line, $query ) !== false );
                    if ( $hit ) $results[ self::normalize( $f->getPathname() ) ][] = ( $i + 1 ) . ': ' . mb_substr( trim( $line ), 0, 300 );
                }
            }
        } catch ( \Throwable $e ) {
            $partial = true;
        }
        return [ $results, $partial ];
    }

    // ── Site info ─────────────────────────────────────────────────────────────

    /** Works in light mode: reads the "stylesheet" option. */
    public static function active_theme_dir(): string {
        if ( function_exists( 'get_stylesheet_directory' ) ) {
            return self::normalize( get_stylesheet_directory() );
        }
        $slug = preg_replace( '/[^A-Za-z0-9._-]/', '', (string) get_option( 'stylesheet', '' ) );
        $dir  = self::normalize( WP_CONTENT_DIR ) . '/themes/' . $slug;
        return ( $slug !== '' && is_dir( $dir ) ) ? $dir : self::normalize( WP_CONTENT_DIR ) . '/themes';
    }

    private static function wp_info(): array {
        $theme = wp_get_theme();
        return [
            'wp_version'     => get_bloginfo( 'version' ),
            'site_url'       => get_site_url(),
            'php_version'    => PHP_VERSION,
            'active_theme'   => [
                'name'      => $theme->get( 'Name' ),
                'directory' => self::relative( get_stylesheet_directory() ),
                'template'  => self::relative( get_template_directory() ),
            ],
            'active_plugins' => get_option( 'active_plugins', [] ),
            'shell'          => LucMCP_Shell::method() ?: 'none',
            'grep'           => LucMCP_Shell::which( 'grep' ) !== '',
            'write_enabled'  => (bool) get_option( 'lucmcp_allow_write', false ),
            'git_enabled'    => (bool) get_option( 'lucmcp_allow_git', false ),
            'backup_dir'     => strpos( self::backup_dir(), self::root() . '/' ) === 0 ? self::relative( self::backup_dir() ) : '(outside the web root)',
            'mcp_version'    => LUCMCP_VERSION,
        ];
    }

    public static function human_size( int $bytes ): string {
        if ( $bytes < 1024 ) return "$bytes B";
        if ( $bytes < 1048576 ) return round( $bytes / 1024, 1 ) . ' KB';
        if ( $bytes < 1073741824 ) return round( $bytes / 1048576, 1 ) . ' MB';
        if ( $bytes < 1099511627776 ) return round( $bytes / 1073741824, 1 ) . ' GB';
        return round( $bytes / 1099511627776, 1 ) . ' TB';
    }
}
