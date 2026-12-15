<?php

require_once dirname(__DIR__, 4) . '/include/cli_only.php';

// Writes back whatever it is given on stdin.
fwrite(STDOUT, (string) stream_get_contents(STDIN));
