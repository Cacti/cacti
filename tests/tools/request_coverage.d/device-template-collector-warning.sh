# dispatch: lib/api_device.php
run_pest_probe tests/Unit/Core/DeviceTemplateCollectorWarningTest.php '^(lib/api_device\.php|tests/Unit/Core/DeviceTemplateCollectorWarningTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
