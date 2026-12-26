# Instructions for coding agents (Cacti `develop`)

Applies to GitHub Copilot, Claude, Codex, and any other agent working in this
repository.

`CLAUDE.md` contains shared repository guidance. Keep private security-research
notes outside tracked instruction files and follow `SECURITY.md` for reporting.

## Big Picture
**Cacti** is a robust, extensible network monitoring and graphing tool built on the LAMP stack.

- **Core Purpose**: Polls devices (SNMP, scripts), stores time-series data in **RRDtool**, and renders historical graphs for network operations.

- **Architecture**:
  - **Frontend**: PHP 8.3+ web UI for configuration and visualization.
  - **Backend**: MySQL/MariaDB for metadata/state/configuration/statistics; 
                 RRD files for metrics.
  - **Polling**: Scalable data collection via `cmd.php` (PHP) or `spine` (C), supporting remote pollers.
- **Key Components**:
  - **Templates**: Abstraction for Graphs, Data Sources, and Devices to simplify management.
  - **Plugins**: Extension system for adding features (e.g., Thold, Weathermap).
  - **Automation**: Rules for discovering and adding devices automatically.

## Entry points & Architecture
- **Web**: Pages start with `include/auth.php` (loads `include/global.php`, enforces auth).
- **CLI**: Scripts load `include/cli_check.php` (enforces CLI context).
- **Polling & Data Flow** (Principles of Operation):
  - **Hierarchy**: Sites > Data Collectors > Devices > Graphs.
  - **Collection**: `poller.php` (cron) or `cactid.php` (daemon) fetch data via SNMP, `script_server.php` (resident PHP pool), or external scripts.
  - **Storage**: Metadata in MySQL/MariaDB; Metrics in RRDfiles (`.rrd`).
  - **Visualization**: RRDtool renders graphs (see `graph_image.php`).
- **API**: REST endpoints in `api/` (Slim framework).
- **CLI Scripts**: Administrative scripts located in `cli/`
- **SNMP Query Templates**: XML templates with snmp OID's to poll located in `resource\snmp_queries`

## Project conventions (follow these)
- **Coding Style**:
  - Indentation: Tabs (4 spaces width).
  - Braces: Start on the same line (`if (...) {`).
  - Quotes: Single quotes `'` preferred over double `"` unless interpolating.
  - Constants: `true`, `false`, `null` should be lowercase.
  - Arrays: Use `foreach` over `while(list() = each())`.
- **Database (MariaDB/Mysql)**:
  - Use helpers in `lib/database.php`; prefer prepared calls like `db_fetch_row_prepared()` / `db_fetch_assoc_prepared()` / `db_execute_prepared()`.
  - **Do NOT quote numeric values** in SQL. Use single quotes for strings.
  - Always use `AS` for aliases.
  - Use explicit `INNER JOIN`, `LEFT JOIN`, etc. (no implicit joins).
- **Request handling (web)**:
  - Avoid direct `$_GET/$_POST/$_REQUEST`.
  - Use `get_request_var()` / `get_filter_request_var()` and `form_input_validate()`.
  - Validation: Use `validate_store_request_vars()` where possible.
  - **Request variable caching** (aliases in `lib/html_utility.php`):
    - `gfrv($name)` / `get_filter_request_var()` — validates input (default: integer via `filter_var`), stores the sanitized value in `$_CACTI_REQUEST`, and **returns** it.
    - `grv($name)` / `get_request_var()` — retrieves from `$_CACTI_REQUEST` cache. Returns pre-validated data if `gfrv()` was called first for that variable.
    - `gnrv($name)` / `get_nfilter_request_var()` — retrieves from cache without filtering. Safe if `gfrv()` was called first.
    - `srv($name, $value)` / `set_request_var()` — stores a value in `$_CACTI_REQUEST`, `$_REQUEST`, `$_POST`, and `$_GET`.
    - **Do NOT flag `grv()`/`gnrv()` calls as unsanitized when `gfrv()` was already called for that variable in the same request.** The validation happens once at the `gfrv()` call site; subsequent retrievals return cached, pre-validated data.
    - Adding redundant `(int)` casts or parameterization after `gfrv()` has validated is unnecessary.
