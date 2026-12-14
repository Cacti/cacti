# dispatch: cli/remove_graphs.php
for words in --graph-id=5 --graph-typo=5 --version; do
	run_php_probe tests/fixtures/Core/RemoveGraphsFilters.php '^(cli/remove_graphs\.php|tests/fixtures/Core/RemoveGraphsFilters\.php)$' "$words" || [[ $words == --graph-typo=5 ]]
done
