# dispatch: lib/csp_report_endpoint.php
# The default report is one byte over the 16 KB limit, so the probe reaches the rejection.
run_php_probe tests/fixtures/Core/CspReportEndpointRead.php '^(lib/csp_report_endpoint\.php|tests/fixtures/Core/CspReportEndpointRead\.php)$'
