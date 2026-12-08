# Instructions for coding agents (Cacti `1.2.x`)

Applies to GitHub Copilot, Claude, Codex, Cursor, Gemini, and any other agent working in this
repository. It is also a concise reference for any human contributor who wants to know the house
conventions at a glance.

Use these notes to navigate and contribute productively to this PHP codebase.

## Do not commit

The following directories are local developer tooling state. They are in `.gitignore` and **must
never appear in a commit**, a diff, a PR, or a push:

- `.claude/` — Claude Code session state, sub-agent worktrees, hook cache
- `.omc/` — oh-my-claudecode orchestration state
- `.worktrees/` — local `git worktree` trees used for parallel experiments
- `notepad.md` — ad-hoc scratch file

If any of these ever show up in `git status` as "Changes not staged for commit" inside a PR branch,
stop and investigate before pushing. The usual cause is an agent that staged them explicitly with
`git add -f`; back them out with `git rm --cached`.

## Big picture
- Cacti is a PHP web app + CLI poller/daemon that stores state in MySQL/MariaDB and graphs via RRDtool.
- Bootstrap: `include/global.php` loads config, DB connection (`lib/database.php`), core libs, and sets `$config` globals. Web pages typically include `include/auth.php` first; CLI scripts include `include/cli_check.php`.
- Major areas:
  - Web UI (top-level `*.php`, helpers in `lib/html*.php`, `include/top_*_header.php`/`bottom_footer.php`).
  - Core APIs in `lib/api_*.php` and domain modules in `lib/*.php` (devices, data sources, graphs, templates, poller, plugins).
  - CLI tools in `cli/` (install, manage, poller operations), used by CI and admins.
  - Poller runners: `poller.php` (single run) and `cactid.php` (systemd-friendly loop; see `service/README.md`).
  - Plugin framework in `lib/plugins.php` with hooks; plugins live under `plugins/`.

## Data access and patterns
- Always use DB helpers from `lib/database.php`. Prefer prepared variants: `db_fetch_cell_prepared`, `db_fetch_assoc_prepared`, `db_execute_prepared`. For inserts/updates, use `sql_save($array, $table)` when possible.
- Under the hood uses PDO; `global.php` decides between local/remote DB for remote pollers.
- Logging: `cacti_log($msg, $echo=false, $subsystem='SYSTEM', $verbosity=POLLER_VERBOSITY_MEDIUM)`; log path via `cacti_log_file()`.

## SNMP behavior
- The PHP **script server** is a persistent process: the poller spawns `script_server.php` once (via `proc_open` in `cmd.php`/spine), then feeds it calls over STDIN. Each `scripts/ss_*.php` file is `include_once`'d once and its function is called many times **in-process**; the dispatch loop itself must never spawn a process per item.
- `snmp_get_method()` in `lib/snmp.php` picks the transport:
  - **Walks / bulk walks: Net-SNMP binary** (`snmpbulkwalk`). The procedural ext-snmp API cannot GETBULK; only the `SNMP` class can, and the class is avoided until PHP 8.6.
  - **Explicit output value (hex / `-Ox`): binary.** The procedural calls cannot set an output format.
  - **SNMPv3 single get/getnext: procedural php-snmp** (`snmp3_get`/`snmp3_getnext`), but only when the running PHP can service the request. These hit libnetsnmp directly and avoid a per-call process spawn. ext-snmp accepts MD5/SHA/SHA256/SHA512 auth and DES/AES/AES128 privacy from PHP 8.2, but the SHA-224/SHA-384 auth variants and the AES-192/256[C] privacy tokens only from PHP 8.6 (earlier builds raise an uncaught `ValueError`), and the procedural API has no context/engine-id parameters. So `snmp_get_method()` routes a v3 request to the procedural path only when the auth/priv tokens are supported by the running PHP and both context and engine id are empty; everything else (and all walks / hex output) falls back to the Net-SNMP binary. (v3 was historically forced to the binary; that is the behavior being changed.)
  - **v1/v2 single get/getnext: procedural** (`snmpget`/`snmp2_get`).
