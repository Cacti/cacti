# Line hits are all the gates read; branch checking of these matrices
# exhausts the 1G memory limit while Xdebug collects the result.
for fixture in AuthPermissionScopeMatrix AuthHardeningMatrix; do
	if [[ -f "tests/Fixtures/Core/$fixture.php" ]]; then
		CACTI_COVERAGE_LINES_ONLY=1 run_probe "$fixture.php" "$fixture"
	fi
done
