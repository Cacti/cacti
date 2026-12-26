# dispatch: include/csrf.php lib/csrf.php lib/Csrf/Guard.php lib/auth.php
run_php_probe tests/Fixtures/Core/CsrfNativeCoverage.php '^((include|lib)/csrf\.php|lib/Csrf/[A-Za-z]+\.php|lib/auth\.php|tests/Fixtures/(Core/CsrfNativeCoverage|CsrfNativeLibraryProbe|CsrfGuardAvailabilityProbe)\.php)$'
