if [[ -f tests/fixtures/Core/AggregateGraphsRequest.php ]]; then
	for request in save-graph save-template-item save-graph-item save-invalid save-legend-type save-vanished edit-template edit-graph edit-unrelated; do
		run_probe AggregateGraphsRequest.php "aggregate-graphs-$request" "$request"
	done
fi
