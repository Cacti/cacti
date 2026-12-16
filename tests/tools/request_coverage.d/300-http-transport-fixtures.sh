# dispatch: lib/Http/AddressGuard.php lib/Http/ClientFactory.php
# These tests need a child process, one without cURL and one that cannot read
# the hosts file. The request coverage helper credits the lines those run.
run_pest_probe tests/Unit/Core/Http/CactiHttpNoCurlTest.php '^(lib/Http/ClientFactory\.php|tests/Unit/Core/Http/CactiHttpNoCurlTest\.php)$'
run_pest_probe tests/Unit/Core/Http/CactiHttpHostsFileTest.php '^(lib/Http/AddressGuard\.php|tests/Unit/Core/Http/CactiHttpHostsFileTest\.php)$'
