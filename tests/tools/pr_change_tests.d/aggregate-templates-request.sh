if [[ -f tests/fixtures/Core/AggregateTemplatesRequest.php ]]; then
	for request in save save-items template-missing missing-row delete list; do
		run_probe AggregateTemplatesRequest.php "aggregate-templates-$request" "$request"
	done
fi
