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
	# a fixture that runs child processes gives each its own "$output.<name>.json"
	local child
	for child in "$output".*.json; do
		if [[ -f "$child" ]]; then
			php_coverage+=("$child")
		fi
	done
}

for fixture in ScriptSubstitutionMatrix ScriptCommandRejection PackageManifestMatrix PackageSaveMatrix ConstantTimeGuardMatrix GraphDrilldownMarkup TranslatedJavaScriptStrings CardWidgetMarkup SpikekillMutationMatrix SpikekillFloatDebug SpikekillCliStatistics RemoveSpikesBackup DnsPtrResponseMatrix CactiLogOutputProbe FollowupSinkMarkup RrdInfoHtmlEscape EscapingSinks LmSensorsFailedReading MailerBinaryAttachment RrdRestoreFileOwnership CactiHttpDestinationMatrix BulkSnmpv3Passphrase SnmpSessionSetupFailure TreeUserNames SessionSignedOutRowProbe; do
	if [[ -f "tests/fixtures/Core/$fixture.php" ]]; then
		run_probe "$fixture.php" "$fixture"
	fi
done
if [[ -f tests/fixtures/Core/CliFlagAliases.php ]]; then
	flag_number=0
	for script in splice_rrd poller_automation poller_commands; do
		for flag in -v -V --version -h -H --help; do
			run_probe CliFlagAliases.php "cli-flag-$flag_number" "$script" "$flag" > /dev/null
			flag_number=$((flag_number + 1))
		done
	done
fi
if [[ -f tests/fixtures/Core/SpikekillRequestGate.php ]]; then
	run_probe SpikekillRequestGate.php spike-get GET '' mutation
	run_probe SpikekillRequestGate.php spike-dry GET dryrun mutation
	run_probe SpikekillRequestGate.php spike-post POST '' mutation
	run_probe SpikekillRequestGate.php spike-setting-get GET '' settings
	run_probe SpikekillRequestGate.php spike-setting-post POST '' settings
fi
if [[ -f tests/fixtures/Core/RraContainmentMatrix.php ]]; then
	run_probe RraContainmentMatrix.php rra-normal normal
	run_probe RraContainmentMatrix.php rra-missing missing
fi
if [[ -f tests/fixtures/Core/ForcedPasswordChangeProbe.php ]]; then
	forced_users='"users":[{"id":7,"realm":0,"must_change_password":"on","password_change":"on"}]'
	forced_login='"password":"Passw0rd!","options":{"secpass_forceold":"on","secpass_minlen":"12"}'
	forced_account='"id":7,"username":"probe","enabled":"on","password":"hash:Passw0rd!"'
	run_probe ForcedPasswordChangeProbe.php forced-request-cookie "{\"mode\":\"request\",\"cookie_user\":7,$forced_users}" > /dev/null
	run_probe ForcedPasswordChangeProbe.php forced-request-guest "{\"mode\":\"request\",\"guest\":7,\"session\":{\"sess_user_id\":7},$forced_users}" > /dev/null
	run_probe ForcedPasswordChangeProbe.php forced-request-withdrawn '{"mode":"request","session":{"sess_user_id":7,"sess_change_password":true},"users":[{"id":7,"realm":0,"must_change_password":"","password_change":"on"}]}' > /dev/null
	run_probe ForcedPasswordChangeProbe.php forced-request-json "{\"mode\":\"request\",\"auth_json\":true,\"cookie_user\":7,$forced_users}" > /dev/null
	run_probe ForcedPasswordChangeProbe.php forced-request-text "{\"mode\":\"request\",\"auth_text\":true,\"cookie_user\":7,$forced_users}" > /dev/null
	run_probe ForcedPasswordChangeProbe.php forced-request-ajax "{\"mode\":\"request\",\"ajax\":\"text/html\",\"cookie_user\":7,$forced_users}" > /dev/null
	run_probe ForcedPasswordChangeProbe.php forced-request-ajax-json "{\"mode\":\"request\",\"ajax\":\"application/json\",\"cookie_user\":7,$forced_users}" > /dev/null
	run_probe ForcedPasswordChangeProbe.php forced-cookie "{\"mode\":\"cookie\",\"user\":{\"id\":7},$forced_users}" > /dev/null
	run_probe ForcedPasswordChangeProbe.php forced-login-change "{\"mode\":\"login\",$forced_login,\"user\":{$forced_account,\"password_change\":\"on\"}}" > /dev/null
	run_probe ForcedPasswordChangeProbe.php forced-login-refused "{\"mode\":\"login\",$forced_login,\"user\":{$forced_account,\"password_change\":\"\"}}" > /dev/null
	run_probe ForcedPasswordChangeProbe.php forced-login-refused-nolastfail "{\"mode\":\"login\",\"lastfail\":false,$forced_login,\"user\":{$forced_account,\"password_change\":\"\"}}" > /dev/null
