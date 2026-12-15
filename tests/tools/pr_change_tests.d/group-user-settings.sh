if [[ -f tests/fixtures/Core/GroupUserSettings.php ]]; then
	for mode in settings sign-in refresh-reload refresh-redirect refresh-suspend language-request; do
		run_probe GroupUserSettings.php "group-user-settings-$mode" "$mode"
	done
fi
