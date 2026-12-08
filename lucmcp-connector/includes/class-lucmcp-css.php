<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class LucMCP_CSS {

    public static function search( string $query, string $scope = 'both', string $mode = 'contains' ): string {
        if ( strlen( $query ) < 2 ) throw new \Exception( 'Query too short.' );

        $dirs = [];
        if ( in_array( $scope, [ 'wp', 'both' ], true ) ) {
            $dirs[] = ABSPATH . 'wp-includes';
            $dirs[] = ABSPATH . 'wp-admin';
        }
        if ( in_array( $scope, [ 'theme', 'both' ], true ) ) {
            // Light-mode safe: theme/plugin APIs are not loaded under SHORTINIT.
            $dirs[] = function_exists( 'get_theme_root' ) ? get_theme_root() : WP_CONTENT_DIR . '/themes';
            $dirs[] = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : WP_CONTENT_DIR . '/plugins';
        }
        $dirs = array_unique( array_filter( $dirs, 'is_dir' ) );

        $files = [];
        foreach ( $dirs as $dir ) {
            self::collect( $dir, $files );
        }

        $pattern = self::build_pattern( $query, $mode );
        $results = [];

        foreach ( $files as $file ) {
            if ( filesize( $file ) > 2 * 1024 * 1024 ) continue;
            $lines = @file( $file, FILE_IGNORE_NEW_LINES );
            if ( ! $lines ) continue;

            $hits = [];
            foreach ( $lines as $i => $line ) {
                $match = $pattern
                    ? (bool) @preg_match( $pattern, $line )
                    : ( stripos( $line, $query ) !== false );

                if ( $match ) {
                    $from    = max( 0, $i - 2 );
                    $to      = min( count( $lines ) - 1, $i + 2 );
                    $context = [];
                    for ( $j = $from; $j <= $to; $j++ ) {
                        $context[] = sprintf( '%s%5d  %s', $j === $i ? '>>>' : '   ', $j + 1, $lines[ $j ] );
                    }
                    $hits[] = [ 'line' => $i + 1, 'context' => $context ];
                }
            }

            if ( $hits ) {
                $relpath   = '/' . ltrim( str_replace( realpath( ABSPATH ), '', realpath( $file ) ), DIRECTORY_SEPARATOR );
                $results[] = [ 'file' => $relpath, 'hits' => $hits ];
            }
        }

        if ( ! $results ) return "No CSS matches for: $query";

        usort( $results, function( $a, $b ) { return substr_count( $a['file'], '/' ) - substr_count( $b['file'], '/' ); } );

        $out = [ count( $results ) . ' file(s) matched "' . $query . '"' ];
        foreach ( $results as $r ) {
            $out[] = "\n── {$r['file']} ──";
            foreach ( $r['hits'] as $h ) {
                $out[] = "  Line {$h['line']}:";
                foreach ( $h['context'] as $c ) {
                    $out[] = "    $c";
                }
            }
        }

        return implode( "\n", $out );
    }

    private static function build_pattern( string $query, string $mode ): ?string {
        switch ( $mode ) {
            case 'selector': return '/' . preg_quote( $query, '/' ) . '[^{]*\{/i';
            case 'property': return '/^\s*' . preg_quote( $query, '/' ) . '\s*:/i';
            case 'regex':
                return ( @preg_match( '/' . $query . '/i', '' ) !== false ) ? '/' . $query . '/i' : null;
            default: return null;
        }
    }

    private static function collect( string $dir, array &$out ): void {
        static $skip = [ 'node_modules', '.git', 'vendor', '.svn' ];
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
                    function ( $c, $k, $it ) use ( $skip ) {
                        if ( $it->hasChildren() ) return ! in_array( $c->getFilename(), $skip, true );
                        return $c->isFile() && strtolower( $c->getExtension() ) === 'css';
                    }
                ),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ( $it as $f ) $out[] = $f->getPathname();
        } catch ( \Exception $e ) {}
    }
}
