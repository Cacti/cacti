#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
set -euo pipefail

if [[ $# != 1 ]]; then
	printf 'Usage: %s BASE_COMMIT\n' "$0" >&2
	exit 2
fi
base_commit=$1
git rev-parse --verify "${base_commit}^{commit}" >/dev/null
coverage_dir=${CACTI_COVERAGE_DIR:-$(mktemp -d)}
mkdir -p "$coverage_dir"
coverage_dir=$(cd "$coverage_dir" && pwd)
php_coverage=()
php_binary=${CACTI_TEST_PHP:-php}
python_binary=${CACTI_TEST_PYTHON:-python3}

run_probe() {
	local fixture=$1 label=$2
	shift 2
	local output="$coverage_dir/$label.json"
	CACTI_COVERAGE_FILE="$output" "$php_binary" -d memory_limit=1G -d xdebug.mode=coverage "tests/fixtures/Core/$fixture" "$@"
	php_coverage+=("$output")
}

for fixture in ScriptSubstitutionMatrix DeviceCollectorMessages ReportMessageDelivery ExternalLinkMessage MessageFormatting TrustedActionMessages PackageManifestMatrix PackageSaveMatrix ConstantTimeGuardMatrix GraphDrilldownMarkup HtmlGraphMarkup FollowupSinkMarkup CactiLogOutputProbe RenderOutputContext CardWidgetMarkup StatusPillMarkup SpikekillMutationMatrix SpikekillFloatDebug RowGuardMatrix DnsPtrResponseMatrix AuthPermissionScopeMatrix AdministrationHardening HostReindexCommand PluginSetupConfigScope FilterRequestVarInt PageRequestIdOutput FilterActionCoverage ScriptCommandRejection DatabaseConnectionCleanup ReplicateUserPermissions AutomationNetworkRangeLimit AutomationRangeLimitEntryPoints SecretFieldSaveMatrix AuthHardeningMatrix StreamDeviceSupport; do
	if [[ -f "tests/fixtures/Core/$fixture.php" ]]; then
		run_probe "$fixture.php" "$fixture"
	fi
done
if [[ -f tests/fixtures/Core/ValidationErrorPage.php ]]; then
	for mode in array scalar; do
		run_probe ValidationErrorPage.php "validation-error-$mode" "$mode"
	done
fi
if [[ -f tests/fixtures/Core/RemoveSpikesHelp.php ]]; then
	run_probe RemoveSpikesHelp.php RemoveSpikesHelp
fi
if [[ -f tests/fixtures/Core/AddDataQueryHelp.php ]]; then
	run_probe AddDataQueryHelp.php AddDataQueryHelp
fi
if [[ -f tests/fixtures/Core/FormHelperEscaping.php ]]; then
	run_probe FormHelperEscaping.php FormHelperEscaping
fi
if [[ -f tests/fixtures/Core/RowGuardMatrix.php ]]; then
	for mode in auth-changepassword add-device reports-edit; do
		run_probe RowGuardMatrix.php "row-guard-$mode" "$mode"
	done
fi
if [[ -f tests/fixtures/Core/MidwinterUpdateHash.php ]]; then
	for mode in cli web; do
		run_probe MidwinterUpdateHash.php "midwinter-update-hash-$mode" "$mode"
	done
fi
if [[ -f tests/fixtures/Core/Auth/BoundaryContracts.php ]]; then
	run_probe Auth/BoundaryContracts.php AuthBoundaryContracts
fi
for fixture in DataDebugView UserGroupGraphPolicy; do
	run_probe "$fixture.php" "$fixture"
done
if [[ -f tests/fixtures/Core/SpikekillRequestGate.php ]]; then
	run_probe SpikekillRequestGate.php spike-get GET '' mutation
	run_probe SpikekillRequestGate.php spike-dry GET dryrun mutation
	run_probe SpikekillRequestGate.php spike-post POST '' mutation
	run_probe SpikekillRequestGate.php spike-setting-get GET '' settings
	run_probe SpikekillRequestGate.php spike-setting-post POST '' settings
fi
if [[ -f tests/fixtures/Core/ScriptQueryPath.php ]]; then
	run_probe ScriptQueryPath.php script-path-win32 win32 'C:\x\ss.php & calc.exe' ''
	run_probe ScriptQueryPath.php script-path-win32-split win32 '/cacti/scripts/."."/x.php' ''
	run_probe ScriptQueryPath.php script-path-unix unix '/srv/cacti/scripts/ss.php ss' 'get total'
fi
if [[ -f tests/fixtures/Core/Rrd/AggregateCdefDefs.php ]]; then
	run_probe Rrd/AggregateCdefDefs.php aggregate-cdef-defs
fi
for fixture in PackageArchive PackageDiffBoundary PackageRepositoryWorkspace PackageImportFileStatus; do
	run_probe "$fixture.php" "$fixture"
done
if [[ -f tests/fixtures/Core/RraContainmentMatrix.php ]]; then
	run_probe RraContainmentMatrix.php rra-normal normal
	run_probe RraContainmentMatrix.php rra-missing missing
fi
run_probe OutputEncodingPaths.php output-encoding-paths
for mode in filter purge-get purge-token purge-post rotate-get rotate-post; do
	run_probe OutputEncodingPaths.php "output-encoding-paths-$mode" "$mode"
done
for fixture in ColorMarkup ColorPage ColorTemplatePage ColorQueries; do
	run_probe "$fixture.php" "$fixture"
done
if [[ -f tests/fixtures/Core/Boost/FailedDataSourceIsolation.php ]]; then
	run_probe Boost/FailedDataSourceIsolation.php boost-failed-data-source-isolation
fi
if [[ -f tests/fixtures/Core/Rrd/TickFraction.php ]]; then
	run_probe Rrd/TickFraction.php rrd-tick-fraction > /dev/null
fi
if [[ -f tests/fixtures/Core/StoredTextAndPasswordHint.php ]]; then
	run_probe StoredTextAndPasswordHint.php stored-text-password-hint
fi
if [[ -f tests/fixtures/BoostBulkDrainFailureProbe.php ]]; then
	for scenario in middle boundary tail none lookup; do
		run_probe ../BoostBulkDrainFailureProbe.php "boost-bulk-drain-$scenario" "$scenario" > /dev/null
	done
fi
if [[ -f tests/fixtures/Core/TreeUserNames.php ]]; then
	run_probe TreeUserNames.php tree-user-names
fi
if [[ -f tests/fixtures/Core/ManagementSave.php ]]; then
	for scenario in device-invalid device-save-failure device-disable device-migrate device-unchanged device-stream limited-titles site-rename site-notes site-save-failure site-delete site-delete-failure site-rename-lookup-failure site-delete-lookup-failure; do
		run_probe ManagementSave.php "management-save-$scenario" "$scenario" > /dev/null
	done
fi
if [[ -f tests/fixtures/Core/SnmpWalkOidGuard.php ]]; then
	run_probe SnmpWalkOidGuard.php snmp-walk-oid-guard > /dev/null
fi
if [[ -f tests/fixtures/Core/Rrd/XportLegends.php ]]; then
	run_probe Rrd/XportLegends.php rrd-xport-legends > /dev/null
fi
if [[ -f tests/fixtures/Core/QueryHostPartitions.php ]]; then
	run_probe QueryHostPartitions.php query-host-partitions-total total 4096 100 > /dev/null
	run_probe QueryHostPartitions.php query-host-partitions-failed used 4096 U > /dev/null
	run_probe QueryHostPartitions.php query-host-partitions-missing-unit total '' 100 > /dev/null
	run_probe QueryHostPartitions.php query-host-partitions-passthrough description '' /var > /dev/null
fi
if [[ -f tests/fixtures/Core/PollerHardening.php ]]; then
	run_probe PollerHardening.php PollerHardening
fi
if [[ -f tests/fixtures/BoostOnDemandFailureProbe.php ]]; then
	for scenario in first middle ok-substring archive-copy temp-create tail ack-create ack-insert ack-delete archive-ok ack-empty no-path; do
		run_probe ../BoostOnDemandFailureProbe.php "boost-on-demand-$scenario" "$scenario" > /dev/null
	done
fi
for mode in profile-messages public-key-details template-import-result template-dependencies package-preview-failure package-details-failure repository-import-selection export-type snmp-option-results template-temp-directory package-temp-directory package-diff-link tree-rule-import-form import-flags; do
	run_probe ImportExportPages.php "import-export-$mode" "$mode"
done
run_probe PackageTemplateResults.php package-template-results
run_probe PackageMissingFile.php package-missing-file
for mode in template-profile package-info template-import-result template-import-failure; do
	run_probe CliImportArguments.php "cli-import-$mode" "$mode"
done
run_probe ImportExportLibraries.php import-export-libraries
if [[ -f tests/fixtures/BoostSourceExistenceProbe.php ]]; then
	for scenario in deleted query-failed; do
		run_probe ../BoostSourceExistenceProbe.php "boost-source-existence-$scenario" "$scenario" > /dev/null
	done
fi
for scenario in first-view unregistered-page listed-column unsortable-column unlisted-column listed-credential-column no-default other-action-unlisted other-action-listed other-script single-column single-column-refused default-outside-header wrapped-column stale-stored-sort orphan-stored-sort stored-sort remove-column remove-column-unlisted remove-last-column; do
	run_probe SortLookupChecks.php "sort-lookup-$scenario" sort "$scenario" > /dev/null
done
run_probe SortLookupChecks.php sort-lookup-helpers helpers > /dev/null
for case in allowed denied; do
	run_probe SortLookupChecks.php "sort-lookup-realtime-$case" realtime "$case" > /dev/null
done
for case in root-allowed root-denied branch-allowed branch-denied lookup-denied default-denied tree-list; do
	run_probe SortLookupChecks.php "sort-lookup-tree-$case" tree "$case" > /dev/null
done

if [[ -f tests/fixtures/Core/DocumentDirectionShells.php ]]; then
	run_probe DocumentDirectionShells.php document-shells
	run_probe DocumentDirectionShells.php document-shells-rtl he-IL rtl-fixture
	run_probe DocumentDirectionShells.php document-shells-rtl-unsupported he-IL modern
	run_probe DocumentDirectionShells.php document-shells-unknown xx-XX modern
fi
if [[ -f tests/fixtures/Core/RealtimeDocumentShell.php ]]; then
	for mode in disabled missing unwritable page; do
		run_probe RealtimeDocumentShell.php "realtime-shell-$mode" "$mode"
		run_probe RealtimeDocumentShell.php "realtime-shell-$mode-rtl" "$mode" he-IL rtl-fixture
		run_probe RealtimeDocumentShell.php "realtime-shell-$mode-rtl-unsupported" "$mode" he-IL modern
	done
fi
if [[ -f tests/fixtures/Core/TableColumnSizing.php ]]; then
	case_number=0
	for request in '{}' '{"action":"go"}' '{"action":"change","tab":"devices"}' '{"action":"reset","report":"summary"}' '{"action":"edit"}'; do
		for mode in table div; do
			for title in '' Title; do
				run_probe TableColumnSizing.php "table-$case_number" "$request" "$mode" "$title"
				case_number=$((case_number + 1))
			done
		done
	done
fi
if [[ -f tests/fixtures/Core/DataInputCommand.php ]]; then
	run_probe DataInputCommand.php data-input-import
	run_probe DataInputCommand.php data-input-form-safe form "$(printf '%s' '<path_php_binary> <path_cacti>/scripts/query.php <hostname>' | base64 | tr -d '\n')"
	run_probe DataInputCommand.php data-input-form-unsafe form "$(printf '%s' 'echo alpha; label' | base64 | tr -d '\n')"
fi

run_probe RrdInfoHtmlEscape.php RrdInfoHtmlEscape
run_probe GraphItemsListMarkup.php GraphItemsListMarkup
if [[ -f tests/fixtures/Core/GraphItemLabelMarkup.php ]]; then
	run_probe GraphItemLabelMarkup.php graph-item-label-aggregate label '<em>Literal label</em>'
	run_probe GraphItemLabelMarkup.php graph-item-label-graph graph '<em>Literal label</em>'
fi

if [[ -f tests/fixtures/Core/UserSettingsAndRealtimeHardening.php ]]; then
	for mode in core auth-guest-exit auth-disable-2fa auth-enable-2fa auth-verify-2fa realtime-denied realtime-view-denied tree-unpublished; do
		run_probe UserSettingsAndRealtimeHardening.php "user-settings-realtime-$mode" "$mode"
	done
fi

if [[ -f tests/fixtures/Core/AutomationAggregateReportDefects.php ]]; then
	for mode in pages regex-valid regex-invalid add-graphs-value-regex add-graphs-exclude-regex apply-rules-regex clog-exclude-regex; do
		run_probe AutomationAggregateReportDefects.php "automation-aggregate-report-defects-$mode" "$mode"
	done
fi

if [[ -f tests/fixtures/Core/AutomationImportFields.php ]]; then
	run_probe AutomationImportFields.php AutomationImportFields
fi
if [[ -f tests/fixtures/Core/AutomationRuleFieldMatrix.php ]]; then
	for mode in fields graph-sensitive graph-invalid tree-sensitive tree-invalid; do
		run_probe AutomationRuleFieldMatrix.php "automation-rule-fields-$mode" "$mode"
	done
fi

if [[ -f tests/fixtures/Core/GraphPermissionGates.php ]]; then
	for mode in gates reports-denied properties-denied tree-denied; do
		run_probe GraphPermissionGates.php "graph-permission-gates-$mode" "$mode"
	done
fi

if [[ -f tests/fixtures/Core/DirectPageLoad.php ]]; then
	for mode in pages pageless import import-pageless import-verify; do
		run_probe DirectPageLoad.php "direct-page-load-$mode" "$mode"
	done
fi

if [[ -f tests/fixtures/Core/DisabledPluginAuthProbe.php ]]; then
	for mode in html json text ajax allowed denied plugins; do
		run_probe DisabledPluginAuthProbe.php "disabled-plugin-auth-$mode" "$mode"
	done
fi

if [[ -f tests/fixtures/Core/SelectedItemsRoundTrip.php ]]; then
	run_probe SelectedItemsRoundTrip.php SelectedItemsRoundTrip
fi
if [[ -f tests/fixtures/Core/SelectedItemsCoverage.php ]]; then
	run_probe SelectedItemsCoverage.php selected-items
fi

if [[ -f tests/fixtures/Core/HardeningCoreBulkMatrix.php ]]; then
	run_probe HardeningCoreBulkMatrix.php HardeningCoreBulkMatrix
fi
if [[ -f tests/fixtures/Core/BasicAuthLogoutProbe.php ]]; then
	for scenario in validate menu-basic menu-basic-off menu-builtin menu-guest logout-link logout-post logout-confirm logout-bare slo timeout; do
		run_probe BasicAuthLogoutProbe.php "basic-auth-logout-$scenario" "$scenario" > /dev/null
	done
fi

if [[ -f tests/fixtures/Core/HardeningCoreBulkMatrix.php ]]; then
	for mode in float-sig genkey-dir-fail genkey-tighten-fail genkey-write-fail; do
		run_probe HardeningCoreBulkMatrix.php "hardening-core-$mode" "$mode"
	done
fi
run_probe ConfiguredCommands.php configured-commands
run_probe ConfiguredCommands.php deprecated-rebuild deprecated
run_probe DisplayAndValidation.php display-validation
run_probe DisplayAndValidation.php input-method-save save
run_probe RrdCleanerProxyQueue.php rrd-cleaner-proxy-queue
run_probe RrdCleanerLocalSource.php rrd-cleaner-local-source
for mode in escape collector post queue-rejection; do
	run_probe CollectorCleanupGates.php "collector-cleanup-$mode" "$mode"
done
for action in 4 6; do
	run_probe CollectorCleanupGates.php "collector-cleanup-sync-$action" sync-denied "$action"
done
for page in user_admin user_group_admin rrdcleaner; do
	run_probe CollectorCleanupGates.php "collector-cleanup-get-$page" refused "$page.php"
done
run_probe CollectorCleanupGates.php collector-cleanup-token refused rrdcleaner.php POST
for mode in requests denied reorder oauth; do
	run_probe AuthorizedActions.php "authorized-actions-$mode" "$mode"
done
if [[ -f tests/fixtures/Core/GroupUserSettings.php ]]; then
	for mode in settings sign-in refresh-reload refresh-redirect refresh-suspend; do
		run_probe GroupUserSettings.php "group-user-settings-$mode" "$mode"
	done
fi
if [[ -f tests/fixtures/Core/BulkActionPostOnly.php ]]; then
	run_probe BulkActionPostOnly.php bulk-action-post-only
fi
run_probe ThemeGraphPalette.php theme-graph-palette
run_probe DbSessionWrite.php db-session-write

run_probe LibraryDataUpdates.php library-data-updates
library_coverage="$coverage_dir/library-regressions"
mkdir -p "$library_coverage"
CACTI_LIBRARY_NATIVE_COVERAGE="$library_coverage" bash tests/tools/run_library_regressions.sh
php_coverage+=("$library_coverage"/*.json)

for fixture in ScriptQueryCommand ScriptQueryCommandWin32 ScriptQueryRejectedPath ScriptQueryRejectedCallers ScriptQuoteGrammar ScriptServerResultMatrix; do
	if [[ -f "tests/fixtures/Core/$fixture.php" ]]; then
		run_probe "$fixture.php" "$fixture"
	fi
done
if [[ -f tests/fixtures/Core/ScriptServerRequestLoop.php ]]; then
	for mode in work standalone; do
		run_probe ScriptServerRequestLoop.php "script-server-loop-$mode" "$mode"
	done
fi

# The data query tests load their production functions as source slices and
# need the disposable cacti_dq_test MariaDB database that the workflow provides.
# They write request coverage, which the report verifies against each source.
data_query_files='^(lib/(api_device|data_query|poller)\.php|poller_commands\.php|tests/(Helpers/DataQueryHarness\.php|fixtures/Core/DataQuery[A-Za-z]*\.php|integration/DataQueryReindexTest\.php|phpunit-data-query-integration\.xml|tools/run_data_query_coverage\.sh))$'
if [[ -f tests/tools/run_data_query_coverage.sh ]] && git diff --name-only "$(git merge-base "$base_commit" HEAD)" HEAD | grep -Eq "$data_query_files"; then
	CACTI_TEST_PHP="$php_binary" bash tests/tools/run_data_query_coverage.sh "$coverage_dir/data-query"
	php_coverage+=("$coverage_dir"/data-query/*.json)
fi

# Library code is exercised by Pest and the Docker request probes. Reuse the
# 80 percent gate's suites, changed-file scope and probe dispatcher so both gates
# measure the same evidence.
request_raw="$coverage_dir/request-coverage"
BASE_COMMIT="$base_commit" CACTI_TEST_COVERAGE=1 CACTI_PR_RAW_COVERAGE="${CACTI_PR_RAW_COVERAGE:-/tmp/cacti-pr-coverage}" \
	CACTI_PR_COVERAGE_OUTPUT="$request_raw" bash tests/tools/run_request_coverage.sh

clover_args=()
if [[ -n "$(git diff --name-only "$(git merge-base "$base_commit" HEAD)" HEAD -- '*.php' ':(exclude)tests/**' ':(exclude)include/vendor/**')" ]]; then
	"$python_binary" tests/tools/check_changed_php_coverage.py --base "$base_commit" \
		--prepare-config tests/phpunit.xml --output-config "$coverage_dir/phpunit-changed.xml"
	XDEBUG_MODE=coverage "$php_binary" -d memory_limit=2G include/vendor/bin/pest --configuration="$coverage_dir/phpunit-changed.xml" \
		--testsuite=Unit,Integration --coverage-clover="$coverage_dir/pest-clover.xml"
	clover_args=(--clover "$coverage_dir/pest-clover.xml")
	# The SNMP suite needs its own database doubles. Its script-query tests run
	# without an SNMP daemon and cover the worker's device credential cache.
	if ! git diff --quiet "$(git merge-base "$base_commit" HEAD)" HEAD -- lib/snmp.php; then
		XDEBUG_MODE=coverage "$php_binary" -d memory_limit=1G include/vendor/bin/pest --configuration=tests/phpunit-snmp.xml \
			--filter='script data query SNMP fields' --coverage-clover="$coverage_dir/snmp-script-clover.xml"
		clover_args+=("$coverage_dir/snmp-script-clover.xml")
	fi
	XDEBUG_MODE=coverage "$php_binary" tests/tools/test_normalize_request_coverage.php

	# Raw Xdebug credits only the first line of a wrapped statement. Normalize the
	# fixture and request evidence with the analyser that wrote the Clover report,
	# which rejects a report whose source no longer matches this checkout.
	native="$coverage_dir/native-coverage"
	mkdir -p "$native"
	"$python_binary" - "$native" "${php_coverage[@]}" <<'PY'
import hashlib
import json
import sys
from pathlib import Path

root = Path.cwd().resolve()
for name in sys.argv[2:]:
    raw = json.loads(Path(name).read_text())
    # Probes such as the data query suite already write request reports.
    if isinstance(raw.get('coverage'), dict) and isinstance(raw.get('root'), str):
        (Path(sys.argv[1]) / ('fixture-' + Path(name).name)).write_text(json.dumps(raw))
        continue
    coverage = {}
    for file, data in raw.items():
        path = Path(file)
        lines = data.get('lines', data) if isinstance(data, dict) else {}
        # PHP encodes a file without line evidence as an empty list.
        if path.is_file() and path.resolve().is_relative_to(root) and '/vendor/' not in file and isinstance(lines, dict):
            coverage[str(path.resolve())] = lines
    hashes = {file: hashlib.sha256(Path(file).read_bytes()).hexdigest() for file in coverage}
    report = {'root': str(root), 'coverage': coverage, 'hashes': hashes}
    (Path(sys.argv[1]) / ('fixture-' + Path(name).name)).write_text(json.dumps(report))
PY
	if compgen -G "$request_raw/*.json" > /dev/null; then
		cp "$request_raw"/*.json "$native/"
	fi
	if [[ -n "${CACTI_PR_PLATFORM_COVERAGE_DIR:-}" ]]; then
		if ! compgen -G "$CACTI_PR_PLATFORM_COVERAGE_DIR/*.json" > /dev/null; then
			printf 'Native platform coverage contains no reports.\n' >&2

			exit 1
		fi
		cp "$CACTI_PR_PLATFORM_COVERAGE_DIR"/*.json "$native/"
	fi
	"$php_binary" tests/tools/normalize_request_coverage.php "$native" "$coverage_dir/native-normalized" "$coverage_dir/pest-clover.xml"

	# Rebase each container report onto this checkout, dropping evidence for any
	# file whose source differs so it stays uninstrumented and fails closed.
	"$python_binary" - "$coverage_dir/native-normalized" "$coverage_dir/php-coverage.json" <<'PY'
import hashlib
import json
import sys
from pathlib import Path

root = Path.cwd().resolve()
merged = {}
for report_path in sorted(Path(sys.argv[1]).glob('*.json')):
    report = json.loads(report_path.read_text())
    prefix = report['root'].rstrip('/') + '/'
    for file, lines in report['coverage'].items():
        if not file.startswith(prefix):
            continue
        local = (root / file[len(prefix):]).resolve()
        if not local.is_relative_to(root) or not local.is_file():
            continue
        if hashlib.sha256(local.read_bytes()).hexdigest() != report['hashes'].get(file):
            continue
        target = merged.setdefault(str(local), {})
        for number, hits in (lines or {}).items():
            target[number] = max(hits, target.get(number, -2))
Path(sys.argv[2]).write_text(json.dumps(merged))
PY
	php_coverage=("$coverage_dir/php-coverage.json")
fi

browser_specs=()
for spec in graph-drilldown graph-spikekill graph-report-add filter-dialog-theme table-column-widths basic-auth-logout realtime-size direct-page-notice aggregate-template-totals; do
	if [[ -f "tests/e2e/tests/$spec.spec.js" ]]; then
		browser_specs+=("tests/$spec.spec.js")
	fi
done
# Theme stylesheets, and the shared include/css sheets the theme specs install,
# are only exercised by the theme correctness specs, which record CSS coverage
# when CACTI_THEME_COVERAGE is set. They are slow, so they run only when the
# change touches a theme or a stylesheet one of those specs loads.
theme_specs=()
for spec in develop-theme-correctness develop-theme-cleanup; do
	if [[ -f "tests/e2e/tests/$spec.spec.ts" ]]; then
		theme_specs+=("tests/e2e/tests/$spec.spec.ts")
	fi
done
browser_specs+=("tests/authorized-post-actions.spec.js")
if [[ -f tests/e2e/tests/develop-theme-scripts.spec.js ]]; then
	browser_specs+=("tests/develop-theme-scripts.spec.js")
fi
theme_coverage=0
if (( ${#theme_specs[@]} )); then
	while IFS= read -r changed; do
		if [[ "$changed" == include/themes/* ]] || grep -qF "'$changed'" "${theme_specs[@]}"; then
			theme_coverage=1
			break
		fi
	done < <(git diff --name-only "$base_commit" -- include/themes include/css)
fi
if (( theme_coverage )); then
	for spec in "${theme_specs[@]}"; do
		browser_specs+=("${spec#tests/e2e/}")
	done
fi
browser_args=()
if (( ${#browser_specs[@]} )); then
	(cd tests/e2e && CACTI_THEME_COVERAGE=$theme_coverage npx --no-install playwright test "${browser_specs[@]}" --workers=2 --reporter=line)
	browser_args=(--browser-root tests/e2e/test-results)
fi

"$python_binary" tests/tools/test_report_changed_coverage.py
"$python_binary" tests/tools/report_changed_coverage.py --base "$base_commit" --php-coverage "${php_coverage[@]}" "${clover_args[@]}" "${browser_args[@]}" | tee "$coverage_dir/report.json"
