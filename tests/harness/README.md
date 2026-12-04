# Release gate

`gate.py` runs the suites listed in `manifest.json` and gives one verdict for
one commit. It exists so that "is this commit ready to release?" has a single
answer with the evidence attached, instead of a reading of many separate
workflow results.

```
python3 tests/harness/gate.py list --profile nightly
python3 tests/harness/gate.py run --profile nightly
python3 tests/harness/gate.py run --profile nightly --only phpstan pest-unit
python3 tests/harness/gate.py run --profile release
```

Run it from an environment that already has the locked Composer and npm
dependencies installed, with the PHP and Node versions the branch declares.
The runner starts each suite's command from the repository root and does not
install anything itself.

## Verdicts

| Verdict | Exit | Meaning |
| --- | --- | --- |
| `pass` | 0 | Every suite in the profile ran and no blocking suite failed. |
| `fail` | 1 | A blocking suite failed, timed out or could not start. |
| `incomplete` | 3 | Nothing blocking failed, but the run does not cover the profile. |

A suite that did not run is never counted as passing, and a run narrowed with
`--only` ends `incomplete` whatever it names. A failing advisory suite is
reported and does not change the verdict.

Exit 2 means the gate refused to run: bad arguments, an invalid manifest, an
unknown suite id, or a release tree it cannot name. A refusal writes no report
and removes any report left in the results directory.

The `release` profile has two extra rules. It refuses a tree with uncommitted
changes, because the verdict names a commit. It stays `incomplete` while any
tier has no blocking suite, so a partly built gate cannot report a release as
ready.

## Where it runs

Every blocking suite runs on the machine that runs the gate: a GitHub-hosted
runner or a local Docker environment. No other infrastructure is required.

A suite may declare `"requires": ["droplet"]` when it needs a dedicated host,
for example to produce timing numbers with less noise than a shared runner
gives. Such suites are left out unless the run passes `--with droplet`, and
the report lists them under `left_out`. They add evidence; they must not be
the only blocking suite in a tier, and a test enforces that for the shipped
manifest.

In GitHub Actions, start the `Release Gate` workflow by hand to choose the
profile and, optionally, a list of suite ids to run.

## Results

Each run writes to `tests/harness/results/` (or `--results DIR`):

- `report.json`: profile, commit, verdict, uncovered tiers and one record per suite.
- `report.html`: the same as a table with links to the logs.
- `<suite id>.log`: the suite's combined output.

## Tiers

The tier names are fixed in `gate.py`. Today the manifest has suites for
`static`, `unit`, `integration`, `ui` and `upgrade`.

| Tier | Purpose | State |
| --- | --- | --- |
| `static` | Lint, static analysis, security baselines, dependency audit | Available |
| `unit` | Pest unit suite, JavaScript and tool tests | Available |
| `integration` | Docker smoke test, LDAP and Basic authentication, graph and support page probes | Available; the database-backed Pest suites are planned |
| `bdd` | Behaviour specifications for user-visible workflows | Planned |
| `mutation` | Mutation score on changed and critical code | Planned |
| `configuration` | Supported PHP, database, authentication and poller combinations | Planned |
| `ui` | Every registered page loads without script, HTTP or PHP errors | Available in the default theme |
| `upgrade` | Fresh install, installer failure recovery and upgrade from 1.2.22 | Available; more starting versions planned |
| `load` | HTTP load and database profiling | Planned |
| `scale` | Poller and storage behaviour at increasing data source counts | Planned |

## Browser suites

`suites/browser.sh` starts the `tests/e2e` stack, runs Playwright in a
container that shares the web container's network, and removes the stack.
Its arguments go to `playwright test`. With `--fail-on-php-errors` first, it
also fails when the application logged a PHP error during the run.

`tests/e2e/tests/page-crawl.spec.ts` uses it to open every page in the
application's own access-control registry. A new page is covered as soon as it
is registered. The spec keeps two short lists: files that are not pages a
browser opens with a plain GET, and pages with a known defect. An entry in the
second list is a bug to fix, and is removed with the fix.

## Advisory suites

`graph-subsystem`, `support-lockout` and `support-triage` wrap existing
scripts that fail on develop today (#9168). They are advisory so the gate
reports them without blocking, and become blocking once they pass.

## Adding a suite

Add an object to `manifest.json`:

| Field | Value |
| --- | --- |
| `id` | Lower-case letters, digits and hyphens. Names the log file. |
| `tier` | One of the tiers above. |
| `title` | What a pass shows, in a few words. |
| `command` | Argument list run from the repository root. No shell is involved. |
| `profiles` | `nightly`, `release` or both. |
| `blocking` | `true` if a failure must fail the gate. |
| `timeout_minutes` | After this long the suite and the processes it started are asked to stop, then killed a minute later. |
| `requires` | Optional. `["droplet"]` for a suite that needs a dedicated host. |

The command must exit non-zero when its check fails. Wrap an existing script
where one exists. `tests/tools/test_release_gate.py` checks that the manifest
is valid and that the scripts it names exist.
