<?php

require_once dirname(__DIR__, 4) . '/include/cli_only.php';

// A listening socket used in place of stderr cannot accept writes.
fwrite(STDOUT, "out 1\n");
@fwrite(STDERR, "err 1\n");
fwrite(STDOUT, "out 2\n");
@fwrite(STDERR, "err 2\n");
