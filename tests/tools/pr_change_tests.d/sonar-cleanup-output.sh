if [[ -f tests/fixtures/Core/SonarCleanupOutput.php ]]; then
	run_probe SonarCleanupOutput.php sonar-cleanup-output
fi
add_browser_spec script-locals
