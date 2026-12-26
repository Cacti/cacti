# dispatch: include/themes/midwinter/update_hash.php
for mode in cli web; do
	run_php_probe tests/Fixtures/Core/MidwinterUpdateHash.php '^(include/themes/midwinter/update_hash\.php|tests/Fixtures/Core/MidwinterUpdateHash\.php)$' "$mode"
done
