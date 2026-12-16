for mode in trusted untrusted; do
	run_probe PackageVerifyCommand.php "package-verify-$mode" "$mode" probe
done