- **Common page flow**: `set_default_action(); switch (get_request_var('action')) { ... }` and render via `top_header()`/`bottom_footer()`.
- **CSRF**: AJAX posts include `__csrf_magic: csrfMagicToken`.
- **Logging**: use `cacti_log(...)` and `cacti_log_file()`. To log through PSR-3, use `new \Cacti\Logging\Logger($app)` (`lib/Logging/`); it calls `cacti_log()`.
- **i18n**: wrap UI strings with `__('...')`.
  - Translatable strings are managed with GNU gettext. `locales/po/cacti.pot` is the source template; **Weblate owns syncing** the per-language `.po`/`.mo` files.
  - **Any PR that adds, changes, or removes a `__('...')` (or `__n()`/`__esc()` etc.) string MUST update `locales/po/cacti.pot` in the same PR.** This is mandatory — a PR that touches translatable strings without updating `cacti.pot` is incomplete. Removing a string counts: it must be dropped from the template too.
  - **Never commit the per-language `.po` or compiled `.mo` files** — `locales/po/cacti.pot` is the only translation artifact a PR may add or modify. Stage **only** that file.
  - Regenerate with `locales/update-pot.sh` (it runs `xgettext`), or, to keep the diff focused, add/remove just the affected `msgid` entries. Validate with `msgfmt --check-format -o /dev/null locales/po/cacti.pot`.
  - If `update-pot.sh` rewrites `.po`/`.mo` side effects, revert them (`git checkout -- locales/po/*.po locales/LC_MESSAGES`) so the PR touches `cacti.pot` only.
- **Plugins**:
  - Hooks via `api_plugin_hook(...)` in `lib/plugins.php`.
  - Must have an `INFO` file (INI format).
  - Use `top_header()`/`bottom_footer()` (no direct includes).
  - Add `&header=false` to URLs for AJAX requests.
- **CHANGELOG**:
  - On `develop`, write each new entry to its own file in `changelog.d/` instead of editing `CHANGELOG` directly. Name it after the issue or originating PR and type, for example `changelog.d/1234.issue`, and put only the description in the file. See [the fragment instructions](changelog.d/README.md).
  - The only folded prefixes are `-security`, `-issue`, and `-feature`, in that group order. Use `-issue#1234: Fix ...`, not `-fix#1234: ...`. Security entries can cite a `#GHSA-...` identifier.
  - In the folded release section, put GHSA entries first within the security group, alphabetically by advisory ID. In each group, sort numbered entries by issue or PR number (security and issue descending; feature ascending), then put unnumbered entries in case-insensitive alphabetical order by description. Keep entries with the same number in their existing order, and preserve release headings and blank-line spacing.
- **URLs and redirects**:
  - Use `cacti_url($path, $params)` for RFC 3986 query-string construction, including URLs with fragments.
  - Use `cacti_redirect($path, $params)` for local redirects; it rejects absolute and protocol-relative destinations (checking both raw and percent-decoded forms) and terminates the request.
  - Escape output for HTML attribute contexts with `html_escape_attr()`, not `htmle()`/`html_escape()`; only the attribute helper double-encodes to stop pre-encoded entities from breaking out of the attribute.
- **Native helpers**: new code uses the helpers Cacti already ships instead of raw PHP calls or a new dependency. Convert existing calls only in code you are already changing:
  - Filesystem: `CactiFilesystem` (`lib/CactiFilesystem.php`) for paths, directory creation, atomic writes (`dumpFile()`), copies and removal in new code. It throws on failure where `mkdir()` or `unlink()` return `false`, so handle the exception when you convert existing calls. Keep it out of per-sample polling loops.
  - Outbound HTTP: `cacti_http()` (`lib/functions.php`) for admin-configured or other SSRF-sensitive URLs, such as identity-provider endpoints. It verifies TLS, refuses redirects and blocks private, loopback and link-local targets, so it doesn't fit polling of devices on private addresses (see `lib/poller_script.php`).
  - Commands: `CactiProcess` (`lib/CactiProcess.php`) to run a program and wait for it. It takes the arguments as an array and uses no shell, so nothing needs escaping; it has a time limit and returns the exit status, both streams and an error code. See `docs/development/running-commands.md`.
  - CLI: `bin/cacti` (`Cacti\Console\CactiApplication`) runs the `cli/` scripts as named commands. When you add a `cli/` script, give it a command name in `lib/Console/LegacyCommandMap.php`.
  - Forms: `CactiForm` (`lib/CactiForm.php`) for edit forms; it keeps the `draw_edit_form()` field schema, so existing forms can move to it incrementally.
  - Validation: `CactiValidator` (`lib/CactiValidator.php`) for constraint checks such as `isValidIpAddress()` and `isValidRrdPath()`. `validateInput()` also records the field error in the session and raises a message, so use it only in web save handlers. Pass translated messages with `__()`.

## JavaScript coding standards

