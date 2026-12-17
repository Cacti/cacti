# dispatch: lib/html_tree.php
run_pest_probe tests/Unit/Core/TreeHostGroupDataParseTest.php '^(lib/html_tree\.php|tests/Unit/Core/TreeHostGroupDataParseTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
