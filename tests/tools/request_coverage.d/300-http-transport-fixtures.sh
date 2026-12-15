# dispatch: lib/Http/ClientFactory.php
# The test builds the client in a child process without cURL; the request
# coverage helper it loads credits the lines that process runs.
run_pest_probe tests/Unit/Core/Http/CactiHttpNoCurlTest.php '^(lib/Http/ClientFactory\.php|tests/Unit/Core/Http/CactiHttpNoCurlTest\.php)$'
