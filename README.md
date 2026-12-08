# WP MCP Tunnel

## Core Concept

WP MCP Tunnel is a WordPress plugin that exposes a Model Context Protocol (MCP) server for a WordPress installation. It lets an MCP-compatible AI client (Claude Code) read, write, patch, and search files on the WordPress install, inspect site/plugin/theme state, and run Git operations against the site's repository — either over an outbound SSH stdio transport or an authenticated HTTP/REST transport.

The plugin does not expose any endpoint that accepts unauthenticated input. All HTTP calls require a per-site bearer token; the SSH transport relies on key-based SSH auth to the host.

## System Architecture

```mermaid
flowchart LR
    A[Claude CLI] -->|MCP protocol| B[MCP Server]
    B -->|stdio, outbound only| C[SSH Tunnel]
    C -->|SSH key auth| D[WordPress Instance]
    B -.->|alternative: HTTPS + bearer token| D

    subgraph D[WordPress Instance]
        E[mcp-stdio.php]
        F[REST endpoint /wp-json/wpmcp/v1/mcp]
        G[WordPress files, DB, Git repo]
        E --> G
        F --> G
    end
```

Two transports are supported:

- **SSH stdio (default, recommended)** — Claude Code spawns `ssh` as a subprocess and speaks MCP over stdin/stdout to `mcp-stdio.php` on the server. No inbound port is opened on the WordPress host; the connection is entirely outbound from the client machine. Bypasses CDN/WAF interference with POST requests.
- **HTTP/REST (fallback)** — the plugin registers `/wp-json/wpmcp/v1/mcp`. Every request must include a valid `X-WPMCPTunnel-Token` header. Some hosting CDNs mangle REST POST bodies from external IPs; use SSH stdio if this happens.

## Prerequisites & Dependencies

