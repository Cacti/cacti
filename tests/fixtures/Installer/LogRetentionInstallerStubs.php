<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// What the installer notice block in lib/installer.php calls, recorded in the
// namespace that RrdcheckUserLogKeys.php runs that block in.

namespace LogRetentionFixture;

class Installer {
	/**
	 * Wrap installer text as Installer::sectionNormal() does.
	 *
	 * @param string $text The text, already escaped
	 *
	 * @return string The section markup
	 */
	public static function sectionNormal(string $text) : string {
		return '<p>' . $text . '</p>';
	}
}

/**
 * Record a raised message.
 *
 * @param mixed  $id      The message id
 * @param string $message The message text
 * @param int    $level   The message level
 *
 * @return bool Always true
 */
function raise_message(mixed $id, string $message, int $level) : bool {
	$GLOBALS['raised'][] = [$id, $message, $level];

	return true;
}

/**
 * Escape text for HTML as lib/html_utility.php does.
 *
 * @param string $text The text
 *
 * @return string The escaped text
 */
function html_escape(string $text) : string {
	return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}
