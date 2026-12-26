# dispatch: api/include/router.php api/public/index.php lib/Http/Request.php lib/Http/Response.php lib/Http/Router.php tests/fixtures/Http/ApiRoutes.php tests/fixtures/Http/ApiEntryPoint.php
# The routes call the data layer through global functions and the entry point boots Cacti,
# so each runs in its own process with stand-ins and reports its coverage from there.
run_php_probe tests/fixtures/Http/ApiRoutes.php '^(api/include/router\.php|lib/Http/(Request|Response|Router)\.php|tests/fixtures/Http/ApiRoutes\.php)$'
run_php_probe tests/fixtures/Http/ApiEntryPoint.php '^(api/public/index\.php|tests/fixtures/Http/ApiEntryPoint\.php)$'
