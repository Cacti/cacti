if [[ -f tests/Fixtures/Core/Auth/BoundaryContracts.php ]]; then
	# Line hits are all the gates read; branch checking exhausts the 1G memory
	# limit while Xdebug collects the result.
	CACTI_COVERAGE_LINES_ONLY=1 run_probe Auth/BoundaryContracts.php AuthBoundaryContracts
fi
