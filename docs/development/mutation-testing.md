# Mutation testing

Mutation testing changes one expression in the code at a time and runs the
tests again. A change that no test notices shows a gap in the tests. Pest
includes this feature, so no other package is needed.

Run it for one file and the tests that cover it:

	composer test:mutate -- --path=lib/csrf.php tests/Unit/Security/Csrf

The run needs a PHP coverage driver, Xdebug or PCOV. It tests only the lines
that those tests execute, and runs in parallel.

A mutation marked as untested survived: the tests pass with and without it.
Add an assertion that fails for it, or leave it if the change has no effect on
behavior. Add `--min=80` to make the command fail below a score.

Code that a test runs in a child process is not measured. For those tests,
change the source by hand in a scratch copy and check that the test fails.

Mutation testing is not part of CI. The whole suite takes too long for that.
