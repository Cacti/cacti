<?php

require_once dirname(__DIR__, 4) . '/include/cli_only.php';

// Writes to the file it is given what its standard streams are connected to,
// after using all three.
fgets(STDIN);
fwrite(STDOUT, "out\n");
fwrite(STDERR, "err\n");
file_put_contents($argv[1], implode("\n", array_map(static fn (int $number): string => (string) readlink('/proc/self/fd/' . $number), [0, 1, 2])));
