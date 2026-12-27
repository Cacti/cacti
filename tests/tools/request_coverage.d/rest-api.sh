# dispatch: api/include/rest/router.php
# dispatch: rest_api.php auth_profile.php lib/Http/Request.php
# dispatch: tests/integration/RestApi/PagesTest.php
run_probe tests/e2e/rest-api-coverage.sh '^(api/|rest_api\.php$|auth_profile\.php$|lib/Http/|cli/rest_api\.php$|scripts/ss_rest_api_stats\.php$|tests/(e2e/rest-api-coverage\.sh$|phpunit-rest-api|(Unit|integration|fixtures)/RestApi/))' 18437
