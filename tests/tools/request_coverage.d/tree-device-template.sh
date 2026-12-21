# dispatch: lib/api_tree.php
tree_device_template_files='^(lib/(aggregate|api_aggregate|api_device|api_graph|api_tree|html_tree|template)\.php|tests/Fixtures/tree_(device_template_aggregate_probe|right_pane_probe_stubs)\.php)$'
for scenario in tree_get_main tree_move_inherit tree_move_node tree_delete_and_sort host_graph_list host_branch_expand tree_level_graphing enable_devices delete_graphs resequence_graphs push_out_custom_data aggregate_member_ties aggregate_helpers update_host_template grow_right_pane_tree site_graphs; do
	run_php_probe tests/Fixtures/tree_device_template_aggregate_probe.php "$tree_device_template_files" "$scenario" > /dev/null
done
