<?php
/**
 * Sandbox tests for WP MCP Tunnel (no WordPress needed).
 *
 *   php tests/sandbox-test.php
 *
 * Builds a fake WordPress tree in a temp folder, stubs the few WP functions
 * the plugin uses in light mode, and starts PHP's built-in server so the
 * health check and auto-rollback run against a real HTTP request.
 */

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );

$tmp  = sys_get_temp_dir() . '/wpmcp-sandbox-' . bin2hex( random_bytes( 4 ) );
$root = "$tmp/site/public_html";
$port = random_int( 20000, 29999 );

@mkdir( "$root/wp-content/themes/t", 0777, true );
@mkdir( "$root/wp-includes", 0777, true );
@mkdir( "$tmp/site/public_html_evil", 0777, true );
file_put_contents( "$root/wp-config.php", "<?php // DB_PASSWORD cfg\n" );
file_put_contents( "$root/.env.local", "SECRET=1\n" );
file_put_contents( "$tmp/site/public_html_evil/x.txt", "SECRET\n" );
file_put_contents( "$root/wp-content/themes/t/style.css", "a { color: red; }\nb { color: red; }\n.btn { padding: 4px; }\n" );
file_put_contents( "$root/wp-content/themes/t/functions.php", "<?php\nfunction t_setup() { return 1; }\n" );
file_put_contents( "$root/wp-content/themes/t/long.txt", implode( "\n", range( 1, 1500 ) ) . "\n" );
// Front controller for the health check: loads the theme functions like WP would.
file_put_contents( "$root/index.php", "<?php\nrequire __DIR__ . '/wp-content/themes/t/functions.php';\necho 'OK';\n" );

// -d opcache.enable=0 keeps the stand-in site simple; OPcache sync is tested on a real host.
$server = proc_open( [ PHP_BINARY, '-d', 'opcache.enable=0', '-S', "127.0.0.1:$port", '-t', $root ], [ 1 => [ 'file', "$tmp/server.log", 'a' ], 2 => [ 'file', "$tmp/server.log", 'a' ] ], $pipes );
register_shutdown_function( function () use ( $server ) {
    $pid = proc_get_status( $server )['pid'] ?? 0;
    if ( PHP_OS_FAMILY === 'Windows' && $pid ) {
        exec( "taskkill /F /T /PID $pid >NUL 2>&1" );
    }
    @proc_terminate( $server );
} );
for ( $i = 0; $i < 50; $i++ ) {
    if ( $fp = @fsockopen( '127.0.0.1', $port, $e1, $e2, 0.1 ) ) { fclose( $fp ); break; }
    usleep( 100000 );
}
if ( $i === 50 ) { fwrite( STDERR, "Test web server did not start.\n" ); exit( 2 ); }

define( 'ABSPATH', $root . '/' );
define( 'WP_CONTENT_DIR', $root . '/wp-content' );
define( 'LUCMCP_VERSION', 'test' );

$GLOBALS['opts'] = [
    'lucmcp_allow_write' => true,
    'lucmcp_allow_git'   => true,
    'lucmcp_token'       => 'secret-token',
    'home'               => "http://127.0.0.1:$port",
    'stylesheet'         => 't',
];
function get_option( $k, $d = false ) { return $GLOBALS['opts'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS["opts"][ $k ] ); return true; }
function wp_mkdir_p( $d ) { return is_dir( $d ) || @mkdir( $d, 0777, true ); }
function current_time( $x ) { return date( 'Y-m-d H:i:s' ); }
// WordPress ships its own mb_substr() fallback (compat.php); mirror that here.
if ( ! function_exists( 'mb_substr' ) ) {
    function mb_substr( $s, $start, $len = null ) { return $len === null ? substr( $s, $start ) : substr( $s, $start, $len ); }
}
if ( ! function_exists( 'mb_strlen' ) ) {
    function mb_strlen( $s ) { return strlen( $s ); }
}
// Same logic as WordPress is_serialized() for the cases tested here.
function is_serialized( $data ) {
    return is_string( $data ) && ( $data === 'b:0;' || @unserialize( $data, [ 'allowed_classes' => false ] ) !== false );
}
function maybe_unserialize( $v ) { return is_serialized( $v ) ? @unserialize( $v, [ 'allowed_classes' => false ] ) : $v; }

define( 'ARRAY_A', 'ARRAY_A' );

