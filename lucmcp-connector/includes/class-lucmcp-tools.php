<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * All MCP tool definitions + dispatcher.
 *
 * FILE OPS
 *   wpmcp_read_file        – read a file (with optional line range)
 *   wpmcp_patch_file       – replace a specific line range (surgical, safe)
 *   wpmcp_write_file       – full file write (timestamped backup, protected paths, PHP validation)
 *   wpmcp_list_dir         – list directory contents
 *   wpmcp_search_files     – search file contents (text/regex, by extension)
 *
 * CSS
 *   wpmcp_css_search       – fast CSS selector/property/regex search
 *
 * GIT
 *   wpmcp_git_status       – git status
 *   wpmcp_git_diff         – git diff (optionally a specific file)
 *   wpmcp_git_pull         – git pull (fetch latest before working)
 *   wpmcp_git_commit       – stage + commit (message required)
 *   wpmcp_git_push         – git push
 *   wpmcp_git_log          – recent commits
 *   wpmcp_git_branch       – create / switch branch
 *   wpmcp_git_init         – initialise repo + configure remote
 *   wpmcp_git_remote_setup – add/update remote origin with PAT auth
 *
 * WP INFO
 *   wpmcp_wp_info          – active theme, plugins, WP version, site URL
 *   wpmcp_active_theme     – active theme root path
 */
class LucMCP_Tools {

    // ── Protected paths — never writable ─────────────────────────────────────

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
    // Entries without "/" match the file name anywhere in the tree
    // ("*" at the end = file name prefix). Entries ending in "/" match a
    // directory prefix from the WP root.

    private static $secret = [
        'wp-config*',
        '.env*',
        '.htpasswd',
        '.user.ini',
        'php.ini',
        '.git/',
    ];

    // ── Definitions ───────────────────────────────────────────────────────────

