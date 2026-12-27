---
name: cacti-regression-test
description: Reproduce a Cacti failure with a regression test or diagnose a missing Pest test, dataset or suite.
---

Choose an assertion that distinguishes the broken revision from the corrected one. Start at the lowest actual production entry point that can produce the reported failure. Check the [test layout](../../../AGENTS.md#unit-test-organization-pest), [Pest registration](../../../tests/Pest.php) and [default suites](../../../tests/phpunit.xml). For plugins, check which core installation and test runner the plugin workflow uses.

On core `develop`, run `composer test -- --testsuite=Unit` for unit tests. Confirm the intended test and dataset cases appear in `composer test -- --testsuite=Unit --list-tests`. For other jobs, match the workflow’s configuration, suite and group selection. A file passed explicitly can run even when normal discovery misses it.

If discovery exhausts PHP's memory limit, set the limit for the Pest process itself. From the core root, run `php -d memory_limit=1G include/vendor/bin/pest --configuration=tests/phpunit.xml --testsuite=Unit --list-tests`. Keep the same suite and configuration when running the filtered case.

If Composer stops a progressing suite at its process timeout, check the last test and any child processes for a hang. For a slow run, use a bounded override such as `COMPOSER_PROCESS_TIMEOUT=900 composer test -- --testsuite=Unit`. Report an interrupted run as incomplete.

For exclusions, use the corresponding workflow's bootstrap, services and command. For the [isolated SNMP tests](../../../.github/workflows/snmp-coverage.yml), start the workflow’s Docker fixture on UDP port 21161 on loopback and verify its response before running `include/vendor/bin/pest --configuration=tests/phpunit-snmp.xml --display-warnings`. Stop the fixture after the run. The [CDEF](../../../.github/workflows/cdef-coverage.yml), [data query](../../../.github/workflows/data-query-reindex.yml) and [database backend](../../../.github/workflows/db-backend-tests.yml) integration jobs need disposable databases.

Use the [shared stubs](../../../tests/Helpers/CactiStubs.php) where available. Restore changed globals and request state even after an exception. Distinguish an absent key from one set to null. Give concurrent workers separate files and databases. When an isolated test passes but the suite fails, repeat with a recorded random seed and inspect earlier cases for leaked state.

For CLI changes, check the exit code and resulting state. For realm changes, exercise an allowed and a denied user. For upgrades, seed relevant prior-version rows and verify the resulting data. For polling, use distinguishable device rows, timestamps or values so an index mix-up cannot pass. Use fixtures at the external device or process boundary and retain the actual parsing or state transition under test.

Run the case on the broken and fixed revisions under equivalent conditions. Check that the first failure is the expected assertion and the second run passes. If a test only inspects source text or runs with a mocked database, state the behavior it still leaves unverified. Give the exact test command and result so a maintainer can repeat it.
