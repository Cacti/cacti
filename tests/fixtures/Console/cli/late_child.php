<?php

require_once dirname(__DIR__, 4) . '/include/cli_only.php';

/* Ends while a process it started still holds the same output, as a script
 * that starts a background poller does. */
$null  = ['file', '/dev/null', 'r'];
$child = proc_open(['sleep', '3'], [$null, STDOUT, STDERR], $pipes);
print "done\n";
exit(6);
