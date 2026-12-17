# dispatch: lib/api_device.php
run_pest_probe tests/Unit/Core/DeviceDeleteOrphanDataSourcesTest.php '^(lib/api_device\.php|tests/Unit/Core/DeviceDeleteOrphanDataSourcesTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
