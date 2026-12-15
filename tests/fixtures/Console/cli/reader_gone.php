<?php

require_once dirname(__DIR__, 4) . '/include/cli_only.php';

/* Waits until its reader is gone, then prints twice. PHP ends a script whose
 * output cannot be written, so "more" is recorded only if the first print
 * went unnoticed. The shutdown function stands for a script's own cleanup. */
register_shutdown_function(static function () use ($argv): void {
	file_put_contents($argv[1], "cleanup\n", FILE_APPEND);
});
print "ready\n";
fgets(STDIN);
print "first\n";
file_put_contents($argv[1], "more\n", FILE_APPEND);
print "second\n";
