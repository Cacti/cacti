# dispatch: include/csrf_refused_get.php include/csrf.php
run_pest_probe tests/Unit/Security/Csrf/RefusedGetRedirectTest.php '^(include/(csrf|csrf_refused_get)\.php|tests/fixtures/Unit/refused_get_redirect_probe\.php|tests/Unit/Security/Csrf/RefusedGetRedirectTest\.php)$'
