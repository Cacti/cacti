# dispatch: cli/add_device.php cli/change_device.php lib/api_automation.php lib/functions.php lib/html.php
run_php_probe tests/fixtures/Core/SonarCleanupOutput.php '^(cli/(add|change)_device\.php|lib/(api_automation|functions|html)\.php|tests/fixtures/Core/SonarCleanupOutput\.php)$'
