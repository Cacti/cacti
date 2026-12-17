# dispatch: cli/genkey.php
hardening_core_files='^((auth_login|help|link)\.php|cli/(float_rrdfiles|genkey)\.php|lib/(Auth/RememberMePolicy|float_rrd_temp|help_error_guard|package_key_writer)\.php|tests/Fixtures/Core/Hardening(CoreBulkMatrix|HelpStubs)\.php)$'
run_php_probe tests/Fixtures/Core/HardeningCoreBulkMatrix.php "$hardening_core_files"
for mode in float-sig genkey-dir-fail genkey-info-fail genkey-tighten-fail genkey-write-fail; do
	run_php_probe tests/Fixtures/Core/HardeningCoreBulkMatrix.php "$hardening_core_files" "$mode"
done
