run_probe PackageInspectionRejects.php package-inspection-rejects
for mode in trusted untrusted hostile; do
	run_probe PackageVerifyCommand.php "package-verify-$mode" "$mode" probe
done
for mode in flag info-flag help; do
	run_probe PackageVerifyCommand.php "package-verify-$mode" "$mode"
done
