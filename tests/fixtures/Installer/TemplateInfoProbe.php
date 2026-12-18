<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/* Reads the installer's template package list from a copy of install/templates/
 * in which one package is damaged and another is missing, and reports the PHP
 * diagnostics the read raised. */

namespace Cacti\Test\InstallerTemplateInfo;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = realpath(dirname(__DIR__, 3));
$base = sys_get_temp_dir() . '/cacti-template-info-' . bin2hex(random_bytes(6));

mkdir($base . '/install/templates', 0700, true);

foreach (glob($root . '/install/templates/*.xml.gz') as $package) {
	symlink($package, $base . '/install/templates/' . basename($package));
}

/* a package cut off in transfer, and one that was never copied */
unlink($base . '/install/templates/SNMP_UPS.xml.gz');
file_put_contents($base . '/install/templates/SNMP_UPS.xml.gz', gzencode('<cacti><garbage'));
unlink($base . '/install/templates/Windows_Device.xml.gz');

$GLOBALS['config'] = array('is_web' => false, 'base_path' => $base);

\cacti_fixture_source_function($root . '/install/functions.php', 'install_setup_get_templates', __NAMESPACE__);

/* the declaration has a space before its parenthesis, which the slicer does not match */
function to_array($data) {
	if (is_object($data)) {
		$data = get_object_vars($data);
	}

	return is_array($data) ? array_map(__FUNCTION__, $data) : $data;
}

$diagnostics = array();

set_error_handler(function ($errno, $message) use (&$diagnostics) {
	/* as CactiErrorHandler(), a diagnostic silenced with @ is not reported */
	if (!(error_reporting() & $errno)) {
		return true;
	}

	$diagnostics[] = $message;

	return true;
});

try {
	$templates = install_setup_get_templates();
} finally {
	restore_error_handler();

	foreach (glob($base . '/install/templates/*') as $file) {
		unlink($file);
	}

	rmdir($base . '/install/templates');
	rmdir($base . '/install');
	rmdir($base);
}

$by_file = array();

foreach ($templates as $template) {
	$by_file[$template['filename']] = $template;
}

print json_encode(array(
	'count'       => count($templates),
	'diagnostics' => $diagnostics,
	'damaged'     => $by_file['SNMP_UPS.xml.gz'] ?? null,
	'missing'     => $by_file['Windows_Device.xml.gz'] ?? null,
	'intact'      => array_intersect_key($by_file['NetSNMP_Device.xml.gz'] ?? array(), array_flip(array('name', 'filename'))),
	'has_author'  => !empty($by_file['NetSNMP_Device.xml.gz']['author']),
), JSON_THROW_ON_ERROR);
