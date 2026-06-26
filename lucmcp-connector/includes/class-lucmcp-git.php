<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class LucMCP_Git {

    private static function run( string $cmd, string $cwd = '' ): array {
        if ( ! get_option( 'lucmcp_allow_git', false ) ) {
            throw new \Exception( 'Git operations are disabled. Enable them in Tools → LucMCP → Settings.' );
        }

        if ( ! LucMCP_Admin::exec_available() ) {
            throw new \Exception( 'Git tools are unavailable: shell exec() is disabled by the hosting provider. File read/write tools still work normally.' );
        }

        $cwd      = $cwd ?: realpath( ABSPATH );
        $git      = escapeshellcmd( get_option( 'lucmcp_git_path', 'git' ) );
        $output   = [];
        $code     = 0;

        $prev = getcwd();
        chdir( $cwd );
        exec( "$git $cmd 2>&1", $output, $code );
        chdir( $prev );

        return [ 'output' => implode( "\n", $output ), 'code' => $code ];
    }

    // ── Read-only ops ─────────────────────────────────────────────────────────

    public static function status( array $args ): string {
        $r = self::run( 'status --short --branch' );
        return $r['output'] ?: '(clean)';
    }

    public static function diff( array $args ): string {
        $staged = ! empty( $args['staged'] ) ? '--cached ' : '';
        $file   = isset( $args['file'] ) ? '-- ' . escapeshellarg( $args['file'] ) : '';
        $r      = self::run( "diff {$staged}--stat --patch $file" );
        return $r['output'] ?: '(no diff)';
    }

    public static function log( array $args ): string {
        $n = max( 1, (int) ( $args['count'] ?? 10 ) );
        $r = self::run( "log --oneline --decorate -$n" );
        return $r['output'] ?: '(no commits)';
    }

    // ── Pull ─────────────────────────────────────────────────────────────────

    public static function pull( array $args ): string {
        $remote = escapeshellarg( $args['remote'] ?? 'origin' );
        $branch = isset( $args['branch'] ) ? escapeshellarg( $args['branch'] ) : '';
        $r      = self::run( "pull $remote $branch --ff-only" );
        if ( $r['code'] !== 0 ) {
            throw new \Exception( "Git pull failed: {$r['output']}" );
        }
        LucMCP_Auth::log( 'GIT_PULL', [] );
        return $r['output'];
    }

    // ── Commit ────────────────────────────────────────────────────────────────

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
            if ( strpos( $r['output'], 'nothing to commit' ) !== false ) {
                return 'Nothing to commit. Working tree clean.';
            }
            throw new \Exception( "Git commit failed: {$r['output']}" );
        }

        LucMCP_Auth::log( 'GIT_COMMIT', [ 'msg' => $args['message'] ] );
        return $r['output'];
    }

    // ── Push ─────────────────────────────────────────────────────────────────

    public static function push( array $args ): string {
        $remote = escapeshellarg( $args['remote'] ?? 'origin' );
        $branch = isset( $args['branch'] ) ? escapeshellarg( $args['branch'] ) : '';
        $r      = self::run( "push $remote $branch" );
        if ( $r['code'] !== 0 ) throw new \Exception( "Git push failed: {$r['output']}" );
        LucMCP_Auth::log( 'GIT_PUSH', [] );
        return $r['output'];
    }

    // ── Branch ───────────────────────────────────────────────────────────────

    public static function branch( array $args ): string {
        $name   = escapeshellarg( $args['name'] );
        $create = ! empty( $args['create'] );
        $r      = self::run( $create ? "checkout -b $name" : "checkout $name" );
        if ( $r['code'] !== 0 ) throw new \Exception( "Git branch failed: {$r['output']}" );
        return $r['output'];
    }

    // ── Init ─────────────────────────────────────────────────────────────────

    public static function init( array $args ): string {
        if ( ! get_option( 'lucmcp_allow_git', false ) ) {
            throw new \Exception( 'Git operations are disabled. Enable them in Tools → LucMCP → Settings.' );
        }
        if ( ! LucMCP_Admin::exec_available() ) {
            throw new \Exception( 'Git tools are unavailable: shell exec() is disabled by the hosting provider.' );
        }

        $rel    = $args['path'] ?? '';
        $cwd    = $rel ? LucMCP_Tools::resolve( $rel ) : realpath( ABSPATH );
        $branch = escapeshellarg( $args['branch'] ?? 'main' );

        if ( ! is_dir( $cwd ) ) throw new \Exception( "Directory not found: $rel" );

        // git init with default branch
        $git  = escapeshellcmd( get_option( 'lucmcp_git_path', 'git' ) );
        $out  = [];
        $code = 0;

        $prev = getcwd();
        chdir( $cwd );
        exec( "$git init -b $branch 2>&1", $out, $code );

        if ( $code !== 0 ) {
            // Older git — try without -b
            $out  = [];
            exec( "$git init 2>&1", $out, $code );
        }

        $result = implode( "\n", $out );

        if ( ! empty( $args['remote_url'] ) ) {
            $url = escapeshellarg( $args['remote_url'] );
            // Add or update origin
            $check = [];
            exec( "$git remote 2>&1", $check );
            if ( in_array( 'origin', $check, true ) ) {
                exec( "$git remote set-url origin $url 2>&1", $tmp );
            } else {
                exec( "$git remote add origin $url 2>&1", $tmp );
            }
            $result .= "\nRemote origin set to: {$args['remote_url']}";
        }

        chdir( $prev );

        LucMCP_Auth::log( 'GIT_INIT', [ 'path' => $rel ?: 'ABSPATH' ] );
        return $result;
    }

    // ── Remote setup with PAT ─────────────────────────────────────────────────

    public static function remote_setup( array $args ): string {
        if ( ! get_option( 'lucmcp_allow_git', false ) ) {
            throw new \Exception( 'Git operations are disabled. Enable them in Tools → LucMCP → Settings.' );
        }
        if ( ! LucMCP_Admin::exec_available() ) {
            throw new \Exception( 'Git tools are unavailable: shell exec() is disabled by the hosting provider.' );
        }

        $repo_url = $args['repo_url'] ?? '';
        $pat      = $args['pat']      ?? '';
        $username = $args['username'] ?? '';

        if ( ! $repo_url || ! $pat || ! $username ) {
            throw new \Exception( 'repo_url, pat, and username are all required.' );
        }

        // Build authenticated URL: https://username:PAT@github.com/org/repo.git
        $parsed = parse_url( $repo_url );
        if ( ! $parsed || empty( $parsed['host'] ) ) {
            throw new \Exception( "Invalid repo URL: $repo_url" );
        }

        $auth_url = $parsed['scheme'] . '://'
            . rawurlencode( $username ) . ':' . rawurlencode( $pat )
            . '@' . $parsed['host'] . ( $parsed['path'] ?? '' );

        $git  = escapeshellcmd( get_option( 'lucmcp_git_path', 'git' ) );
        $cwd  = realpath( ABSPATH );
        $out  = [];
        $code = 0;

        $prev = getcwd();
        chdir( $cwd );

        // Add or update origin
        $remotes = [];
        exec( "$git remote 2>&1", $remotes );

        if ( in_array( 'origin', $remotes, true ) ) {
            exec( "$git remote set-url origin " . escapeshellarg( $auth_url ) . ' 2>&1', $out, $code );
            $action = 'updated';
        } else {
            exec( "$git remote add origin " . escapeshellarg( $auth_url ) . ' 2>&1', $out, $code );
            $action = 'added';
        }

        chdir( $prev );

        if ( $code !== 0 ) {
            throw new \Exception( "Remote setup failed: " . implode( ' ', $out ) );
        }

        // Store repo URL (without PAT) in WP options for display in admin
        update_option( 'lucmcp_github_repo', $repo_url );
        update_option( 'lucmcp_github_user', $username );

        LucMCP_Auth::log( 'GIT_REMOTE_SETUP', [ 'repo' => $repo_url, 'action' => $action ] );
        return "Remote origin $action successfully.\nRepo: $repo_url\nNote: PAT is stored only in the server git config.";
    }
}
