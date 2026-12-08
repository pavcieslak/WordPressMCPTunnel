# WP MCP Tunnel Roadmap

**Goal:** a fast, reliable MCP tool for an agency that builds and runs many client WordPress sites. It works on sites with and without SSH, never slows a site down for visitors, and covers day-to-day WordPress administration.

**Principles**

| Principle | Meaning |
|---|---|
| Fast | File tools answer in milliseconds; WordPress loads only when a tool needs it |
| Safe on live sites | Every change has a backup, can be rolled back, and is checked after it is made |
| Zero visitor cost | Nothing runs on public pages |
| Least privilege | Read-only by default; write access is scoped and time-limited |
| Small answers | Limits, pagination and diffs keep responses short for the AI client |

---

## Done

### 1.3.0
- HTTP endpoint fixed: `/wp-json/wpmcp/v1/mcp`
- Path checks normalise `..` and resolve symlinks, also for new files
- Protected-path checks run on resolved paths
- Secret files (`wp-config*`, `.env*`, `.htpasswd`, `.git/`) cannot be read or searched
- Backups stored outside the public web root
- Git ref and remote validation; PAT never stored on the server
- PHP errors caught in both transports; PHP lint works without `exec()`

---

## Stage 1: Fast and safe core ✅ (1.4.0)

Measured on a shared host: server time per file call ~35 ms (light) vs ~150 ms (REST); whole-site search 30 ms; broken PHP edits roll back automatically.

**Speed**

| Item | Detail |
|---|---|
| Light file mode | File tools run without loading plugins or the theme (`SHORTINIT` or a standalone entry point). Full WordPress loads only for WordPress tools |
| Batch calls | One call can read several files or apply several edits |
| Fast search | Use system `grep` when `exec()` is available; otherwise a PHP scan with time and size limits, defaulting to the active theme |
| Short answers | Size limits and pagination for read, list and search; edits return a diff, not the whole file |
| Admin bar status | Poll every 30 s, only in the visible tab; no polling when the tab is hidden |
| Log storage | Move the activity log out of autoloaded options |

**Safe changes**

| Item | Detail |
|---|---|
| `search_replace` edit tool | Replace an exact, unique text block; safer than line numbers |
| Restore tool | List and restore backups of a file |
| Health check after PHP writes | Request the site after the write; on a fatal error or 5xx, restore the backup automatically and report it |
| Conflict check | Writes accept the expected file hash; refuse if the file changed since it was read |
| Atomic writes | Write to a temp file, then rename |
| Cache flush | `opcache_invalidate` after PHP writes; purge LiteSpeed and regenerate Elementor CSS on request |

**Done when:** a typical edit (read, replace, verify) takes one or two calls and under a second on a WooCommerce site, and a broken PHP edit rolls itself back.

---

## Stage 2: WordPress administration ✅ (1.5.0)

Done: site health, debug log, cron, admins, core integrity, plugin/theme updates with rollback, plugin toggle, read-only SQL, options, safe search & replace with undo, new dashboard. Still open: known-vulnerability check (needs an external database such as WPScan) and media tools.

| Area | Tools |
|---|---|
| Plugins and themes | List, check updates, update, activate, deactivate (backup before each change) |
| Site health | Site Health summary, PHP/WP versions, last `debug.log` errors, cron events, database size |
| Cache | One tool to clear LiteSpeed, OPcache and Elementor CSS |
| Database | Read-only queries, get/set options, search and replace with dry run (domain changes, serialized data safe) |
| Site security | Administrator list, core file integrity check, plugins with known vulnerabilities |
| Media | Upload, list and find unused media |

**Done when:** routine maintenance of a client site (updates, cache, health check) can be done from Claude Code without opening wp-admin.

---

## Stage 3: Access for client sites

| Item | Detail |
|---|---|
| Multiple keys | Several named keys per site, each revocable |
| Scopes | `read`, `write`, `admin`, `git` per key |
| Expiry | Keys expire; write scope can be time-limited (e.g. 60 minutes) |
| Hashed storage | Store only a hash of each key |
| Write allowlist | Writes allowed only in chosen folders (e.g. the child theme), on top of the protected list |
| Rate limiting | Lock out an IP after repeated failed keys |
| Audit log | Own table: who, when, which tool, which file, diff summary; export to CSV |
| Proxy-aware IP | Optional trusted-proxy header for the IP allowlist behind a CDN |

**Done when:** a client site can get a read-only key for audits and a short-lived write key for work, and every change is traceable.

---

## Stage 4: Quality and updates

| Item | Detail |
|---|---|
| Tests | PHPUnit with `wp-env`; the path and git guard tests move into the repo |
| CI | GitHub Actions: PHP 8.0 to 8.4 lint, PHPCS (WordPress standards), PHPStan |
| Updates | Self-updates from GitHub Releases on every installed site |
| Releases | Zip built and attached to each release by CI |
| Clean uninstall | `uninstall.php` removes options, keys and the log table |
| Housekeeping | One prefix and name everywhere (`wpmcp`), one licence, WordPress `readme.txt` with `Requires PHP` and `Requires at least` |
| MCP protocol | Current protocol version; tool annotations (`readOnlyHint`, `destructiveHint`) so clients ask before risky actions |

**Done when:** a release is one tag, every site updates itself, and CI blocks a broken build.

---

## Stage 5: Version 2.0 on the WordPress MCP Adapter

- Register the tools as WordPress Abilities for the official MCP Adapter.
- Auth through WordPress application passwords and capabilities instead of a custom key.
- One MCP connection per site for files, administration and page builders.
- Keep the SSH stdio transport for sites where it is faster.

**Done when:** a site with the MCP Adapter needs no separate connector for this plugin.
