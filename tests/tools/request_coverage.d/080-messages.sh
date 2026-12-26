# dispatch: lib/api_device.php lib/reports.php link.php lib/plugins.php
run_php_probe tests/Fixtures/Core/DeviceCollectorMessages.php '^(lib/api_device\.php|tests/Fixtures/Core/DeviceCollectorMessages\.php)'
run_php_probe tests/Fixtures/Core/ReportMessageDelivery.php '^(lib/(functions|reports)\.php|tests/Fixtures/Core/ReportMessageDelivery\.php)'
run_php_probe tests/Fixtures/Core/ExternalLinkMessage.php '^(link\.php|tests/Fixtures/Core/ExternalLinkMessage\.php)$'
run_php_probe tests/Fixtures/Core/TrustedActionMessages.php '^(aggregate_graphs\.php|lib/plugins\.php|tests/Fixtures/Core/TrustedActionMessages\.php)$'
