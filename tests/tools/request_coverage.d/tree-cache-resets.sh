# dispatch: tree.php lib/api_tree.php lib/api_graph.php lib/api_automation.php lib/template.php
tree_cache_reset_files='^(tree\.php|lib/(api_tree|api_graph|api_automation|template)\.php|tests/(Unit/TreeVisibleBranchesResetTest|fixtures/Core/TreeActionsCacheReset)\.php)$'
run_pest_probe tests/Unit/TreeVisibleBranchesResetTest.php "$tree_cache_reset_files" -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
for action in delete publish unpublish; do
	run_php_probe tests/fixtures/Core/TreeActionsCacheReset.php "$tree_cache_reset_files" "$action"
done