fi
if [[ -f tests/fixtures/Core/CsrfBootstrapSecretProbe.php ]]; then
	run_probe CsrfBootstrapSecretProbe.php csrf-secret-stored '{}' > /dev/null
	run_probe CsrfBootstrapSecretProbe.php csrf-secret-kept '{"stored":"valid","post":"own"}' > /dev/null
	run_probe CsrfBootstrapSecretProbe.php csrf-secret-unstored '{"writable":false,"session":"kept","post":"invalid"}' > /dev/null
fi
if [[ -f tests/fixtures/Core/StoredTextAndPasswordHint.php ]]; then
	run_probe StoredTextAndPasswordHint.php stored-text-password-hint
fi
if [[ -f tests/fixtures/Core/PollerIntervalReaders.php ]]; then
	run_probe PollerIntervalReaders.php poller-interval-readers > /dev/null
fi
if [[ -f tests/fixtures/Core/ReorderDataQuery.php ]]; then
	run_probe ReorderDataQuery.php reorder-data-query --qid=all > /dev/null
fi
if [[ -f tests/fixtures/Core/UserSettingAndMessageScope.php ]]; then
	run_probe UserSettingAndMessageScope.php user-setting-and-message-scope > /dev/null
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

# The installer runs against a real MariaDB; its request coverage joins the fixture evidence.
if [[ -f tests/e2e/installer-coverage.sh ]] && git diff --name-only "$(git merge-base "$base_commit" HEAD)" HEAD | grep -Eq '^(lib/installer\.php|install/(functions|background|install|step_json)\.php|cli/install_cacti\.php|tests/e2e/installer-coverage\.sh|tests/fixtures/Installer/)'; then
	installer_requests="$coverage_dir/installer-requests"
	CACTI_PR_COVERAGE_OUTPUT="$installer_requests" bash tests/e2e/installer-coverage.sh
	"$php_binary" tests/fixtures/Installer/RequestCoverageToFixture.php "$installer_requests" "$coverage_dir/installer.json"
	php_coverage+=("$coverage_dir/installer.json")
fi

browser_specs=()
for spec in graph-drilldown graph-spikekill filter-dialog-theme table-column-widths translated-js-strings installer-page-load; do
	if [[ -f "tests/e2e/tests/$spec.spec.js" ]]; then
		browser_specs+=("tests/$spec.spec.js")
	fi
done
browser_args=()
if (( ${#browser_specs[@]} )); then
	(cd tests/e2e && npx --no-install playwright test "${browser_specs[@]}" --workers=2 --reporter=line)
	browser_args=(--browser-root tests/e2e/test-results)
fi

"$python_binary" tests/tools/test_report_changed_coverage.py
"$python_binary" tests/tools/report_changed_coverage.py --base "$base_commit" --php-coverage "${php_coverage[@]}" "${browser_args[@]}" | tee "$coverage_dir/report.json"
