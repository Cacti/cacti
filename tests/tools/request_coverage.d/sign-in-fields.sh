# dispatch: auth_login.php auth_changepassword.php lib/auth.php
for test in ChangePasswordFieldType LoginFieldType SecondFactorEnrolment; do
	run_pest_probe "tests/Unit/Security/Auth/${test}Test.php" "^((auth_login|auth_changepassword|lib/auth)\\.php|tests/Unit/Security/Auth/${test}Test\\.php)\$" -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
done
