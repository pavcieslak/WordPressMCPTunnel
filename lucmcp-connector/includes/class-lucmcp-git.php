<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Git operations against the site's repository.
 *
 * Security notes (v1.3.0):
 * - Every user-supplied ref/remote name is validated (no leading "-", safe
 *   characters only), so it can never be read by git as an option
 *   (e.g. --upload-pack / --receive-pack command execution).
 * - Paths are always passed after "--".
 * - A GitHub PAT is never written to .git/config. It is passed per call
 *   (pull/push) as an HTTP header via "git -c http.extraHeader=...".
 */
class LucMCP_Git {

    // ── Guards ────────────────────────────────────────────────────────────────

    private static function guard(): void {
        if ( ! get_option( 'lucmcp_allow_git', false ) ) {
            throw new \Exception( 'Git operations are disabled. Enable them in Tools → WP MCP Tunnel → Settings.' );
        }
        if ( ! LucMCP_Tools::can_exec() ) {
            throw new \Exception( 'Git tools are unavailable: shell exec() is disabled by the hosting provider. File read/write tools still work normally.' );
        }
    }

    /** Validate a branch / remote name and return it shell-escaped. */
    private static function ref( $value, string $label ): string {
        $v = (string) $value;
        if (
            $v === '' ||
            $v[0] === '-' ||
            strpos( $v, '..' ) !== false ||
            ! preg_match( '#^[A-Za-z0-9._/\-]+$#', $v )
        ) {
            throw new \Exception( "Invalid $label: '$v'. Use letters, digits, '.', '_', '-' and '/' only, not starting with '-'." );
        }
        return escapeshellarg( $v );
    }

    /** Validate a remote URL (https / ssh / scp-style) and return it shell-escaped. */
    private static function url( $value ): string {
        $v = trim( (string) $value );
        if (
            $v === '' ||
            $v[0] === '-' ||
            ! preg_match( '#^(https://|ssh://|git@)[^\s]+$#i', $v ) ||
            preg_match( '#^https://[^/@]+@#i', $v )
        ) {
            throw new \Exception( 'Invalid remote URL. Use https://host/org/repo.git (without credentials), ssh:// or git@host:org/repo.git.' );
        }
        return escapeshellarg( $v );
    }

    /** Build "-c http.extraHeader=..." for a per-call PAT, or ''. */
    private static function auth_config( array $args ): string {
        $pat = (string) ( $args['pat'] ?? '' );
        if ( $pat === '' ) return '';

        $user   = (string) ( $args['username'] ?? 'x-access-token' );
        $header = 'Authorization: Basic ' . base64_encode( $user . ':' . $pat );
        return '-c ' . escapeshellarg( 'http.extraHeader=' . $header ) . ' ';
    }

    private static function git_bin(): string {
        return escapeshellcmd( get_option( 'lucmcp_git_path', 'git' ) ?: 'git' );
    }

    /**
     * Run "git <$cmd>" in $cwd. $pre goes between "git" and the sub-command
     * (used for -c options). The command line is never logged.
     */
    private static function run( string $cmd, string $cwd = '', string $pre = '' ): array {
        self::guard();

        $cwd    = $cwd ?: LucMCP_Tools::root();
        $git    = self::git_bin();
        $output = [];
        $code   = 0;

        $prev = getcwd();
        chdir( $cwd );
        exec( "$git $pre$cmd 2>&1", $output, $code );
        chdir( $prev );

        return [ 'output' => implode( "\n", $output ), 'code' => $code ];
    }

    /** Optional repo path argument → absolute cwd inside the WP root. */
    private static function cwd( array $args ): string {
        $rel = (string) ( $args['path'] ?? '' );
        $cwd = LucMCP_Tools::resolve( $rel );
        if ( ! is_dir( $cwd ) ) throw new \Exception( "Directory not found: $rel" );
        return $cwd;
    }

    // ── Read-only ops ─────────────────────────────────────────────────────────

    public static function status( array $args ): string {
        $r = self::run( 'status --short --branch', self::cwd( $args ) );
        return $r['output'] ?: '(clean)';
    }

    public static function diff( array $args ): string {
        $staged = ! empty( $args['staged'] ) ? '--cached ' : '';
        $file   = '';
        if ( ! empty( $args['file'] ) ) {
            LucMCP_Tools::resolve( $args['file'] ); // must stay inside the root
            $file = '-- ' . escapeshellarg( $args['file'] );
        }
        $r = self::run( "diff {$staged}--stat --patch $file" );
        return $r['output'] ?: '(no diff)';
    }

    public static function log( array $args ): string {
        $n = min( 200, max( 1, (int) ( $args['count'] ?? 10 ) ) );
        $r = self::run( "log --oneline --decorate -n $n" );
        return $r['output'] ?: '(no commits)';
    }

    // ── Pull ─────────────────────────────────────────────────────────────────

