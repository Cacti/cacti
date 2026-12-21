if [[ -f tests/fixtures/Core/TreeEditFailures.php ]]; then
	run_probe TreeEditFailures.php TreeEditFailures
fi
add_browser_spec tree-move-refused
