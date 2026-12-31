if [[ -f tests/phpunit-installer-components.xml && -x include/vendor/bin/pest ]]; then
	clover="$coverage_dir/installer-components.xml"
	XDEBUG_MODE=coverage "$php_binary" -d memory_limit=1G include/vendor/bin/pest \
		--configuration=tests/phpunit-installer-components.xml --colors=never --coverage-clover="$clover"
	component_clover+=("$clover")
fi
