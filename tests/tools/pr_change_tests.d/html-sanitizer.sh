# The HTML sanitizer library is credited from its own unit and behaviour
# suites, recorded for lib/HtmlSanitizer only; its call sites and the mail
# text part by probes.
if [[ -f tests/phpunit-html-sanitizer.xml ]]; then
	CACTI_COVERAGE_FILE="$coverage_dir/html-sanitizer.json" "$php_binary" -d memory_limit=1G -d xdebug.mode=coverage \
		-d auto_prepend_file="$PWD/tests/Helpers/HtmlSanitizerCoverage.php" include/vendor/bin/pest \
		--configuration=tests/phpunit-html-sanitizer.xml --testsuite='HTML sanitizer unit,Behaviour' > /dev/null
	php_coverage+=("$coverage_dir/html-sanitizer.json")
	run_probe AccountEmailTemplates.php account-email-templates
	run_probe MailerTextPart.php mailer-text-part
fi
