<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class LucMCP_Admin {

    public static function register(): void {
        add_management_page( 'WP MCP Tunnel', 'WP MCP', 'manage_options', 'lucmcp', [ __CLASS__, 'page' ] );
    }

    public static function settings(): void {
        register_setting( 'lucmcp', 'lucmcp_allow_write',  [ 'type' => 'boolean', 'default' => false ] );
        register_setting( 'lucmcp', 'lucmcp_allow_git',    [ 'type' => 'boolean', 'default' => false ] );
        register_setting( 'lucmcp', 'lucmcp_allowed_ips',  [ 'type' => 'string',  'default' => '' ] );
        register_setting( 'lucmcp', 'lucmcp_git_path',     [ 'type' => 'string',  'default' => 'git' ] );
        register_setting( 'lucmcp', 'lucmcp_git_user',     [ 'type' => 'string',  'default' => '' ] );
        register_setting( 'lucmcp', 'lucmcp_git_email',    [ 'type' => 'string',  'default' => '' ] );
        register_setting( 'lucmcp', 'lucmcp_ssh_host',     [ 'type' => 'string',  'default' => '' ] );
        register_setting( 'lucmcp', 'lucmcp_ssh_port',     [ 'type' => 'string',  'default' => '22' ] );
        register_setting( 'lucmcp', 'lucmcp_ssh_user',     [ 'type' => 'string',  'default' => '' ] );
        register_setting( 'lucmcp', 'lucmcp_ssh_key',      [ 'type' => 'string',  'default' => '' ] );
    }

    public static function page(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;

        // Rotate token
        if ( isset( $_POST['lucmcp_rotate'] ) && check_admin_referer( 'lucmcp_rotate' ) ) {
            update_option( 'lucmcp_token', wp_generate_password( 48, false ) );
            echo '<div class="notice notice-success"><p>Token rotated.</p></div>';
        }

        // Apply git user/email to server git config when settings saved
        if ( isset( $_POST['option_page'] ) && $_POST['option_page'] === 'lucmcp' ) {
            self::apply_git_identity();
        }

        $token       = get_option( 'lucmcp_token', '(not set)' );
        $endpoint    = get_rest_url( null, 'wpmcp/v1/mcp' );
        $allow_write = get_option( 'lucmcp_allow_write', false );
        $allow_git   = get_option( 'lucmcp_allow_git', false );
        $allowed_ips = get_option( 'lucmcp_allowed_ips', '' );
        $git_path    = get_option( 'lucmcp_git_path', 'git' );
        $git_user    = get_option( 'lucmcp_git_user', '' );
        $git_email   = get_option( 'lucmcp_git_email', '' );
        $ssh_host    = get_option( 'lucmcp_ssh_host', '' );
        $ssh_port    = get_option( 'lucmcp_ssh_port', '22' );
        $ssh_user    = get_option( 'lucmcp_ssh_user', '' );
        $ssh_key     = get_option( 'lucmcp_ssh_key', '' );
        $github_repo = get_option( 'lucmcp_github_repo', '' );
        $github_user = get_option( 'lucmcp_github_user', '' );
        $log         = array_reverse( get_option( 'lucmcp_log', [] ) );

        $cmd = 'claude mcp add-json wpmcp \'{"type":"http","url":"' . esc_url( $endpoint ) . '","headers":{"X-WPMCPTunnel-Token":"' . esc_attr( $token ) . '"}}\'';

        // Build SSH stdio command
        $stdio_php   = WP_PLUGIN_DIR . '/lucmcp-connector/mcp-stdio.php';
        $ssh_cmd     = '';
        $ssh_ready   = $ssh_host && $ssh_user;
        if ( $ssh_ready ) {
            $ssh_args = [ '-o', 'StrictHostKeyChecking=accept-new' ];
            $key_path = $ssh_key ?: '~/.ssh/YOUR_PRIVATE_KEY';
            $ssh_args[] = '-i'; $ssh_args[] = $key_path;
            if ( $ssh_port && $ssh_port !== '22' ) { $ssh_args[] = '-p'; $ssh_args[] = $ssh_port; }
            $ssh_args[] = $ssh_user . '@' . $ssh_host;
            $ssh_args[] = 'php';
            $ssh_args[] = $stdio_php;
            $ssh_cmd = 'claude mcp add-json wpmcp-ssh \'' . json_encode( [
                'type'    => 'stdio',
                'command' => 'ssh',
                'args'    => $ssh_args,
            ], JSON_UNESCAPED_SLASHES ) . '\'';
        }

        $git_status = self::git_repo_status();
        ?>
        <div class="wrap">
        <h1>🔌 WP MCP Tunnel</h1>
        <p style="color:#555">Claude Code ↔ WordPress secure bridge &mdash; <a href="https://github.com/pavcieslak/WordPressMCPTunnel" target="_blank">GitHub</a></p>

        <?php /* ── Connection ── */ ?>
        <div style="background:#fff;border:1px solid #ddd;border-radius:8px;padding:20px 24px;margin:16px 0;max-width:860px">
            <h2 style="margin-top:0">Connection</h2>
            <table class="form-table" style="max-width:none">
                <tr><th>Endpoint</th><td><code><?php echo esc_html( $endpoint ); ?></code></td></tr>
                <tr><th>Secret token</th><td>
                    <code id="lucmcp-token" style="word-break:break-all"><?php echo esc_html( $token ); ?></code>
                    <form method="post" style="display:inline;margin-left:12px">
                        <?php wp_nonce_field( 'lucmcp_rotate' ); ?>
                        <button name="lucmcp_rotate" value="1" class="button">Rotate token</button>
                    </form>
                </td></tr>
            </table>

            <h3>Option A — SSH stdio (recommended)</h3>
            <p style="color:#555;font-size:13px">
                Runs MCP over SSH — bypasses CDN/WAF restrictions. Fill in the <strong>SSH Connection</strong> settings below, then run this command on your dev machine:
            </p>
            <?php if ( $ssh_ready ): ?>
                <?php self::code_block( $ssh_cmd ); ?>
                <p style="color:#888;font-size:12px;margin-top:6px">
                    Verify: <code>claude mcp list</code> — you should see <strong>wpmcp-ssh</strong> listed.
                </p>
            <?php else: ?>
                <div style="background:#fff8e1;border-left:4px solid #f0a500;padding:10px 14px;border-radius:4px;font-size:13px">
                    ⚠️ Fill in <strong>SSH host</strong> and <strong>SSH username</strong> in Settings below, then come back here for the command.
                </div>
            <?php endif; ?>

            <h3>Option B — HTTP (fallback)</h3>
            <p style="color:#555;font-size:13px">Use only if SSH is not available. May be blocked by CDN/WAF on some hosts.</p>
            <?php self::code_block( $cmd ); ?>
            <p style="color:#888;font-size:12px;margin-top:6px">
                Verify: <code>claude mcp list</code> — you should see <strong>wpmcp</strong> listed.
            </p>

            <h3>GitHub MCP (optional)</h3>
            <p style="color:#555;font-size:13px">Add GitHub MCP to let Claude Code work with PRs and issues. Replace <code>YOUR_GITHUB_PAT</code>:</p>
            <?php self::code_block( 'claude mcp add-json github \'{"type":"http","url":"https://api.githubcopilot.com/mcp","headers":{"Authorization":"Bearer YOUR_GITHUB_PAT"}}\'' ); ?>

            <h3>Open in github.dev (VS Code web)</h3>
            <p style="color:#555;font-size:13px">Once pushed to GitHub, open any file instantly in VS Code web:</p>
            <?php self::code_block( 'https://github.dev/YOUR_ORG/YOUR_REPO/blob/main/path/to/file.css' ); ?>
            <p style="color:#888;font-size:12px">Or press <kbd>.</kbd> on any GitHub repo page to open the whole repo in VS Code web.</p>
        </div>

        <?php /* ── Git / GitHub status ── */ ?>
        <div style="background:#fff;border:1px solid #ddd;border-radius:8px;padding:20px 24px;margin:16px 0;max-width:860px">
            <h2 style="margin-top:0">Version Control Status</h2>
            <?php if ( ! empty( $git_status['exec_disabled'] ) ): ?>
            <div style="background:#fff8e1;border-left:4px solid #f0a500;padding:12px 16px;border-radius:4px;margin-bottom:12px">
                <strong>⚠️ Shell execution is disabled on this server.</strong><br>
                <span style="font-size:13px;color:#555">
                    Git tools (<code>wpmcp_git_*</code>) require the PHP <code>exec()</code> function, which your hosting provider has disabled.
                    File read/write and CSS search tools work normally.<br><br>
                    To enable Git support, ask your host to allow <code>exec()</code> for your account, or switch to a VPS/dedicated server.
                </span>
            </div>
            <?php else: ?>
            <table class="form-table" style="max-width:none">
                <tr>
                    <th>Git repo</th>
                    <td>
                        <?php if ( $git_status['is_repo'] ): ?>
                            <span style="color:#0a5;font-weight:600">✓ Initialised</span>
                            <span style="color:#888;margin-left:8px">Branch: <code><?php echo esc_html( $git_status['branch'] ); ?></code></span>
                        <?php else: ?>
                            <span style="color:#c00">✗ Not initialised</span>
                            <span style="color:#888;margin-left:8px">Use <code>wpmcp_git_init</code> to set up a repo.</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th>Remote origin</th>
                    <td>
                        <?php if ( $git_status['remote'] ): ?>
                            <span style="color:#0a5;font-weight:600">✓ Configured</span>
                            <code style="margin-left:8px"><?php echo esc_html( $git_status['remote_display'] ); ?></code>
                        <?php else: ?>
                            <span style="color:#c00">✗ Not configured</span>
                            <span style="color:#888;margin-left:8px">Use <code>wpmcp_git_remote_setup</code> with your GitHub PAT.</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php if ( $github_repo ): ?>
                <tr>
                    <th>GitHub repo</th>
                    <td>
                        <a href="<?php echo esc_url( $github_repo ); ?>" target="_blank"><?php echo esc_html( $github_repo ); ?></a>
                        <?php if ( $github_user ): ?>
                            &nbsp; (user: <code><?php echo esc_html( $github_user ); ?></code>)
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endif; ?>
                <?php if ( $git_status['is_repo'] ): ?>
                <tr>
                    <th>Working tree</th>
                    <td><pre style="margin:0;font-size:12px;max-height:120px;overflow:auto;background:#f6f6f6;padding:8px;border-radius:4px"><?php echo esc_html( $git_status['status'] ); ?></pre></td>
                </tr>
                <?php endif; ?>
            </table>
            <?php endif; ?>
        </div>

        <?php /* ── Settings ── */ ?>
        <div style="background:#fff;border:1px solid #ddd;border-radius:8px;padding:20px 24px;margin:16px 0;max-width:860px">
            <h2 style="margin-top:0">Settings</h2>
            <form method="post" action="options.php">
                <?php settings_fields( 'lucmcp' ); ?>
                <table class="form-table">
                    <tr>
                        <th>Allow file writes</th>
                        <td>
                            <label><input type="checkbox" name="lucmcp_allow_write" value="1" <?php checked( $allow_write ); ?> />
                            Enable <code>wpmcp_write_file</code> and <code>wpmcp_patch_file</code></label>
                            <p class="description">⚠️ Only enable when actively working with Claude. Disable when idle.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Allow Git operations</th>
                        <td>
                            <label><input type="checkbox" name="lucmcp_allow_git" value="1" <?php checked( $allow_git ); ?> />
                            Enable <code>wpmcp_git_*</code> tools (status, diff, pull, commit, push, branch, init, remote setup)</label>
                            <p class="description">Requires Git installed on the server.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Git binary path</th>
                        <td><input type="text" name="lucmcp_git_path" value="<?php echo esc_attr( $git_path ); ?>" class="regular-text" placeholder="/usr/bin/git" /></td>
                    </tr>
                    <tr>
                        <th>Git commit name</th>
                        <td>
                            <input type="text" name="lucmcp_git_user" value="<?php echo esc_attr( $git_user ); ?>" class="regular-text" placeholder="Your Name" />
                            <p class="description">Used for <code>git config user.name</code> on this server. Required for commits.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Git commit email</th>
                        <td>
                            <input type="text" name="lucmcp_git_email" value="<?php echo esc_attr( $git_email ); ?>" class="regular-text" placeholder="you@example.com" />
                            <p class="description">Used for <code>git config user.email</code> on this server. Required for commits.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Allowed IPs</th>
                        <td>
                            <textarea name="lucmcp_allowed_ips" rows="4" class="large-text"><?php echo esc_textarea( $allowed_ips ); ?></textarea>
                            <p class="description">One IP per line. Leave empty to allow any IP (token still required). Your current IP: <code><?php echo esc_html( $_SERVER['REMOTE_ADDR'] ?? '' ); ?></code></p>
                        </td>
                    </tr>
                    <tr><td colspan="2"><hr style="margin:8px 0"><strong>SSH Connection (for wpmcp-ssh stdio transport)</strong></td></tr>
                    <tr>
                        <th>SSH host</th>
                        <td>
                            <input type="text" name="lucmcp_ssh_host" value="<?php echo esc_attr( $ssh_host ); ?>" class="regular-text" placeholder="your.server.ip" />
                            <p class="description">Server IP or hostname used to SSH into this WordPress server.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>SSH port</th>
                        <td>
                            <input type="text" name="lucmcp_ssh_port" value="<?php echo esc_attr( $ssh_port ); ?>" class="small-text" placeholder="22" />
                            <p class="description">Default is 22. Some managed hosts use a custom port — check your hosting panel.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>SSH username</th>
                        <td>
                            <input type="text" name="lucmcp_ssh_user" value="<?php echo esc_attr( $ssh_user ); ?>" class="regular-text" placeholder="your_ssh_user" />
                            <p class="description">Hosting account username for SSH login.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>SSH key path <span style="font-weight:normal">(on your local machine)</span></th>
                        <td>
                            <input type="text" name="lucmcp_ssh_key" value="<?php echo esc_attr( $ssh_key ); ?>" class="large-text" placeholder="~/.ssh/id_ed25519" />
                            <p class="description">Path to your <strong>private</strong> SSH key on your <strong>local dev machine</strong> (not the server). Example: <code>~/.ssh/id_ed25519</code>. If left empty the generated command uses <code>~/.ssh/YOUR_PRIVATE_KEY</code> as placeholder — replace it with your actual key.</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
        </div>

        <?php /* ── Available tools ── */ ?>
        <div style="background:#fff;border:1px solid #ddd;border-radius:8px;padding:20px 24px;margin:16px 0;max-width:860px">
            <h2 style="margin-top:0">Available tools</h2>
            <table class="widefat striped" style="font-size:13px">
                <thead><tr><th>Tool</th><th>Description</th></tr></thead>
                <tbody>
                <?php foreach ( LucMCP_Tools::definitions() as $t ): ?>
                    <tr>
                        <td><code><?php echo esc_html( $t['name'] ); ?></code></td>
                        <td><?php echo esc_html( $t['description'] ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php /* ── Activity log ── */ ?>
        <div style="background:#fff;border:1px solid #ddd;border-radius:8px;padding:20px 24px;margin:16px 0;max-width:860px">
            <h2 style="margin-top:0">Recent activity log</h2>
            <?php if ( $log ): ?>
            <table class="widefat striped" style="font-size:12px">
                <thead><tr><th>Time</th><th>Event</th><th>Context</th></tr></thead>
                <tbody>
                <?php foreach ( array_slice( $log, 0, 50 ) as $entry ): ?>
                <tr>
                    <td><?php echo esc_html( $entry['time'] ); ?></td>
                    <td><code><?php echo esc_html( $entry['event'] ); ?></code></td>
                    <td><?php echo esc_html( wp_json_encode( $entry['ctx'] ) ); ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
            <p style="color:#888">No activity yet.</p>
            <?php endif; ?>
        </div>

        </div>
        <?php
    }

    // ── Admin bar connection indicator ────────────────────────────────────────

    public static function admin_bar_node( $wp_admin_bar ): void {
        if ( ! current_user_can( 'manage_options' ) ) return;

        $last_seen   = (int) get_option( 'lucmcp_last_seen', 0 );
        $seconds_ago = $last_seen ? ( time() - $last_seen ) : null;

        if ( $last_seen && $seconds_ago <= 30 ) {
            $state = 'connected';
            $label = 'MCP · Live';
            $title = 'Claude is connected right now';
        } elseif ( $last_seen && $seconds_ago <= 120 ) {
            $state = 'recent';
            $label = 'MCP · Recent';
            $title = 'Claude last seen ' . $seconds_ago . 's ago';
        } else {
            $state = 'idle';
            $label = 'MCP · Offline';
            $title = $last_seen ? 'Claude last seen ' . human_time_diff( $last_seen ) . ' ago' : 'Not connected — run the setup command';
        }

        $wp_admin_bar->add_node( [
            'id'    => 'lucmcp-status',
            'title' => '<span class="lucmcp-ab-dot lucmcp-ab-dot--' . esc_attr( $state ) . '" aria-hidden="true"></span>'
                     . '<span class="lucmcp-ab-label">' . esc_html( $label ) . '</span>',
            'href'  => admin_url( 'tools.php?page=lucmcp' ),
            'meta'  => [
                'title' => $title,
                'class' => 'lucmcp-ab-node',
            ],
        ] );
    }

    public static function enqueue_status_assets(): void {
        if ( ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) ) return;

        $status_url = rest_url( 'wpmcp/v1/status' );
        $nonce      = wp_create_nonce( 'wp_rest' );
        ?>
        <style id="lucmcp-ab-css">
        #wpadminbar #wp-admin-bar-lucmcp-status > .ab-item {
            display: flex;
            align-items: center;
            gap: 6px;
            padding: 0 10px;
        }
        .lucmcp-ab-dot {
            display: inline-block;
            width: 9px;
            height: 9px;
            border-radius: 50%;
            flex-shrink: 0;
            transition: background 0.4s;
        }
        .lucmcp-ab-dot--connected {
            background: #22c55e;
            box-shadow: 0 0 0 0 rgba(34,197,94,0.7);
            animation: lucmcp-pulse 1.8s ease-in-out infinite;
        }
        .lucmcp-ab-dot--recent {
            background: #f59e0b;
        }
        .lucmcp-ab-dot--idle {
            background: #ef4444;
        }
        @keyframes lucmcp-pulse {
            0%   { box-shadow: 0 0 0 0   rgba(34,197,94,0.7); }
            60%  { box-shadow: 0 0 0 7px rgba(34,197,94,0);   }
            100% { box-shadow: 0 0 0 0   rgba(34,197,94,0);   }
        }
        .lucmcp-ab-label {
            font-size: 12px;
            font-weight: 500;
            letter-spacing: 0.02em;
        }
        </style>
        <script id="lucmcp-ab-js">
        (function() {
            var statusUrl = <?php echo wp_json_encode( $status_url ); ?>;
            var nonce     = <?php echo wp_json_encode( $nonce ); ?>;

            function setState(state, label, title) {
                var node = document.getElementById('wp-admin-bar-lucmcp-status');
                if (!node) return;
                var dot = node.querySelector('.lucmcp-ab-dot');
                var lbl = node.querySelector('.lucmcp-ab-label');
                var link = node.querySelector('.ab-item');
                if (dot) {
                    dot.className = 'lucmcp-ab-dot lucmcp-ab-dot--' + state;
                }
                if (lbl) lbl.textContent = label;
                if (link) link.title = title;
            }

            function poll() {
                fetch(statusUrl, {
                    headers: { 'X-WP-Nonce': nonce }
                })
                .then(function(r) { return r.ok ? r.json() : null; })
                .then(function(data) {
                    if (!data) return;
                    if (data.connected) {
                        setState('connected', 'MCP · Live', 'Claude is connected right now');
                    } else if (data.seconds_ago !== null && data.seconds_ago <= 120) {
                        setState('recent', 'MCP · Recent', 'Claude last seen ' + data.seconds_ago + 's ago');
                    } else {
                        var when = data.last_seen ? 'last seen a while ago' : 'not connected';
                        setState('idle', 'MCP · Offline', 'Claude ' + when);
                    }
                })
                .catch(function() {
                    setState('idle', 'MCP · Offline', 'Status unavailable');
                });
            }

            // Initial poll after a short delay, then every 5 seconds
            setTimeout(poll, 1000);
            setInterval(poll, 5000);
        })();
        </script>
        <?php
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private static function code_block( string $text ): void {
        ?>
        <div style="background:#1e1e1e;color:#d4d4d4;padding:14px 18px;border-radius:6px;font-family:monospace;font-size:12.5px;word-break:break-all;position:relative">
            <?php echo esc_html( $text ); ?>
            <button onclick="navigator.clipboard.writeText(this.dataset.cmd);this.textContent='✓ Copied';setTimeout(()=>this.textContent='Copy',1500)"
                data-cmd="<?php echo esc_attr( $text ); ?>"
                style="position:absolute;top:10px;right:10px;background:#333;color:#fff;border:1px solid #555;border-radius:4px;padding:3px 10px;cursor:pointer;font-size:11px">Copy</button>
        </div>
        <?php
    }

    public static function exec_available(): bool {
        if ( ! function_exists( 'exec' ) ) return false;
        $disabled = array_map( 'trim', explode( ',', ini_get( 'disable_functions' ) ) );
        return ! in_array( 'exec', $disabled, true );
    }

    private static function git_repo_status(): array {
        $is_repo        = false;
        $branch         = '';
        $remote         = '';
        $remote_display = '';
        $status         = '';
        $exec_disabled  = ! self::exec_available();

        if ( $exec_disabled ) {
            return compact( 'is_repo', 'branch', 'remote', 'remote_display', 'status', 'exec_disabled' );
        }

        $git  = escapeshellcmd( get_option( 'lucmcp_git_path', 'git' ) );
        $cwd  = realpath( ABSPATH );
        $prev = getcwd();
        chdir( $cwd );

        $check = [];
        exec( "$git rev-parse --is-inside-work-tree 2>&1", $check, $code );
        if ( $code === 0 ) {
            $is_repo = true;

            $b = [];
            exec( "$git rev-parse --abbrev-ref HEAD 2>&1", $b );
            $branch = isset( $b[0] ) ? $b[0] : '';

            $r  = [];
            exec( "$git remote get-url origin 2>&1", $r, $rc );
            if ( $rc === 0 && ! empty( $r[0] ) ) {
                $remote         = $r[0];
                $remote_display = preg_replace( '#https?://[^@]+@#', 'https://', $remote );
            }

            $s = [];
            exec( "$git status --short 2>&1", $s );
            $status = $s ? implode( "\n", $s ) : '(clean)';
        }

        chdir( $prev );

        return compact( 'is_repo', 'branch', 'remote', 'remote_display', 'status', 'exec_disabled' );
    }

    private static function apply_git_identity(): void {
        if ( ! self::exec_available() ) return;

        $user  = get_option( 'lucmcp_git_user', '' );
        $email = get_option( 'lucmcp_git_email', '' );
        if ( ! $user && ! $email ) return;

        $git  = escapeshellcmd( get_option( 'lucmcp_git_path', 'git' ) );
        $cwd  = realpath( ABSPATH );
        $prev = getcwd();
        chdir( $cwd );

        if ( $user )  exec( "$git config user.name "  . escapeshellarg( $user ) );
        if ( $email ) exec( "$git config user.email " . escapeshellarg( $email ) );

        chdir( $prev );
    }
}
