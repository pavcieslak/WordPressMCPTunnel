# WordPress MCP Tunnel

Connect your WordPress site to **Claude Code** as a local MCP (Model Context Protocol) server. Claude can then read, edit, search and commit files on your live server — directly from your terminal.

Works via an **SSH stdio tunnel**, so it bypasses CDN/firewall restrictions and requires no inbound port forwarding.

---

## How it works

```
Your machine (Claude Code CLI)
    │
    └── SSH tunnel (stdio) ──→ WordPress server
                                    │
                                    └── mcp-stdio.php (MCP server)
                                            │
                                            └── WordPress files, DB, Git
```

Claude Code speaks MCP over the SSH tunnel. Your server never needs to accept inbound connections — the tunnel is outbound from your machine.

---

## Quick start

### 1. Install the plugin

Download `lucmcp-connector.zip` from [Releases](../../releases) and upload it via **Plugins → Add New → Upload Plugin** in your WordPress admin. Activate it.

A secret token is auto-generated on activation.

### 2. Configure SSH access

In **Tools → LucMCP → Settings**, fill in:

- **SSH Host** — your server IP or hostname
- **SSH Port** — usually `22`, or whatever your host uses
- **SSH User** — your shell username
- **SSH Key** — path to your **local** private key (e.g. `~/.ssh/id_ed25519`)

> **Tip:** Generate a dedicated SSH key pair and add the public key to your server's `~/.ssh/authorized_keys`. This avoids using password auth.

### 3. Run the setup command

The **Instructions** tab in **Tools → LucMCP** shows a ready-to-run command. Copy it and run it in your terminal — it looks like this:

```bash
claude mcp add-json lucwp-ssh '{
  "type": "stdio",
  "command": "ssh",
  "args": [
    "-i", "~/.ssh/YOUR_KEY",
    "-o", "StrictHostKeyChecking=no",
    "-p", "YOUR_PORT",
    "YOUR_USER@YOUR_HOST",
    "php /path/to/wp-content/plugins/lucmcp-connector/mcp-stdio.php"
  ]
}'
```

Verify with `claude mcp list` — you should see **lucwp-ssh** listed.

That's it. Open `claude` and you're connected.

---

## What Claude can do

| Tool | Description |
|------|-------------|
| `lucwp_read_file` | Read any file (with optional line range) |
| `lucwp_write_file` | Write / create a file (auto-backup as `.bak`) |
| `lucwp_patch_file` | Surgically replace a block of text in a file |
| `lucwp_list_dir` | List a directory |
| `lucwp_search_files` | Search text or regex across any file type |
| `lucwp_css_search` | Fast CSS selector/property/value search |
| `lucwp_wp_info` | WordPress version, active theme, plugins, paths |
| `lucwp_active_theme` | Active theme directory path |
| `lucwp_git_status` | `git status` |
| `lucwp_git_diff` | `git diff` (single file or all) |
| `lucwp_git_pull` | `git pull` |
| `lucwp_git_commit` | Stage and commit |
| `lucwp_git_push` | Push to remote |
| `lucwp_git_log` | Recent commits |
| `lucwp_git_branch` | Create or switch branch |
| `lucwp_git_init` | Initialize a git repo |
| `lucwp_git_remote_setup` | Add or update a git remote |

---

## Example prompts

```
Find all CSS files in the active theme that define a z-index above 100.

Read wp-content/themes/mytheme/style.css lines 1–60.

Change the hero background colour from #ffffff to #f8f8f6 in home.css.

Show git diff, then commit with message "fix: hero background colour" and push.

What WordPress plugins are active and are any outdated?
```

---

## Admin bar status

Once installed, a dot appears in the WordPress admin bar:

| Dot | Meaning |
|-----|---------|
| Green (pulsing) | Claude active in the last 30 seconds |
| Amber | Claude active in the last 2 minutes |
| Red — **MCP · Offline** | Not connected — run the setup command |

---

## Security

| Feature | Default | Notes |
|---------|---------|-------|
| Token authentication | Always on | 48-char random token, rotatable in admin |
| File writes | Controlled by WP settings | Scoped to the WordPress install root |
| Git operations | Available when configured | Requires Git on the server |
| IP allowlist | Off | Optionally lock to your dev machine IP |
| SSH tunnel | Outbound only | No inbound port required |

---

## Requirements

- WordPress 6.0+
- PHP 8.0+
- SSH access to the server (most managed hosts provide this)
- Claude Code CLI installed locally (`npm i -g @anthropic-ai/claude-code`)
- Git on the server (optional — for Git tools only)

---

## HTTP endpoint (alternative)

The plugin also registers a REST endpoint at `/wp-json/lucmcp/v1/` for HTTP transport. This can be used with:

```bash
claude mcp add-json lucwp '{
  "type": "http",
  "url": "https://yoursite.com/wp-json/lucmcp/v1",
  "headers": { "X-LucMCP-Token": "YOUR_TOKEN" }
}'
```

**Note:** Some hosting CDNs (including Hostinger's `hcdn`) block or mangle POST requests to the REST API from external IPs. If HTTP doesn't work, use the SSH tunnel above — it always does.

---

Made by [Lucmedia](https://lucmedia.pl)
