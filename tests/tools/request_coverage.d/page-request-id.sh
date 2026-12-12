# dispatch: vdef.php
page_request_id_files='^((automation_snmp|automation_templates|cdef|color_templates|data_input|data_queries|data_source_profiles|data_templates|graph_templates|host_templates|managers|tree|user_admin|user_group_admin|vdef)\.php|tests/fixtures/Core/PageRequestIdOutput\.php)$'
run_php_probe tests/fixtures/Core/PageRequestIdOutput.php "$page_request_id_files" > /dev/null