/** Minimal $wpdb stand-in that records SQL. */
class Fake_WPDB {
    public $prefix = 'wp_';
    public $options = 'wp_options';
    public $last_error = '';
    public $log = [];
    public function query( $sql ) { $this->log[] = $sql; return true; }
    public function get_results( $sql, $o = null ) { $this->log[] = $sql; return [ [ 'option_name' => 'stripe_secret_key', 'option_value' => 'sk_live_123', 'user_pass' => '$P$hash' ] ]; }
    public function esc_like( $t ) { return addcslashes( $t, '_%\\' ); }
}
$GLOBALS['wpdb'] = new Fake_WPDB();

$inc = dirname( __DIR__ ) . '/lucmcp-connector/includes';
foreach ( [ 'auth', 'shell', 'full-wp-tools', 'tools', 'edit', 'css', 'git', 'server', 'db' ] as $c ) {
    require "$inc/class-lucmcp-$c.php";
}
function priv( string $class, string $method, ...$args ) {
    $m = new ReflectionMethod( $class, $method );
    $m->setAccessible( true );
    return $m->invoke( null, ...$args );
}

$pass = 0;
$fail = 0;
function t( string $label, callable $fn, bool $expect_ok, ?string $must_contain = null ): void {
    global $pass, $fail;
    try {
        $r   = $fn();
        $ok  = true;
        $msg = is_string( $r ) ? $r : json_encode( $r );
    } catch ( \Throwable $e ) {
        $ok  = false;
        $msg = $e->getMessage();
    }
    $good = ( $ok === $expect_ok ) && ( $must_contain === null || stripos( $msg, $must_contain ) !== false );
    $good ? $pass++ : $fail++;
    printf( "%s %-46s %s\n", $good ? 'PASS' : 'FAIL', $label, ( $ok ? 'ok: ' : 'err: ' ) . mb_substr( str_replace( "\n", ' | ', $msg ), 0, 110 ) );
}
$d   = fn( $n, $a = [] ) => LucMCP_Tools::dispatch( $n, $a );
$css = 'wp-content/themes/t/style.css';
$fn  = 'wp-content/themes/t/functions.php';

echo "── Read & guards\n";
t( 'read returns sha1 header',          fn() => $d( 'wpmcp_read_file', [ 'path' => $css ] ), true, 'sha1:' );
t( 'long file is cut with hint',        fn() => $d( 'wpmcp_read_file', [ 'path' => 'wp-content/themes/t/long.txt' ] ), true, 'start_line=601' );
t( 'read wp-config.php blocked',        fn() => $d( 'wpmcp_read_file', [ 'path' => 'wp-config.php' ] ), false, 'secrets' );
t( 'read ./WP-CONFIG.php blocked',      fn() => $d( 'wpmcp_read_file', [ 'path' => './WP-CONFIG.php' ] ), false, 'secrets' );
t( 'read .env.local blocked',           fn() => $d( 'wpmcp_read_file', [ 'path' => '.env.local' ] ), false, 'secrets' );
t( 'read sibling folder blocked',       fn() => $d( 'wpmcp_read_file', [ 'path' => '../public_html_evil/x.txt' ] ), false, 'outside' );
t( 'write ../../escape blocked',        fn() => $d( 'wpmcp_write_file', [ 'path' => '../../escape.txt', 'content' => 'x' ] ), false, 'outside' );
t( 'write via wp-includes/.. blocked',  fn() => $d( 'wpmcp_write_file', [ 'path' => 'wp-includes/../wp-config.php', 'content' => 'x' ] ), false, 'protected' );
t( 'write sub/.htaccess blocked',       fn() => $d( 'wpmcp_write_file', [ 'path' => 'wp-content/.htaccess', 'content' => 'x' ] ), false, 'protected' );

