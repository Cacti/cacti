run_probe PackageInspectionRejects.php package-inspection-rejects
run_probe PackageImportFileStatus.php package-import-file-status
for mode in trusted untrusted; do
	run_probe PackageVerifyCommand.php "package-verify-$mode" "$mode" probe
done
