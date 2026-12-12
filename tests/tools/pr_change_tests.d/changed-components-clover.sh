if [[ -f tests/phpunit-changed-components.xml && -x include/vendor/bin/pest ]]; then
	clover="$coverage_dir/changed-components.xml"
	XDEBUG_MODE=coverage "$php_binary" -d memory_limit=1G include/vendor/bin/pest \
		--configuration=tests/phpunit-changed-components.xml --colors=never --coverage-clover="$clover"
	clover_reports+=("$clover")
fi