echo "── search_replace\n";
t( 'unique replace returns diff',       fn() => $d( 'wpmcp_search_replace', [ 'path' => $css, 'old_text' => '.btn { padding: 4px; }', 'new_text' => '.btn { padding: 8px; }' ] ), true, '+ .btn { padding: 8px; }' );
t( 'ambiguous text refused',            fn() => $d( 'wpmcp_search_replace', [ 'path' => $css, 'old_text' => 'color: red', 'new_text' => 'color: blue' ] ), false, 'occurs 2 times' );
t( 'replace_all works',                 fn() => $d( 'wpmcp_search_replace', [ 'path' => $css, 'old_text' => 'color: red', 'new_text' => 'color: blue', 'replace_all' => true ] ), true, '2 replacements' );
t( 'missing text refused',              fn() => $d( 'wpmcp_search_replace', [ 'path' => $css, 'old_text' => 'nope', 'new_text' => 'x' ] ), false, 'not found' );
t( 'whitespace near-miss hint',         fn() => $d( 'wpmcp_search_replace', [ 'path' => $css, 'old_text' => ".btn {   padding: 8px; }", 'new_text' => 'x' ] ), false, 'different whitespace' );
t( 'dry run writes nothing',            function () use ( $d, $css, $root ) {
    $before = file_get_contents( "$root/$css" );
    $r      = $d( 'wpmcp_search_replace', [ 'path' => $css, 'old_text' => 'a {', 'new_text' => 'html a {', 'dry_run' => true ] );
    if ( file_get_contents( "$root/$css" ) !== $before ) throw new Exception( 'file changed' );
    return $r;
}, true, 'DRY RUN' );
t( 'stale sha1 refused (conflict)',     fn() => $d( 'wpmcp_search_replace', [ 'path' => $css, 'old_text' => 'a {', 'new_text' => 'x {', 'expected_sha1' => sha1( 'old' ) ] ), false, 'Conflict' );
t( 'fresh sha1 accepted',               fn() => $d( 'wpmcp_search_replace', [ 'path' => $css, 'old_text' => 'a {', 'new_text' => 'html a {', 'expected_sha1' => sha1_file( "$root/$css" ) ] ), true, 'Saved' );
t( 'no temp files left behind',         fn() => glob( "$root/wp-content/themes/t/.wpmcp-*" ) ? throw new Exception( 'temp file left' ) : 'clean', true );

echo "── patch / write / backups / restore\n";
t( 'patch line range',                  fn() => $d( 'wpmcp_patch_file', [ 'path' => 'wp-content/themes/t/long.txt', 'start_line' => 2, 'end_line' => 3, 'content' => "two\nthree" ] ), true, '+ two' );
t( 'create new file',                   fn() => $d( 'wpmcp_write_file', [ 'path' => 'wp-content/themes/t/new.css', 'content' => "x{}\n" ] ), true, 'created' );
t( 'identical write is a no-op',        fn() => $d( 'wpmcp_write_file', [ 'path' => 'wp-content/themes/t/new.css', 'content' => "x{}\n" ] ), true, 'No change' );
t( 'list backups',                      fn() => $d( 'wpmcp_list_backups', [ 'path' => $css ] ), true, 'backup(s)' );
t( 'restore newest backup',             function () use ( $d, $css, $root ) {
    $before = file_get_contents( "$root/$css" );
    $r      = $d( 'wpmcp_restore_backup', [ 'path' => $css ] );
    if ( file_get_contents( "$root/$css" ) === $before ) throw new Exception( 'content did not change' );
    return $r;
}, true, 'restored from' );
t( 'backups stored outside web root',   fn() => strpos( LucMCP_Tools::backup_dir(), $root ) === 0 ? throw new Exception( 'inside root' ) : LucMCP_Tools::backup_dir(), true );

echo "── PHP safety (live HTTP health check)\n";
t( 'syntax error refused',              fn() => $d( 'wpmcp_write_file', [ 'path' => $fn, 'content' => "<?php if( {\n" ] ), false, 'syntax error' );
t( 'good PHP passes health check',      fn() => $d( 'wpmcp_search_replace', [ 'path' => $fn, 'old_text' => 'return 1;', 'new_text' => 'return 2;' ] ), true, 'Health check OK' );
t( 'fatal PHP is rolled back',          fn() => $d( 'wpmcp_search_replace', [ 'path' => $fn, 'old_text' => 'function t_setup', 'new_text' => "undefined_fn_xyz();\nfunction t_setup" ] ), false, 'rolled back automatically' );
t( 'file content restored after fatal', fn() => strpos( file_get_contents( "$root/$fn" ), 'undefined_fn_xyz' ) === false ? 'restored' : throw new Exception( 'still broken' ), true );
t( 'site OK after rollback',            fn() => LucMCP_Edit::health_check()['ok'] ? 'ok' : throw new Exception( 'site down' ), true );