- **Protocol token spelling differs by path.** The binary CLI (`-a`/`-x`) wants the dashed form (`SHA-256`, `AES-256-C`); procedural php-snmp / native libnetsnmp wants the dash-less form (`SHA256`, `AES256C`). Cacti's `$snmp_auth_protocols`/`$snmp_priv_protocols` keys are dash-less (native) and values are dashed (binary). Normalize for the native path by stripping dashes.
- **Procedural agent string needs bracketing:** IPv6 literal -> `[addr]:port`; a non-default port -> bracket the host; a DNS name being forced onto IPv6 -> bracket the name. The binary path uses `snmp_format_target*()` with the `udp6:` transport.
- **`cacti_exec()` timeout is an idle timeout, not a total-runtime cap.** It resets whenever the child emits output, so a long but actively streaming `snmpbulkwalk` is never killed mid-stream and is reaped only after a genuine silent stall. There is no fixed `usleep`; `stream_select` gets a real seconds+microseconds split and blocks on output-or-timeout.
- **SNMP process timeout = Net-SNMP's retry budget + ~0.5s smidge** (`cacti_snmp_command_timeout()`), passed as fractional seconds that `cacti_exec()` honors, so a hung binary is reaped just past its own timeout without killing one still performing its retries.
- **DES/MD5 and the escape hatch:** the **Enable MD5 and DES for SNMPv3** setting is **off by default**, so new installs offer only the SHA/AES families in the dropdowns (matching hardened EL9/FIPS builds); enable it only for legacy devices that still require MD5/DES. Uninstalling php-snmp forces everything back to the binary path, and any SNMPv3 trouble with the procedural path is resolved the same way.
- **Shared SNMP auth cache** (`Cacti\Cache\SharedCache`; built in `poller.php`, read in `cmd.php`/`script_server.php`) pre-hardens the **binary** SNMPv3 argument vector, keyed by a sha1 of the credential tuple and sealed with the per-installation AES-256-GCM secret key (`cacti_encrypt_secret()` in `lib/functions.php`). It serves the remaining binary paths and is one of the few intentional namespaced classes in the tree.
- **The credential set is discovered by a scan gated on a cheap version token, not every poll.** `snmp_cred_version` (a tiny opaque value in `settings`) is bumped by `api_device_save()` and `poller_update_poller_cache_from_buffer()` whenever device/data-source SNMP settings may have changed (a plain `set_config_option`, so it needs no `lib/snmp.php`). `snmp_auth_cache_refresh()` compares it to the token stamped into the `SharedCache`; only when it differs does it run the full `host` + `poller_item` `SELECT DISTINCT` and rebuild. So normal polls never rescan, a credential change triggers exactly one rebuild, and removed/rotated credentials drop out naturally because the rebuild scans fresh. Do not reintroduce a per-poll scan or an unbounded credential blob in `settings` (the value column is `varchar(4096)`).
- **The cache holds SNMPv3 credential vectors only.** v1/v2 are deliberately excluded: their entire hardening is wrapping the community in `['-c', <community>]`, which is cheaper to build inline than a sha1-keyed lookup, so `snmp_auth_cache_build_map()` skips any row without a username and `cacti_get_snmp_auth_args()` resolves v1/v2 directly without consulting the cache.
- **Deferred to develop:** the PHP 8.6 `SNMP` class path (in-process GETBULK + output formats). Before enabling it, verify from public sources that the class supports AES256C (required by some Cisco devices).

