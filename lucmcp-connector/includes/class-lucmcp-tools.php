<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * All MCP tool definitions + dispatcher.
 *
 * Tools exposed to Claude Code:
 *
 *  FILE OPS
 *   lucwp_read_file        – read a file relative to ABSPATH
 *   lucwp_write_file       – write/create a file (auto-backup)
 *   lucwp_list_dir         – list directory contents
 *   lucwp_search_files     – search file contents (text/regex, by extension)
 *
 *  CSS
 *   lucwp_css_search       – fast CSS selector/property/regex search
 *
 *  GIT
 *   lucwp_git_status       – git status
 *   lucwp_git_diff         – git diff (optionally a specific file)
 *   lucwp_git_commit       – stage + commit (message required)
 *   lucwp_git_push         – git push
 *   lucwp_git_log          – recent commits
 *   lucwp_git_branch       – create / switch branch
 *
 *  WP INFO
 *   lucwp_wp_info          – active theme, plugins, WP version, site URL
 *   lucwp_active_theme     – active theme root path
 */
class LucMCP_Tools {

    // ── Definitions (what Claude Code sees) ──────────────────────────────────

    public static function definitions(): array {
        return [
            // --- File ops ---
            [
                'name'        => 'lucwp_read_file',
                'description' => 'Read the contents of a file on the WordPress server. Path is relative to ABSPATH (e.g. wp-content/themes/mytheme/style.css).',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'path'       => [ 'type' => 'string', 'description' => 'Relative path from ABSPATH' ],
                        'start_line' => [ 'type' => 'integer', 'description' => 'Start line (1-based, optional)' ],
                        'end_line'   => [ 'type' => 'integer', 'description' => 'End line (1-based, optional)' ],
                    ],
                    'required' => [ 'path' ],
                ],
            ],
            [
                'name'        => 'lucwp_write_file',
                'description' => 'Write (create or overwrite) a file on the WordPress server. A .bak backup is created automatically. Path relative to ABSPATH.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'path'    => [ 'type' => 'string', 'description' => 'Relative path from ABSPATH' ],
                        'content' => [ 'type' => 'string', 'description' => 'Full file content to write' ],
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
                        'path'      => [ 'type' => 'string', 'description' => 'Relative path from ABSPATH (empty = root)' ],
                        'recursive' => [ 'type' => 'boolean', 'description' => 'Recurse into subdirectories (default false)' ],
                        'ext'       => [ 'type' => 'string', 'description' => 'Filter by extension e.g. "css" or "php"' ],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name'        => 'lucwp_search_files',
                'description' => 'Search file contents for a text string or regex across the WP directory. Returns matching file paths + line numbers.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'query'     => [ 'type' => 'string', 'description' => 'Search string or regex' ],
                        'path'      => [ 'type' => 'string', 'description' => 'Directory to search (relative to ABSPATH, default: whole WP root)' ],
                        'ext'       => [ 'type' => 'string', 'description' => 'File extension to limit search (e.g. "php", "css", "js")' ],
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
                        'file'   => [ 'type' => 'string', 'description' => 'Specific file (relative to ABSPATH) — optional' ],
                        'staged' => [ 'type' => 'boolean', 'description' => 'Show staged diff (git diff --cached)' ],
                    ],
                ],
            ],
            [
                'name'        => 'lucwp_git_commit',
                'description' => 'Stage all changes (git add -A) and commit with a message.',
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
                        'name'   => [ 'type' => 'string', 'description' => 'Branch name' ],
                        'create' => [ 'type' => 'boolean', 'description' => 'Create branch if it does not exist (default false)' ],
                    ],
                    'required' => [ 'name' ],
                ],
            ],
            // --- WP info ---
            [
                'name'        => 'lucwp_wp_info',
                'description' => 'Return WordPress site info: version, site URL, active theme, active plugins, PHP version, WP root path.',
                'inputSchema' => [ 'type' => 'object', 'properties' => [] ],
            ],
            [
                'name'        => 'lucwp_active_theme',
                'description' => 'Return the absolute path to the active theme directory (useful for scoping file operations).',
                'inputSchema' => [ 'type' => 'object', 'properties' => [] ],
            ],
        ];
    }

    // ── Dispatcher ────────────────────────────────────────────────────────────

    public static function dispatch( string $name, array $args ): mixed {
        return match ( $name ) {
            'lucwp_read_file'    => self::read_file( $args ),
            'lucwp_write_file'   => self::write_file( $args ),
            'lucwp_list_dir'     => self::list_dir( $args ),
            'lucwp_search_files' => self::search_files( $args ),
            'lucwp_css_search'   => LucMCP_CSS::search( $args['query'] ?? '', $args['scope'] ?? 'both', $args['mode'] ?? 'contains' ),
            'lucwp_git_status'   => LucMCP_Git::status( $args ),
            'lucwp_git_diff'     => LucMCP_Git::diff( $args ),
            'lucwp_git_commit'   => LucMCP_Git::commit( $args ),
            'lucwp_git_push'     => LucMCP_Git::push( $args ),
            'lucwp_git_log'      => LucMCP_Git::log( $args ),
            'lucwp_git_branch'   => LucMCP_Git::branch( $args ),
            'lucwp_wp_info'      => self::wp_info(),
            'lucwp_active_theme' => self::active_theme(),
            default              => throw new \Exception( "Unknown tool: $name" ),
        };
    }

    // ── File ops ──────────────────────────────────────────────────────────────

    private static function resolve( string $rel ): string {
        // Strip leading slash, prevent path traversal
        $rel  = ltrim( $rel, '/\\' );
        $abs  = realpath( ABSPATH . $rel );
        $root = realpath( ABSPATH );

        if ( $abs === false ) {
            // File doesn't exist yet (write path)
            $abs = ABSPATH . $rel;
        }

        // Security: must stay inside ABSPATH
        if ( strpos( $abs, $root ) !== 0 ) {
            throw new \Exception( "Path traversal blocked: $rel" );
        }

        return $abs;
    }

    private static function read_file( array $args ): string {
        $path = self::resolve( $args['path'] );
        if ( ! is_file( $path ) ) throw new \Exception( "File not found: {$args['path']}" );

        $lines = file( $path, FILE_IGNORE_NEW_LINES );
        if ( $lines === false ) throw new \Exception( "Cannot read file: {$args['path']}" );

        $start = isset( $args['start_line'] ) ? max( 1, (int) $args['start_line'] ) - 1 : 0;
        $end   = isset( $args['end_line'] )   ? min( count( $lines ), (int) $args['end_line'] ) : count( $lines );

        $slice = array_slice( $lines, $start, $end - $start );

        // Return with line numbers
        $out = [];
        foreach ( $slice as $i => $line ) {
            $out[] = sprintf( '%5d  %s', $start + $i + 1, $line );
        }

        return implode( "\n", $out );
    }

    private static function write_file( array $args ): string {
        self::check_write_enabled();
        $path    = self::resolve( $args['path'] );
        $content = $args['content'] ?? '';

        // Backup existing file
        if ( is_file( $path ) ) {
            copy( $path, $path . '.bak' );
        }

        // Create directories if needed
        $dir = dirname( $path );
        if ( ! is_dir( $dir ) ) {
            wp_mkdir_p( $dir );
        }

        $bytes = file_put_contents( $path, $content );
        if ( $bytes === false ) throw new \Exception( "Write failed: {$args['path']}" );

        return "Written $bytes bytes to {$args['path']} (backup: {$args['path']}.bak)";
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
            $rel = str_replace( $base . DIRECTORY_SEPARATOR, '', $abs );

            if ( is_dir( $abs ) ) {
                if ( in_array( $item, $skip, true ) ) continue;
                $out[] = str_repeat( '  ', $depth ) . "📁 $item/";
                if ( $recursive ) {
                    self::scan_dir( $base, $abs, true, $ext, $out, $depth + 1 );
                }
            } else {
                if ( $ext && strtolower( pathinfo( $item, PATHINFO_EXTENSION ) ) !== $ext ) continue;
                $size  = filesize( $abs );
                $out[] = str_repeat( '  ', $depth ) . "  $item  (" . self::human_size( $size ) . ")";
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

        $files   = [];
        self::collect_files( $base, $files, $ext );

        $pattern = $is_regex
            ? '/' . $query . '/i'
            : null;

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
                    $relpath = str_replace( realpath( ABSPATH ) . DIRECTORY_SEPARATOR, '', $file );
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

    private static function check_write_enabled(): void {
        if ( ! get_option( 'lucmcp_allow_write', false ) ) {
            throw new \Exception( 'Write operations are disabled. Enable them in LucMCP settings.' );
        }
    }

    private static function human_size( int $bytes ): string {
        if ( $bytes < 1024 ) return "$bytes B";
        if ( $bytes < 1048576 ) return round( $bytes / 1024, 1 ) . ' KB';
        return round( $bytes / 1048576, 1 ) . ' MB';
    }
}
