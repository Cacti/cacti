if [[ -f tests/fixtures/Core/DirectPageLoad.php ]]; then
	for mode in pages pageless; do
		run_probe DirectPageLoad.php "direct-page-load-$mode" "$mode"
	done
fi
add_browser_spec direct-page-notice
