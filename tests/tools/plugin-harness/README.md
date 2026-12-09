# Plugin test dependencies

The shared `setup-plugin-dependencies` action installs the Cacti fixture's
committed Composer lock without changing it. LTS fixtures use this separate
locked Pest 3 harness. Fixtures targeting develop use the development tools in
the core lock, so two PHPUnit dependency graphs are never loaded together.
Both installs run as the runner user. Only downloaded Composer archives are
cached; installed vendor trees are rebuilt from the locks.

Plugin callers pin the tooling checkout and Cacti fixture to full commit SHAs.
Cacti source archives exclude `.github` and `tests`, so callers sparse-checkout
those tooling paths into `ci-tools` and invoke the composite action locally.
Do not use a remote `uses: Cacti/cacti/.github/actions/...@SHA` reference: the
GitHub Action archive does not contain these paths. Callers that keep their
own workflow keep their existing jobs, matrices, PHPUnit configuration, coverage
thresholds, database/schema setup, localization checks and polling steps.
No plugin-local Composer manifest is needed for test tooling. Stream retains
its separate runtime Composer manifest and lock.

The action exports `CACTI_PEST_BIN`; callers invoke `"$CACTI_PEST_BIN"` from
the Cacti directory with their existing PHPUnit configuration. The action does
not install PHP: callers use their existing pinned setup-php action and matrix.
Callers must request the extensions required by both the plugin and the core
fixture, including LDAP for the current LTS manifest.

Dependabot updates this harness independently. Regenerate the lock using
Composer with the configured PHP 8.2 platform, then validate and test it:

```sh
composer update --working-dir=tests/tools/plugin-harness
composer validate --strict --working-dir=tests/tools/plugin-harness
composer install --working-dir=tests/tools/plugin-harness
```

Before advancing the fixture/action pins, run Syslog, Thold, FlowView and Stream
against the supported PHP versions, including Linux polling/database checks.
Existing failing assertions must be reported separately; do not lower coverage
thresholds or suppress failures to migrate the harness.

## Reusable plugin test workflow

`.github/workflows/reusable-plugin-tests.yml` runs the common plugin job: it
installs a chosen Cacti ref against a MariaDB service, installs and enables the
calling plugin, makes `cacti.log` writable, serves Cacti with `php -S` as the
web user, runs the plugin's tests with Clover coverage, requires coverage of the
lines a pull request changes, runs one poller cycle and fails on log errors
written after installation. A plugin calls it with a pinned commit:

```yaml
jobs:
  tests:
    uses: Cacti/cacti/.github/workflows/reusable-plugin-tests.yml@<sha>
    with:
      plugin_dir: maint
      cacti_ref: 1.2.x
      tools_ref: <sha>
      php_versions: '["8.2", "8.4"]'
      e2e_prefix: MAINT
      coverage_unmeasured: |
        maint.php
```

Inputs: `plugin_dir`, `cacti_ref`, `tools_ref`, `php_versions` (a JSON list),
`install_core_dev` (develop fixtures: also lint, check the coding standard and
run PHPStan level 6 on the plugin), `test_command`, `coverage_threshold`,
`coverage_unmeasured`, `e2e_prefix`, `stub_check_files`, `plugin_checks`,
`run_poller` and `log_error_pattern`. `tools_ref` is required and must be a
full 40-character commit SHA; set it to the same commit as the workflow
reference so the workflow and its scripts match, and bump both together.

`php_versions` defaults to PHP 8.2 through 8.6, the 1.2.x range. develop
requires PHP 8.3 or later, so a caller whose `cacti_ref` is develop, or a
develop commit, must pass its own list, for example `'["8.3", "8.4"]'`.

The changed-line coverage gate runs only when the caller was triggered by
`pull_request`. Under `pull_request_target` the plugin checkout is the base
branch rather than the pull request, so there is nothing to measure and the
gate is skipped; checking out the pull request there would run untrusted code
with the base repository's token. Call the workflow from a `pull_request`
trigger to get the gate.

End-to-end tests read `CACTI_E2E_URL`, `CACTI_E2E_SCHEME`, `CACTI_E2E_HOST`,
`CACTI_E2E_CACTI` and `CACTI_E2E_DB_HOST`, `_DB_PORT`, `_DB_NAME`, `_DB_USER`
and `_DB_PASS`. With `e2e_prefix: MAINT` the same values are also exported as
`MAINT_E2E_*`, so existing tests keep working. The test command runs from the
Cacti directory and writes Clover XML to `$CACTI_COVERAGE_CLOVER`.

## Core function stubs

Unit tests that load plugin code without a running Cacti need stand-ins for the
core functions it calls. `cacti-stubs.php` reads the core source without running
it and writes one guarded stub per top-level function, with the parameter list
and return type of the real function:

```sh
php cacti-stubs.php generate /path/to/cacti cacti-stubs.php
php cacti-stubs.php check /path/to/cacti tests/bootstrap-unit.php
```

The workflow generates the file for the installed Cacti and exports its path as
`CACTI_STUBS`. A bootstrap can require it after defining any stub it wants to
behave differently, because every stub is skipped when the function exists.
A test sets a stub's result with `cacti_stub_set()` (a value, or a Closure
that receives the call's arguments) or queues several with `cacti_stub_queue()`.
An unconfigured stub returns `null` when its return type allows it and throws a
`LogicException` naming the function otherwise;
`cacti_stub_calls()` returns the recorded arguments and `cacti_stub_reset()`
clears both. `check` compares a plugin's hand-written stubs with core and lists
every parameter that differs in name, position, optionality, reference or variadic
form; the workflow runs it on the files named in `stub_check_files`.

## Patch coverage

`patch-coverage.php <clover.xml> <base-ref> <minimum> [<unmeasured-file>...]`
measures the changed PHP lines between the base ref and `HEAD`. A changed
production file missing from the report fails unless listed as unmeasured, and
a missing or unreadable report is an error rather than a pass.
