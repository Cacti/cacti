if [[ -f tests/Fixtures/Core/ScriptQueryRejectedCallers.php ]]; then
	# Branch checking of these three libraries needs more than the 1G limit.
	CACTI_COVERAGE_LINES_ONLY=1 run_probe ScriptQueryRejectedCallers.php ScriptQueryRejectedCallers
fi
