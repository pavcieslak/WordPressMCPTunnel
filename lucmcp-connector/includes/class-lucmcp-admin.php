<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Admin dashboard: Tools → WP MCP.
 *
 * Views are separate admin URLs (?view=…), so the view switcher is page
 * navigation with aria-current, not an ARIA tablist.
 */
class LucMCP_Admin {

    const VIEWS = [
        'overview' => 'Overview',
        'connect'  => 'Connect',
        'activity' => 'Activity',
        'backups'  => 'Backups',
        'settings' => 'Settings',
    ];

    public static function register(): void {
        add_management_page( 'WP MCP Tunnel', 'WP MCP', 'manage_options', 'lucmcp', [ __CLASS__, 'page' ] );
    }

    public static function settings(): void {
        // Access switches live in their own group: saving one form must not reset the other.
        register_setting( 'lucmcp_access', 'lucmcp_allow_write', [ 'type' => 'boolean', 'default' => false, 'sanitize_callback' => 'rest_sanitize_boolean' ] );
        register_setting( 'lucmcp_access', 'lucmcp_allow_git',   [ 'type' => 'boolean', 'default' => false, 'sanitize_callback' => 'rest_sanitize_boolean' ] );

        $text = [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ];
        register_setting( 'lucmcp', 'lucmcp_allowed_ips',  [ 'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field', 'default' => '' ] );
        register_setting( 'lucmcp', 'lucmcp_git_path',     $text + [ 'default' => 'git' ] );
        register_setting( 'lucmcp', 'lucmcp_git_user',     $text + [ 'default' => '' ] );
        register_setting( 'lucmcp', 'lucmcp_git_email',    [ 'type' => 'string', 'sanitize_callback' => 'sanitize_email', 'default' => '' ] );
        register_setting( 'lucmcp', 'lucmcp_ssh_host',     $text + [ 'default' => '' ] );
        register_setting( 'lucmcp', 'lucmcp_ssh_port',     $text + [ 'default' => '22' ] );
        register_setting( 'lucmcp', 'lucmcp_ssh_user',     $text + [ 'default' => '' ] );
        register_setting( 'lucmcp', 'lucmcp_ssh_key',      $text + [ 'default' => '' ] );
        register_setting( 'lucmcp', 'lucmcp_backups_keep', [ 'type' => 'integer', 'sanitize_callback' => 'absint', 'default' => 10 ] );

        if ( isset( $_POST['option_page'] ) && $_POST['option_page'] === 'lucmcp' ) {
            add_action( 'update_option_lucmcp_git_user', [ __CLASS__, 'apply_git_identity' ] );
            add_action( 'update_option_lucmcp_git_email', [ __CLASS__, 'apply_git_identity' ] );
        }
    }

    // ── Page ──────────────────────────────────────────────────────────────────

    public static function page(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;

        $notice = self::handle_actions();
        $view   = isset( $_GET['view'], self::VIEWS[ $_GET['view'] ] ) ? sanitize_key( $_GET['view'] ) : 'overview';

        $last  = (int) get_option( 'lucmcp_last_seen', 0 );
        $state = self::state( $last );
        ?>
        <div class="wrap wpmcp">
            <?php self::styles(); ?>

            <header class="wpmcp-head">
                <div>
                    <h1 class="wpmcp-title">WP MCP Tunnel <span class="wpmcp-ver">v<?php echo esc_html( LUCMCP_VERSION ); ?></span></h1>
                    <p class="wpmcp-sub">Claude Code ↔ WordPress: files, administration and rollback.</p>
                </div>
                <p class="wpmcp-pill wpmcp-pill--<?php echo esc_attr( $state['key'] ); ?>">
                    <span class="wpmcp-dot" aria-hidden="true"></span>
                    <span><?php echo esc_html( $state['label'] ); ?></span>
                </p>
            </header>
            <?php // Admin notices from other plugins are moved here by WordPress, not into the header. ?>
            <hr class="wp-header-end">

            <?php if ( $notice ) : ?>
                <div class="notice notice-<?php echo esc_attr( $notice[0] ); ?> is-dismissible"><p><?php echo esc_html( $notice[1] ); ?></p></div>
            <?php endif; ?>

            <nav class="wpmcp-nav" aria-label="WP MCP Tunnel sections">
                <?php foreach ( self::VIEWS as $key => $label ) : ?>
                    <a href="<?php echo esc_url( self::url( $key ) ); ?>" <?php echo $key === $view ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
                <?php endforeach; ?>
            </nav>

            <main class="wpmcp-main">
                <?php
                switch ( $view ) {
                    case 'connect':  self::view_connect(); break;
                    case 'activity': self::view_activity(); break;
                    case 'backups':  self::view_backups(); break;
                    case 'settings': self::view_settings(); break;
                    default:         self::view_overview( $state, $last );
                }
                ?>
            </main>

            <?php self::scripts(); ?>
        </div>
        <?php
    }

    // ── Views ─────────────────────────────────────────────────────────────────

