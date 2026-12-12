for scenario in first-view unregistered-page listed-column unsortable-column unlisted-column listed-credential-column no-default other-action-unlisted other-action-listed other-script single-column single-column-refused default-outside-header wrapped-column stale-stored-sort orphan-stored-sort stored-sort remove-column remove-column-unlisted remove-last-column; do
	run_probe SortLookupChecks.php "sort-lookup-$scenario" sort "$scenario" > /dev/null
done
run_probe SortLookupChecks.php sort-lookup-helpers helpers > /dev/null
for case in allowed denied; do
	run_probe SortLookupChecks.php "sort-lookup-realtime-$case" realtime "$case" > /dev/null
done
for case in root-allowed root-denied branch-allowed branch-denied lookup-denied default-denied tree-list; do
	run_probe SortLookupChecks.php "sort-lookup-tree-$case" tree "$case" > /dev/null
done
