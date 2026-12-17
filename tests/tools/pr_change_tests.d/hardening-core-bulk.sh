if [[ -f tests/Fixtures/Core/HardeningCoreBulkMatrix.php ]]; then
	run_probe HardeningCoreBulkMatrix.php HardeningCoreBulkMatrix
	for mode in float-sig genkey-dir-fail genkey-info-fail genkey-tighten-fail genkey-write-fail; do
		run_probe HardeningCoreBulkMatrix.php "hardening-core-$mode" "$mode"
	done
fi