    private static function view_overview( array $state, int $last ): void {
        $write   = (bool) get_option( 'lucmcp_allow_write', false );
        $git     = (bool) get_option( 'lucmcp_allow_git', false );
        $health  = self::health_cached();
        $backups = self::file_backups();
        $fast    = is_file( WPMU_PLUGIN_DIR . '/wpmcp-fast-lane.php' );
        $log     = array_slice( array_reverse( (array) get_option( 'lucmcp_log', [] ) ), 0, 6 );
        ?>
        <div class="wpmcp-grid">

            <section class="wpmcp-card" aria-labelledby="wpmcp-c-conn">
                <h2 id="wpmcp-c-conn">Connection</h2>
                <p class="wpmcp-big"><?php echo esc_html( $state['label'] ); ?></p>
                <p class="wpmcp-muted"><?php echo $last ? esc_html( 'Last call ' . human_time_diff( $last ) . ' ago' ) : 'No calls yet. See Connect.'; ?></p>
                <dl class="wpmcp-dl">
                    <dt>Fast lane</dt><dd><?php echo $fast ? 'Installed' : 'Not installed'; ?></dd>
                    <dt>Shell</dt><dd><?php echo esc_html( LucMCP_Shell::method() ?: 'Disabled by host' ); ?></dd>
                    <dt>grep</dt><dd><?php echo LucMCP_Shell::which( 'grep' ) !== '' ? 'Available' : 'PHP search'; ?></dd>
                </dl>
            </section>

            <section class="wpmcp-card" aria-labelledby="wpmcp-c-access">
                <h2 id="wpmcp-c-access">Access</h2>
                <form method="post" action="options.php" class="wpmcp-switches" data-autosubmit>
                    <?php settings_fields( 'lucmcp_access' ); ?>
                    <label class="wpmcp-switch">
                        <span>
                            <strong>File &amp; admin changes</strong>
                            <span class="wpmcp-muted">Edit files, update plugins, change options.</span>
                        </span>
                        <input type="checkbox" switch role="switch" name="lucmcp_allow_write" value="1" <?php checked( $write ); ?>>
                    </label>
                    <label class="wpmcp-switch">
                        <span>
                            <strong>Git</strong>
                            <span class="wpmcp-muted">Commit, pull and push.</span>
                        </span>
                        <input type="checkbox" switch role="switch" name="lucmcp_allow_git" value="1" <?php checked( $git ); ?>>
                    </label>
                    <noscript><?php submit_button( 'Save access', 'secondary', 'submit', false ); ?></noscript>
                </form>
                <p class="wpmcp-muted">Reading files and site data is always allowed for a valid token.</p>
            </section>

            <section class="wpmcp-card" aria-labelledby="wpmcp-c-backups">
                <h2 id="wpmcp-c-backups">Backups</h2>
                <p class="wpmcp-big"><?php echo (int) count( $backups ); ?></p>
                <p class="wpmcp-muted">file backups, <?php echo strpos( LucMCP_Tools::backup_dir(), LucMCP_Tools::root() . '/' ) === 0 ? 'in a protected folder' : 'outside the public web root'; ?>.</p>
                <p><a class="button" href="<?php echo esc_url( self::url( 'backups' ) ); ?>">View and restore</a></p>
            </section>

            <section class="wpmcp-card wpmcp-card--wide" aria-labelledby="wpmcp-c-health">
                <div class="wpmcp-card-head">
                    <h2 id="wpmcp-c-health">Site health</h2>
                    <form method="post">
                        <?php wp_nonce_field( 'lucmcp_action' ); ?>
                        <button type="submit" name="lucmcp_action" value="refresh_health" class="button button-small">Refresh</button>
                    </form>
                </div>
                <?php if ( isset( $health['error'] ) ) : ?>
                    <p class="wpmcp-muted"><?php echo esc_html( $health['error'] ); ?></p>
                <?php else : ?>
                    <ul class="wpmcp-issues">
                        <?php foreach ( $health['issues'] as $issue ) : $ok = $issue === 'No issues found.'; ?>
                            <li class="<?php echo $ok ? 'is-ok' : 'is-warn'; ?>"><span class="wpmcp-ico" aria-hidden="true"><?php echo $ok ? '✓' : '!'; ?></span><?php echo esc_html( $issue ); ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <dl class="wpmcp-stats">
                        <div><dt>WordPress</dt><dd><?php echo esc_html( $health['wordpress'] ); ?></dd></div>
                        <div><dt>PHP</dt><dd><?php echo esc_html( $health['php'] ); ?></dd></div>
                        <div><dt>Database</dt><dd><?php echo esc_html( $health['database']['total'] ); ?></dd></div>
                        <div><dt>Autoload</dt><dd><?php echo esc_html( $health['database']['autoload_kb'] . ' KB' ); ?></dd></div>
                        <div><dt>Updates</dt><dd><?php echo esc_html( ( $health['updates']['plugins'] + $health['updates']['themes'] ) . ( $health['updates']['core'] ? ' + core' : '' ) ); ?></dd></div>
                        <div><dt>Disk free</dt><dd><?php echo esc_html( $health['disk_free'] ?? '–' ); ?></dd></div>
                    </dl>
                    <p class="wpmcp-muted">Checked <?php echo esc_html( human_time_diff( $health['_time'] ) ); ?> ago.</p>
                <?php endif; ?>
            </section>

            <section class="wpmcp-card wpmcp-card--wide" aria-labelledby="wpmcp-c-act">
                <div class="wpmcp-card-head">
                    <h2 id="wpmcp-c-act">Recent activity</h2>
                    <a href="<?php echo esc_url( self::url( 'activity' ) ); ?>">All activity</a>
                </div>
                <?php self::activity_table( $log, 'wpmcp-recent' ); ?>
            </section>
        </div>
        <?php
    }

    private static function view_connect(): void {
        $token    = (string) get_option( 'lucmcp_token', '' );
        $rest     = get_rest_url( null, 'wpmcp/v1/mcp' );
        $light    = plugins_url( 'mcp-http.php', LUCMCP_DIR . 'lucmcp-connector.php' );
        $name     = 'wpmcp-' . sanitize_title( wp_parse_url( home_url(), PHP_URL_HOST ) );
        $http_cmd = fn( $url ) => 'claude mcp add-json ' . $name . ' \'' . wp_json_encode( [ 'type' => 'http', 'url' => $url, 'headers' => [ 'X-WPMCPTunnel-Token' => $token ] ], JSON_UNESCAPED_SLASHES ) . '\'';

        $ssh_host = get_option( 'lucmcp_ssh_host', '' );
        $ssh_user = get_option( 'lucmcp_ssh_user', '' );
        $ssh_cmd  = '';
        if ( $ssh_host && $ssh_user ) {
            $a = [ '-o', 'StrictHostKeyChecking=accept-new', '-i', get_option( 'lucmcp_ssh_key', '' ) ?: '~/.ssh/YOUR_PRIVATE_KEY' ];
            $port = get_option( 'lucmcp_ssh_port', '22' );
            if ( $port && $port !== '22' ) array_push( $a, '-p', $port );
            array_push( $a, $ssh_user . '@' . $ssh_host, 'php', LUCMCP_DIR . 'mcp-stdio.php' );
            $ssh_cmd = 'claude mcp add-json ' . $name . '-ssh \'' . wp_json_encode( [ 'type' => 'stdio', 'command' => 'ssh', 'args' => $a ], JSON_UNESCAPED_SLASHES ) . '\'';
        }
        ?>
        <section class="wpmcp-card" aria-labelledby="wpmcp-token-h">
            <h2 id="wpmcp-token-h">Secret token</h2>
            <p class="wpmcp-muted">Treat it like a password. Anyone with it can read this site's files.</p>
            <div class="wpmcp-token">
                <code id="wpmcp-token" data-secret="<?php echo esc_attr( $token ); ?>"><?php echo esc_html( str_repeat( '•', 24 ) ); ?></code>
                <button type="button" class="button" data-reveal="wpmcp-token" aria-pressed="false">Show</button>
                <?php self::copy_button( 'wpmcp-token-raw', 'Copy token' ); ?>
                <span id="wpmcp-token-raw" hidden><?php echo esc_html( $token ); ?></span>
                <form method="post" class="wpmcp-inline" onsubmit="return confirm('Rotate the token? Every connected Claude Code setup must be updated.');">
                    <?php wp_nonce_field( 'lucmcp_action' ); ?>
                    <button type="submit" name="lucmcp_action" value="rotate" class="button button-link-delete">Rotate</button>
                </form>
            </div>
        </section>

        <div class="wpmcp-methods">
            <?php
            self::method_card( 'wpmcp-cmd-rest', 'REST', 'Recommended', 'Works everywhere, also behind CDNs. The fast lane answers file tools before other plugins load.', $http_cmd( $rest ) );
            self::method_card( 'wpmcp-cmd-light', 'Direct', 'Fastest', 'Skips the REST layer. Some hosts and CDNs block direct requests to plugin files (403); then use REST.', $http_cmd( $light ) );
            if ( $ssh_cmd ) {
                self::method_card( 'wpmcp-cmd-ssh', 'SSH', 'No public endpoint', 'Runs over your SSH key. Needs SSH access to this host.', $ssh_cmd );
            } else {
                ?>
                <section class="wpmcp-card">
                    <h2>SSH <span class="wpmcp-tag">Optional</span></h2>
                    <p class="wpmcp-muted">Add SSH host and user in <a href="<?php echo esc_url( self::url( 'settings' ) ); ?>">Settings</a> to generate this command.</p>
                </section>
                <?php
            }
            ?>
        </div>
        <p class="wpmcp-muted">Run the command in a terminal, then check with <code>claude mcp list</code>.</p>

        <?php self::readonly_card(); ?>
        <?php
    }

