if [[ -f tests/Fixtures/Core/LoginThrottleMatrix.php ]]; then
	run_probe LoginThrottleMatrix.php login-throttle-matrix > /dev/null
fi