echo "── batch / search / server\n";
t( 'batch: 2 reads + 1 error',          fn() => $d( 'wpmcp_batch', [ 'calls' => [
    [ 'tool' => 'wpmcp_read_file', 'arguments' => [ 'path' => $css ] ],
    [ 'tool' => 'wpmcp_read_file', 'arguments' => [ 'path' => 'wp-config.php' ] ],
    [ 'tool' => 'wpmcp_list_dir',  'arguments' => [ 'path' => 'wp-content/themes/t' ] ],
] ] ), true, '2/3 calls succeeded' );
t( 'nested batch refused',              fn() => $d( 'wpmcp_batch', [ 'calls' => [ [ 'tool' => 'wpmcp_batch', 'arguments' => [] ] ] ] ), true, 'nested batch' );
t( 'search defaults to active theme',   fn() => $d( 'wpmcp_search_files', [ 'query' => 'padding' ] ), true, 'in /wp-content/themes/t' );
t( 'search whole site skips secrets',   fn() => strpos( $d( 'wpmcp_search_files', [ 'query' => 'DB_PASSWORD', 'path' => '/' ] ), 'wp-config' ) === false ? 'no leak' : throw new Exception( 'leak' ), true );
t( 'bad regex refused',                 fn() => $d( 'wpmcp_search_files', [ 'query' => '(', 'is_regex' => true ] ), false, 'Invalid regex' );
t( 'git option injection refused',      fn() => $d( 'wpmcp_git_push', [ 'remote' => '--receive-pack=touch /tmp/pwn' ] ), false, 'Invalid remote' );
t( 'full-WP routing',                   fn() => ( LucMCP_Full_WP_Tools::needed( 'wpmcp_cache_flush' ) && ! LucMCP_Full_WP_Tools::needed( 'wpmcp_read_file' )
    && LucMCP_Full_WP_Tools::needed( 'wpmcp_batch', [ 'calls' => [ [ 'tool' => 'wpmcp_wp_info' ] ] ] ) ) ? 'ok' : throw new Exception( 'routing' ), true );
