for fixture in ColorMarkup ColorPage ColorTemplatePage ColorQueries; do
	run_probe "$fixture.php" "$fixture"
done