    private static function view_activity(): void {
        $log    = array_reverse( (array) get_option( 'lucmcp_log', [] ) );
        $events = array_values( array_unique( array_map( fn( $e ) => (string) ( $e['event'] ?? '' ), $log ) ) );
        sort( $events );
        $filter = isset( $_GET['event'] ) ? sanitize_text_field( wp_unslash( $_GET['event'] ) ) : '';
        if ( $filter !== '' ) $log = array_values( array_filter( $log, fn( $e ) => ( $e['event'] ?? '' ) === $filter ) );
        ?>
        <section class="wpmcp-card">
            <div class="wpmcp-card-head">
                <h2>Activity</h2>
                <form method="get" class="wpmcp-inline">
                    <input type="hidden" name="page" value="lucmcp">
                    <input type="hidden" name="view" value="activity">
                    <label for="wpmcp-ev">Event</label>
                    <select id="wpmcp-ev" name="event" onchange="this.form.requestSubmit()">
                        <option value="">All</option>
                        <?php foreach ( $events as $ev ) : ?>
                            <option value="<?php echo esc_attr( $ev ); ?>" <?php selected( $filter, $ev ); ?>><?php echo esc_html( $ev ); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <noscript><button class="button">Filter</button></noscript>
                </form>
            </div>
            <p class="wpmcp-muted">Changes, errors and sign-in failures. Read-only calls are not logged. Last 200 entries.</p>
            <?php self::activity_table( $log, 'wpmcp-all' ); ?>
        </section>
        <?php
    }

    private static function view_backups(): void {
        $files = self::file_backups();
        ?>
        <section class="wpmcp-card">
            <h2 id="wpmcp-bk-h">File backups</h2>
            <p class="wpmcp-muted">Created before every change. Restoring also backs up the current version first.</p>
            <?php if ( ! $files ) : ?>
                <p>No backups yet.</p>
            <?php else : ?>
                <div class="wpmcp-table-wrap" tabindex="0" role="region" aria-labelledby="wpmcp-bk-h">
                    <table class="wpmcp-table" style="--l1:'File';--l2:'Saved';--l3:'Size';--l4:''">
                        <thead><tr><th scope="col">File</th><th scope="col">Saved</th><th scope="col">Size</th><th scope="col"><span class="screen-reader-text">Action</span></th></tr></thead>
                        <tbody>
                        <?php foreach ( array_slice( $files, 0, 100 ) as $b ) : ?>
                            <tr>
                                <th scope="row"><code><?php echo esc_html( $b['path'] ); ?></code></th>
                                <td><?php echo esc_html( human_time_diff( $b['time'] ) . ' ago' ); ?></td>
                                <td><?php echo esc_html( LucMCP_Tools::human_size( $b['size'] ) ); ?></td>
                                <td>
                                    <form method="post" onsubmit="return confirm('Restore this version of <?php echo esc_js( $b['path'] ); ?>?');">
                                        <?php wp_nonce_field( 'lucmcp_action' ); ?>
                                        <input type="hidden" name="backup" value="<?php echo esc_attr( $b['name'] ); ?>">
                                        <input type="hidden" name="path" value="<?php echo esc_attr( $b['path'] ); ?>">
                                        <button type="submit" name="lucmcp_action" value="restore" class="button button-small">Restore</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="wpmcp-card">
            <h2>Plugin &amp; theme backups</h2>
            <p class="wpmcp-muted">Copies taken before updates (last <?php echo (int) LucMCP_Extensions::KEEP_BACKUPS; ?> per item). Restored automatically if an update breaks the site.</p>
            <?php
            $ext = glob( LucMCP_Tools::backup_dir() . '/extensions/*', GLOB_ONLYDIR ) ?: [];
            rsort( $ext );
            echo $ext ? '<ul class="wpmcp-list">' . implode( '', array_map( fn( $d ) => '<li><code>' . esc_html( basename( $d ) ) . '</code></li>', array_slice( $ext, 0, 30 ) ) ) . '</ul>' : '<p>None yet.</p>';
            ?>
        </section>

        <section class="wpmcp-card">
            <h2>Database undo files</h2>
            <p class="wpmcp-muted">Saved before option changes and search &amp; replace. Ask Claude to run <code>wpmcp_db_undo</code> to revert one.</p>
            <?php
            $undo = glob( LucMCP_Tools::backup_dir() . '/db/undo-*.json' ) ?: [];
            rsort( $undo );
            if ( $undo ) {
                echo '<ul class="wpmcp-list">';
                foreach ( array_slice( $undo, 0, 30 ) as $f ) {
                    $d = json_decode( (string) file_get_contents( $f ), true );
                    echo '<li><code>' . esc_html( basename( $f ) ) . '</code> ' . esc_html( $d['label'] ?? '' ) . '</li>';
                }
                echo '</ul>';
            } else {
                echo '<p>None yet.</p>';
            }
            ?>
        </section>
        <?php
    }

