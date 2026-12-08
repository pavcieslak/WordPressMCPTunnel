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

### Alternative: HTTP transport

```bash
claude mcp add-json wpmcp '{
  "type": "http",
  "url": "https://yoursite.com/wp-json/wpmcp/v1/mcp",
  "headers": { "X-WPMCPTunnel-Token": "YOUR_TOKEN" }
}'
```

## Available Tools

| Tool | Description |
|---|---|
| `wpmcp_read_file` | Read a file, optional line range |
| `wpmcp_write_file` | Write/create a file (timestamped backup stored outside the public web root) |
| `wpmcp_patch_file` | Replace a block of text in a file |
| `wpmcp_list_dir` | List a directory |
| `wpmcp_search_files` | Search text/regex across files |
| `wpmcp_css_search` | Search CSS selectors/properties/values |
| `wpmcp_wp_info` | WP version, active theme, plugins, paths |
| `wpmcp_active_theme` | Active theme directory path |
| `wpmcp_git_status` / `_diff` / `_pull` / `_commit` / `_push` / `_log` / `_branch` / `_init` / `_remote_setup` | Git operations against the site's repo |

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
