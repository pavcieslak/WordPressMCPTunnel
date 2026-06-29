<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * All MCP tool definitions + dispatcher.
 *
 * FILE OPS
 *   lucwp_read_file        – read a file (with optional line range)
 *   lucwp_patch_file       – replace a specific line range (surgical, safe)
 *   lucwp_write_file       – full file write (timestamped backup, protected paths, PHP validation)
 *   lucwp_list_dir         – list directory contents
 *   lucwp_search_files     – search file contents (text/regex, by extension)
 *
 * CSS
 *   lucwp_css_search       – fast CSS selector/property/regex search
 *
 * GIT
 *   lucwp_git_status       – git status
 *   lucwp_git_diff         – git diff (optionally a specific file)
 *   lucwp_git_pull         – git pull (fetch latest before working)
 *   lucwp_git_commit       – stage + commit (message required)
 *   lucwp_git_push         – git push
 *   lucwp_git_log          – recent commits
 *   lucwp_git_branch       – create / switch branch
 *   lucwp_git_init         – initialise repo + configure remote
 *   lucwp_git_remote_setup – add/update remote origin with PAT auth
 *
 * WP INFO
 *   lucwp_wp_info          – active theme, plugins, WP version, site URL
 *   lucwp_active_theme     – active theme root path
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
    ];

    // ── Definitions ───────────────────────────────────────────────────────────

    public static function definitions(): array {
        return [
            // --- File ops ---
            [
                'name'        => 'lucwp_read_file',
                'description' => 'Read the contents of a file on the WordPress server. Path is relative to ABSPATH (e.g. wp-content/themes/mytheme/style.css).',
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
                'name'        => 'lucwp_patch_file',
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
                'name'        => 'lucwp_write_file',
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
                'name'        => 'lucwp_list_dir',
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
                'name'        => 'lucwp_search_files',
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
                'name'        => 'lucwp_css_search',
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
                'name'        => 'lucwp_git_status',
                'description' => 'Run git status in the WordPress root (or a specified path).',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'path' => [ 'type' => 'string', 'description' => 'Repo path relative to ABSPATH (default: root)' ],
                    ],
                ],
            ],
            [
                'name'        => 'lucwp_git_diff',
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
                'name'        => 'lucwp_git_pull',
                'description' => 'Pull latest changes from the remote before working. Run this first to ensure you are not overwriting newer changes on the server.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'remote' => [ 'type' => 'string', 'description' => 'Remote name (default: origin)' ],
                        'branch' => [ 'type' => 'string', 'description' => 'Branch to pull (default: current branch)' ],
                    ],
                ],
            ],
            [
                'name'        => 'lucwp_git_commit',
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
                'name'        => 'lucwp_git_push',
                'description' => 'Push current branch to remote (origin by default).',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'remote' => [ 'type' => 'string', 'description' => 'Remote name (default: origin)' ],
                        'branch' => [ 'type' => 'string', 'description' => 'Branch name (default: current branch)' ],
                    ],
                ],
            ],
            [
                'name'        => 'lucwp_git_log',
                'description' => 'Show recent git commit log.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'count' => [ 'type' => 'integer', 'description' => 'Number of commits to show (default 10)' ],
                    ],
                ],
            ],
            [
                'name'        => 'lucwp_git_branch',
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
                'name'        => 'lucwp_git_init',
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
                'name'        => 'lucwp_git_remote_setup',
                'description' => 'Add or update the git remote origin, embedding a GitHub PAT for authenticated push/pull. The PAT is stored only in the server git config, not in WordPress options.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'repo_url' => [ 'type' => 'string', 'description' => 'GitHub repo URL, e.g. https://github.com/org/repo.git' ],
                        'pat'      => [ 'type' => 'string', 'description' => 'GitHub Personal Access Token (repo scope)' ],
                        'username' => [ 'type' => 'string', 'description' => 'GitHub username' ],
                    ],
                    'required' => [ 'repo_url', 'pat', 'username' ],
                ],
            ],
            // --- WP info ---
            [
                'name'        => 'lucwp_wp_info',
                'description' => 'Return WordPress site info: version, site URL, active theme, active plugins, PHP version, WP root path.',
                'inputSchema' => [ 'type' => 'object', 'properties' => new stdClass() ],
            ],
            [
                'name'        => 'lucwp_active_theme',
                'description' => 'Return the absolute path to the active theme directory (useful for scoping file operations).',
                'inputSchema' => [ 'type' => 'object', 'properties' => new stdClass() ],
            ],
        ];
    }

    // ── Dispatcher ────────────────────────────────────────────────────────────

    public static function dispatch( string $name, array $args ) {
        switch ( $name ) {
            case 'lucwp_read_file':        return self::read_file( $args );
            case 'lucwp_patch_file':       return self::patch_file( $args );
            case 'lucwp_write_file':       return self::write_file( $args );
            case 'lucwp_list_dir':         return self::list_dir( $args );
            case 'lucwp_search_files':     return self::search_files( $args );
            case 'lucwp_css_search':       return LucMCP_CSS::search( $args['query'] ?? '', $args['scope'] ?? 'both', $args['mode'] ?? 'contains' );
            case 'lucwp_git_status':       return LucMCP_Git::status( $args );
            case 'lucwp_git_diff':         return LucMCP_Git::diff( $args );
            case 'lucwp_git_pull':         return LucMCP_Git::pull( $args );
            case 'lucwp_git_commit':       return LucMCP_Git::commit( $args );
            case 'lucwp_git_push':         return LucMCP_Git::push( $args );
            case 'lucwp_git_log':          return LucMCP_Git::log( $args );
            case 'lucwp_git_branch':       return LucMCP_Git::branch( $args );
            case 'lucwp_git_init':         return LucMCP_Git::init( $args );
            case 'lucwp_git_remote_setup': return LucMCP_Git::remote_setup( $args );
            case 'lucwp_wp_info':          return self::wp_info();
            case 'lucwp_active_theme':     return self::active_theme();
            default:                       throw new \Exception( "Unknown tool: $name" );
        }
    }

    // ── Path resolution + protection ─────────────────────────────────────────

    public static function resolve( string $rel ): string {
        $rel  = ltrim( $rel, '/\\' );
        $root = realpath( ABSPATH );
        $abs  = realpath( ABSPATH . $rel );

        if ( $abs === false ) {
            $abs = ABSPATH . $rel;
        }

        if ( strpos( str_replace( '\\', '/', $abs ), str_replace( '\\', '/', $root ) ) !== 0 ) {
            throw new \Exception( "Path traversal blocked: $rel" );
        }

        return $abs;
    }

    private static function check_write_enabled(): void {
        if ( ! get_option( 'lucmcp_allow_write', false ) ) {
            throw new \Exception( 'Write operations are disabled. Enable them in Tools → LucMCP → Settings.' );
        }
    }

    private static function check_protected( string $rel ): void {
        $rel = ltrim( str_replace( '\\', '/', $rel ), '/' );
        foreach ( self::$protected as $guard ) {
            if ( substr( $guard, -1 ) === '/' ) {
                if ( strpos( $rel, $guard ) === 0 ) {
                    throw new \Exception( "Write blocked: '$rel' is inside a protected path ($guard)." );
                }
            } else {
                if ( $rel === $guard ) {
                    throw new \Exception( "Write blocked: '$rel' is a protected file." );
                }
            }
        }
    }

    // ── Timestamped backup (keep last 5) ─────────────────────────────────────

    private static function backup( string $abs_path ): string {
        if ( ! is_file( $abs_path ) ) return '';

        $stamp = date( 'Ymd-His' );
        $bak   = $abs_path . '.' . $stamp . '.bak';
        copy( $abs_path, $bak );

        $baks = glob( $abs_path . '.*.bak' );
        if ( $baks && count( $baks ) > 5 ) {
            sort( $baks );
            foreach ( array_slice( $baks, 0, count( $baks ) - 5 ) as $old ) {
                @unlink( $old );
            }
        }

        return $bak;
    }

    // ── PHP syntax validation ─────────────────────────────────────────────────

    private static function validate_php( string $content, string $path ): void {
        if ( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) !== 'php' ) return;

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
        $path = self::resolve( $args['path'] );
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
        self::check_protected( $args['path'] );

        $path    = self::resolve( $args['path'] );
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
        self::check_protected( $args['path'] );

        $path    = self::resolve( $args['path'] );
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
        $base = $rel ? self::resolve( $rel ) : realpath( ABSPATH );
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

        $base = $rel ? self::resolve( $rel ) : realpath( ABSPATH );
        if ( ! is_dir( $base ) ) throw new \Exception( "Not a directory: $rel" );

        $files = [];
        self::collect_files( $base, $files, $ext );

        $pattern = $is_regex ? '/' . $query . '/i' : null;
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
            $relpath = str_replace( realpath( ABSPATH ) . DIRECTORY_SEPARATOR, '/', $file );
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
                        if ( $it->hasChildren() ) return ! in_array( $c->getFilename(), $skip, true );
                        if ( ! $c->isFile() ) return false;
                        if ( preg_match( '/\.\d{8}-\d{6}\.bak$/', $c->getFilename() ) ) return false;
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