    public static function definitions(): array {
        return [
            // --- File ops ---
            [
                'name'        => 'wpmcp_read_file',
                'description' => 'Read the contents of a file on the WordPress server. Path is relative to ABSPATH (e.g. wp-content/themes/mytheme/style.css). Files that may hold secrets (wp-config*, .env*, .htpasswd, .git/) are blocked.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'path'       => [ 'type' => 'string',  'description' => 'Relative path from ABSPATH' ],
                        'start_line' => [ 'type' => 'integer', 'description' => 'Start line (1-based, optional)' ],
                        'end_line'   => [ 'type' => 'integer', 'description' => 'End line (1-based, optional)' ],
                    ],
                    'required' => [ 'path' ],
                ],
            ],
            [
                'name'        => 'wpmcp_patch_file',
                'description' => 'Replace a specific line range in a file with new content. Safer than write_file — only the targeted lines change. A timestamped backup is created automatically. Path relative to ABSPATH.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'path'       => [ 'type' => 'string',  'description' => 'Relative path from ABSPATH' ],
                        'start_line' => [ 'type' => 'integer', 'description' => 'First line to replace (1-based, inclusive)' ],
                        'end_line'   => [ 'type' => 'integer', 'description' => 'Last line to replace (1-based, inclusive)' ],
                        'content'    => [ 'type' => 'string',  'description' => 'Replacement content for the line range' ],
                        'dry_run'    => [ 'type' => 'boolean', 'description' => 'If true, return the resulting file without writing (preview mode)' ],
                    ],
                    'required' => [ 'path', 'start_line', 'end_line', 'content' ],
                ],
            ],
            [
                'name'        => 'wpmcp_write_file',
                'description' => 'Write (create or overwrite) a file on the WordPress server. A timestamped backup is created automatically. Core WP files are protected. PHP files are syntax-checked before writing. Path relative to ABSPATH.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'path'    => [ 'type' => 'string',  'description' => 'Relative path from ABSPATH' ],
                        'content' => [ 'type' => 'string',  'description' => 'Full file content to write' ],
                        'dry_run' => [ 'type' => 'boolean', 'description' => 'If true, validate and return a preview without writing' ],
                    ],
                    'required' => [ 'path', 'content' ],
                ],
            ],
            [
                'name'        => 'wpmcp_list_dir',
                'description' => 'List files and subdirectories at a path. Path relative to ABSPATH.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'path'      => [ 'type' => 'string',  'description' => 'Relative path from ABSPATH (empty = root)' ],
                        'recursive' => [ 'type' => 'boolean', 'description' => 'Recurse into subdirectories (default false)' ],
                        'ext'       => [ 'type' => 'string',  'description' => 'Filter by extension e.g. "css" or "php"' ],
                    ],
                ],
            ],
            [
                'name'        => 'wpmcp_search_files',
                'description' => 'Search file contents for a text string or regex across the WP directory. Returns matching file paths + line numbers.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'query'     => [ 'type' => 'string',  'description' => 'Search string or regex' ],
                        'path'      => [ 'type' => 'string',  'description' => 'Directory to search (relative to ABSPATH, default: whole WP root)' ],
                        'ext'       => [ 'type' => 'string',  'description' => 'File extension to limit search (e.g. "php", "css", "js")' ],
                        'is_regex'  => [ 'type' => 'boolean', 'description' => 'Treat query as regex (default false)' ],
                        'max_files' => [ 'type' => 'integer', 'description' => 'Stop after N matching files (default 50)' ],
                    ],
                    'required' => [ 'query' ],
                ],
            ],
            // --- CSS ---
            [
                'name'        => 'wpmcp_css_search',
                'description' => 'Search all CSS files in the WordPress/theme/plugin directories for a selector, property, value, or regex. Returns file path, line number, and context.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'query' => [ 'type' => 'string', 'description' => 'CSS selector, property, value snippet, or regex' ],
                        'mode'  => [
                            'type'        => 'string',
                            'enum'        => [ 'contains', 'selector', 'property', 'regex' ],
                            'description' => 'Match mode: contains=anywhere, selector=before {, property=declaration name, regex=custom',
                        ],
                        'scope' => [
                            'type'        => 'string',
                            'enum'        => [ 'both', 'theme', 'wp' ],
                            'description' => 'both=everywhere, theme=themes+plugins, wp=core only',
                        ],
                    ],
                    'required' => [ 'query' ],
                ],
            ],
            // --- Git ---
            [
                'name'        => 'wpmcp_git_status',
                'description' => 'Run git status in the WordPress root (or a specified path).',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'path' => [ 'type' => 'string', 'description' => 'Repo path relative to ABSPATH (default: root)' ],
                    ],
                ],
            ],
            [
                'name'        => 'wpmcp_git_diff',
                'description' => 'Show git diff. Optionally limit to a specific file.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'file'   => [ 'type' => 'string',  'description' => 'Specific file (relative to ABSPATH) — optional' ],
                        'staged' => [ 'type' => 'boolean', 'description' => 'Show staged diff (git diff --cached)' ],
                    ],
                ],
            ],
            [
                'name'        => 'wpmcp_git_pull',
                'description' => 'Pull latest changes from the remote before working. Run this first to ensure you are not overwriting newer changes on the server.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'remote' => [ 'type' => 'string', 'description' => 'Remote name (default: origin)' ],
                        'branch' => [ 'type' => 'string', 'description' => 'Branch to pull (default: current branch)' ],
                        'pat'      => [ 'type' => 'string', 'description' => 'Optional GitHub PAT for this call only (never stored on the server)' ],
                        'username' => [ 'type' => 'string', 'description' => 'Optional username for the PAT (default: x-access-token)' ],
                    ],
                ],
            ],
            [
                'name'        => 'wpmcp_git_commit',
                'description' => 'Stage changes and commit with a message. Specify paths to stage only those files, or leave empty to stage everything.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'message' => [ 'type' => 'string', 'description' => 'Commit message' ],
                        'paths'   => [
                            'type'        => 'array',
                            'items'       => [ 'type' => 'string' ],
                            'description' => 'Specific paths to stage (relative to ABSPATH). If empty, stages everything.',
                        ],
                    ],
                    'required' => [ 'message' ],
                ],
            ],
            [
                'name'        => 'wpmcp_git_push',
                'description' => 'Push current branch to remote (origin by default).',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'remote' => [ 'type' => 'string', 'description' => 'Remote name (default: origin)' ],
                        'branch' => [ 'type' => 'string', 'description' => 'Branch name (default: current branch)' ],
                        'pat'      => [ 'type' => 'string', 'description' => 'Optional GitHub PAT for this call only (never stored on the server)' ],
                        'username' => [ 'type' => 'string', 'description' => 'Optional username for the PAT (default: x-access-token)' ],
                    ],
                ],
            ],
            [
                'name'        => 'wpmcp_git_log',
                'description' => 'Show recent git commit log.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'count' => [ 'type' => 'integer', 'description' => 'Number of commits to show (default 10)' ],
                    ],
                ],
            ],
            [
                'name'        => 'wpmcp_git_branch',
                'description' => 'Create a new branch or switch to an existing one.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'name'   => [ 'type' => 'string',  'description' => 'Branch name' ],
                        'create' => [ 'type' => 'boolean', 'description' => 'Create branch if it does not exist (default false)' ],
                    ],
                    'required' => [ 'name' ],
                ],
            ],
            [
                'name'        => 'wpmcp_git_init',
                'description' => 'Initialise a Git repository in the WordPress root (or a subdirectory) and optionally set the remote origin. Safe to run on an existing repo — it will not overwrite history.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'path'       => [ 'type' => 'string', 'description' => 'Directory to initialise (relative to ABSPATH, default: root)' ],
                        'remote_url' => [ 'type' => 'string', 'description' => 'Remote URL to set as origin (optional)' ],
                        'branch'     => [ 'type' => 'string', 'description' => 'Default branch name (default: main)' ],
                    ],
                ],
            ],
            [
                'name'        => 'wpmcp_git_remote_setup',
                'description' => 'Add or update the git remote origin with a clean URL (no credentials). Also removes a PAT embedded by older versions. For private repos, pass `pat` to wpmcp_git_pull / wpmcp_git_push per call; it is never stored.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'repo_url' => [ 'type' => 'string', 'description' => 'Repo URL without credentials, e.g. https://github.com/org/repo.git' ],
                        'username' => [ 'type' => 'string', 'description' => 'GitHub username (optional, shown in admin only)' ],
                    ],
                    'required' => [ 'repo_url' ],
                ],
            ],
            // --- WP info ---
            [
                'name'        => 'wpmcp_wp_info',
                'description' => 'Return WordPress site info: version, site URL, active theme, active plugins, PHP version, WP root path.',
                'inputSchema' => [ 'type' => 'object', 'properties' => new stdClass() ],
            ],
            [
                'name'        => 'wpmcp_active_theme',
                'description' => 'Return the absolute path to the active theme directory (useful for scoping file operations).',
                'inputSchema' => [ 'type' => 'object', 'properties' => new stdClass() ],
            ],
        ];
    }

    // ── Dispatcher ────────────────────────────────────────────────────────────

    public static function dispatch( string $name, array $args ) {
        switch ( $name ) {
            case 'wpmcp_read_file':        return self::read_file( $args );
            case 'wpmcp_patch_file':       return self::patch_file( $args );
            case 'wpmcp_write_file':       return self::write_file( $args );
            case 'wpmcp_list_dir':         return self::list_dir( $args );
            case 'wpmcp_search_files':     return self::search_files( $args );
            case 'wpmcp_css_search':       return LucMCP_CSS::search( $args['query'] ?? '', $args['scope'] ?? 'both', $args['mode'] ?? 'contains' );
            case 'wpmcp_git_status':       return LucMCP_Git::status( $args );
            case 'wpmcp_git_diff':         return LucMCP_Git::diff( $args );
            case 'wpmcp_git_pull':         return LucMCP_Git::pull( $args );
            case 'wpmcp_git_commit':       return LucMCP_Git::commit( $args );
            case 'wpmcp_git_push':         return LucMCP_Git::push( $args );
            case 'wpmcp_git_log':          return LucMCP_Git::log( $args );
            case 'wpmcp_git_branch':       return LucMCP_Git::branch( $args );
            case 'wpmcp_git_init':         return LucMCP_Git::init( $args );
            case 'wpmcp_git_remote_setup': return LucMCP_Git::remote_setup( $args );
            case 'wpmcp_wp_info':          return self::wp_info();
            case 'wpmcp_active_theme':     return self::active_theme();
            default:                       throw new \Exception( "Unknown tool: $name" );
        }
    }

    // ── Path resolution + protection ─────────────────────────────────────────

    /**
     * Collapse "." / ".." segments and unify separators, without touching
     * the filesystem (works for paths that do not exist yet).
     */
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
        return self::normalize( realpath( ABSPATH ) ?: ABSPATH );
    }

    /**
     * Resolve a path relative to the WP root and make sure it stays inside it.
     * Symlinks are resolved for the existing part of the path, so a link that
     * points outside the root is blocked too.
     */
    public static function resolve( string $rel ): string {
        if ( strpos( $rel, "\0" ) !== false ) {
            throw new \Exception( 'Invalid path.' );
        }

        $root = self::root();
        $abs  = self::normalize( $root . '/' . ltrim( str_replace( '\\', '/', $rel ), '/' ) );

        $real = realpath( $abs );
        if ( $real !== false ) {
            $real = self::normalize( $real );
        } else {
            // Path does not exist yet: resolve the nearest existing parent.
            $parent = $abs;
            do {
                $parent = dirname( $parent );
            } while ( strlen( $parent ) > 1 && realpath( $parent ) === false && $parent !== dirname( $parent ) );

            $rp   = realpath( $parent );
            $real = ( $rp === false )
                ? $abs
                : self::normalize( $rp ) . substr( $abs, strlen( self::normalize( $parent ) ) );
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

    /** Return the first guard in $list that matches $rel, or null. */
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

    private static function check_write_enabled(): void {
        if ( ! get_option( 'lucmcp_allow_write', false ) ) {
            throw new \Exception( 'Write operations are disabled. Enable them in Tools → WP MCP Tunnel → Settings.' );
        }
    }

    /** $abs must come from resolve(). */
    private static function check_protected( string $abs ): void {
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
    private static function check_secret( string $abs ): void {
        $rel   = self::relative( $abs );
        $guard = self::match_guard( $rel, self::$secret );
        if ( $guard !== null ) {
            throw new \Exception( "Read blocked: '$rel' may contain secrets ($guard)." );
        }
    }

    private static function is_secret( string $abs ): bool {
        return self::match_guard( self::relative( $abs ), self::$secret ) !== null
            || self::in_backup_dir( $abs );
    }

    /** True for anything inside wp-content/lucmcp-backups-* (no filesystem side effects). */
    private static function in_backup_dir( string $abs ): bool {
        return (bool) preg_match( '#(^|/)lucmcp-backups(-[^/]*)?(/|$)#i', self::relative( $abs ) );
    }

    // ── Timestamped backup (keep last 5), stored outside public access ──────

    /**
     * Backups go one level above the WP root when possible (not web-reachable).
     * Otherwise into wp-content/lucmcp-backups-<random>/ with deny rules.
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
            $key = wp_generate_password( 20, false );
            update_option( 'lucmcp_backup_key', $key, false );
        }

        $dir = self::normalize( WP_CONTENT_DIR ) . '/lucmcp-backups-' . $key;
        if ( ! is_dir( $dir ) ) {
            wp_mkdir_p( $dir );
        }
        if ( ! file_exists( "$dir/.htaccess" ) ) {
            file_put_contents( "$dir/.htaccess",
                "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
        }
        if ( ! file_exists( "$dir/index.php" ) ) {
            file_put_contents( "$dir/index.php", "<?php\n// Silence is golden.\n" );
        }

        return $dir;
    }

    private static function backup( string $abs_path ): string {
        if ( ! is_file( $abs_path ) ) return '';

        $dir   = self::backup_dir();
        $name  = str_replace( '/', '__', self::relative( $abs_path ) );
        $stamp = date( 'Ymd-His' );
        $bak   = "$dir/$name.$stamp.bak";

        if ( ! @copy( $abs_path, $bak ) ) {
            throw new \Exception( 'Backup failed — file NOT written. Check that the backup directory is writable.' );
        }

        $baks = glob( "$dir/" . addcslashes( $name, '*?[]' ) . '.*.bak' );
        if ( $baks && count( $baks ) > 5 ) {
            sort( $baks );
            foreach ( array_slice( $baks, 0, count( $baks ) - 5 ) as $old ) {
                @unlink( $old );
            }
        }

        return $bak;
    }

    // ── PHP syntax validation ─────────────────────────────────────────────────

    public static function can_exec(): bool {
        if ( ! function_exists( 'exec' ) ) return false;
        $disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
        return ! in_array( 'exec', $disabled, true );
    }

    private static function validate_php( string $content, string $path ): void {
        if ( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) !== 'php' ) return;

        // Without exec(): parse in-process (catches syntax errors only).
        if ( ! self::can_exec() ) {
            try {
                token_get_all( $content, TOKEN_PARSE );
            } catch ( \ParseError $e ) {
                throw new \Exception( "PHP syntax error — file NOT written.\n$path line {$e->getLine()}: {$e->getMessage()}" );
            }
            return;
        }

        $tmp = tempnam( sys_get_temp_dir(), 'lucmcp_php_' );
        file_put_contents( $tmp, $content );

        $php  = escapeshellarg( PHP_BINARY );
        $out  = [];
        $code = 0;
        exec( "$php -l " . escapeshellarg( $tmp ) . ' 2>&1', $out, $code );
        @unlink( $tmp );

        if ( $code !== 0 ) {
            $err = str_replace( $tmp, $path, implode( ' ', $out ) );
            throw new \Exception( "PHP syntax error — file NOT written.\n$err" );
        }
    }

    // ── File ops ──────────────────────────────────────────────────────────────

    private static function read_file( array $args ): string {
        $path = self::resolve( $args['path'] ?? '' );
        self::check_secret( $path );
        if ( ! is_file( $path ) ) throw new \Exception( "File not found: {$args['path']}" );

        $lines = file( $path, FILE_IGNORE_NEW_LINES );
        if ( $lines === false ) throw new \Exception( "Cannot read file: {$args['path']}" );

        $start = isset( $args['start_line'] ) ? max( 1, (int) $args['start_line'] ) - 1 : 0;
        $end   = isset( $args['end_line'] )   ? min( count( $lines ), (int) $args['end_line'] ) : count( $lines );

        $slice = array_slice( $lines, $start, $end - $start );
        $out   = [];
        foreach ( $slice as $i => $line ) {
            $out[] = sprintf( '%5d  %s', $start + $i + 1, $line );
        }

        return implode( "\n", $out );
    }

    private static function patch_file( array $args ): string {
        self::check_write_enabled();

        $path    = self::resolve( $args['path'] ?? '' );
        self::check_protected( $path );
        if ( ! is_file( $path ) ) throw new \Exception( "File not found: {$args['path']}" );

        $start   = max( 1, (int) $args['start_line'] );
        $end     = max( $start, (int) $args['end_line'] );
        $content = $args['content'] ?? '';
        $dry_run = ! empty( $args['dry_run'] );

        $lines = file( $path );
        if ( $lines === false ) throw new \Exception( "Cannot read file: {$args['path']}" );

        $total = count( $lines );
        if ( $start > $total ) throw new \Exception( "start_line ($start) exceeds file length ($total lines)." );

        // Ensure replacement ends with newline
        $replacement = $content;
        if ( $replacement !== '' && substr( $replacement, -1 ) !== "\n" ) {
            $replacement .= "\n";
        }

        $new_lines = array_merge(
            array_slice( $lines, 0, $start - 1 ),
            [ $replacement ],
            array_slice( $lines, $end )
        );
        $new_content = implode( '', $new_lines );

        self::validate_php( $new_content, $args['path'] );

        if ( $dry_run ) {
            return "DRY RUN — nothing written.\n\nResult preview:\n" . $new_content;
        }

        $bak   = self::backup( $path );
        $bytes = file_put_contents( $path, $new_content );
        if ( $bytes === false ) throw new \Exception( "Write failed: {$args['path']}" );

        LucMCP_Auth::log( 'PATCH_FILE', [ 'path' => $args['path'], 'lines' => "$start-$end" ] );
        return "Patched {$args['path']} (lines $start–$end replaced). Backup: " . basename( $bak );
    }

    private static function write_file( array $args ): string {
        self::check_write_enabled();

        $path    = self::resolve( $args['path'] ?? '' );
        self::check_protected( $path );
        $content = $args['content'] ?? '';
        $dry_run = ! empty( $args['dry_run'] );

        self::validate_php( $content, $args['path'] );

        if ( $dry_run ) {
            return "DRY RUN — nothing written.\n\nContent preview (" . strlen( $content ) . " bytes):\n" . $content;
        }

        $bak = self::backup( $path );

        $dir = dirname( $path );
        if ( ! is_dir( $dir ) ) {
            wp_mkdir_p( $dir );
        }

        $bytes = file_put_contents( $path, $content );
        if ( $bytes === false ) throw new \Exception( "Write failed: {$args['path']}" );

        LucMCP_Auth::log( 'WRITE_FILE', [ 'path' => $args['path'], 'bytes' => $bytes ] );
        $bak_note = $bak ? ' Backup: ' . basename( $bak ) . '.' : '';
        return "Written $bytes bytes to {$args['path']}.$bak_note";
    }

    private static function list_dir( array $args ): string {
        $rel  = $args['path'] ?? '';
        $base = self::resolve( $rel );
        if ( ! is_dir( $base ) ) throw new \Exception( "Not a directory: $rel" );

        $recursive = ! empty( $args['recursive'] );
        $ext       = isset( $args['ext'] ) ? strtolower( ltrim( $args['ext'], '.' ) ) : null;

        $out = [];
        self::scan_dir( $base, $base, $recursive, $ext, $out, 0 );

        return implode( "\n", $out ) ?: '(empty directory)';
    }

    private static function scan_dir( string $base, string $dir, bool $recursive, ?string $ext, array &$out, int $depth ): void {
        static $skip = [ 'node_modules', '.git', 'vendor', '.svn', '__pycache__' ];
        if ( $depth > 8 ) return;

        $items = scandir( $dir );
        foreach ( $items as $item ) {
            if ( $item === '.' || $item === '..' ) continue;
            $abs = $dir . DIRECTORY_SEPARATOR . $item;

            if ( is_dir( $abs ) ) {
                if ( in_array( $item, $skip, true ) ) continue;
                $out[] = str_repeat( '  ', $depth ) . "📁 $item/";
                if ( $recursive ) self::scan_dir( $base, $abs, true, $ext, $out, $depth + 1 );
            } else {
                if ( $ext && strtolower( pathinfo( $item, PATHINFO_EXTENSION ) ) !== $ext ) continue;
                if ( preg_match( '/\.\d{8}-\d{6}\.bak$/', $item ) ) continue;
                $out[] = str_repeat( '  ', $depth ) . "  $item  (" . self::human_size( filesize( $abs ) ) . ")";
            }
        }
    }

    private static function search_files( array $args ): string {
        $query    = $args['query']     ?? '';
        $rel      = $args['path']      ?? '';
        $ext      = $args['ext']       ?? null;
        $is_regex = ! empty( $args['is_regex'] );
        $max      = (int) ( $args['max_files'] ?? 50 );

        $base = self::resolve( $rel );
        if ( ! is_dir( $base ) ) throw new \Exception( "Not a directory: $rel" );

        $files = [];
        self::collect_files( $base, $files, $ext );

        $pattern = $is_regex ? '~' . str_replace( '~', '\~', $query ) . '~i' : null;
        if ( $pattern !== null && @preg_match( $pattern, '' ) === false ) {
            throw new \Exception( "Invalid regex: $query" );
        }
        $results = [];

        foreach ( $files as $file ) {
            if ( count( $results ) >= $max ) break;
            $lines = @file( $file, FILE_IGNORE_NEW_LINES );
            if ( ! $lines ) continue;

            foreach ( $lines as $i => $line ) {
                $match = $pattern
                    ? (bool) @preg_match( $pattern, $line )
                    : ( stripos( $line, $query ) !== false );

                if ( $match ) {
                    $results[ $file ][] = ( $i + 1 ) . ': ' . trim( $line );
                }
            }
        }

        if ( ! $results ) return "No matches found for: $query";

        $out = [];
        foreach ( $results as $file => $hits ) {
            $relpath = '/' . self::relative( $file );
            $out[]   = "\n── $relpath ──";
            foreach ( array_slice( $hits, 0, 10 ) as $h ) {
                $out[] = "  $h";
            }
            if ( count( $hits ) > 10 ) {
                $out[] = '  … (' . ( count( $hits ) - 10 ) . ' more)';
            }
        }

        return count( $results ) . " file(s) matched.\n" . implode( "\n", $out );
    }

    private static function collect_files( string $dir, array &$out, ?string $ext ): void {
        static $skip = [ 'node_modules', '.git', 'vendor', '.svn' ];
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
                    function ( $c, $k, $it ) use ( $skip, $ext ) {
                        if ( $it->hasChildren() ) {
                            return ! in_array( $c->getFilename(), $skip, true )
                                && stripos( $c->getFilename(), 'lucmcp-backups' ) !== 0;
                        }
                        if ( ! $c->isFile() ) return false;
                        if ( preg_match( '/\.\d{8}-\d{6}\.bak$/', $c->getFilename() ) ) return false;
                        if ( self::is_secret( $c->getPathname() ) ) return false;
                        if ( $ext && strtolower( $c->getExtension() ) !== strtolower( $ext ) ) return false;
                        return $c->getSize() < 3 * 1024 * 1024;
                    }
                ),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ( $it as $f ) $out[] = $f->getPathname();
        } catch ( \Exception $e ) {}
    }

    // ── WP info ───────────────────────────────────────────────────────────────

    private static function wp_info(): array {
        $theme   = wp_get_theme();
        $plugins = get_option( 'active_plugins', [] );

        return [
            'wp_version'     => get_bloginfo( 'version' ),
            'site_url'       => get_site_url(),
            'abspath'        => ABSPATH,
            'php_version'    => PHP_VERSION,
            'active_theme'   => [
                'name'      => $theme->get( 'Name' ),
                'directory' => get_stylesheet_directory(),
                'template'  => get_template_directory(),
            ],
            'active_plugins' => $plugins,
            'mcp_version'    => LUCMCP_VERSION,
        ];
    }

    private static function active_theme(): string {
        return get_stylesheet_directory();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private static function human_size( int $bytes ): string {
        if ( $bytes < 1024 ) return "$bytes B";
        if ( $bytes < 1048576 ) return round( $bytes / 1024, 1 ) . ' KB';
        return round( $bytes / 1048576, 1 ) . ' MB';
    }
}
