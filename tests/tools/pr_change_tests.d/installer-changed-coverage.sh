if [[ -f tests/Fixtures/Core/InstallerChangedCoverage.php ]]; then
	run_probe InstallerChangedCoverage.php InstallerChangedCoverage
fi

# The installer runs against a real MariaDB; its request coverage joins the fixture evidence.
if [[ -f tests/e2e/installer-coverage.sh ]] && git diff --name-only "$(git merge-base "$base_commit" HEAD)" HEAD | grep -Eq '^(lib/installer\.php|install/(functions|background|install)\.php|cli/install_cacti\.php|tests/e2e/installer-coverage\.sh|tests/Fixtures/Installer/)'; then
	installer_requests="$coverage_dir/installer-requests"
	CACTI_PR_COVERAGE_OUTPUT="$installer_requests" bash tests/e2e/installer-coverage.sh
	"$php_binary" tests/Fixtures/Installer/RequestCoverageToFixture.php "$installer_requests" "$coverage_dir/installer.json"
	php_coverage+=("$coverage_dir/installer.json")
fi
add_browser_spec installer-page-load

if [[ -f tests/Fixtures/Core/InstallerFullSync.php ]]; then
	run_probe InstallerFullSync.php InstallerFullSync
fi
