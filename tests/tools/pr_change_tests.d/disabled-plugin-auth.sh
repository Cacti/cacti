if [[ -f tests/fixtures/Core/DisabledPluginAuthProbe.php ]]; then
	for mode in html json text ajax allowed denied plugins; do
		run_probe DisabledPluginAuthProbe.php "disabled-plugin-auth-$mode" "$mode"
	done
fi
