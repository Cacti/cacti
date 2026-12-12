if [[ -f tests/fixtures/Core/UserSettingsAndRealtimeHardening.php ]]; then
	for mode in core auth-guest-exit auth-disable-2fa auth-enable-2fa auth-verify-2fa realtime-denied realtime-view-denied tree-unpublished; do
		run_probe UserSettingsAndRealtimeHardening.php "user-settings-realtime-$mode" "$mode"
	done
fi
