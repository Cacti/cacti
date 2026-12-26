# dispatch: lib/api_graph.php lib/api_device.php
run_pest_probe tests/Unit/Ui/Graph/GraphDuplicateMissingRowTest.php '^(lib/api_graph\.php|tests/Unit/Ui/Graph/GraphDuplicateMissingRowTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
run_pest_probe tests/Unit/ApiDeviceCloneGraphTemplateFailureTest.php '^(lib/api_device\.php|tests/Unit/ApiDeviceCloneGraphTemplateFailureTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
