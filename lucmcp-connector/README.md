# LucMCP Connector

WordPress plugin — part of [WordPress MCP Tunnel](https://github.com/pavcieslak/WordPressMCPTunnel).

Exposes your WordPress install as a secure MCP server so Claude Code can read, search, write, and commit files on your live server via an SSH stdio tunnel.

---

## Installation

1. Upload the `lucmcp-connector` folder to `/wp-content/plugins/`
2. Activate in **Plugins → Installed Plugins**
3. Go to **Tools → LucMCP** — a 48-char secret token is auto-generated on activation

---

## Connect Claude Code (SSH — recommended)

Copy the command from **Tools → LucMCP → Instructions** and run it in your terminal:

```bash
claude mcp add-json lucwp-ssh '{
  "type": "stdio",
  "command": "ssh",
  "args": [
    "-i", "~/.ssh/YOUR_PRIVATE_KEY",
    "-o", "StrictHostKeyChecking=accept-new",
    "-p", "YOUR_PORT",
    "YOUR_USER@YOUR_HOST",
    "php /home/USER/domains/SITE/public_html/wp-content/plugins/lucmcp-connector/mcp-stdio.php"
  ]
}'
```

> **SSH host key:** `StrictHostKeyChecking=accept-new` trusts the server's key on the first connection and refuses to connect if it ever changes. Before registering the server, connect once manually (`ssh -p YOUR_PORT YOUR_USER@YOUR_HOST`) and compare the fingerprint with the one shown in your hosting panel, so the right key is saved to `~/.ssh/known_hosts`. Requires OpenSSH 7.6+ (included in current Windows, macOS and Linux).

The command shown in the Instructions tab is pre-filled with your server settings.

Verify: `claude mcp list` — you should see **lucwp-ssh**.

---

## Connect Claude Code (HTTP — fallback)

If SSH isn't available, the plugin also exposes a REST endpoint:

```bash
claude mcp add-json lucwp '{
  "type": "http",
  "url": "https://your-site.com/wp-json/lucmcp/v1",
  "headers": { "X-LucMCP-Token": "YOUR_TOKEN" }
}'
```

> Some CDNs block external POST requests to the WP REST API. SSH is more reliable.

---

## Available tools

| Tool | What it does |
|------|-------------|
| `lucwp_read_file` | Read file contents (with optional line range) |
| `lucwp_write_file` | Write/create a file (backup stored outside the public web root) |
| `lucwp_patch_file` | Replace a block of text in a file |
| `lucwp_list_dir` | List directory contents |
| `lucwp_search_files` | Search text or regex across any file type |
| `lucwp_css_search` | Fast CSS selector/property/value search |
| `lucwp_wp_info` | WP version, active theme, plugins, paths |
| `lucwp_active_theme` | Active theme directory path |
| `lucwp_git_status` | `git status` |
| `lucwp_git_diff` | `git diff` (file or all) |
| `lucwp_git_pull` | `git pull` |
| `lucwp_git_commit` | Stage + commit |
| `lucwp_git_push` | Push to remote |
| `lucwp_git_log` | Recent commits |
| `lucwp_git_branch` | Create/switch branch |
| `lucwp_git_init` | Initialize a git repo |
| `lucwp_git_remote_setup` | Add or update a git remote |

---

## Security

| Feature | Default | Notes |
|---------|---------|-------|
| Token auth | Always on | 48-char random token, rotatable in admin |
| IP allowlist | Off | Lock to your dev machine IP in Settings |
| File write scope | WordPress root | Cannot escape the WP install directory |

---

## Requirements

- WordPress 6.0+
- PHP 8.0+
- SSH access to server (for SSH transport)
- HTTPS (for HTTP transport)
- Git on server (optional — for Git tools)
- Claude Code CLI on your dev machine

---

Made by [Lucmedia](https://lucmedia.pl)
