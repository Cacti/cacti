<?php

require_once dirname(__DIR__, 4) . '/include/cli_only.php';

// Writes its process group and session.
print posix_getpgrp() . ' ' . posix_getsid(0);
