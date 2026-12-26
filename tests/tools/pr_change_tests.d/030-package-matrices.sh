for fixture in PackageManifestMatrix PackageSaveMatrix; do
	if [[ -f "tests/Fixtures/Core/$fixture.php" ]]; then
		run_probe "$fixture.php" "$fixture"
	fi
done
