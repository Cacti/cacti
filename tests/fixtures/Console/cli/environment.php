<?php

require_once dirname(__DIR__, 4) . '/include/cli_only.php';

// Writes the environment it was given.
print json_encode(getenv(), JSON_THROW_ON_ERROR);