## Web page conventions
- Start with `include('./include/auth.php');` to enforce auth/session/CSRF.
- Flow pattern: `set_default_action(); switch (get_request_var('action')) { ... }` with helpers like `top_header()` and `bottom_footer()` for layout (see `data_input.php`).
- Request/validation: use `get_request_var/get_filter_request_var/get_nfilter_request_var`, `form_input_validate(...)`, and utilities like `sanitize_unserialize_selected_items(...)`. Don’t read `$_REQUEST` directly.
- CSRF: AJAX posts include `__csrf_magic: csrfMagicToken` (see usages in `host_templates.php`, `data_queries.php`).
- i18n: wrap UI strings with `__('...')`.
  - Translatable strings are managed with GNU gettext. `locales/po/cacti.pot` is the source template; **Weblate owns syncing** the per-language `.po`/`.mo` files.
  - **Never commit the per-language `.po` or compiled `.mo` files** — `locales/po/cacti.pot` is the only translation artifact a PR may add or modify.
  - **Any PR that adds, changes, or removes a `__('...')` string MUST update `locales/po/cacti.pot` in the same PR** before pushing, and stage **only** that file. This is mandatory, not optional — removing a translatable string counts, and it must be dropped from the template too. Regenerate with `locales/update-pot.sh` (it runs `xgettext`), or, to keep the PR diff focused, add or remove just the affected `msgid` entries extracted with `xgettext`/`msggrep`. Validate with `msgfmt --check-format -o /dev/null locales/po/cacti.pot`.
  - If `update-pot.sh` rewrites `.po`/`.mo` side effects, revert them (`git checkout -- locales/po/*.po locales/LC_MESSAGES`) so the PR touches `cacti.pot` only.

## CLI and daemon workflows
- Install/upgrade: `php -q cli/install_cacti.php --accept-eula --install --force`; DB upgrade when needed: `php -q cli/upgrade_database.php --forcever=$(cat include/cacti_version)` (see README).
- Polling:
  - One-shot: `php poller.php --poller=1 --force --debug`.
  - Daemon loop: `./cactid.php --foreground --debug` or systemd via `tests/tools/cactid.service` and `service/README.md`.
- Common maintenance: `cli/rebuild_poller_cache.php`, `cli/poller_reindex_hosts.php`, `cli/plugin_manage.php`, etc.

## Plugin framework
- Hooks are declared in DB and executed via `api_plugin_hook(...)` and `api_plugin_hook_function(...)` (see `lib/plugins.php`).
- Plugins must reside in `plugins/<name>/` with `setup.php` and `INFO`; enabled/ordered via `plugin_config` table. CI fetches core plugins (`.github/workflows/syntax.yml`).
- Use hooks like `page_head`, `poller_top`, `device_remove`, `create_complete_graph_from_template` to integrate (grep for `api_plugin_hook_function` in `lib/`).

## Workflows you’ll actually use
- **Windows/WSL**: When working in VS Code from a Windows machine, run all fixes, builds, linters, tests, and git operations inside WSL (a Linux distro) rather than native Windows. The toolchain (PHP 8.2+, Composer, Pest) and the repo's tab indentation / `\n` line-ending conventions are Linux-first; running them on native Windows produces spurious diffs and failures. Edit the WSL-mounted checkout (e.g. under `/mnt/c/...` or a native WSL path) and invoke `composer` and the test tools from the WSL shell.
- **Always drive WSL through a bash script file, never inline from PowerShell.** Passing anything non-trivial as `wsl bash -lc "..."` (or `wsl <cmd>`) lets PowerShell mangle the arguments first: quotes, `$`, backslashes, globs, `&&`, `|`, loops, here-strings and `grep`/`sed`/`awk` patterns get rewritten or split before `bash` ever sees them, producing "unexpected EOF", "command not found" and bogus failures. Write the commands into a `.sh` file and run it with a single clean argument: `wsl bash /mnt/c/.../script.sh`. Keep every multi-step, quoted, or pattern-bearing operation (searches, lint loops, gettext/pot work, git plumbing) in such a script.

## Testing, CI, and local checks
- No PHPUnit; CI runs syntax checks and an end-to-end smoke: sets up Apache+MySQL, installs Cacti, enables plugins, runs poller, and spiders pages (see `.github/workflows/syntax.yml`, scripts in `tests/tools/`).
- Local quick checks:
  - PHP lint: `find . -name '*.php' -exec php -l {} \; | grep -iv 'no syntax errors detected'` (CI uses similar).
  - Minimal smoke: create `include/config.php` from `.dist`, import `cacti.sql`, then run install + `poller.php` as above; tail `log/cacti.log` for `SYSTEM STATS`.

