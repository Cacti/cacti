for fixture in FollowupSinkMarkup CactiLogOutputProbe RenderOutputContext; do
	if [[ -f "tests/Fixtures/Core/$fixture.php" ]]; then
		run_probe "$fixture.php" "$fixture"
	fi
done
