if [[ -f tests/fixtures/Core/CsrfPostGuardBatch3Probe.php ]]; then
	# csrf_require_post() exits, so every guard decision runs in its own process.
	case_number=0
	while read -r file kind mode; do
		run_probe CsrfPostGuardBatch3Probe.php "csrf-post-$case_number" "$file" "$kind" "$mode" < /dev/null
		case_number=$((case_number + 1))
	done < <("$php_binary" tests/fixtures/Core/CsrfPostGuardBatch3Probe.php --list)
fi
