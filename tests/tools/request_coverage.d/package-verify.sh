# dispatch: lib/Console/Command/ImportPackageCommand.php
# dispatch: lib/CactiPackage.php cli/import_package.php tests/fixtures/Core/PackageInspectionRejects.php tests/fixtures/Core/PackageVerifyCommand.php
run_php_probe tests/fixtures/Core/PackageInspectionRejects.php '^(lib/CactiPackage\.php|lib/import\.php|tests/fixtures/Core/PackageInspectionRejects\.php)'
for mode in trusted untrusted hostile; do
	run_php_probe tests/fixtures/Core/PackageVerifyCommand.php '^(cli/import_package\.php|lib/Console/Command/ImportPackageCommand\.php|tests/fixtures/Core/PackageVerifyCommand\.php)' "$mode" probe
done
for mode in flag info-flag help; do
	run_php_probe tests/fixtures/Core/PackageVerifyCommand.php '^(cli/import_package\.php|lib/Console/Command/ImportPackageCommand\.php|tests/fixtures/Core/PackageVerifyCommand\.php)' "$mode"
done
