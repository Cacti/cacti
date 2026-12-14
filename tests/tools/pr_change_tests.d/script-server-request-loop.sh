if [[ -f tests/fixtures/Core/ScriptServerRequestLoop.php ]]; then
	for mode in work standalone; do
		run_probe ScriptServerRequestLoop.php "script-server-loop-$mode" "$mode"
	done
fi
