# The HTML sanitizer library is credited from its own unit and behaviour
# suites, recorded for lib/HtmlSanitizer only; its call sites and the mail
# text part by probes. The suites run only for a change to the library or to
# what tests it, and record lines only: branches take minutes and no gate
# reads them.
if [[ -f tests/phpunit-html-sanitizer.xml ]]; then
	if ! git diff --quiet "$(git merge-base "$base_commit" HEAD)" HEAD -- lib/HtmlSanitizer tests/Unit/HtmlSanitizer tests/Behaviour/HtmlSanitizer \
		tests/phpunit-html-sanitizer.xml tests/Helpers/HtmlSanitizerCoverage.php tests/Helpers/FixtureCoverage.php \
		tests/tools/pr_change_tests.d/html-sanitizer.sh; then
		CACTI_COVERAGE_LINES_ONLY=1 CACTI_COVERAGE_FILE="$coverage_dir/html-sanitizer.json" "$php_binary" -d memory_limit=1G -d xdebug.mode=coverage \
			-d auto_prepend_file="$PWD/tests/Helpers/HtmlSanitizerCoverage.php" include/vendor/bin/pest \
			--configuration=tests/phpunit-html-sanitizer.xml --testsuite='HTML sanitizer unit,Behaviour' > /dev/null
		php_coverage+=("$coverage_dir/html-sanitizer.json")
	fi
	run_probe AccountEmailTemplates.php account-email-templates
	run_probe MailerTextPart.php mailer-text-part
fi
