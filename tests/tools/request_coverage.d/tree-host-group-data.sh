# dispatch: lib/html_tree.php
run_pest_probe tests/Unit/Core/TreeHostGroupDataParseTest.php '^(lib/html_tree\.php|tests/Unit/Core/TreeHostGroupDataParseTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
run_php_probe tests/fixtures/tree_device_template_aggregate_probe.php '^(lib/html_tree\.php|tests/fixtures/tree_(device_template_aggregate_probe|right_pane_probe_stubs)\.php)$' host_group_data > /dev/null
run_php_probe tests/fixtures/tree_device_template_aggregate_probe.php '^(lib/html_tree\.php|tests/fixtures/tree_(device_template_aggregate_probe|right_pane_probe_stubs)\.php)$' pager_link > /dev/null
run_pest_probe tests/Unit/TreeRenderingQueryTest.php '^(lib/html_tree\.php|tests/Unit/TreeRenderingQueryTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
run_pest_probe tests/Unit/TreeStructureIntegrityTest.php '^(lib/html_tree\.php|tests/Unit/TreeStructureIntegrityTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