- WordPress 6.0+
- PHP 8.0+
- SSH access to the WordPress host (key-based auth), for the SSH transport
- Git installed on the host, for the Git tools only (optional)
- [Claude Code CLI](https://github.com/anthropics/claude-code) installed on the client machine: `npm i -g @anthropic-ai/claude-code`

## Installation & Setup

### 1. Install the plugin

```bash
# Download lucmcp-connector.zip from Releases, then in WP Admin:
# Plugins → Add New → Upload Plugin → activate
```

A secret token (48 chars, random) is generated automatically on activation and stored in `wp_options`.

### 2. Generate a dedicated SSH key (recommended)

```bash
ssh-keygen -t ed25519 -C "wp-mcp-tunnel" -f ~/.ssh/wp_mcp_tunnel
```

Add the resulting public key to the WordPress host's `~/.ssh/authorized_keys`.

### 3. Configure SSH connection details

In WP Admin → **Tools → WP MCP Tunnel → Settings**, set:

| Field | Value |
|---|---|
| SSH Host | Your server's IP or hostname |
| SSH Port | Usually `22`, some hosts use a custom port |
| SSH User | Your shell username on the host |
| SSH Key | Path to the **private** key on your **local** machine, e.g. `~/.ssh/wp_mcp_tunnel` |

### 4. Register the MCP server with Claude Code

The **Instructions** tab on the same settings page generates this command with your values filled in:

```bash
claude mcp add-json wpmcp-ssh '{
  "type": "stdio",
  "command": "ssh",
  "args": [
    "-i", "~/.ssh/YOUR_PRIVATE_KEY",
    "-o", "StrictHostKeyChecking=accept-new",
    "-p", "YOUR_PORT",
    "YOUR_SSH_USER@YOUR_SERVER_IP",
    "php /path/to/wp-content/plugins/lucmcp-connector/mcp-stdio.php"
  ]
}'
```

> **SSH host key:** `StrictHostKeyChecking=accept-new` trusts the server's key on the first connection and refuses to connect if it ever changes. Before registering the server, connect once manually (`ssh -p YOUR_PORT YOUR_SSH_USER@YOUR_SERVER_IP`) and compare the fingerprint with the one shown in your hosting panel, so the right key is saved to `~/.ssh/known_hosts`. Requires OpenSSH 7.6+ (included in current Windows, macOS and Linux).

### 5. Verify

```bash
claude mcp list
# wpmcp-ssh should be listed
```

### Alternative: HTTP transport (light endpoint, recommended without SSH)

```bash
claude mcp add-json wpmcp '{
  "type": "http",
  "url": "https://yoursite.com/wp-content/plugins/lucmcp-connector/mcp-http.php",
  "headers": { "X-WPMCPTunnel-Token": "YOUR_TOKEN" }
}'
```

The light endpoint runs file tools with WordPress in `SHORTINIT` mode (options and database only, no plugins or theme). On a typical host the server time per call drops from ~150 ms to ~35 ms. If your host blocks direct requests to plugin files, use the REST fallback: `https://yoursite.com/wp-json/wpmcp/v1/mcp`.

## Available Tools

| Tool | Description |
|---|---|
| `wpmcp_read_file` | Read a file with line numbers; header shows sha1 and total lines; long files are paged |
| `wpmcp_search_replace` | **Preferred edit.** Replace an exact, unique text block; returns a diff |
| `wpmcp_patch_file` | Replace a line range; returns a diff |
| `wpmcp_write_file` | Create or overwrite a file; returns a diff |
| `wpmcp_list_backups` / `wpmcp_restore_backup` | List and restore backups of a file |
| `wpmcp_batch` | Up to 20 tool calls in one request |
| `wpmcp_list_dir` | List a directory (max 500 entries) |
| `wpmcp_search_files` | Search text/regex; active theme by default, `"/"` for the whole site; uses `grep` when available |
| `wpmcp_css_search` | Search CSS selectors/properties/values |
| `wpmcp_cache_flush` | Clear OPcache, LiteSpeed Cache, Elementor CSS, object cache |
| `wpmcp_site_health` | One-call check: issues, versions, pending updates, debug.log errors, cron, database and autoload size, disk |
| `wpmcp_debug_log` | Tail of debug.log / PHP error log, filter by level or text |
| `wpmcp_cron_list` | WP-Cron events, overdue ones flagged |
| `wpmcp_admins` / `wpmcp_core_verify` | Administrator accounts; core files vs official checksums (modified, missing, unknown PHP) |
| `wpmcp_extensions_list` / `_update` | Plugins and themes with updates; update with a backup copy and automatic rollback if the site breaks |
| `wpmcp_plugin_toggle` | Activate / deactivate, reverted if the site breaks |
| `wpmcp_db_query` | Read-only SQL in a READ ONLY transaction; secrets redacted |
| `wpmcp_option_get` / `wpmcp_option_set` | Read / write options; secrets redacted; undo file on write |
| `wpmcp_db_search_replace` / `wpmcp_db_undo` | Serialized- and JSON-safe search & replace (dry run by default) with undo |
| `wpmcp_wp_info` | WP version, active theme, plugins, shell and write status |
| `wpmcp_active_theme` | Active theme folder |
| `wpmcp_git_status` / `_diff` / `_pull` / `_commit` / `_push` / `_log` / `_branch` / `_init` / `_remote_setup` | Git operations against the site's repo |

Every write: protected-path check → optional `expected_sha1` conflict check → PHP syntax check → backup outside the web root → atomic write → OPcache invalidation → for PHP files, a request to the home page with automatic rollback on a fatal error.

## Security Considerations

| Control | Default | Notes |
|---|---|---|
| Token authentication (HTTP transport) | On | 48-char random token, rotatable in admin; required on every REST call |
| SSH key auth (SSH transport) | N/A | Auth is delegated entirely to SSH; the plugin issues no credentials for this path |
| File writes | Off by default | Must be explicitly enabled in Tools → WP MCP Tunnel → Settings; scoped to the WP install root |
| IP allowlist (HTTP transport) | Off | Optional; restricts REST calls to specific source IPs |
| Private key handling | Client-side only | The SSH private key never leaves the client machine and is never transmitted to or stored by the plugin |
| Git push credentials | Not stored | Any Git remote token/credential is supplied per-operation by the client, not persisted by the plugin |

**Operational guidance:**

- Use a dedicated SSH key for this integration rather than reusing a general-purpose key, so access can be revoked independently.
- Keep file writes disabled until needed, and disable again when not actively in use.
- Rotate the HTTP token if it is ever exposed (e.g. committed to a repo, logged, or shared).
- Prefer the SSH transport over HTTP where the host's network path allows it — it requires no inbound listener and no bearer token to protect.

## Changelog

### 1.5.1
- **Read-only URL key** for apps that cannot send a token header, such as ChatGPT connectors: `/wp-json/wpmcp/v1/mcp/k/<key>` with *No authentication* in the client. Only read tools are listed and callable (files, site health, plugins, cron, error log, options with secrets redacted). No SQL and no user list, so customers' personal data cannot reach a third-party AI. Only a SHA-256 hash of the key is stored; the URL is shown once. Create, replace or revoke it in Tools → WP MCP → Connect.

### 1.5.0
- **Administration:** site health, debug log, cron, administrators, core integrity check, plugin/theme list, update (backup copy + automatic rollback), activate/deactivate (reverted if the site breaks).
- **Database:** read-only SQL in a READ ONLY transaction, options get/set, serialized- and JSON-safe search & replace (Elementor data included) with dry run and undo files. Secrets (API keys, tokens, licences, password hashes) are redacted in every result.
- **Dashboard:** new Tools → WP MCP screen: status, access switches, site health, backups with one-click restore, activity log, connect commands with copy buttons (token masked), settings.
- **Fast lane:** a small must-use plugin answers MCP calls on the normal REST URL before other plugins load, also behind CDNs that block direct plugin files (WooCommerce site: 736 ms → 100 ms).

### 1.4.0
- **Speed:** light HTTP endpoint `mcp-http.php` (WordPress in `SHORTINIT` mode for file tools, ~4x less server time than REST). Classes load on first use only, so public page views load nothing.
- **Speed:** `grep` search stops as soon as it has enough results (whole-site search: 8 s → 30 ms on a test host). Works where `exec()` is disabled but `proc_open()` is allowed.
- **Speed:** `wpmcp_batch` runs up to 20 calls in one request. Responses are capped and paged; edits return a diff instead of the whole file.
- **Safety:** `wpmcp_search_replace`, `expected_sha1` conflict check, atomic writes, `wpmcp_list_backups` / `wpmcp_restore_backup`.
- **Safety:** after a PHP write the home page is requested; on a fatal error the change is rolled back automatically. Over SSH the web server's OPcache is invalidated through the light endpoint first.
- **Admin:** `wpmcp_cache_flush` (OPcache, LiteSpeed, Elementor CSS, object cache).
- **MCP:** protocol negotiation up to 2025-06-18, `ping`, server instructions, tool annotations (`readOnlyHint`, `destructiveHint`).
- **Performance:** admin bar status polls every 30 s and only in a visible tab; the activity log is no longer autoloaded and read calls are not logged.
- Tests: `php tests/sandbox-test.php` (41 checks, including a real HTTP health check and rollback).

### 1.3.0
- **Fix:** HTTP transport works again. The MCP endpoint moved to `/wp-json/wpmcp/v1/mcp` (WordPress strips the trailing slash, so `/wpmcp/v1/` was unreachable). Update the URL in your Claude Code config.
- **Security:** path checks normalise `..` before the root check, also for files that do not exist yet, and resolve symlinks. Sibling folders such as `public_html_old` are no longer treated as inside the root.
- **Security:** protected-path checks run on the resolved path, so `./wp-config.php` or `wp-includes/../wp-config.php` no longer bypass them. Matching is case-insensitive.
- **Security:** files that may hold secrets (`wp-config*`, `.env*`, `.htpasswd`, `.user.ini`, `php.ini`, `.git/`) can no longer be read or searched.
- **Security:** backups are written one level above the web root (`../lucmcp-backups/`), or to a random, access-denied folder in `wp-content` when that is not writable. They were previously saved next to the original file and readable over HTTP.
- **Security:** Git branch and remote names are validated, so they cannot be read as options (`--upload-pack`, `--receive-pack`). Paths are passed after `--` and must stay inside the root.
- **Security:** a GitHub PAT is no longer written into `.git/config`. Pass `pat` per call to `wpmcp_git_pull` / `wpmcp_git_push`. Running `wpmcp_git_remote_setup` removes a PAT stored by older versions.
- **Reliability:** PHP errors (not only exceptions) are caught in both transports. PHP syntax checks fall back to an in-process parser when `exec()` is disabled.
- HTTP: notifications return `202 Accepted`. `GET` returns `405` (no SSE stream).

> Upgrading from 1.2.0 or older: remove leftover `*.bak` files next to edited files on the server; they are publicly readable.

## License

MIT — see [LICENSE](./LICENSE).
