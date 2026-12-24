# dispatch: lib/api_tree.php
tree_branch_content_files='^(lib/api_tree\.php|tests/Unit/Ui/Tree/TreeBranchContentRemovalTest\.php)$'
run_pest_probe tests/Unit/Ui/Tree/TreeBranchContentRemovalTest.php "$tree_branch_content_files" -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
