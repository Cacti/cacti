# dispatch: automation_snmp.php
run_php_probe tests/fixtures/Core/SelectedItemsCoverage.php '^((automation_(graph_rules|networks|snmp|templates|tree_rules)|data_source_profiles|host_templates)\.php|lib/html_form\.php|tests/fixtures/Core/SelectedItems)'
