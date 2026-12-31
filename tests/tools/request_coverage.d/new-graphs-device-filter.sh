# dispatch: graphs_new.php
run_pest_probe tests/Unit/Ui/Graph/NewGraphsDeviceFilterTest.php '^(graphs_new\.php|tests/Unit/Ui/Graph/NewGraphsDeviceFilterTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
