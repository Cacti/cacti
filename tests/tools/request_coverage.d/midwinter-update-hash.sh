# dispatch: include/themes/midwinter/update_hash.php
for mode in cli web; do
	run_php_probe tests/fixtures/Core/MidwinterUpdateHash.php '^(include/themes/midwinter/update_hash\.php|tests/fixtures/Core/MidwinterUpdateHash\.php)$' "$mode"
done
