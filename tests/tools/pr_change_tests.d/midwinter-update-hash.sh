if [[ -f tests/fixtures/Core/MidwinterUpdateHash.php ]]; then
	for mode in cli web; do
		run_probe MidwinterUpdateHash.php "midwinter-update-hash-$mode" "$mode"
	done
fi
