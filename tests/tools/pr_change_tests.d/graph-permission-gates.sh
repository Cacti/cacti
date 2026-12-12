if [[ -f tests/fixtures/Core/GraphPermissionGates.php ]]; then
	for mode in gates reports-denied properties-denied tree-denied; do
		run_probe GraphPermissionGates.php "graph-permission-gates-$mode" "$mode"
	done
fi
