# Instructions for coding agents (Cacti `develop`)

Applies to GitHub Copilot, Claude, Codex, and any other agent working in this
repository.

Keep shared instructions here. `CLAUDE.md` imports this file.
For task-specific guidance, see [Contributor skills](#contributor-skills).
Keep private security research outside the repository and follow
[the security policy](SECURITY.md) for reporting.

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
- **SNMP Query Templates**: XML templates with SNMP OIDs in `resource/snmp_queries`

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
  - Check the [request helpers](lib/html_utility.php) for the type, default and handling of missing input. Use `request_int()`, `request_string()`, `request_bool()` or `request_enum()` where their contracts fit.
  - `gfrv()` validates with the selected filter (integer by default). Later `grv()` and `gnrv()` calls reuse the cached value for the same name. Check every path to the read and any intervening writes. Neither getter establishes validation by itself.
  - `srv()` replaces the value in `$_CACTI_REQUEST`, `$_REQUEST`, `$_POST` and `$_GET`. Avoid redundant casts after validation. Keep SQL parameter binding and context-specific output escaping.
- **Common page flow**: `set_default_action(); switch (get_request_var('action')) { ... }` and render via `top_header()`/`bottom_footer()`.
- **CSRF**: AJAX posts include `__csrf_magic: csrfMagicToken`.
- **Logging**: use `cacti_log(...)` and `cacti_log_file()`. To log through PSR-3, use `new \Cacti\Logging\Logger($app)` (`lib/Logging/`); it calls `cacti_log()`.
- **i18n**: wrap UI strings with `__('...')`.
  - Translatable strings are managed with GNU gettext. `locales/po/cacti.pot` is the source template; **Weblate owns syncing** the per-language `.po`/`.mo` files.
  - **Any PR that adds, changes, or removes a `__('...')` (or `__n()`/`__esc()` etc.) string MUST update `locales/po/cacti.pot` in the same PR.** This is mandatory — a PR that touches translatable strings without updating `cacti.pot` is incomplete. Removing a string counts: it must be dropped from the template too.
  - **Never commit the per-language `.po` or compiled `.mo` files** — `locales/po/cacti.pot` is the only translation artifact a PR may add or modify. Stage **only** that file.
  - Follow the [localization workflow](.agents/skills/cacti-localization/SKILL.md) for extraction and validation. Preserve unrelated local translation changes.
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

## Pull request pre-flight (MANDATORY)
- Run `composer run-script php-cs-fixit` before opening a pull request. It fixes files in place. Review the resulting diff and include only changes within scope. Use a clean checkout for repository-wide checks.
- Every commit must pass `composer run-script phpstan -- --memory-limit=2G`. The [level 8 configuration](.phpstan.neon) excludes `tests/*`. Run the affected tests separately.
- On Windows, follow the WSL instructions below.

## Workflows you’ll actually use
- **Windows/WSL**: When working in VS Code from a Windows machine, run all fixes, builds, linters, tests, and git operations inside WSL (a Linux distro) rather than native Windows. The toolchain (PHP 8.3, Composer, `php-cs-fixer`, Pest) and the repo's tab indentation / `\n` line-ending conventions are Linux-first; running them on native Windows produces spurious diffs and failures. Edit the WSL-mounted checkout (e.g. under `/mnt/c/...` or a native WSL path) and invoke `composer` scripts such as `composer php-cs-fixit` from the WSL shell.
- Match PHP and Node to [Composer](composer.json), [.nvmrc](.nvmrc) and [CI](.github/workflows/syntax.yml). Use `mise` when available. Install locked dependencies with `composer install` and run `composer check` for the repository checks.
- For frontend changes, run `npm ci` and `npm test` in a clean checkout. The install rebuilds managed assets. Review the generated diff against [the asset map](build/sync-js.mjs).
- Run the installer, upgrades and polling commands below only in a disposable Cacti instance with a dedicated database and test devices. Offline checks do not require a live poller.
- For a fresh test instance, follow the [installer prerequisites](docs/INSTALLER_RECOVERY.md). Import `cacti.sql` into an empty disposable database. Create a local `include/config.php` from `include/config.php.dist` and verify it points to that database before running `php -q cli/install_cacti.php --accept-eula --install`. Keep local configuration out of Git.
- For an upgrade test, start from a populated prior release and run `php -q cli/upgrade_database.php`. It reads the database version. The optional `--forcever` specifies the starting version. Passing the target version makes the command report that Cacti is already up to date.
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
- Manage frontend dependencies with [the npm build](build/README.md). Document any packaging requirement that Composer and npm cannot meet before adding files.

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

## Select2 multi-select dropdown search

When updating Select2, check [the upstream proposal](https://github.com/select2/select2/pull/6462)
against the version locked in `package-lock.json`. The multi-select control in
[include/layout.js](include/layout.js) composes dropdown and selection adapters
to keep search in the dropdown. Preserve the synchronous string form of
`amd.require()` while using these adapters. Before removing them, verify the
native option with multiple selections, filtering and the selection count.
Update the npm dependency through [the asset build](build/README.md) and
check each target branch separately.

## Contributor skills

Open the relevant `SKILL.md` below when the task calls for it. The links
work even if your tool does not discover `.agents/skills/` automatically.
Resolve relative links from the skill's directory. Check the code and
contribution rules on the target branch before applying an example to a
maintenance release or a plugin.

| Task | Skill |
| --- | --- |
| Create a plugin or check compatibility with a core branch | [cacti-plugin-contract](.agents/skills/cacti-plugin-contract/SKILL.md) |
| Fix core behavior | [cacti-core-fix](.agents/skills/cacti-core-fix/SKILL.md) |
| Develop a data query or diagnose a graph | [cacti-data-query-graph](.agents/skills/cacti-data-query-graph/SKILL.md) |
| Identify when a regression began | [cacti-regression-origin](.agents/skills/cacti-regression-origin/SKILL.md) |
| Assess a maintenance backport | [cacti-backport](.agents/skills/cacti-backport/SKILL.md) |
| Find other affected callers | [cacti-related-failures](.agents/skills/cacti-related-failures/SKILL.md) |
| Describe a patch for maintainers | [cacti-patch-description](.agents/skills/cacti-patch-description/SKILL.md) |
| Write a regression test or diagnose missing Pest cases | [cacti-regression-test](.agents/skills/cacti-regression-test/SKILL.md) |
| Develop a polling or storage change | [cacti-poller-reliability](.agents/skills/cacti-poller-reliability/SKILL.md) |
| Develop a database upgrade | [cacti-database-upgrade](.agents/skills/cacti-database-upgrade/SKILL.md) |
| Implement or verify graph access | [cacti-effective-permissions](.agents/skills/cacti-effective-permissions/SKILL.md) |
| Develop template import or export | [cacti-template-roundtrip](.agents/skills/cacti-template-roundtrip/SKILL.md) |
| Develop a localized UI change | [cacti-localization](.agents/skills/cacti-localization/SKILL.md) |
| Document a feature or correct an existing guide | [cacti-documentation](.agents/skills/cacti-documentation/SKILL.md) |
| Review the security of changed code | [cacti-security-review](.agents/skills/cacti-security-review/SKILL.md) |
| Review a patch for idiomatic Cacti code | [cacti-idiomatic-review](.agents/skills/cacti-idiomatic-review/SKILL.md) |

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

From the repository root, run `composer test -- --testsuite=Unit` for unit
tests or `composer test` for the [default suites](tests/phpunit.xml). Check
the exclusions and the relevant workflow before reporting coverage. See
[regression tests](.agents/skills/cacti-regression-test/SKILL.md) for
dedicated configurations. Report the PHP version and which cases ran.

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

## Verifying pull request checks

Run `gh pr checks NUMBER --repo Cacti/cacti` for the pull request and compare
the reported jobs with the workflows that apply to its changed paths. A
fork run may be waiting for approval. Inspect the current head commit in
the Checks tab or run `gh run list --repo Cacti/cacti --commit SHA`.
Distinguish pending, skipped and absent checks from passes. Recheck the
head after a push before describing the result.
