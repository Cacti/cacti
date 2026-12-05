<?php

require_once dirname(__DIR__, 4) . '/include/cli_only.php';

// Dies by SIGKILL, so it has no exit status of its own.
posix_kill(getmypid(), SIGKILL);
sleep(5);
