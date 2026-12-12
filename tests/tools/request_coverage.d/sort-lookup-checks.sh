# dispatch: lib/html_utility.php
sort_lookup_files='^((graph_realtime|user_group_admin)\.php|lib/(html|html_tree|html_utility)\.php|tests/fixtures/Core/SortLookupChecks\.php)$'
for scenario in first-view unregistered-page listed-column unsortable-column unlisted-column listed-credential-column no-default other-action-unlisted other-action-listed other-script single-column single-column-refused default-outside-header wrapped-column stale-stored-sort orphan-stored-sort stored-sort remove-column remove-column-unlisted remove-last-column; do
	run_php_probe tests/fixtures/Core/SortLookupChecks.php "$sort_lookup_files" sort "$scenario" > /dev/null
done
run_php_probe tests/fixtures/Core/SortLookupChecks.php "$sort_lookup_files" helpers > /dev/null
for case in allowed denied; do
	run_php_probe tests/fixtures/Core/SortLookupChecks.php "$sort_lookup_files" realtime "$case" > /dev/null
done
for case in root-allowed root-denied branch-allowed branch-denied lookup-denied default-denied tree-list; do
	run_php_probe tests/fixtures/Core/SortLookupChecks.php "$sort_lookup_files" tree "$case" > /dev/null
done
