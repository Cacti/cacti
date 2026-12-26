# dispatch: sites.php lib/sites.php lib/Sites/SiteService.php tests/e2e/sites_verify.php tests/e2e/tests/sites-management.spec.ts tests/e2e/definition_resolution.py
run_probe tests/e2e/sites-coverage.sh '^(sites\.php|lib/sites\.php|lib/Sites/|tests/e2e/(sites|tests/sites-management|definition_resolution))' 18278
