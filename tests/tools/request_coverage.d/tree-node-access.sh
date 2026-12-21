# dispatch: lib/html_tree.php
tree_node_access_files='^(lib/(auth|functions|html_tree)\.php|tests/Fixtures/Core/TreeNodeAccessProbe\.php)$'
for scenario in '{"mode":"parse","nodes":["tree_anchor-4","tbranch-21","x"]}' '{"mode":"filter","nodes":["tbranch-21"]}' '{"mode":"path","node":"tree_anchor-4"}' '{"mode":"path","node":"tbranch-22"}' \
	'{"mode":"title","node":"tree_anchor-4"}' '{"mode":"title","node":"tbranch-22"}' '{"mode":"title","node":"tbranch-20"}' \
	'{"mode":"item","ids":[21,21,20,20],"users":[5,6]}' \
	'{"mode":"item","ids":[3,5,20,21,22,30,32,40,99]}' '{"mode":"pane_names","request":{"host_id":2,"site_id":2}}' \
	'{"mode":"path","node":"tbranch-52"}' '{"mode":"heading","id":52}' '{"mode":"content","node":"tbranch-21"}' '{"mode":"content","node":"tbranch-20"}'; do
	run_php_probe tests/Fixtures/Core/TreeNodeAccessProbe.php "$tree_node_access_files" "$scenario"
done
