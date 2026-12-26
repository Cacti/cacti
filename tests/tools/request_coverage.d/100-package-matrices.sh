# dispatch: package_repos.php lib/import.php
run_php_probe tests/Fixtures/Core/PackageManifestMatrix.php '^(package_import\.php|package_repos\.php|lib/import\.php|tests/Fixtures/Core/PackageManifestMatrix\.php)'
run_php_probe tests/Fixtures/Core/PackageSaveMatrix.php '^(package_repos\.php|tests/Fixtures/Core/PackageSaveMatrix\.php)'
