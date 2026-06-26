<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class LucMCP_Git {

    private static function run( string $cmd, string $cwd = '' ): array {
        if ( ! get_option( 'lucmcp_allow_git', false ) ) {
            throw new \Exception( 'Git operations are disabled. Enable them in LucMCP settings.' );
        }

        $cwd = $cwd ?: realpath( ABSPATH );
        $git_path = get_option( 'lucmcp_git_path', 'git' );

        $escaped = escapeshellcmd( $git_path ) . ' ' . $cmd;
        $output  = [];
        $code    = 0;

        $prev = getcwd();
        chdir( $cwd );
        exec( $escaped . ' 2>&1', $output, $code );
        chdir( $prev );

        return [ 'output' => implode( "\n", $output ), 'code' => $code ];
    }

    public static function status( array $args ): string {
        $r = self::run( 'status --short --branch' );
        return $r['output'] ?: '(clean)';
    }

    public static function diff( array $args ): string {
        $staged = ! empty( $args['staged'] ) ? '--cached ' : '';
        $file   = isset( $args['file'] ) ? escapeshellarg( $args['file'] ) . ' ' : '';
        $r      = self::run( "diff {$staged}{$file}--stat --patch" );
        return $r['output'] ?: '(no diff)';
    }

    public static function commit( array $args ): string {
        $msg   = escapeshellarg( $args['message'] ?? 'chore: update via LucMCP' );
        $paths = $args['paths'] ?? [];

        if ( $paths ) {
            $escaped = implode( ' ', array_map( 'escapeshellarg', $paths ) );
            self::run( "add $escaped" );
        } else {
            self::run( 'add -A' );
        }

        $r = self::run( "commit -m $msg" );

        if ( $r['code'] !== 0 ) {
            // Nothing to commit?
            if ( strpos( $r['output'], 'nothing to commit' ) !== false ) {
                return 'Nothing to commit. Working tree clean.';
            }
            throw new \Exception( "Git commit failed: {$r['output']}" );
        }

        LucMCP_Auth::log( 'GIT_COMMIT', [ 'msg' => $args['message'] ] );
        return $r['output'];
    }

    public static function push( array $args ): string {
        $remote = escapeshellarg( $args['remote'] ?? 'origin' );
        $branch = isset( $args['branch'] ) ? escapeshellarg( $args['branch'] ) : '';
        $r      = self::run( "push $remote $branch" );
        if ( $r['code'] !== 0 ) throw new \Exception( "Git push failed: {$r['output']}" );
        LucMCP_Auth::log( 'GIT_PUSH', [] );
        return $r['output'];
    }

    public static function log( array $args ): string {
        $n = (int) ( $args['count'] ?? 10 );
        $r = self::run( "log --oneline --decorate -$n" );
        return $r['output'] ?: '(no commits)';
    }

    public static function branch( array $args ): string {
        $name   = escapeshellarg( $args['name'] );
        $create = ! empty( $args['create'] );
        $r      = self::run( $create ? "checkout -b $name" : "checkout $name" );
        if ( $r['code'] !== 0 ) throw new \Exception( "Git branch failed: {$r['output']}" );
        return $r['output'];
    }
}
