if [[ -f tests/fixtures/Core/BasicAuthLogoutProbe.php ]]; then
	for scenario in validate menu-basic menu-basic-off menu-builtin menu-guest logout-link logout-post logout-confirm logout-bare slo timeout; do
		run_probe BasicAuthLogoutProbe.php "basic-auth-logout-$scenario" "$scenario" > /dev/null
	done
fi
add_browser_spec basic-auth-logout
