# dispatch: oauth2.php vdef.php
for mode in requests denied reorder oauth oauth-tenant oauth-redirect oauth-state oauth-callback profile; do
	run_php_probe tests/fixtures/Core/AuthorizedActions.php '^((auth_profile|automation_templates|data_debug|graph_templates|graphs|oauth2|tree|utilities)\.php|include/global_arrays\.php|lib/(auth|functions|reports)\.php|tests/fixtures/Core/AuthorizedActions\.php)' "$mode"
done
bulk_action_files='^((aggregate_graphs|aggregate_templates|automation_devices|automation_graph_rules|automation_networks|automation_snmp|automation_templates|automation_tree_rules|cdef|color|color_templates|data_input|data_queries|data_source_profiles|data_sources|data_templates|gprint_presets|graph_templates|graphs|host|host_templates|layouts|links|login_providers|managers|package_keys|package_repos|pollers|sites|user_admin|user_group_admin|vdef)\.php|lib/html_reports\.php|tests/fixtures/Core/BulkActionPostOnly)'
run_php_probe tests/fixtures/Core/BulkActionPostOnly.php "$bulk_action_files"
