# dispatch: lib/html_validate.php
for mode in array scalar secret json; do
	run_php_probe tests/Fixtures/Core/ValidationErrorPage.php '^(lib/html_validate\.php|tests/Fixtures/Core/ValidationErrorPage\.php)' "$mode"
done