t( 'initialize negotiates protocol',    fn() => LucMCP_Server::handle( [ 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [ 'protocolVersion' => '2025-03-26' ] ], 't' )[1]['result']['protocolVersion'], true, '2025-03-26' );
t( 'notification returns 202',          fn() => (string) LucMCP_Server::handle( [ 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ], 't' )[0], true, '202' );
t( 'tools/list has annotations',        fn() => json_encode( LucMCP_Server::handle( [ 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list' ], 't' )[1] ), true, 'readOnlyHint' );
t( 'token check rejects bad token',     fn() => LucMCP_Auth::check( 'wrong' ) === null ? 'accepted' : throw new Exception( 'rejected' ), false, 'rejected' );
t( 'token check accepts good token',    fn() => LucMCP_Auth::check( 'secret-token' ) === null ? 'accepted' : throw new Exception( 'rejected' ), true, 'accepted' );

echo "── read-only key\n";
$ro_list = fn() => array_column( LucMCP_Server::handle( [ 'jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/list' ], 't', true )[1]['result']['tools'], 'name' );
t( 'read-only list hides write tools',  fn() => ( $n = $ro_list() ) && ! array_intersect( $n, [ 'wpmcp_write_file', 'wpmcp_search_replace', 'wpmcp_batch', 'wpmcp_db_query', 'wpmcp_admins', 'wpmcp_option_set' ] ) && in_array( 'wpmcp_read_file', $n, true ) ? count( $n ) . ' tools' : throw new Exception( implode( ',', $n ) ), true );
t( 'read-only call to write refused',   fn() => json_encode( LucMCP_Server::handle( [ 'jsonrpc' => '2.0', 'id' => 10, 'method' => 'tools/call', 'params' => [ 'name' => 'wpmcp_write_file', 'arguments' => [ 'path' => 'x.txt', 'content' => 'x' ] ] ], 't', true )[1] ), true, 'not available with a read-only key' );
t( 'read-only call to SQL refused',     fn() => json_encode( LucMCP_Server::handle( [ 'jsonrpc' => '2.0', 'id' => 11, 'method' => 'tools/call', 'params' => [ 'name' => 'wpmcp_db_query', 'arguments' => [ 'sql' => 'SELECT 1' ] ] ], 't', true )[1] ), true, 'not available with a read-only key' );
t( 'read-only read works',              fn() => json_encode( LucMCP_Server::handle( [ 'jsonrpc' => '2.0', 'id' => 12, 'method' => 'tools/call', 'params' => [ 'name' => 'wpmcp_read_file', 'arguments' => [ 'path' => $css ] ] ], 't', true )[1] ), true, 'sha1' );
t( 'opcache method hidden read-only',   fn() => json_encode( LucMCP_Server::handle( [ 'jsonrpc' => '2.0', 'id' => 13, 'method' => 'wpmcp/opcache_invalidate', 'params' => [ 'paths' => [] ] ], 't', true )[1] ), true, 'Unknown method' );
t( 'key: stored as hash, checks',       function () {
    $k = LucMCP_Auth::new_readonly_key();
    if ( get_option( 'lucmcp_readonly_key_hash' ) === $k ) throw new Exception( 'stored plain' );
    if ( LucMCP_Auth::check_readonly_key( $k ) !== null ) throw new Exception( 'valid key rejected' );
    if ( LucMCP_Auth::check_readonly_key( strrev( $k ) ) === null ) throw new Exception( 'wrong key accepted' );
    LucMCP_Auth::revoke_readonly_key();
    if ( LucMCP_Auth::check_readonly_key( $k ) === null ) throw new Exception( 'revoked key accepted' );
    return 'ok';
}, true, 'ok' );

echo "── database\n";
t( 'UPDATE refused',                    fn() => $d( 'wpmcp_db_query', [ 'sql' => 'UPDATE wp_options SET option_value = 1' ] ), false, 'Only SELECT' );
t( 'two statements refused',            fn() => $d( 'wpmcp_db_query', [ 'sql' => 'SELECT 1; DROP TABLE wp_posts' ] ), false, 'One statement' );
t( 'INTO OUTFILE refused',              fn() => $d( 'wpmcp_db_query', [ 'sql' => "SELECT * FROM wp_users INTO OUTFILE '/tmp/x'" ] ), false, 'not allowed' );
t( 'keywords inside quotes are fine',   fn() => $d( 'wpmcp_db_query', [ 'sql' => "SELECT 'sleep(1); drop' AS x" ] ), true, 'row(s)' );
t( 'LIMIT added + {prefix} + read-only',function () use ( $d ) {
    $GLOBALS['wpdb']->log = [];
    $d( 'wpmcp_db_query', [ 'sql' => 'SELECT * FROM {prefix}posts', 'limit' => 7 ] );
    $log = implode( ' | ', $GLOBALS['wpdb']->log );
    if ( strpos( $log, 'START TRANSACTION READ ONLY' ) === false || strpos( $log, 'wp_posts LIMIT 7' ) === false || strpos( $log, 'ROLLBACK' ) === false ) throw new Exception( $log );
    return $log;
}, true );
t( 'secrets redacted in results',       fn() => ( $r = $d( 'wpmcp_db_query', [ 'sql' => 'SELECT * FROM wp_options' ] ) ) && strpos( $r, 'sk_live' ) === false && strpos( $r, '$P$' ) === false ? $r : throw new Exception( 'leak: ' . $r ), true );
t( 'serialized length fixed',           function () {
    $old = serialize( [ 'url' => 'http://old.example/x', 'n' => [ 'http://old.example' ] ] );
    $new = priv( 'LucMCP_DB', 'replace_value', $old, 'http://old.example', 'https://new-domain.example' );
    $u   = unserialize( $new );
    if ( ( $u['url'] ?? '' ) !== 'https://new-domain.example/x' || $u['n'][0] !== 'https://new-domain.example' ) throw new Exception( $new );
    return $new;
}, true );
t( 'JSON-escaped (Elementor) replaced', fn() => priv( 'LucMCP_DB', 'replace_value', '{"url":"http:\/\/old.example\/a"}', 'http://old.example', 'https://new.example' ), true, 'https:\/\/new.example\/a' );
t( 'serialized object left untouched',  function () {
    $obj = serialize( new ArrayObject( [ 'http://old.example' ] ) );
    return priv( 'LucMCP_DB', 'replace_value', $obj, 'http://old.example', 'https://x.example' ) === $obj ? 'untouched' : throw new Exception( 'changed' );
}, true, 'untouched' );
t( 'users table refused',               fn() => $d( 'wpmcp_db_search_replace', [ 'search' => 'abc', 'replace' => 'x', 'tables' => [ 'users' ] ] ), false, 'excluded' );
t( 'locked option refused',             fn() => $d( 'wpmcp_option_set', [ 'name' => 'lucmcp_allow_git', 'value' => '1' ] ), false, 'locked' );
t( 'siteurl needs confirm',             fn() => $d( 'wpmcp_option_set', [ 'name' => 'siteurl', 'value' => 'https://x' ] ), false, 'confirm' );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
