# dispatch: lib/package.php package_import.php
run_php_probe tests/Fixtures/Core/PackageArchive.php '^(lib/package\.php|tests/Fixtures/Core/PackageArchive\.php)'
run_php_probe tests/Fixtures/Core/PackageRepositoryWorkspace.php '^((package_import|lib/package)\.php|tests/Fixtures/Core/PackageRepositoryWorkspace\.php)'
run_php_probe tests/Fixtures/Core/PackageImportFileStatus.php '^(lib/(import|package)\.php|tests/Fixtures/Core/PackageImportFileStatus\.php)'
run_php_probe tests/Fixtures/Core/PackageDiffBoundary.php '^(package_import\.php|tests/Fixtures/Core/PackageDiffBoundary\.php)'
