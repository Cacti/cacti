<?php

require_once dirname(__DIR__, 4) . '/include/cli_only.php';

// Counts its runs in the file it is given and reports in its exit status
// whether its output went to a terminal: 17 if it did, 18 if not.
file_put_contents($argv[1], 'x', FILE_APPEND);
exit(stream_isatty(STDOUT) ? 17 : 18);
