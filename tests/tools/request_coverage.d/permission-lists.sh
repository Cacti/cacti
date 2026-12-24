# dispatch: lib/auth.php lib/reports.php
for test in Auth/AllowedFilterGroup Auth/AllowedListScope Auth/GraphItemPermissionLimit Auth/GraphItemSearchFilter Auth/TreePermissionScope Reports/UnpublishedTreeReport; do
	run_pest_probe "tests/Unit/Security/${test}Test.php" "^(lib/(auth|reports)\\.php|tests/Unit/Security/${test}Test\\.php)\$" -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
done