- **Scope:** These rules apply to new JavaScript and to the code you are editing. Existing files such as `include/layout.js`, `include/js/cards.js`, `include/js/cacti-rendering.js`, `include/js/navigationBox.js`, and the theme `main.js` scripts still use native DOM APIs heavily. Do not rewrite existing code only to comply. Vendored and third-party libraries are exempt and must not be modified. This includes the third-party files under `include/js/` (for example jQuery, jQuery UI, D3, billboard.js, Chart.js, and select2), `include/js/vendor/`, and `include/fa/`.
- In new or edited code, use jQuery for DOM selection and manipulation, and always reference it through the `$` alias, for example `$('#id')`, `$('.class').addClass('active')`, and `$(document).on('click', '.selector', handler)`.
- In new or edited code, do not use native DOM APIs to select or manipulate elements (`document.getElementById()`, `document.querySelector()`/`querySelectorAll()`, `getElementsByClassName()`, `innerHTML`, `classList`, `element.style`, `addEventListener()`, and similar), and do not write the long-form `jQuery(...)` in place of `$`.
- **Untrusted data:** Insert untrusted or user-supplied plain text with `.text()`, and set form control values with `.val()`. Pass untrusted values to `.attr()` only for fixed, inert attributes such as `title`, `alt`, or `aria-label`, with one exception: an untrusted URL may be assigned to `href` on an `<a>` element or `src` on an `<img>` element, but only after it is validated against an allowed scheme (for example `https:` or `http:`, never `javascript:` or `data:`) and, where appropriate, an allowed origin. Never put untrusted values in event-handler attributes (`onclick`, `onerror`, and the other `on*` attributes), `style`, or `srcdoc`, because the browser interprets those values as code. Keep the URLs of scripts, stylesheets, iframes, objects, and form `action` targets under application control. Never build them from untrusted input, because an allowed `https:` scheme does not make the fetched content safe. Use `.html()` only with markup that was already escaped server-side by Cacti's helpers (for example `html_escape()`). `$(el).html(userData)` is the same XSS sink as `innerHTML`.
- **jQuery version:** Use the bundled `include/js/jquery.js` and `include/js/jquery-ui.js`. Do not add, vendor, or load from a CDN another copy of jQuery or jQuery UI, and do not add jQuery Migrate. `develop` ships jQuery 4.x, while Cacti 1.2.x ships jQuery 3.x. Avoid the APIs removed in jQuery 4, such as `$.trim()`, `$.isArray()`, `$.isFunction()`, `$.isNumeric()`, `$.type()`, `$.parseJSON()`, and `$.now()`. Use native equivalents instead, such as `String.prototype.trim()`, `Array.isArray()`, `typeof`, `JSON.parse()`, and `Date.now()`. Plugins run on core's copy, so these removals also affect plugins that support both branches.

## Maintenance fix scope

Keep maintenance fixes focused on the reported defect and preserve branch compatibility.

- Before adding persistent caches, staging tables, locks, shutdown handlers, or invalidation hooks across management APIs, show why the existing mechanism cannot support the fix. Use a concrete failure case from the target branch's implementation and its callers.
- Identify the authoritative data, the derived result, and the exact operations that can change that result. Add invalidation hooks only for those operations. A component that displays or combines existing data does not automatically own its lifecycle.
- If a cache design requires hooks across unrelated subsystems, reconsider the cache design before expanding the patch. Do not use dependencies introduced by the proposed design as proof that the original bug requires that scope.
- Keep architectural changes in a separate proposal unless required for correctness. Before expanding a focused fix across unrelated subsystems, explain the dependency with a concrete example and the smallest viable alternative. Continue work already within scope.
- Tests must validate intended product behavior and realistic failures. Passing tests or tests that require every proposed hook do not establish that the design or expanded scope is necessary.
- For maintenance branches such as `1.2.x`, prefer the smallest compatible fix. Avoid unrelated refactors, new dependencies, and expanded CI requirements.

## Merging a plugin into core

When a plugin is absorbed into Cacti, its code moves into the core layout and
keeps its subsystem name as the in-context prefix. The `plugin_` prefix is
dropped everywhere. Existing installations must upgrade without losing data.

- **Integration list:** add the plugin's directory name to `$plugins_integrated`
  in `include/plugins.php`. The installer then removes its hooks, realms and
  `plugin_config` row, and ignores any copy left in `plugins/`. Never load or
  call the old plugin's `setup.php` or uninstall function.
- **Names:** drop `plugin_` from tables, functions, settings and files
  (`plugin_foo_items` becomes `foo_items`, `plugin_foo_version()` is removed).
  Keep the subsystem name as the prefix so code reads in context:
  `credentials_get()` in `lib/credentials.php`, and the `audit_*()` functions in
  `lib/audit.php`.
