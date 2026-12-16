# dispatch: cli/import_package.php
for mode in trusted untrusted; do
	run_php_probe tests/fixtures/Core/PackageVerifyCommand.php '^(cli/import_package\.php|tests/fixtures/Core/PackageVerifyCommand\.php)' "$mode" probe
done
