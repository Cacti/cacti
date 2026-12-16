# dispatch: include/csrf.php lib/csrf.php lib/Csrf/Guard.php lib/auth.php
run_php_probe tests/fixtures/Core/CsrfNativeCoverage.php '^((include|lib)/csrf\.php|lib/Csrf/[A-Za-z]+\.php|lib/auth\.php|tests/fixtures/(Core/CsrfNativeCoverage|CsrfNativeLibraryProbe|CsrfGuardAvailabilityProbe)\.php)$'
