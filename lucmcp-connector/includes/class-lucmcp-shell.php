<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Runs shell commands for git, grep and php -l.
 *
 * Uses exec() when allowed, otherwise proc_open() (many shared hosts disable
 * exec but keep proc_open). Commands get a time limit through `timeout` when
 * the binary exists. Callers must escape every argument themselves.
 */
class LucMCP_Shell {

    private static $method = null;

    private static function disabled( string $fn ): bool {
        if ( ! function_exists( $fn ) ) return true;
        $list = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
        return in_array( $fn, $list, true );
    }

    /** 'exec', 'proc_open' or '' when no shell is available. */
    public static function method(): string {
        if ( self::$method === null ) {
            if ( ! self::disabled( 'exec' ) ) {
                self::$method = 'exec';
            } elseif ( ! self::disabled( 'proc_open' ) ) {
                self::$method = 'proc_open';
            } else {
                self::$method = '';
            }
        }
        return self::$method;
    }

    public static function available(): bool {
        return self::method() !== '';
    }

    /** Path of a binary in PATH, or '' (cached per request). */
    public static function which( string $bin ): string {
        static $cache = [];
        if ( isset( $cache[ $bin ] ) ) return $cache[ $bin ];
        if ( ! self::available() || ! preg_match( '/^[a-z0-9._-]+$/i', $bin ) ) return $cache[ $bin ] = '';

        foreach ( explode( PATH_SEPARATOR, (string) getenv( 'PATH' ) ?: '/usr/local/bin:/usr/bin:/bin' ) as $dir ) {
            $p = rtrim( $dir, '/' ) . '/' . $bin;
            if ( @is_file( $p ) && @is_executable( $p ) ) return $cache[ $bin ] = $p;
        }
        return $cache[ $bin ] = '';
    }

    /**
     * Run an already-escaped command line.
     *
     * @return array{output:string,code:int,timed_out:bool}
     */
    public static function run( string $cmd, string $cwd = '', int $timeout = 20, int $max_bytes = 2097152 ): array {
        $method = self::method();
        if ( $method === '' ) {
            throw new \Exception( 'Shell commands are disabled by the hosting provider (exec and proc_open).' );
        }

        $t = self::which( 'timeout' );
        if ( $t !== '' && $timeout > 0 ) {
            $cmd = escapeshellarg( $t ) . ' ' . (int) $timeout . ' ' . $cmd;
        }

        if ( $method === 'exec' ) {
            $prev = getcwd();
            if ( $cwd !== '' ) chdir( $cwd );
            $out  = [];
            $code = 0;
            exec( $cmd . ' 2>&1', $out, $code );
            if ( $cwd !== '' && $prev ) chdir( $prev );
            $output = implode( "\n", $out );
        } else {
            $proc = proc_open(
                $cmd . ' 2>&1',
                [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ] ],
                $pipes,
                $cwd !== '' ? $cwd : null
            );
            if ( ! is_resource( $proc ) ) {
                throw new \Exception( 'Could not start command.' );
            }
            fclose( $pipes[0] );
            $output = (string) stream_get_contents( $pipes[1], $max_bytes );
            fclose( $pipes[1] );
            $code = proc_close( $proc );
            $output = rtrim( $output, "\n" );
        }

        if ( strlen( $output ) > $max_bytes ) {
            $output = substr( $output, 0, $max_bytes ) . "\n… (output truncated)";
        }

        return [
            'output'    => $output,
            'code'      => (int) $code,
            'timed_out' => ( $t !== '' && (int) $code === 124 ),
        ];
    }
}
