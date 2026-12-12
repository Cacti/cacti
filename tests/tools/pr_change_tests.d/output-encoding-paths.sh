run_probe OutputEncodingPaths.php output-encoding-paths
for mode in filter purge-get purge-token purge-post rotate-get rotate-post; do
	run_probe OutputEncodingPaths.php "output-encoding-paths-$mode" "$mode"
done
