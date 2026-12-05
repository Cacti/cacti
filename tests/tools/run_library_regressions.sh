#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
set -euo pipefail

python3 tests/tools/test_replication_mutations.py

# php -d options on Pest's command line do not reach tests that spawn PHP_BINARY.
# Keep the configuration local to this invocation and its children.
ini_dir=$(mktemp -d)
trap 'rm -rf -- "$ini_dir"' EXIT
{
	printf 'auto_prepend_file="%s/tests/Helpers/LibraryProcessCoverage.php"\n' "$PWD"
	printf 'xdebug.mode=coverage\nmemory_limit=1G\n'
	if [[ -n "${CACTI_PR_XDEBUG_EXTENSION:-}" ]]; then
		printf 'zend_extension="%s"\n' "$CACTI_PR_XDEBUG_EXTENSION"
	fi
} > "$ini_dir/library-tests.ini"
export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:$ini_dir"
export XDEBUG_MODE=coverage

# This fixture maps source slices back to lib/poller.php. Run it before enabling the library-only Xdebug filter.
if [[ -n "${CACTI_PR_RAW_COVERAGE:-}" ]]; then
	"${CACTI_TEST_PHP:-php}" tests/fixtures/Core/ReplicateUserPermissions.php
fi
export CACTI_LIBRARY_COVERAGE=1

"${CACTI_TEST_PHP:-php}" include/vendor/bin/pest --configuration=tests/phpunit.xml \
	tests/integration/MailerBinaryAttachmentTest.php \
	tests/Unit/Core/Boost/BoostStreamRrdMetadataTest.php \
	tests/Unit/Core/CactiProcessLockTest.php \
	tests/Unit/DataCollection/DataSourceDuplicateFieldListTest.php \
	tests/Unit/DataCollection/Poller/PollerConnectToRemoteNullTlsTest.php \
	tests/Unit/DataCollection/Poller/ReplicateTableExcludedColumnsTest.php \
	tests/Unit/Core/Dsstats/DsstatsStreamDataSourceTest.php \
	tests/Unit/Installer/Upgrade130InputDataTest.php \
	tests/Unit/Lock \
	tests/Unit/Plugin/PluginArchiveRestoreSequenceTest.php \
	tests/Unit/Poller/RunLockTest.php \
	tests/Unit/Security/Ldap/LdapPropertyDefaultsTest.php \
	tests/Unit/Security/Session/CookieRuntimeTest.php \
	tests/Unit/Ui/Html/FormColorDropdownEscapeTest.php \
	tests/Unit/Ui/Reports/ReportsAddItemTimespanTest.php \
	tests/integration/CollectorFullTableReplicationTest.php