### Unit test organization (Pest)
- Unit tests live in `tests/Unit/` and use [Pest](https://pestphp.com/) (`test()` / `it()` functions, not PHPUnit classes). The Pest bootstrap is `tests/Pest.php`; a lightweight source-scan bootstrap is `tests/bootstrap-unit.php`.
- Tests are organized into category subfolders by domain. New tests **must** follow this structure — do not add flat files to `tests/Unit/` root:
  - `Security/` — security-related tests, subfoldered by vulnerability class (`SqlInjection/`, `Xss/`, `Shell/`, `Auth/`, `Csrf/`, `Csp/`, `Redirect/`, `PathTraversal/`, `Ssrf/`, `Crypto/`, `InputValidation/`, `Session/`, `Ldap/`, `Type/`, `ShellInjection/`, `Misc/`).
  - `DataCollection/` — poller/SNMP/cmd/data-query tests (`Poller/`, `Snmp/`, `Cmd/`, `DataQuery/`).
  - `Ui/` — front-end/graph rendering tests (`Aggregate/`, `Graph/`, `Html/`, `Theme/`, `Colour/`, `Tree/`, `Spikekill/`, `Utility/`).
  - `Core/` — core library tests, with subfolders for distinct subsystems (`Rrd/`, `RemoteAgent/`, `Automation/`, `Cli/`, `Mailer/`, `Boost/`, `Availability_Tests/`).
  - `Database/`, `Installer/`, `Scripts/`, `Plugin/` — domain-specific folders at the top level.
- When adding a new test, place it in the matching category folder. If a new domain is needed, create a folder for it rather than leaving the file flat in `tests/Unit/`.
- **File naming:** do not encode GitHub issue or GHSA numbers in filenames. Name the file after the behavior it tests (e.g. `PercentileContractTest.php`, not `Issue7070PercentileContractTest.php`). The GHSA/issue ID belongs in the test's `test('...')` description string or a file-level docblock, not the filename.
- **`__DIR__` path depth:** tests read source files via `file_get_contents(__DIR__ . '/../../../...')` or `dirname(__DIR__, N)`. The depth must match the folder's nesting level:
  - `tests/Unit/<Category>/` → 3 levels (`'/../../../'` or `dirname(__DIR__, 3)`)
  - `tests/Unit/<Category>/<Subcategory>/` → 4 levels (`'/../../../../'` or `dirname(__DIR__, 4)`)
  - After moving a test between folders, always update the `__DIR__` relative paths to match the new depth.

## Cacti idioms

Use the house wrappers instead of raw equivalents:

| Prefer | Avoid |
|---|---|
| `cacti_sizeof($x)` | `count($x)` / `sizeof($x)` |
| `cacti_count($x)` | same |
| `html_escape($s)` / `htmle($s)` | `htmlspecialchars($s)` |
| `html_escape_request_var('k')` | manual escape of `$_REQUEST['k']` |
| `get_filter_request_var('id')` | `(int) $_REQUEST['id']` |
| `get_request_var('k')` | `$_REQUEST['k']` |
| `get_nfilter_request_var('k')` | unfiltered `$_REQUEST['k']` |
| `isset_request_var('k')` | `isset($_REQUEST['k'])` |
| `CACTI_SERVER_OS` (develop only) | `DIRECTORY_SEPARATOR` / platform sniffing |
| `CACTI_PATH_BASE` (develop) / `$config['base_path']` (1.2.x) | hardcoded repo paths |
| `db_fetch_cell_prepared(...)` | string-interpolated SQL |
| `db_qstr_rlike($s)` | manual `'RLIKE ' . db_qstr(...)` |
| `cacti_escapeshellarg($s)` | `escapeshellarg($s)` |
| `cacti_escapeshellcmd($s)` | `escapeshellcmd($s)` |

## Coding do’s in this repo
- Use prepared DB helpers and input validators; follow patterns in `data_input.php`, `host_templates.php`.
- Reuse HTML helpers (`lib/html_*.php`) for forms, filters, pagination.
- Raise UI messages via `raise_message(...)`. Redirect with `cacti_redirect()` whenever the target can come from request data or the HTTP referer; it validates the target with `validate_redirect_url()` first. Use a plain `header('Location: ...')` only for fixed local URLs.
- Respect remote poller modes and `$config['is_web']`/CLI guards (`$no_http_header_files` in `include/global.php`).

## CHANGELOG

- Only `-security`, `-issue`, and `-feature` are valid prefixes, in that group order. Use `-issue#1234: Fix ...`, not `-fix#1234: ...`.
- Put the issue or originating PR number immediately after `#` in new entries. Security entries can cite a `#GHSA-...` identifier.
- Within the security group, put GHSA entries first, alphabetically by advisory ID. In each group, sort numbered entries by issue or PR number (security, issue and feature ascending), then put unnumbered entries in case-insensitive alphabetical order by description.
- Keep entries with the same number in their existing order, and preserve release headings and blank-line spacing.

## Commit messages

- Conventional Commits format: `fix(area): short description`, `feat(area): ...`, `security(area): ...`.
- One commit = one intent. Do not bundle style, test, and security fixes in a single commit.
- Do **not** list every bullet point you can think of in the commit body. Human commits on this repo use 1-3 body lines max. Anything with 9 bulleted "fixes" in one commit reads as AI-generated.
- Do not add a `Co-authored-by:` trailer for an AI assistant (Claude, Copilot, or any other). Cacti does not use DCO attribution for AI assistants.
- Match the existing style of `git log --oneline -30` before writing your message.

## PR hygiene

- One clear purpose per PR. If you are tempted to say "while I was in there I also fixed …", that is a separate PR.
- Do not include `include/vendor/**` in a PR diff unless the PR is an intentional dependency bump. If vendor files appear, they came from a dirty `composer install` or a stale worktree; back them out from the PR's base branch, for example `git checkout upstream/1.2.x -- include/vendor/`.
- Rebase cleanly before pushing. Force-pushes are fine with `--force-with-lease`; never use bare `--force`.
- Respond to review comments with one sentence. Long justifications read as AI output.

## Coding standards
- Follow PHP PSR standards (PSR-12/PSR-1) for new or standalone code where practical, but match the file’s existing conventions.
  - Preserve the file’s indentation (tabs vs spaces) and brace style; do not reformat unrelated code. Tabs are the default indentation, with one blank line after a function's closing brace.
  - Do not rewrite `lib/api_aggregate.php`, `lib/aggregate.php`, or any other file you are not explicitly touching. Multiple past PRs have been rejected because an AI assistant "tidied" unrelated code.
  - Long lines in `locales/po/*.po` are intentional. Do not rewrap them at 80 columns.
  - Keep the Cacti GPL header block at the top of PHP files.
  - Use snake_case functions and procedural structure consistent with the codebase; avoid introducing namespaces unless integrating vendor code.
  - Target PHP 8.2+, the 1.2.x floor (`composer.json` requires `>=8.2`; CI tests 8.2 through 8.6). `develop` requires PHP 8.3+. PHP 8.2 syntax (typed properties, union types, enums, `readonly`, `never`, DNF types, `match`, the nullsafe operator, named arguments, `str_contains`) is available. `1.2.x` is a point-release branch, so prefer the construct already used around the code you are editing over a newer equivalent, and keep syntax changes out of bug fixes. That is a review-noise rule, not a compatibility one.
  - `1.2.x` has no PHP-CS-Fixer configuration, Composer script, or pre-commit hook. Run `php-cs-fixer` only if the branch you are working on provides it; otherwise match the surrounding formatting by hand.
  - Don’t change public function signatures in `lib/api_*.php` or widely used helpers without auditing usages.
  - For dependencies, prefer Composer-managed libs under `include/vendor` and keep versions pinned by `composer.lock`.

## JavaScript coding standards

- **Scope:** These rules apply to new JavaScript and to the code you are editing. Existing files such as `include/layout.js`, `include/js/cards.js`, and the theme `main.js` scripts still use native DOM APIs heavily. Do not rewrite existing code only to comply. Vendored and third-party libraries are exempt and must not be modified. This includes the third-party files under `include/js/` (for example jQuery, jQuery UI, the jQuery plugins, D3, billboard.js, Chart.js, dygraphs, and select2), the theme `vendor/` directories, and `include/fa/`.
- In new or edited code, use jQuery for DOM selection and manipulation, and always reference it through the `$` alias, for example `$('#id')`, `$('.class').addClass('active')`, and `$(document).on('click', '.selector', handler)`.
- In new or edited code, do not use native DOM APIs to select or manipulate elements (`document.getElementById()`, `document.querySelector()`/`querySelectorAll()`, `getElementsByClassName()`, `innerHTML`, `classList`, `element.style`, `addEventListener()`, and similar), and do not write the long-form `jQuery(...)` in place of `$`.
- **Untrusted data:** Insert untrusted or user-supplied plain text with `.text()`, and set form control values with `.val()`. Pass untrusted values to `.attr()` only for fixed, inert attributes such as `title`, `alt`, or `aria-label`, with one exception: an untrusted URL may be assigned to `href` on an `<a>` element or `src` on an `<img>` element, but only after it is validated against an allowed scheme (for example `https:` or `http:`, never `javascript:` or `data:`) and, where appropriate, an allowed origin. Never put untrusted values in event-handler attributes (`onclick`, `onerror`, and the other `on*` attributes), `style`, or `srcdoc`, because the browser interprets those values as code. Keep the URLs of scripts, stylesheets, iframes, objects, and form `action` targets under application control. Never build them from untrusted input, because an allowed `https:` scheme does not make the fetched content safe. Use `.html()` only with markup that was already escaped server-side by Cacti's helpers (for example `html_escape()`). `$(el).html(userData)` is the same XSS sink as `innerHTML`.
- **jQuery version:** Use the bundled `include/js/jquery.js` and `include/js/jquery-ui.js`. Do not add, vendor, or load from a CDN another copy of jQuery or jQuery UI, and do not add jQuery Migrate. `1.2.x` ships jQuery 3.x, while `develop` ships jQuery 4.x. Changes forward-ported to `develop` and plugins that support both branches must run on both, so avoid the APIs removed in jQuery 4, such as `$.trim()`, `$.isArray()`, `$.isFunction()`, `$.isNumeric()`, `$.type()`, `$.parseJSON()`, and `$.now()`. Use native equivalents instead, such as `String.prototype.trim()`, `Array.isArray()`, `typeof`, `JSON.parse()`, and `Date.now()`.

## Security rules

- Never `include`/`require` a path that came from request data without routing it through `validate_path_within()` or `validate_relative_path_within()`.
- Never compose a shell command by string concatenation. Use `cacti_exec()`, `cacti_exec_string()`, or per-argument `cacti_escapeshellarg()`.
- Never compose an LDAP filter by string concatenation. Use `cacti_ldap_filter($template, $vars)`.
- Every `ORDER BY` clause that references a request value must pass through `cacti_validate_sort_column($col, $allowed, $default)` with an explicit per-page allowlist.
- Every `RLIKE` clause must use `db_qstr_rlike($s)`; do not build RLIKE strings manually.
- Every HTTP fetch of an outbound URL must go through `cacti_http()`, which disables redirects and can enforce a host allowlist. It verifies the TLS peer and hostname unless an administrator turns on the `allow_unsafe_https` setting, which disables both checks. Do not treat `cacti_http()` as an unconditional TLS guarantee, and never turn that setting on from code.

## Security advisories and CVE policy
- `1.2.x` is the released/LTS branch. A security fix landing here means real, released installations are affected, so **a CVE is requested** for any GitHub Security Advisory (GHSA) whose vulnerable code is reachable on `1.2.x` (in addition to `develop`, if also affected there).
- `develop`/`1.3.x` is unreleased. A vulnerability that exists **only** on `develop` (confirmed absent/already-mitigated on `1.2.x`, e.g. the feature doesn't exist yet, or `1.2.x` already has an equivalent guard) does **not** get a CVE requested, since no released version is affected.
- Before deciding CVE vs. no-CVE for a given advisory, verify the claim against both branches' actual current source (don't rely solely on the reporter's stated `vulnerable_version_range` — it can be wrong, e.g. describing a bug already fixed on `1.2.x` that only regressed on `develop`).
- When an advisory turns out to be `develop`-only, record that determination directly in the GHSA description (a dated "Triage Note") rather than requesting a CVE, and note that the policy applies specifically because no released version is affected.
- If a `develop`-only advisory is later found to also affect a released `1.2.x` version, request a CVE at that point.

## Common failure modes (avoid)

1. Branch contains `.claude/`, `.omc/`, or `.worktrees/`. See "Do not commit" above.
2. Branch contains `include/vendor/**` edits. A stale `composer install` leaked into the diff; restore the directory from the PR's base branch (for example `git checkout upstream/1.2.x -- include/vendor/`) and re-push.
3. Commit touches `lib/api_aggregate.php` or `lib/aggregate.php` when the PR title does not mention aggregates. An assistant rewrote it by mistake.
4. PR description has "Summary / Test plan / Impact" headers with bullets. Write a short paragraph instead.
5. Nine commits pushed within 30 seconds. Pace commits, or squash them before the first push.

## What lives where

- `lib/functions.php` — core helpers (escaping, redaction, session, path)
- `lib/auth.php` — session and lockout logic; `cacti_authorize_resource()` and `cacti_authorize_has_realm()` live here
- `lib/database.php` — `db_qstr()`, `db_qstr_like()`, `db_qstr_rlike()`
- `lib/ldap.php` — LDAP helpers; `cacti_ldap_filter()` is at the bottom
- `lib/import.php` — package import; the path-traversal hardening lives here
- `lib/html_utility.php` — `validate_redirect_url()`, `get_order_string()`
- `lib/html_form.php` — form rendering (careful: tooltips render HTML by design on some fields, see maintainer feedback on #7054)

## Useful references
- Bootstrap/config: `include/global.php`, `include/config.php.dist`.
- Core libs: `lib/database.php`, `lib/functions.php`, `lib/poller.php`, `lib/template.php`, `lib/plugins.php`.
- Exemplars: `data_input.php` (full CRUD page), `host_templates.php` (AJAX + CSRF + validation), `cactid.php` (daemon loop), `cli/install_cacti.php` (installer flow).

## Pending upstream dependency: select2 multi-select dropdown search
- `include/layout.js` (`select2-multi-count` init, both this branch and `feature/select2-select-conversion`)
  works around select2 4.2.0 not natively supporting "search from the dropdown
  panel instead of an inline box" for multi-selects. It manually builds custom
  `dropdownAdapter`/`selectionAdapter` combinations via
  `$.fn.select2.amd.require('select2/...')` (synchronous string-form require -
  see the comment at that call site for why array-form must not be used).
- TheWitness has an upstream pull request open against `select2/select2`
  proposing this behavior as a first-class option:
  `https://github.com/select2/select2/pull/6462`
- **Action item for any future coding-agent session working in this repo:** when
  starting work here, check whether a select2 release has shipped that
  includes that PR (check `select2/select2` releases/CHANGELOG for a
  first-class dropdown-search-for-multiple-selects option). If it has:
  1. Bump the vendored `include/js/select2.js` to that release.
  2. Replace the manual adapter-composition workaround in `include/layout.js`
     with the new native option on both `feature/select2-select-conversion`
     (develop) and `feature/select2-select-conversion-1.2.x` (1.2.x), or their
     successor branches/develop/1.2.x if already merged.
  3. Remove the now-unnecessary `multiCountDropdownAdapter`/
     `multiCountSelectionAdapter` wiring and related comments once the native
     option covers it.
  4. Open a Cacti PR for this cleanup as a matter of course - don't wait to be
     asked.

## Contact and review

- Upstream maintainer: @TheWitness
- Reviewer who catches style drift: @netniV
- When in doubt, open a draft PR and ask before you rebase across 60 files.