    public static function pull( array $args ): string {
        $remote = self::ref( $args['remote'] ?? 'origin', 'remote' );
        $branch = isset( $args['branch'] ) ? self::ref( $args['branch'], 'branch' ) : '';
        $r      = self::run( "pull --ff-only $remote $branch", '', self::auth_config( $args ) );
        if ( $r['code'] !== 0 ) {
            throw new \Exception( "Git pull failed: {$r['output']}" );
        }
        LucMCP_Auth::log( 'GIT_PULL', [] );
        return $r['output'];
    }

    // ── Commit ────────────────────────────────────────────────────────────────

    public static function commit( array $args ): string {
        $msg   = escapeshellarg( (string) ( $args['message'] ?? 'chore: update via WP MCP Tunnel' ) );
        $paths = array_values( array_filter( (array) ( $args['paths'] ?? [] ), 'strlen' ) );

        if ( $paths ) {
            foreach ( $paths as $p ) {
                LucMCP_Tools::resolve( $p ); // must stay inside the root
            }
            $escaped = implode( ' ', array_map( 'escapeshellarg', $paths ) );
            $add     = self::run( "add -- $escaped" );
        } else {
            $add = self::run( 'add -A' );
        }
        if ( $add['code'] !== 0 ) {
            throw new \Exception( "Git add failed: {$add['output']}" );
        }

        $r = self::run( "commit -m $msg" );

        if ( $r['code'] !== 0 ) {
            if ( strpos( $r['output'], 'nothing to commit' ) !== false ) {
                return 'Nothing to commit. Working tree clean.';
            }
            throw new \Exception( "Git commit failed: {$r['output']}" );
        }

        LucMCP_Auth::log( 'GIT_COMMIT', [ 'msg' => $args['message'] ?? '' ] );
        return $r['output'];
    }

    // ── Push ─────────────────────────────────────────────────────────────────

    public static function push( array $args ): string {
        $remote = self::ref( $args['remote'] ?? 'origin', 'remote' );
        $branch = isset( $args['branch'] ) ? self::ref( $args['branch'], 'branch' ) : '';
        $r      = self::run( "push $remote $branch", '', self::auth_config( $args ) );
        if ( $r['code'] !== 0 ) throw new \Exception( "Git push failed: {$r['output']}" );
        LucMCP_Auth::log( 'GIT_PUSH', [] );
        return $r['output'];
    }

    // ── Branch ───────────────────────────────────────────────────────────────

    public static function branch( array $args ): string {
        $name   = self::ref( $args['name'] ?? '', 'branch' );
        $create = ! empty( $args['create'] );
        $r      = self::run( $create ? "checkout -b $name" : "checkout $name --" );
        if ( $r['code'] !== 0 ) throw new \Exception( "Git branch failed: {$r['output']}" );
        return $r['output'];
    }

    // ── Init ─────────────────────────────────────────────────────────────────

    public static function init( array $args ): string {
        $cwd    = self::cwd( $args );
        $branch = self::ref( $args['branch'] ?? 'main', 'branch' );

        $r = self::run( "init -b $branch", $cwd );
        if ( $r['code'] !== 0 ) {
            // Older git — try without -b
            $r = self::run( 'init', $cwd );
        }
        $result = $r['output'];

        if ( ! empty( $args['remote_url'] ) ) {
            $result .= "\n" . self::set_origin( self::url( $args['remote_url'] ), $cwd );
        }

        LucMCP_Auth::log( 'GIT_INIT', [ 'path' => LucMCP_Tools::relative( $cwd ) ?: 'root' ] );
        return $result;
    }

    // ── Remote setup ─────────────────────────────────────────────────────────

    /**
     * Set origin to a clean URL. Also removes a PAT embedded by v1.2.0 or older.
     * Pass the PAT per call to wpmcp_git_pull / wpmcp_git_push instead.
     */
    public static function remote_setup( array $args ): string {
        $repo_url = (string) ( $args['repo_url'] ?? '' );
        $result   = self::set_origin( self::url( $repo_url ), LucMCP_Tools::root() );

        update_option( 'lucmcp_github_repo', $repo_url, false );
        if ( ! empty( $args['username'] ) ) {
            update_option( 'lucmcp_github_user', sanitize_text_field( $args['username'] ), false );
        }

        LucMCP_Auth::log( 'GIT_REMOTE_SETUP', [ 'repo' => $repo_url ] );
        return $result . "\nNo credentials are stored on the server. Pass `pat` (and optionally `username`) to wpmcp_git_pull / wpmcp_git_push.";
    }

    private static function set_origin( string $escaped_url, string $cwd ): string {
        $remotes = self::run( 'remote', $cwd );
        $has     = in_array( 'origin', array_map( 'trim', explode( "\n", $remotes['output'] ) ), true );

        $r = self::run( ( $has ? 'remote set-url origin ' : 'remote add origin ' ) . $escaped_url, $cwd );
        if ( $r['code'] !== 0 ) {
            throw new \Exception( "Remote setup failed: {$r['output']}" );
        }
        return 'Remote origin ' . ( $has ? 'updated' : 'added' ) . '.';
    }
}
