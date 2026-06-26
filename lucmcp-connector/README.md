# LucMCP Connector

**Claude Code ↔ WordPress integration** — Lucmedia internal tool

Expose your WordPress server as an MCP endpoint so Claude Code can:
- Read and write any theme / plugin / WP file
- Search CSS selectors, properties, values across the entire install
- Search file contents by text or regex
- Commit, diff, push via Git (optional)
- Bridge to GitHub and open files in github.dev (VS Code web)

---

## Installation

1. Upload the `lucmcp-connector` folder to `/wp-content/plugins/`
2. Activate in **Plugins → Installed Plugins**
3. Go to **Tools → LucMCP** — a secret token is auto-generated

---

## Connect Claude Code

### Option A — one-liner (quickest)

Copy the command shown in **Tools → LucMCP → Connection** and run it in your terminal:

```bash
claude mcp add-json lucwp '{"type":"http","url":"https://YOUR-SITE/wp-json/lucmcp/v1","headers":{"X-LucMCP-Token":"YOUR_TOKEN"}}'
```

### Option B — .mcp.json (team / project-scoped)

1. Copy `mcp-server/.mcp.json.example` to your project root as `.mcp.json`
2. Fill in your site URL and add env vars to your shell:

```bash
export LUCMCP_TOKEN="your-token-from-wp-admin"
export GITHUB_PAT="ghp_..."
```

3. Claude Code picks up `.mcp.json` automatically when run inside the project folder.

Verify: `claude mcp list` — you should see **lucwp** (and **github** if configured).

---

## Add GitHub MCP

```bash
claude mcp add-json github '{"type":"http","url":"https://api.githubcopilot.com/mcp","headers":{"Authorization":"Bearer YOUR_GITHUB_PAT"}}'
```

Create a GitHub Personal Access Token at https://github.com/settings/tokens with `repo` scope.

---

## Open in VS Code web (github.dev)

After Claude Code pushes a commit to GitHub, open the file instantly in VS Code web:

```
https://github.dev/YOUR_ORG/YOUR_REPO/blob/main/wp-content/themes/mytheme/style.css
```

Or press `.` on any GitHub repo page to open the whole repo.

---

## Example Claude Code prompts

```
Search all CSS files for ".btn-primary" and tell me every file that defines it.

Find all z-index declarations above 100 in the active theme.

Read wp-content/themes/mytheme/style.css lines 1-50.

Update the background-color of .hero in wp-content/themes/mytheme/assets/css/home.css from #fff to #f8f8f6.

Show git diff for the last change.

Commit the changes with message "fix: hero background colour".

Push to origin main.
```

---

## Security

| Feature | Default | Notes |
|---|---|---|
| Token auth | Always on | 48-char random token, rotatable in admin |
| File writes | **OFF** | Enable only when working with Claude |
| Git operations | **OFF** | Enable only when needed |
| IP allowlist | Off | Optionally lock to your dev machine IP |

**Best practice:** Enable writes → work with Claude → disable writes. Toggle is one click in admin.

---

## Available tools

| Tool | What it does |
|---|---|
| `lucwp_read_file` | Read file contents (with optional line range) |
| `lucwp_write_file` | Write/create a file (auto-backup as .bak) |
| `lucwp_list_dir` | List directory contents |
| `lucwp_search_files` | Search text/regex across any file type |
| `lucwp_css_search` | Fast CSS selector/property search |
| `lucwp_git_status` | git status |
| `lucwp_git_diff` | git diff (file or all) |
| `lucwp_git_commit` | Stage + commit |
| `lucwp_git_push` | Push to remote |
| `lucwp_git_log` | Recent commits |
| `lucwp_git_branch` | Create/switch branch |
| `lucwp_wp_info` | WP version, theme, plugins, paths |
| `lucwp_active_theme` | Active theme directory path |

---

## Requirements

- WordPress 6.0+
- PHP 8.0+
- HTTPS on the server (Claude Code MCP HTTP requires HTTPS)
- Git installed on server (for Git tools only)
- Claude Code CLI on your dev machine

---

## Workflow: Claude Code + GitHub + VS Code web

```
Dev machine (Claude Code CLI)
    │
    ├─── lucwp MCP ──→ WordPress server (reads/writes files)
    │
    ├─── github MCP ─→ GitHub (creates PR, pushes, reads issues)
    │
    └─── You open github.dev in browser → VS Code web editor
                (full IntelliSense, diff view, manual edits)
```

Typical session:
1. `claude` → "Search for all uses of `#primary-color` in the theme CSS"
2. Claude finds the files, reads them, proposes changes
3. Claude writes the updated files via `lucwp_write_file`
4. Claude runs `lucwp_git_commit` + `lucwp_git_push`
5. You open the commit in github.dev for a final review
6. Merge the PR

---

Made by [Lucmedia](https://lucmedia.pl)
