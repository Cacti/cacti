for fixture in DataDebugView UserGroupGraphPolicy; do
	run_probe "$fixture.php" "$fixture"
done
