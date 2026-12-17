# Line hits are all the gates read; branch checking of this matrix exhausts
# the 1G memory limit while Xdebug collects the result.
if [[ -f tests/fixtures/Core/AutomationImportFields.php ]]; then
	CACTI_COVERAGE_LINES_ONLY=1 run_probe AutomationImportFields.php AutomationImportFields
fi
