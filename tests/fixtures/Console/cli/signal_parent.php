<?php

require_once dirname(__DIR__, 4) . '/include/cli_only.php';

/* Sends the signal it is given to the process that started it, as an
 * operator's kill would, then waits long enough to be stopped by the
 * signal the parent forwards back. */
fwrite(STDOUT, "ready\n");
posix_kill(posix_getppid(), (int) $argv[1]);
sleep(5);
exit(0);