- **Libraries:** map the plugin's `includes/` into `lib/`:

  | Plugin file | Core file |
  | --- | --- |
  | `includes/functions.php` | `lib/<name>.php` |
  | `includes/<topic>.php` | `lib/<name>_<topic>.php` |
  | Classes (`includes/<dir>/*.php`) | `lib/<Name>/...`, namespace `Cacti\<Name>\`, with a PSR-4 entry in `composer.json` |
  | `includes/arrays.php` | `include/global_arrays.php`, with form arrays in `include/global_form.php` and settings in `include/global_settings.php` |
  | Pages (`<page>.php`) | repository root, same file name |
  | JavaScript (`<name>.js`) | `include/js/<name>.js` |

- **No hooks:** the plugin's hook callbacks become direct calls at the core site
  that fired the hook, or plain entries in the core arrays (menu, navigation,
  realms, settings). Do not register hooks or realms for core code.
- **Permissions:** add a core realm to `$user_auth_realms` and
  `$user_auth_realm_filenames`. In the upgrade, grant it to every user and group
  that held the plugin's realm (`100 + plugin_realms.id`) before the installer
  removes that realm.
- **Schema:** add the tables to `cacti.sql`. Adopt existing tables in
  `install/upgrades/<version>.php`, renamed with `db_install_rename_table()`
  where a `plugin_` prefix is dropped, and never re-encrypt or rewrite data that
  core can read as-is. Fresh installs and upgrades must end with the same schema.
- **Strings:** remove the plugin text domain (`__('Text', 'foo')` becomes
  `__('Text')`) and add the strings to `locales/po/cacti.pot`.
- **Tests:** port the plugin's tests to `tests/Unit/<Name>/`, adjusting paths per
  [Path depth](#path-depth). Drop tests that only checked the plugin framework
  (hook registration, `INFO`, `setup.php` structure).

## Pull request pre-flight (MANDATORY)
- **Before creating any pull request you MUST run `composer run-script php-cs-fixit`** to apply the repo's `php-cs-fixer` formatting rules, then commit any resulting changes. This script fixes in place (unlike the dry-run `composer phpcsfixer`), so creating a PR without running it is what trips the coding-standards job in CI. Run it from WSL (see Windows/WSL note below). Do not open the PR until the working tree is clean after the fixer runs.
- **Every commit must also pass PHPStan static analysis.** Run `composer run-script phpstan -- --memory-limit=2G` from WSL and confirm it reports `No errors` before opening the PR. The default 128M limit crashes a parallel worker, so always pass `--memory-limit=2G` (or higher). The repo config (`.phpstan.neon`) analyses at **level 8**, which is cumulative and therefore satisfies the Level 6 floor; `tests/*` is excluded from analysis, so test-only files will not surface here but production code (e.g. `lib/`) will.

## Workflows you’ll actually use
- **Windows/WSL**: When working in VS Code from a Windows machine, run all fixes, builds, linters, tests, and git operations inside WSL (a Linux distro) rather than native Windows. The toolchain (PHP 8.3, Composer, `php-cs-fixer`, Pest) and the repo's tab indentation / `\n` line-ending conventions are Linux-first; running them on native Windows produces spurious diffs and failures. Edit the WSL-mounted checkout (e.g. under `/mnt/c/...` or a native WSL path) and invoke `composer` scripts such as `composer php-cs-fixit` from the WSL shell.
- Install deps: `composer install` (CI validates via `.github/workflows/syntax.yml`).
- Install/upgrade DB: `php -q cli/install_cacti.php --accept-eula --install --force` and `php -q cli/upgrade_database.php --forcever=$(cat include/cacti_version)`.
- Run poller: `php poller.php --poller=1 --force --debug` (daemon debug: `./cactid.php --foreground --debug`).
- Repo checks: `composer lint`, `composer phpstan`, `composer phpcsfixer` (dry-run).
- Refresh security baselines when the sink or hotspot guard reports drift:
  `tests/security/build_sink_inventory.sh | tr -d '\r' | LC_ALL=C sort > tests/security/baselines/sink_inventory.baseline.tsv`
  and the matching `build_architectural_helper_report.sh --hotspots` for
  `architectural_hotspots.baseline.tsv`. Use the command the verifier prints
  rather than editing the file. The verifiers strip `:LINE` before comparing, so
  most of the resulting diff is renumbering they ignore; say in the pull request
  how many entries are substantive.

## Dependency management: never vendor packages
- Do not add, copy, or update third-party package source under `include/vendor/` or elsewhere in the repository. Existing vendored dependencies may be removed by an in-scope change, but must not be expanded or refreshed.
- Add PHP dependencies through Composer: update `composer.json`, update and commit `composer.lock`, and let `composer install` install the locked packages in development, CI, and release builds.
- Do not commit Composer-installed package trees or hand-edit Composer-generated autoload metadata. Validate dependency changes with `composer validate` and a clean `composer install`.
- If a third-party asset cannot be managed through Composer, stop and document the concrete packaging requirement before adding files. Do not silently create a vendored exception.

## Polling and script-server performance

Treat polling performance as an architectural constraint when changing
`poller.php`, `cmd.php`, `script_server.php`, polling scripts, SNMP helpers,
subprocess wrappers, `lib/poller.php` or RRD update paths. Cacti installations
can have millions of data sources. Trace the actual call chain before adding
work: script-server launch, script include, function call, SNMP query, process
execution and individual SNMP requests. Preserve existing process reuse and
avoid introducing repeated includes, launches or network requests per sample.

- Resolve shared metadata at template scope and cache it once per process or
  explicitly defined polling cycle. Cache empty results with a separate loaded
  flag or equivalent sentinel; an empty array must not cause another query on
  every pass. Define invalidation for long-lived workers and configuration
  changes so the cache does not serve stale metadata indefinitely.
- Do not query or scan individual data sources inside every loop to answer a
  template-level question. Do not preload millions of source records as a
  substitute. Source-specific state, ownership, graph bindings, orphan handling
  and permissions still require correct source-specific checks; sharing a
  template does not make those values interchangeable. Batch necessary reads
  and keep cache cardinality and memory bounded.
- Do not add fixed sleeps to each subprocess or SNMP call. Prefer readiness
  waiting and monotonic deadlines where supported, while preserving active
  output handling, silent-child timeouts, exit status and resource cleanup.
  Measure overhead relative to direct execution. An extra 50 ms across 20,000
  serialized calls adds approximately 1,000 seconds before useful work.
- Confirm the implementation on the target branch. `cacti_exec()` and transport
  implementations differ across release branches; a fix or test for one branch
  must not be assumed applicable to another.
- Treat credential caching as a separate optimization. Measure hit rates,
  avoided lookups, time and memory before claiming a benefit. Preserve device,
  poller and credential identity, invalidation and secret-handling boundaries;
  never log secrets as performance evidence. Credential caching does not fix
  repeated template queries or per-call process delays.
- For changes to these paths, run applicable polling performance regressions.
  Instrument query and call counts over repeated passes, including empty-cache
  results. Compare subprocess wrapper overhead with direct execution and cover
  streaming output, silent-child timeouts and exit codes. Exercise representative
  synthetic scales, including 150k, 1M and 2.5M sources where the branch's harness
  supports them, and record runtime, elapsed time and peak memory. Keep timings
  from hosted runners diagnostic; use reproducible count-based regressions and
  tests that detect reintroduced repeated queries or fixed delays.
- Label synthetic PHP processing results as synthetic. They do not establish
  real RTM throughput, database query plans, SNMP/Spine performance, RRD I/O,
  remote replication or full Boost behavior. Production-scale claims require a
  representative end-to-end benchmark, including those costs.

## Database Optimization (DBA Mode)
- **Context**: The full schema (DDL/DML) is in `cacti.sql`. Check it for table structures and indexes.
- **Optimize**: Proactively look for slow query patterns (e.g., missing indexes, non-sargable `WHERE` clauses).
- **Best Practices**:
  - Prefer `JOIN` over subqueries where efficient.
  - Ensure columns in `WHERE`/`JOIN` clauses are indexed (check `cacti.sql`).
  - Avoid `SELECT *` in production code; list columns explicitly.

## Security Advisor (AppSec Mode)
- **Context**: Cacti Takes Security Seriously consider the security implications when reviewing current and new code base
- **Vulnerability Checks**:
  - **SQL Injection**: STRICTLY enforce prepared statements (`db_*_prepared`). Flag any variable interpolation in SQL strings.
  - **XSS**: Ensure user input is sanitized/escaped before output (use `htmlspecialchars` or Cacti's wrappers).
  - **CSRF**: Verify forms/AJAX include `__csrf_magic`.
  - **Command Injection**: Scrutinize `shell_exec`, `exec`, `passthru`. Ensure arguments are escaped (`escapeshellarg`).
  - **Auth**: Verify `include/auth.php` is loaded and permissions are checked (`api_user_realm_auth`).
- **Security advisories and CVE policy**:
  - `develop`/`1.3.x` is unreleased. A vulnerability that exists **only** on `develop` does **not** get a CVE requested, since no released version is affected — document that determination in the GHSA description (a dated "Triage Note") instead.
  - `1.2.x` is the released/LTS branch. If the same vulnerable code is also reachable on `1.2.x` (or was historically, for an unpatched released version), **a CVE is requested**.
  - Before deciding CVE vs. no-CVE, verify the claim against both branches' actual current source rather than trusting the reporter's stated affected-version range — it can be wrong (e.g. describing a bug already fixed on `1.2.x` that only regressed on `develop`).
  - If a `develop`-only advisory is later found to also affect a released `1.2.x` version, request a CVE at that point.

## Anti-patterns (reject these)
- **Twig**: Twig (PHP templating engine) is NOT to be used in Cacti. Any PR that adds or introduces Twig code (`twig/twig` dependency, `.twig` templates, `Twig\` classes, `{{ }}` / `{% %}` template syntax) must be **rejected**. Use Cacti's existing HTML output helpers (`top_header()`/`bottom_footer()`, `html_*` functions in `lib/html.php`) instead.

## Clean-as-you-code
- While implementing a change, do small, behavior-preserving refactors in the *touched area* (dedupe logic, extract helpers, simplify conditions).
- **Formatting**: Enforce tabs for indentation (no spaces for indentation).
- **Legacy**: Avoid `preg_*` if simple string functions work. Use `preg_*` over `ereg_*`.
- Avoid drive-by rewrites: no repo-wide formatting, no unrelated cleanup, and preserve existing file conventions (keep the GPL header blocks).

## Unit test organization (Pest)
- Unit tests live in `tests/Unit/` and use [Pest](https://pestphp.com/) (`test()` / `it()` functions, not PHPUnit classes). The Pest bootstrap is `tests/Pest.php`; a lightweight source-scan bootstrap is `tests/bootstrap-unit.php`.
- Tests are organized into category subfolders by domain. New tests **must** follow this structure — do not add flat files to `tests/Unit/` root:
  - `Security/` — security-related tests, subfoldered by vulnerability class (`SqlInjection/`, `Xss/`, `Shell/`, `Auth/`, `Csrf/`, `Csp/`, `Redirect/`, `PathTraversal/`, `Ssrf/`, `Crypto/`, `InputValidation/`, `Session/`, `Ldap/`, `Type/`, `ShellInjection/`, `Misc/`).
  - `DataCollection/` — poller/SNMP/cmd/data-query tests (`Poller/`, `Snmp/`, `Cmd/`, `DataQuery/`, `DataInput/`).
  - `Ui/` — front-end/graph rendering tests (`Aggregate/`, `Graph/`, `Html/`, `Theme/`, `Colour/`, `Tree/`, `Spikekill/`, `Utility/`).
  - `Core/` — core library tests, with subfolders for distinct subsystems (`Rrd/`, `RemoteAgent/`, `Automation/`, `Cli/`, `Mailer/`, `Boost/`, `Availability_Tests/`).
  - `Database/`, `Installer/`, `Scripts/`, `Plugin/` — domain-specific folders at the top level.
- When adding a new test, place it in the matching category folder. If a new domain is needed, create a folder for it rather than leaving the file flat in `tests/Unit/`.
- **File naming:** do not encode GitHub issue or GHSA numbers in filenames. Name the file after the behavior it tests (e.g. `PercentileContractTest.php`, not `Issue7070PercentileContractTest.php`). The GHSA/issue ID belongs in the test's `test('...')` description string or a file-level docblock, not the filename.
- **`__DIR__` path depth:** the depth depends on both the folder's nesting level and on what the path points at. Paths that reach the repository root need one more level than paths that stop at `tests/`, so a single file often needs two different depths.

  | test file location | to reach repo root (`lib/`, `include/`) | to reach `tests/` (`Helpers/`, `fixtures/`, `tools/`) |
  | --- | --- | --- |
  | `tests/Unit/` | `dirname(__DIR__, 2)` | `dirname(__DIR__)` |
  | `tests/Unit/<Category>/` | `dirname(__DIR__, 3)` | `dirname(__DIR__, 2)` |
  | `tests/Unit/<Category>/<Subcategory>/` | `dirname(__DIR__, 4)` | `dirname(__DIR__, 3)` |

  - After moving a test between folders, update every path in it, and check each one individually. Setting them all to the repo-root depth silently breaks the `tests/`-internal ones. A `require` that resolves to a missing file is fatal during bootstrap and stops the whole suite rather than failing one test.
  - Verify a move by running the suite, not by reading the diff.

## Pending upstream dependency: select2 multi-select dropdown search
- `include/layout.js` (`select2-multi-count` init, both this branch and `feature/select2-select-conversion-1.2.x`)
  works around select2 4.1.0 not natively supporting "search from the dropdown
  panel instead of an inline box" for multi-selects. It manually builds custom
  `dropdownAdapter`/`selectionAdapter` combinations via
  `$.fn.select2.amd.require('select2/...')` (synchronous string-form require -
  see the comment at that call site for why array-form must not be used).
- TheWitness has an upstream pull request open against `select2/select2`
  proposing this behavior as a first-class option:
  `https://github.com/select2/select2/pull/6462`
- **Action item for any future Copilot session working in this repo:** when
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

## Contributor skills

Choose a workflow for the task at hand. Use the target branch's code and
contributor instructions when a skill refers to a branch-specific contract.

| Task | Skill |
| --- | --- |
| Create or change a plugin | [cacti-plugin-contract](.agents/skills/cacti-plugin-contract/SKILL.md) |
| Fix core behavior | [cacti-core-fix](.agents/skills/cacti-core-fix/SKILL.md) |
| Develop a data query or diagnose a graph | [cacti-data-query-graph](.agents/skills/cacti-data-query-graph/SKILL.md) |
| Identify when a regression began | [cacti-regression-origin](.agents/skills/cacti-regression-origin/SKILL.md) |
| Assess a maintenance backport | [cacti-backport](.agents/skills/cacti-backport/SKILL.md) |
| Find other affected callers | [cacti-related-failures](.agents/skills/cacti-related-failures/SKILL.md) |
| Describe a patch for maintainers | [cacti-patch-description](.agents/skills/cacti-patch-description/SKILL.md) |
| Design or verify a regression test | [cacti-regression-test](.agents/skills/cacti-regression-test/SKILL.md) |
| Develop a polling or storage change | [cacti-poller-reliability](.agents/skills/cacti-poller-reliability/SKILL.md) |
| Develop a database upgrade | [cacti-database-upgrade](.agents/skills/cacti-database-upgrade/SKILL.md) |
| Implement or verify graph access | [cacti-effective-permissions](.agents/skills/cacti-effective-permissions/SKILL.md) |
| Develop template import or export | [cacti-template-roundtrip](.agents/skills/cacti-template-roundtrip/SKILL.md) |
| Develop a localized UI change | [cacti-localization](.agents/skills/cacti-localization/SKILL.md) |
| Document a feature or correct an existing guide | [cacti-documentation](.agents/skills/cacti-documentation/SKILL.md) |
| Review the security of changed code | [cacti-security-review](.agents/skills/cacti-security-review/SKILL.md) |
| Review a patch for idiomatic Cacti code | [cacti-idiomatic-review](.agents/skills/cacti-idiomatic-review/SKILL.md) |

## Maintenance fix scope: design checks

Follow the [maintenance fix scope rules](#maintenance-fix-scope) above.
Before adding cache lifecycle machinery or hooks across management APIs, show
why the existing mechanism cannot support the fix and which operations change
the derived result. Reconsider designs that introduce dependencies across
unrelated subsystems. Passing tests alone do not justify expanded scope.
Keep maintenance fixes small and compatible with the target branch.

## Where tests go

Unit tests live under `tests/Unit/` in a category subfolder. Do not add a flat
file to `tests/Unit/` root.

- `Security/` — subfoldered by vulnerability class (`SqlInjection/`, `Xss/`,
  `Shell/`, `ShellInjection/`, `Auth/`, `Csrf/`, `Csp/`, `Redirect/`,
  `PathTraversal/`, `Ssrf/`, `Crypto/`, `InputValidation/`, `Session/`, `Ldap/`,
  `Type/`, `Misc/`)
- `DataCollection/` — `Poller/`, `Snmp/`, `Cmd/`, `DataQuery/`, `DataInput/`
- `Ui/` — `Aggregate/`, `Graph/`, `Html/`, `Theme/`, `Colour/`, `Tree/`,
  `Spikekill/`, `Utility/`
- `Core/` — `Rrd/`, `RemoteAgent/`, `Automation/`, `Cli/`, `Mailer/`, `Boost/`,
  `Availability_Tests/`
- `Database/`, `Installer/`, `Scripts/`, `Plugin/` at the top level

If a new domain is needed, create a folder for it. Name the file after the
behaviour it tests, not the issue number: `PercentileContractTest.php`, not
`Issue7070PercentileContractTest.php`. The GHSA or issue ID goes in the
`test('...')` description or a file docblock.

## Path depth

The depth depends on the folder's nesting level and on what the path points at.
Paths that reach the repository root need one more level than paths that stop at
`tests/`, so one file often needs two different depths.

| test file location | repo root (`lib/`, `include/`) | `tests/` (`Helpers/`, `fixtures/`, `tools/`) |
| --- | --- | --- |
| `tests/Unit/` | `dirname(__DIR__, 2)` | `dirname(__DIR__)` |
| `tests/Unit/<Category>/` | `dirname(__DIR__, 3)` | `dirname(__DIR__, 2)` |
| `tests/Unit/<Category>/<Subcategory>/` | `dirname(__DIR__, 4)` | `dirname(__DIR__, 3)` |

Setting every path in a moved file to the repo-root depth breaks the
`tests/`-internal ones. A `require` that resolves to a missing file is fatal
during bootstrap and stops the entire suite rather than failing one test.

## Do not shadow core functions

Test files must not declare Cacti functions (`db_fetch_assoc()`,
`read_config_option()`, `cacti_log()`, `__()`) at file scope, and must not wrap
production declarations in `function_exists()`.

Pest's `TestSuiteLoader` includes every test file in one process while
collecting, so the first definition wins and later ones are skipped. Behaviour
then depends on load order, and moving a file changes results. `processIsolation`
does not help: it isolates execution, not collection.

Configure a stub instead of redefining it. See
[`tests/Helpers/CactiStubs.php`](tests/Helpers/CactiStubs.php) for the
repository's working example.

## Running tests

Pest, through Cacti's own toolchain:

```
composer test -- --testsuite=Unit
```

Match the PHP version declared by `composer.json` and the CI matrix rather than
whatever is on `PATH`. Report which version produced a result.

## Polling performance is an architectural constraint

Read the [polling and script-server performance](#polling-and-script-server-performance)
section above before changing
poller, script-server, SNMP, subprocess or RRD update paths. These paths can serve
millions of data sources; repeated work inside their loops must be justified.

Cache shared template metadata once per process or explicit polling cycle,
including empty results. Do not replace that cache with per-data-source lookups
or load millions of source records to answer a template-level question. Preserve
source-specific correctness and bounded memory. Avoid fixed per-call sleeps and
repeated process launches, includes or SNMP requests introduced by wrappers.

Verify query/call counts, subprocess overhead and cache lifecycle using the
target branch's actual code. Synthetic scale tests are regression evidence,
not proof of production RTM throughput. Credential-cache benefits require
measurement; they do not excuse repeated metadata work or process delays.

## Never vendor dependencies

Do not add, copy, or update third-party package source under `include/vendor/`
or elsewhere in the repository. Existing vendored dependencies may be removed
by an in-scope change, but must not be expanded or refreshed.

Add PHP dependencies through Composer: update `composer.json`, update and commit
`composer.lock`, and let `composer install` install the locked packages in local
development, CI, and release builds. Do not commit Composer-installed package
trees or hand-edit Composer-generated autoload metadata. Validate dependency
changes with `composer validate` and a clean `composer install`.

If a third-party asset cannot be managed through Composer, stop and document
the concrete packaging requirement before adding files. Do not silently create
a vendored exception.

## Confirm the defect before writing the fix

A finding from a review, a scan or another agent is a claim about a branch, not
a fact about this one. `develop` and `1.2.x` diverge, and a defect reported
against one is often already fixed on the other, sometimes by a pull request
that has since merged.

Before writing a fix, check that the target still exists where you intend to
land it:

    git show upstream/develop:path/to/file.php | rg 'the pattern'
    git log -S 'the pattern' --oneline upstream/develop | head

Then choose the branch deliberately, and say in the pull request which branches
the defect affects. Porting a fix to a branch that never had the bug adds review
work and risk for no benefit.

## A pull request with no checks has not been verified

Branches pushed from a fork hold their workflow runs in `action_required` until
someone approves them. Until that happens the pull request reports **no checks
at all**, which is easy to read as passing in both the merge box and
`gh pr checks`. Nothing has run.

    # runs waiting for approval
    gh run list --repo Cacti/cacti --limit 200 --json conclusion \
      --jq '[.[]|select(.conclusion=="action_required")]|length'

    # a pull request with zero checks is unverified, not green
    gh pr checks <pr> --repo Cacti/cacti | wc -l

`gh run list` pages by recency, so one sweep can miss older branches; re-check
with `--branch <name>`. Report a pull request as green only once its checks
exist and have completed.

