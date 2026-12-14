# dispatch: lib/auth.php
for test in UserCopySaveFailure UserRemoveProtectedAccount; do
	run_pest_probe "tests/Unit/Security/Auth/${test}Test.php" "^(lib/auth\\.php|tests/Unit/Security/Auth/${test}Test\\.php)\$" -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
done