    private static function view_settings(): void {
        $f = fn( $k, $d = '' ) => esc_attr( (string) get_option( $k, $d ) );
        ?>
        <form method="post" action="options.php" class="wpmcp-settings">
            <?php settings_fields( 'lucmcp' ); ?>

            <section class="wpmcp-card">
                <h2>Security</h2>
                <p>
                    <label for="lucmcp_allowed_ips"><strong>Allowed IP addresses</strong></label>
                    <textarea id="lucmcp_allowed_ips" name="lucmcp_allowed_ips" rows="3" class="large-text code" aria-describedby="lucmcp_ips_d"><?php echo esc_textarea( (string) get_option( 'lucmcp_allowed_ips', '' ) ); ?></textarea>
                    <span id="lucmcp_ips_d" class="wpmcp-muted">One per line. Empty = any IP (the token is still required). Your IP: <code><?php echo esc_html( $_SERVER['REMOTE_ADDR'] ?? '' ); ?></code></span>
                </p>
                <p>
                    <label for="lucmcp_backups_keep"><strong>Backups kept per file</strong></label><br>
                    <input id="lucmcp_backups_keep" type="number" min="1" max="100" name="lucmcp_backups_keep" value="<?php echo $f( 'lucmcp_backups_keep', 10 ); ?>" class="small-text">
                </p>
            </section>

            <section class="wpmcp-card">
                <h2>SSH (for the SSH connect command)</h2>
                <div class="wpmcp-fields">
                    <p><label for="lucmcp_ssh_host">Host</label><input id="lucmcp_ssh_host" name="lucmcp_ssh_host" value="<?php echo $f( 'lucmcp_ssh_host' ); ?>" class="regular-text" autocomplete="off" placeholder="203.0.113.10"></p>
                    <p><label for="lucmcp_ssh_port">Port</label><input id="lucmcp_ssh_port" name="lucmcp_ssh_port" value="<?php echo $f( 'lucmcp_ssh_port', '22' ); ?>" class="small-text" inputmode="numeric"></p>
                    <p><label for="lucmcp_ssh_user">User</label><input id="lucmcp_ssh_user" name="lucmcp_ssh_user" value="<?php echo $f( 'lucmcp_ssh_user' ); ?>" class="regular-text" autocomplete="off"></p>
                    <p><label for="lucmcp_ssh_key">Private key path (on your computer)</label><input id="lucmcp_ssh_key" name="lucmcp_ssh_key" value="<?php echo $f( 'lucmcp_ssh_key' ); ?>" class="regular-text" placeholder="~/.ssh/id_ed25519" autocomplete="off"></p>
                </div>
            </section>

            <section class="wpmcp-card">
                <h2>Git</h2>
                <div class="wpmcp-fields">
                    <p><label for="lucmcp_git_path">Git binary</label><input id="lucmcp_git_path" name="lucmcp_git_path" value="<?php echo $f( 'lucmcp_git_path', 'git' ); ?>" class="regular-text"></p>
                    <p><label for="lucmcp_git_user">Commit name</label><input id="lucmcp_git_user" name="lucmcp_git_user" value="<?php echo $f( 'lucmcp_git_user' ); ?>" class="regular-text" autocomplete="name"></p>
                    <p><label for="lucmcp_git_email">Commit email</label><input id="lucmcp_git_email" type="email" name="lucmcp_git_email" value="<?php echo $f( 'lucmcp_git_email' ); ?>" class="regular-text" autocomplete="email"></p>
                </div>
            </section>

            <?php submit_button( 'Save settings' ); ?>
        </form>
        <?php
    }

    // ── Pieces ────────────────────────────────────────────────────────────────

    /** Read-only URL key for ChatGPT and other clients without custom headers. */
    private static function readonly_card(): void {
        $created = (int) get_option( 'lucmcp_readonly_key_created', 0 );
        $active  = get_option( 'lucmcp_readonly_key_hash', '' ) !== '';
        $flash   = get_transient( 'lucmcp_ro_flash_' . get_current_user_id() );
        if ( $flash ) delete_transient( 'lucmcp_ro_flash_' . get_current_user_id() );
        $base    = get_rest_url( null, 'wpmcp/v1/mcp/k/' );
        ?>
        <section class="wpmcp-card" aria-labelledby="wpmcp-ro-h">
            <h2 id="wpmcp-ro-h">ChatGPT &amp; other apps <span class="wpmcp-tag">Read-only key</span></h2>
            <p class="wpmcp-muted">For apps that cannot send a token header, such as ChatGPT connectors (Developer mode → Create connector → Authentication: <em>No authentication</em>). The key is part of the URL and allows only reading: files, site health, plugins, cron, error log. No changes, no SQL and no user data.</p>

            <?php if ( $flash ) : ?>
                <div class="notice notice-warning inline"><p><strong>Copy this URL now.</strong> It is shown only once; only a hash of the key is stored.</p></div>
                <div class="wpmcp-code">
                    <pre tabindex="0"><code><?php echo esc_html( $base . $flash ); ?></code></pre>
                    <span id="wpmcp-ro-url" hidden><?php echo esc_html( $base . $flash ); ?></span>
                    <?php self::copy_button( 'wpmcp-ro-url', 'Copy read-only URL' ); ?>
                </div>
            <?php elseif ( $active ) : ?>
                <p><strong>Active</strong> since <?php echo esc_html( human_time_diff( $created ) ); ?> ago. URL: <code><?php echo esc_html( $base ); ?>••••••</code></p>
            <?php else : ?>
                <p>No read-only key.</p>
            <?php endif; ?>

            <form method="post" class="wpmcp-inline">
                <?php wp_nonce_field( 'lucmcp_action' ); ?>
                <button type="submit" name="lucmcp_action" value="ro_new" class="button button-primary"
                    <?php if ( $active ) : ?>onclick="return confirm('Create a new key? The current URL stops working.');"<?php endif; ?>>
                    <?php echo $active ? 'Replace key' : 'Create read-only key'; ?>
                </button>
                <?php if ( $active ) : ?>
                    <button type="submit" name="lucmcp_action" value="ro_revoke" class="button button-link-delete" onclick="return confirm('Revoke the read-only key? Connected apps lose access immediately.');">Revoke</button>
                <?php endif; ?>
            </form>
        </section>
        <?php
    }

