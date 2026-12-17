# dispatch: cli/import_package.php
run_php_probe tests/fixtures/Core/PackageInspectionRejects.php '^(lib/CactiPackage\.php|lib/import\.php|tests/fixtures/Core/PackageInspectionRejects\.php)'
run_php_probe tests/fixtures/Core/PackageImportFileStatus.php '^(lib/import\.php|tests/fixtures/Core/PackageImportFileStatus\.php)'
for mode in trusted untrusted; do
	run_php_probe tests/fixtures/Core/PackageVerifyCommand.php '^(cli/import_package\.php|tests/fixtures/Core/PackageVerifyCommand\.php)' "$mode" probe
done
