# dispatch: snmpagent_persist.php
null_coalesce_files='^((aggregate_graphs|aggregate_templates|automation_graph_rules|automation_snmp|automation_tree_rules|cdef|color|color_templates|data_queries|data_sources|gprint_presets|graph_templates|graph_xport|graphs|graphs_new|links|managers|poller_realtime|snmpagent_persist|tree|user_admin|user_group_admin|vdef)\.php|lib/(auth|html|mib_parser|rrd|rrdcheck|snmp)\.php|tests/fixtures/Core/NullCoalesceFallbacks\.php)$'
for mode in pages aggregate-item aggregate-legend tree-save tree-refused graph-aggregate snmpagent; do
	run_php_probe tests/fixtures/Core/NullCoalesceFallbacks.php "$null_coalesce_files" "$mode"
done
