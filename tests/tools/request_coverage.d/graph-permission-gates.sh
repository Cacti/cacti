# dispatch: graph_image.php
graph_permission_gate_files='^((graph_image|graph_json|graph_realtime|graph_xport)\.php|lib/html_(graph|tree)\.php|tests/fixtures/Core/GraphPermissionGates\.php)$'
for mode in gates reports-denied properties-denied tree-denied; do
	run_php_probe tests/fixtures/Core/GraphPermissionGates.php "$graph_permission_gate_files" "$mode"
done
