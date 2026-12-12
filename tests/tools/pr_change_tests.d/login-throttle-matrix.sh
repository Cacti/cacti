if [[ -f tests/fixtures/Core/LoginThrottleMatrix.php ]]; then
	run_probe LoginThrottleMatrix.php login-throttle-matrix > /dev/null
fi