    private static function method_card( string $id, string $title, string $tag, string $desc, string $cmd ): void {
        ?>
        <section class="wpmcp-card" aria-labelledby="<?php echo esc_attr( $id ); ?>-h">
            <h2 id="<?php echo esc_attr( $id ); ?>-h"><?php echo esc_html( $title ); ?> <span class="wpmcp-tag"><?php echo esc_html( $tag ); ?></span></h2>
            <p class="wpmcp-muted"><?php echo esc_html( $desc ); ?></p>
            <?php
            // Show the command with the token masked; the copy button copies the full command.
            $token  = (string) get_option( 'lucmcp_token', '' );
            $masked = $token !== '' ? str_replace( $token, str_repeat( '•', 12 ), $cmd ) : $cmd;
            ?>
            <div class="wpmcp-code">
                <pre tabindex="0"><code><?php echo esc_html( $masked ); ?></code></pre>
                <span id="<?php echo esc_attr( $id ); ?>" hidden><?php echo esc_html( $cmd ); ?></span>
                <?php self::copy_button( $id, 'Copy ' . $title . ' command' ); ?>
            </div>
        </section>
        <?php
    }

    private static function copy_button( string $target, string $label ): void {
        ?>
        <span class="wpmcp-copy">
            <button type="button" class="button wpmcp-copy-btn" command="--copy" commandfor="<?php echo esc_attr( $target ); ?>" aria-label="<?php echo esc_attr( $label ); ?>">
                <span class="wpmcp-copy-ico" aria-hidden="true"></span><span aria-hidden="true">Copy</span>
            </button>
            <span class="wpmcp-tip" role="status"></span>
        </span>
        <?php
    }

