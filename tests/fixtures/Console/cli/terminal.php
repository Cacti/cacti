<?php

require_once dirname(__DIR__, 4) . '/include/cli_only.php';

// Counts its runs in the file it is given and reports in its exit status
// whether its output went to a terminal: 17 if it did, 18 if not. On a
// terminal it also asks a question, the way the scripts under cli/ do.
file_put_contents($argv[1], 'x', FILE_APPEND);

if (stream_isatty(STDIN)) {
	print 'Name: ';
	file_put_contents($argv[1], trim((string) fgets(STDIN)), FILE_APPEND);
}

exit(stream_isatty(STDOUT) ? 17 : 18);
