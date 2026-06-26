<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class LucMCP_Admin {

    public static function register(): void {
        add_management_page( 'LucMCP Connector', 'LucMCP', 'manage_options', 'lucmcp', [ __CLASS__, 'page' ] );
    }

    public static function settings(): void {
        register_setting( 'lucmcp', 'lucmcp_allow_write', [ 'type' => 'boolean', 'default' => false ] );
        register_setting( 'lucmcp', 'lucmcp_allow_git',   [ 'type' => 'boolean', 'default' => false ] );
        register_setting( 'lucmcp', 'lucmcp_allowed_ips', [ 'type' => 'string',  'default' => '' ] );
        register_setting( 'lucmcp', 'lucmcp_git_path',    [ 'type' => 'string',  'default' => 'git' ] );
    }

    public static function page(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;

        // Rotate token
        if ( isset( $_POST['lucmcp_rotate'] ) && check_admin_referer( 'lucmcp_rotate' ) ) {
            update_option( 'lucmcp_token', wp_generate_password( 48, false ) );
            echo '<div class="notice notice-success"><p>Token rotated.</p></div>';
        }

        $token      = get_option( 'lucmcp_token', '(not set)' );
        $endpoint   = get_rest_url( null, 'lucmcp/v1' );
        $allow_write= get_option( 'lucmcp_allow_write', false );
        $allow_git  = get_option( 'lucmcp_allow_git', false );
        $allowed_ips= get_option( 'lucmcp_allowed_ips', '' );
        $git_path   = get_option( 'lucmcp_git_path', 'git' );
        $log        = array_reverse( get_option( 'lucmcp_log', [] ) );

        $cmd = 'claude mcp add-json lucwp \'{"type":"http","url":"' . esc_url( $endpoint ) . '","headers":{"X-LucMCP-Token":"' . esc_attr( $token ) . '"}}\'';
        ?>
        <div class="wrap">
        <h1>🔌 LucMCP Connector</h1>
        <p style="color:#555">Claude Code integration for WordPress &mdash; <a href="https://lucmedia.pl" target="_blank">Lucmedia</a></p>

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

            <h3>Register with Claude Code</h3>
            <p>Run this command once in your terminal (on your dev machine, not the server):</p>
            <div style="background:#1e1e1e;color:#d4d4d4;padding:14px 18px;border-radius:6px;font-family:monospace;font-size:12.5px;word-break:break-all;position:relative">
                <?php echo esc_html( $cmd ); ?>
                <button onclick="navigator.clipboard.writeText(this.dataset.cmd);this.textContent='✓ Copied';setTimeout(()=>this.textContent='Copy',1500)"
                    data-cmd="<?php echo esc_attr( $cmd ); ?>"
                    style="position:absolute;top:10px;right:10px;background:#333;color:#fff;border:1px solid #555;border-radius:4px;padding:3px 10px;cursor:pointer;font-size:11px">Copy</button>
            </div>
            <p style="color:#888;font-size:12px;margin-top:6px">
                Then verify: <code>claude mcp list</code> — you should see <strong>lucwp</strong> listed.
            </p>

            <h3>GitHub MCP (optional)</h3>
            <p style="color:#555;font-size:13px">Add GitHub MCP to also let Claude Code commit and push directly. Replace <code>YOUR_GITHUB_PAT</code>:</p>
            <div style="background:#1e1e1e;color:#d4d4d4;padding:12px 16px;border-radius:6px;font-family:monospace;font-size:12px;word-break:break-all">
                claude mcp add-json github '{"type":"http","url":"https://api.githubcopilot.com/mcp","headers":{"Authorization":"Bearer YOUR_GITHUB_PAT"}}'
            </div>

            <h3>Open in github.dev (VS Code web)</h3>
            <p style="color:#555;font-size:13px">Once pushed to GitHub, open any file instantly in VS Code web editor:</p>
            <div style="background:#1e1e1e;color:#d4d4d4;padding:12px 16px;border-radius:6px;font-family:monospace;font-size:12px">
                https://github.dev/YOUR_ORG/YOUR_REPO/blob/main/path/to/file.css
            </div>
            <p style="color:#888;font-size:12px">Or press <kbd>.</kbd> on any GitHub repo page to open the whole repo in VS Code web.</p>
        </div>

        <div style="background:#fff;border:1px solid #ddd;border-radius:8px;padding:20px 24px;margin:16px 0;max-width:860px">
            <h2 style="margin-top:0">Settings</h2>
            <form method="post" action="options.php">
                <?php settings_fields( 'lucmcp' ); ?>
                <table class="form-table">
                    <tr>
                        <th>Allow file writes</th>
                        <td>
                            <label><input type="checkbox" name="lucmcp_allow_write" value="1" <?php checked( $allow_write ); ?> />
                            Enable <code>lucwp_write_file</code> (lets Claude write/edit files)</label>
                            <p class="description">⚠️ Only enable when actively working with Claude. Disable when idle.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Allow Git operations</th>
                        <td>
                            <label><input type="checkbox" name="lucmcp_allow_git" value="1" <?php checked( $allow_git ); ?> />
                            Enable <code>lucwp_git_*</code> tools (commit, push, branch)</label>
                            <p class="description">Requires Git installed on the server and a configured repo in ABSPATH.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Git binary path</th>
                        <td><input type="text" name="lucmcp_git_path" value="<?php echo esc_attr( $git_path ); ?>" class="regular-text" placeholder="/usr/bin/git" /></td>
                    </tr>
                    <tr>
                        <th>Allowed IPs</th>
                        <td>
                            <textarea name="lucmcp_allowed_ips" rows="4" class="large-text"><?php echo esc_textarea( $allowed_ips ); ?></textarea>
                            <p class="description">One IP per line. Leave empty to allow any IP (token still required). Your current IP: <code><?php echo esc_html( $_SERVER['REMOTE_ADDR'] ?? '' ); ?></code></p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
        </div>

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
}