    private static function activity_table( array $log, string $id ): void {
        if ( ! $log ) {
            echo '<p>No activity yet.</p>';
            return;
        }
        ?>
        <div class="wpmcp-table-wrap" tabindex="0" role="region" aria-label="Activity log">
            <table class="wpmcp-table" id="<?php echo esc_attr( $id ); ?>" style="--l1:'When';--l2:'Event';--l3:'Details'">
                <thead><tr><th scope="col">When</th><th scope="col">Event</th><th scope="col">Details</th></tr></thead>
                <tbody>
                <?php foreach ( $log as $e ) :
                    $ctx  = (array) ( $e['ctx'] ?? [] );
                    $ev   = (string) ( $e['event'] ?? '' );
                    $kind = str_contains( $ev, 'FAIL' ) || str_contains( $ev, 'ERROR' ) || str_contains( $ev, 'ROLLBACK' ) ? 'bad' : ( str_contains( $ev, 'WRITE' ) || str_contains( $ev, 'UPDATE' ) || str_contains( $ev, 'SET' ) || str_contains( $ev, 'REPLACE' ) ? 'change' : 'info' );
                    $ts   = strtotime( (string) ( $e['time'] ?? '' ) );
                    $bits = [];
                    foreach ( $ctx as $k => $v ) $bits[] = $k . ': ' . ( is_scalar( $v ) ? $v : wp_json_encode( $v ) );
                    ?>
                    <tr>
                        <th scope="row"><time datetime="<?php echo esc_attr( (string) ( $e['time'] ?? '' ) ); ?>"><?php echo esc_html( $ts ? human_time_diff( $ts, current_time( 'timestamp' ) ) . ' ago' : '' ); ?></time></th>
                        <td><span class="wpmcp-ev wpmcp-ev--<?php echo esc_attr( $kind ); ?>"><?php echo esc_html( $ev ); ?></span></td>
                        <td class="wpmcp-ctx"><?php echo esc_html( implode( ' · ', $bits ) ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    // ── Actions ───────────────────────────────────────────────────────────────

    /** @return array{0:string,1:string}|null */
    private static function handle_actions(): ?array {
        if ( empty( $_POST['lucmcp_action'] ) ) {
            return isset( $_GET['settings-updated'] ) ? [ 'success', 'Saved.' ] : null;
        }
        check_admin_referer( 'lucmcp_action' );

        switch ( sanitize_key( $_POST['lucmcp_action'] ) ) {
            case 'rotate':
                update_option( 'lucmcp_token', wp_generate_password( 48, false ), false );
                LucMCP_Auth::log( 'TOKEN_ROTATED', [ 'user' => wp_get_current_user()->user_login ] );
                return [ 'success', 'Token rotated. Update every Claude Code setup that used the old one.' ];

            case 'refresh_health':
                delete_transient( 'lucmcp_health' );
                return [ 'success', 'Site health refreshed.' ];

            case 'ro_new':
                // Shown once on the next render, then deleted.
                set_transient( 'lucmcp_ro_flash_' . get_current_user_id(), LucMCP_Auth::new_readonly_key(), 10 * MINUTE_IN_SECONDS );
                LucMCP_Auth::log( 'READONLY_KEY_CREATED', [ 'user' => wp_get_current_user()->user_login ] );
                return [ 'success', 'Read-only key created. Copy the URL below now.' ];

            case 'ro_revoke':
                LucMCP_Auth::revoke_readonly_key();
                LucMCP_Auth::log( 'READONLY_KEY_REVOKED', [ 'user' => wp_get_current_user()->user_login ] );
                return [ 'success', 'Read-only key revoked.' ];

            case 'restore':
                try {
                    LucMCP_Edit::$admin_override = true;
                    $msg = LucMCP_Edit::restore( [
                        'path'   => sanitize_text_field( wp_unslash( $_POST['path'] ?? '' ) ),
                        'backup' => sanitize_file_name( wp_unslash( $_POST['backup'] ?? '' ) ),
                    ] );
                    return [ 'success', strtok( $msg, "\n" ) ];
                } catch ( \Throwable $e ) {
                    return [ 'error', $e->getMessage() ];
                } finally {
                    LucMCP_Edit::$admin_override = false;
                }
        }
        return null;
    }

    public static function apply_git_identity(): void {
        if ( ! LucMCP_Shell::available() ) return;
        $git = escapeshellcmd( get_option( 'lucmcp_git_path', 'git' ) ?: 'git' );
        try {
            foreach ( [ 'user.name' => get_option( 'lucmcp_git_user', '' ), 'user.email' => get_option( 'lucmcp_git_email', '' ) ] as $k => $v ) {
                if ( $v !== '' ) LucMCP_Shell::run( "$git config $k " . escapeshellarg( (string) $v ), LucMCP_Tools::root(), 10 );
            }
        } catch ( \Throwable $e ) {
            // Not fatal for the settings page.
        }
    }

    /** Kept for compatibility. */
    public static function exec_available(): bool {
        return LucMCP_Shell::available();
    }

    // ── Data helpers ──────────────────────────────────────────────────────────

    private static function url( string $view ): string {
        return admin_url( 'tools.php?page=lucmcp' . ( $view === 'overview' ? '' : '&view=' . $view ) );
    }

    private static function state( int $last ): array {
        $ago = $last ? time() - $last : null;
        if ( $ago !== null && $ago <= 30 )  return [ 'key' => 'live', 'label' => 'Live' ];
        if ( $ago !== null && $ago <= 600 ) return [ 'key' => 'recent', 'label' => 'Recently active' ];
        return [ 'key' => 'idle', 'label' => $last ? 'Idle' : 'Not connected' ];
    }

    private static function health_cached(): array {
        $h = get_transient( 'lucmcp_health' );
        if ( is_array( $h ) ) return $h;
        try {
            $h          = LucMCP_Site::health();
            $h['_time'] = time();
            set_transient( 'lucmcp_health', $h, 10 * MINUTE_IN_SECONDS );
            return $h;
        } catch ( \Throwable $e ) {
            return [ 'error' => 'Health check failed: ' . $e->getMessage() ];
        }
    }

    /** File backups, newest first. */
    private static function file_backups(): array {
        $out = [];
        foreach ( glob( LucMCP_Tools::backup_dir() . '/*.bak' ) ?: [] as $f ) {
            $name = basename( $f );
            if ( ! preg_match( '/^(.+)\.(\d{8}-\d{6})(?:-\d+)?\.bak$/', $name, $m ) ) continue;
            $out[] = [
                'name' => $name,
                'path' => str_replace( '__', '/', $m[1] ),
                'time' => (int) filemtime( $f ),
                'size' => (int) filesize( $f ),
            ];
        }
        usort( $out, fn( $a, $b ) => $b['time'] <=> $a['time'] );
        return $out;
    }

    // ── Admin bar indicator ───────────────────────────────────────────────────

    public static function admin_bar_node( $wp_admin_bar ): void {
        if ( ! current_user_can( 'manage_options' ) ) return;
        $state = self::state( (int) get_option( 'lucmcp_last_seen', 0 ) );
        $wp_admin_bar->add_node( [
            'id'    => 'lucmcp-status',
            'title' => '<span class="lucmcp-ab-dot lucmcp-ab-dot--' . esc_attr( $state['key'] ) . '" aria-hidden="true"></span><span class="lucmcp-ab-label">MCP · ' . esc_html( $state['label'] ) . '</span>',
            'href'  => self::url( 'overview' ),
        ] );
    }

    public static function enqueue_status_assets(): void {
        if ( ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) ) return;
        ?>
        <style id="lucmcp-ab-css">
            #wpadminbar #wp-admin-bar-lucmcp-status > .ab-item { display: flex; align-items: center; gap: 6px; }
            .lucmcp-ab-dot { inline-size: 9px; block-size: 9px; border-radius: 50%; background: #d63638; }
            .lucmcp-ab-dot--live { background: #00a32a; }
            .lucmcp-ab-dot--recent { background: #dba617; }
            @media (forced-colors: active) { .lucmcp-ab-dot { background: CanvasText; } }
        </style>
        <script id="lucmcp-ab-js">
        (() => {
            const url = <?php echo wp_json_encode( rest_url( 'wpmcp/v1/status' ) ); ?>;
            const nonce = <?php echo wp_json_encode( wp_create_nonce( 'wp_rest' ) ); ?>;
            const set = (key, label) => {
                const node = document.getElementById('wp-admin-bar-lucmcp-status');
                if (!node) return;
                node.querySelector('.lucmcp-ab-dot').className = 'lucmcp-ab-dot lucmcp-ab-dot--' + key;
                node.querySelector('.lucmcp-ab-label').textContent = 'MCP · ' + label;
            };
            const poll = () => fetch(url, { headers: { 'X-WP-Nonce': nonce } })
                .then(r => r.ok ? r.json() : null)
                .then(d => {
                    if (!d) return;
                    if (d.connected) set('live', 'Live');
                    else if (d.seconds_ago !== null && d.seconds_ago <= 600) set('recent', 'Recently active');
                    else set('idle', d.last_seen ? 'Idle' : 'Not connected');
                })
                .catch(() => {});
            // Every 30 s, only while the tab is visible.
            let timer = null;
            const start = () => { if (!timer) { poll(); timer = setInterval(poll, 30000); } };
            const stop = () => { clearInterval(timer); timer = null; };
            document.addEventListener('visibilitychange', () => document.hidden ? stop() : start());
            if (!document.hidden) setTimeout(start, 1500);
        })();
        </script>
        <?php
    }

    // ── Styles & scripts ─────────────────────────────────────────────────────

    private static function styles(): void {
        ?>
        <style>
        .wpmcp {
            --wpmcp-accent: var(--wp-admin-theme-color, #2271b1);
            --wpmcp-text: #1d2327;
            --wpmcp-muted: #50575e;
            --wpmcp-line: #dcdcde;
            --wpmcp-surface: #fff;
            --wpmcp-ok: #007017;
            --wpmcp-warn: #8a4b00;
            --wpmcp-bad: #b32d2e;
            --wpmcp-radius: 12px;
            max-inline-size: 1200px;
            color: var(--wpmcp-text);
        }
        .wpmcp-head { display: flex; flex-wrap: wrap; gap: 1rem; align-items: center; justify-content: space-between; margin-block: 1rem 1.25rem; }
        .wpmcp-title { font-size: 1.6rem; font-weight: 600; margin: 0; padding: 0; display: flex; align-items: baseline; gap: .6rem; }
        .wpmcp-ver { font-size: .8rem; font-weight: 500; color: var(--wpmcp-muted); background: #f0f0f1; border-radius: 999px; padding: .15rem .6rem; }
        .wpmcp-sub { margin: .3rem 0 0; color: var(--wpmcp-muted); }
        .wpmcp-pill { display: inline-flex; align-items: center; gap: .5rem; margin: 0; padding: .45rem .9rem; border-radius: 999px; border: 1px solid var(--wpmcp-line); background: var(--wpmcp-surface); font-weight: 600; }
        .wpmcp-dot { inline-size: .65rem; block-size: .65rem; border-radius: 50%; background: var(--wpmcp-bad); }
        .wpmcp-pill--live .wpmcp-dot { background: #00a32a; }
        .wpmcp-pill--recent .wpmcp-dot { background: #dba617; }
        @media (prefers-reduced-motion: no-preference) {
            .wpmcp-pill--live .wpmcp-dot { animation: wpmcp-pulse 1.8s ease-in-out infinite; }
        }
        @keyframes wpmcp-pulse { 50% { box-shadow: 0 0 0 .4rem rgb(0 163 42 / 0); } 0% { box-shadow: 0 0 0 0 rgb(0 163 42 / .5); } }

        .wpmcp-nav { display: flex; gap: .25rem; overflow: auto hidden; scrollbar-width: none; border-block-end: 1px solid var(--wpmcp-line); margin-block-end: 1.25rem; }
        .wpmcp-nav a { position: relative; flex: none; padding: .7rem 1rem; color: var(--wpmcp-muted); text-decoration: none; font-weight: 500; }
        .wpmcp-nav a:hover { color: var(--wpmcp-text); }
        .wpmcp-nav a:focus-visible { outline: 2px solid var(--wpmcp-accent); outline-offset: -2px; box-shadow: none; }
        .wpmcp-nav a[aria-current="page"] { color: var(--wpmcp-accent); }
        .wpmcp-nav a[aria-current="page"]::after { content: ""; position: absolute; inset: auto 0 0; border-block-end: 3px solid var(--wpmcp-accent); }

        .wpmcp-grid { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fit, minmax(min(100%, 300px), 1fr)); }
        .wpmcp-card { background: var(--wpmcp-surface); border: 1px solid var(--wpmcp-line); border-radius: var(--wpmcp-radius); padding: 1.1rem 1.25rem; margin-block-end: 1rem; }
        .wpmcp-grid .wpmcp-card { margin: 0; }
        .wpmcp-card--wide { grid-column: 1 / -1; }
        .wpmcp-card h2 { font-size: 1rem; margin: 0 0 .6rem; display: flex; align-items: center; gap: .5rem; }
        .wpmcp-card-head { display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-block-end: .6rem; }
        .wpmcp-card-head h2 { margin: 0; }
        .wpmcp-big { font-size: 1.6rem; font-weight: 600; margin: .2rem 0; }
        .wpmcp-muted { color: var(--wpmcp-muted); }
        .wpmcp-tag { font-size: .72rem; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; color: var(--wpmcp-accent); border: 1px solid currentColor; border-radius: 999px; padding: .05rem .5rem; }

        .wpmcp-dl { display: grid; grid-template-columns: auto 1fr; gap: .3rem 1rem; margin: .8rem 0 0; }
        .wpmcp-dl dt { color: var(--wpmcp-muted); }
        .wpmcp-dl dd { margin: 0; font-weight: 500; }
        .wpmcp-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(120px, 1fr)); gap: .75rem; margin: 1rem 0 .5rem; }
        .wpmcp-stats div { background: #f6f7f7; border-radius: 8px; padding: .6rem .75rem; }
        .wpmcp-stats dt { font-size: .78rem; color: var(--wpmcp-muted); }
        .wpmcp-stats dd { margin: .15rem 0 0; font-size: 1.05rem; font-weight: 600; }

        .wpmcp-issues { margin: 0; padding: 0; list-style: none; display: grid; gap: .4rem; }
        .wpmcp-issues li { display: flex; gap: .55rem; align-items: baseline; }
        .wpmcp-ico { display: inline-grid; place-items: center; flex: none; inline-size: 1.25rem; block-size: 1.25rem; border-radius: 50%; font-size: .75rem; font-weight: 700; color: #fff; }
        .is-ok .wpmcp-ico { background: var(--wpmcp-ok); }
        .is-warn .wpmcp-ico { background: var(--wpmcp-warn); }

        .wpmcp-switches { display: grid; gap: .25rem; }
        .wpmcp-switch { display: flex; align-items: center; justify-content: space-between; gap: 1rem; padding: .6rem 0; border-block-end: 1px solid #f0f0f1; cursor: pointer; }
        .wpmcp-switch > span { display: grid; gap: .1rem; }
        /* Same look in every browser: native switch where supported, styled checkbox elsewhere. */
        .wpmcp-switch input[type="checkbox"] {
            appearance: none; flex: none; margin: 0; cursor: pointer;
            inline-size: 2.75rem; block-size: 1.5rem; border-radius: 999px;
            background: #8c8f94; border: 0; position: relative; transition: background .15s;
        }
        .wpmcp-switch input[type="checkbox"]::before {
            content: ""; position: absolute; inset-block-start: 3px; inset-inline-start: 3px;
            inline-size: calc(1.5rem - 6px); block-size: calc(1.5rem - 6px); border-radius: 50%;
            background: #fff; transition: translate .15s; margin: 0;
        }
        .wpmcp-switch input[type="checkbox"]:checked { background: var(--wpmcp-accent); }
        .wpmcp-switch input[type="checkbox"]:checked::before { translate: 1.25rem 0; content: ""; }
        .wpmcp-switch input[type="checkbox"]:focus-visible { outline: 3px solid var(--wpmcp-accent); outline-offset: 3px; box-shadow: none; }
        @media (forced-colors: active) {
            .wpmcp-switch input[type="checkbox"] { border: 2px solid ButtonText; }
            .wpmcp-switch input[type="checkbox"]::before { background: ButtonText; }
            .wpmcp-switch input[type="checkbox"]:checked { background: Highlight; }
        }
        @media (prefers-reduced-motion: reduce) {
            .wpmcp-switch input, .wpmcp-switch input::before { transition: none; }
        }

        .wpmcp-methods { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fit, minmax(min(100%, 340px), 1fr)); }
        .wpmcp-methods .wpmcp-card { margin: 0; display: flex; flex-direction: column; }
        .wpmcp-code { position: relative; margin-block-start: auto; }
        .wpmcp-code pre { margin: 0; padding: .8rem 1rem; padding-inline-end: 5.5rem; background: #1d2327; color: #f0f0f1; border-radius: 8px; overflow-x: auto; font-size: 12px; line-height: 1.5; white-space: pre-wrap; word-break: break-all; }
        .wpmcp-code pre:focus-visible { outline: 3px solid var(--wpmcp-accent); outline-offset: 2px; }
        .wpmcp-code .wpmcp-copy { position: absolute; inset-block-start: .5rem; inset-inline-end: .5rem; }
        .wpmcp-token { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
        .wpmcp-token code { font-size: 13px; padding: .4rem .6rem; border-radius: 6px; word-break: break-all; }
        .wpmcp-inline { display: inline-flex; align-items: center; gap: .5rem; margin: 0; }

        .wpmcp-copy { position: relative; display: inline-flex; }
        .wpmcp-copy-btn { min-inline-size: 24px; min-block-size: 24px; display: inline-flex !important; align-items: center; gap: .35rem; }
        .wpmcp-copy-ico { inline-size: .9rem; block-size: .9rem; border: 2px solid currentColor; border-radius: 3px; box-shadow: 3px -3px 0 -1px currentColor; }
        .wpmcp-copy-btn[data-copied] .wpmcp-copy-ico { border: 0; box-shadow: none; inline-size: auto; block-size: auto; }
        .wpmcp-copy-btn[data-copied] .wpmcp-copy-ico::before { content: "✓"; font-weight: 700; }
        .wpmcp-tip { position: absolute; inset-block-start: calc(100% + 6px); inset-inline-end: 0; background: #1d2327; color: #fff; font-size: 12px; padding: .2rem .5rem; border-radius: 4px; white-space: nowrap; opacity: 0; transition: opacity .15s; pointer-events: none; }
        .wpmcp-tip:not(:empty) { opacity: 1; }

        .wpmcp-table-wrap { overflow: auto; max-block-size: min(560px, 75vh); container-type: inline-size; border: 1px solid #f0f0f1; border-radius: 8px; }
        .wpmcp-table-wrap:focus-visible { outline: 3px solid var(--wpmcp-accent); outline-offset: 2px; }
        .wpmcp-table { inline-size: 100%; border-collapse: separate; border-spacing: 0; }
        .wpmcp-table th, .wpmcp-table td { text-align: start; padding: .55rem .75rem; border-block-end: 1px solid #f0f0f1; vertical-align: top; }
        .wpmcp-table thead { position: sticky; inset-block-start: 0; z-index: 1; background: #f6f7f7; }
        .wpmcp-table thead th { font-size: .78rem; text-transform: uppercase; letter-spacing: .03em; color: var(--wpmcp-muted); }
        .wpmcp-table tbody th { font-weight: 500; white-space: nowrap; background: var(--wpmcp-surface); }
        .wpmcp-ctx { color: var(--wpmcp-muted); font-size: 12.5px; word-break: break-word; }
        .wpmcp-ev { font-family: ui-monospace, SFMono-Regular, Consolas, monospace; font-size: 12px; padding: .1rem .45rem; border-radius: 4px; border: 1px solid currentColor; }
        .wpmcp-ev--bad { color: var(--wpmcp-bad); }
        .wpmcp-ev--change { color: var(--wpmcp-accent); }
        .wpmcp-ev--info { color: var(--wpmcp-muted); }
        @container (width < 560px) {
            .wpmcp-table, .wpmcp-table tbody, .wpmcp-table tr, .wpmcp-table th, .wpmcp-table td { display: block; }
            .wpmcp-table thead { display: none; }
            .wpmcp-table tr { border-block-end: 1px solid var(--wpmcp-line); padding-block: .4rem; }
            .wpmcp-table th, .wpmcp-table td { border: 0; padding-block: .2rem; }
            .wpmcp-table td:nth-child(2)::before { content: var(--l2) ": "; color: var(--wpmcp-muted); }
            .wpmcp-table td:nth-child(3)::before { content: var(--l3) ": "; color: var(--wpmcp-muted); }
        }

        .wpmcp-list { margin: 0; padding-inline-start: 1.1rem; }
        .wpmcp-list li { margin-block: .25rem; }
        .wpmcp-fields { display: grid; gap: .25rem 1.5rem; grid-template-columns: repeat(auto-fit, minmax(min(100%, 260px), 1fr)); }
        .wpmcp-fields label { display: block; font-weight: 500; margin-block-end: .25rem; }
        .wpmcp-fields input { inline-size: 100%; max-inline-size: 100%; }
        </style>
        <?php
    }

    private static function scripts(): void {
        ?>
        <script>
        (() => {
            const root = document.querySelector('.wpmcp');
            if (!root) return;

            // Access switches save immediately.
            root.querySelectorAll('form[data-autosubmit] input[type="checkbox"]').forEach(input => {
                input.addEventListener('change', () => input.form.requestSubmit());
            });

            // Show / hide the token.
            root.querySelectorAll('[data-reveal]').forEach(btn => {
                btn.addEventListener('click', () => {
                    const el = document.getElementById(btn.dataset.reveal);
                    const show = btn.getAttribute('aria-pressed') !== 'true';
                    el.textContent = show ? el.dataset.secret : '•'.repeat(24);
                    btn.setAttribute('aria-pressed', String(show));
                    btn.textContent = show ? 'Hide' : 'Show';
                });
            });

            // Copy buttons (Invoker Commands with a click fallback).
            const timers = new WeakMap();
            let lastMessage = '';
            const report = (button, ok) => {
                const tip = button.nextElementSibling;
                clearTimeout(timers.get(button));
                button.removeAttribute('data-copied');
                let message = ok ? 'Copied' : 'Copy failed';
                if (message === lastMessage) message += ' ';
                lastMessage = message;
                tip.textContent = '';
                if (ok) button.setAttribute('data-copied', '');
                requestAnimationFrame(() => (tip.textContent = message));
                timers.set(button, setTimeout(() => {
                    button.removeAttribute('data-copied');
                    tip.textContent = '';
                }, 2000));
            };
            const copy = async (button, target) => {
                const text = target.innerText.trim() || target.textContent.trim();
                if (!text) return;
                try {
                    await navigator.clipboard.writeText(text);
                    report(button, true);
                } catch {
                    report(button, false);
                }
            };
            if ('CommandEvent' in window) {
                document.addEventListener('command', e => {
                    if (e.command === '--copy') copy(e.source, e.target);
                }, true);
            } else {
                document.addEventListener('click', e => {
                    if (e.defaultPrevented) return;
                    const b = e.target.closest('button[command="--copy"]');
                    if (!b) return;
                    const t = document.getElementById(b.getAttribute('commandfor'));
                    if (t) copy(b, t);
                });
            }
        })();
        </script>
        <?php
    }
}
