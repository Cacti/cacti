<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Pest does not set PHPUnit's autoloader path for isolated child processes.
if (!defined('PHPUNIT_COMPOSER_INSTALL')) {
	define('PHPUNIT_COMPOSER_INSTALL', dirname(__DIR__, 3) . '/include/vendor/autoload.php');
}
