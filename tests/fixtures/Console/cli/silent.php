<?php

require_once dirname(__DIR__, 4) . '/include/cli_only.php';

// Writes nothing, waits the milliseconds it is given second, and exits with
// the status it is given first.
usleep((int) ($argv[2] ?? 0) * 1000);

exit((int) ($argv[1] ?? 0));
