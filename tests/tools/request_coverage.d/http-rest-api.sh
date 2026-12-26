# dispatch: api/include/router.php api/public/index.php lib/Http/Request.php lib/Http/Response.php lib/Http/Router.php tests/Fixtures/Http/ApiRoutes.php tests/Fixtures/Http/ApiEntryPoint.php
# The routes call the data layer through global functions and the entry point boots Cacti,
# so each runs in its own process with stand-ins and reports its coverage from there.
run_php_probe tests/Fixtures/Http/ApiRoutes.php '^(api/include/router\.php|lib/Http/(Request|Response|Router)\.php|tests/Fixtures/Http/ApiRoutes\.php)$'
run_php_probe tests/Fixtures/Http/ApiEntryPoint.php '^(api/public/index\.php|tests/Fixtures/Http/ApiEntryPoint\.php)$'
