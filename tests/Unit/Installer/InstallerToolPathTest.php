<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The installer collects the binary paths on every wizard page and stores
 * them again, so a path read from the wrong setting, or replaced by a
 * detected one, silently changed the configuration during an upgrade.
 * tests/fixtures/Core/InstallerToolPathProbe.php runs the unchanged
 * install_file_paths().
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function tool_paths(array $settings, array $files) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/InstallerToolPathProbe.php', array(json_encode(array('settings' => (object) $settings, 'files' => $files))));
}

test('a configured sendmail path is kept', function () {
	$paths = tool_paths(array('settings_sendmail_path' => '/opt/mail/sendmail'), array());

	expect($paths['settings_sendmail_path'])->toBe('/opt/mail/sendmail');
});

test('a configured spine is kept when another spine is installed under /usr/local', function () {
	$paths = tool_paths(array('path_spine' => '/usr/sbin/spine'), array('/usr/sbin/spine', '/usr/local/spine/bin/spine'));

	expect($paths['path_spine'])->toBe('/usr/sbin/spine');
});

test('spine under /usr/local is still used when no spine was found', function () {
	$paths = tool_paths(array(), array('/usr/local/spine/bin/spine'));

	expect($paths['path_spine'])->toBe('/usr/local/spine/bin/spine');
});
