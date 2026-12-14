# dispatch: lib/html_validate.php
for mode in array scalar secret json; do
	run_php_probe tests/fixtures/Core/ValidationErrorPage.php '^(lib/html_validate\.php|tests/fixtures/Core/ValidationErrorPage\.php)' "$mode"
done
