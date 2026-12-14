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

/*
 * Runs the unchanged settings.php block that sets the Availability choices
 * of the new device defaults, and prints the choices it leaves.
 *
 *   php SettingsAvailabilityDefaultProbe.php '{"value":"2"}'
 */

namespace CactiSettingsAvailabilityDefaultProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

require $root . '/include/global_constants.php';

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$form_array = array(
	'availability_method' => array(
		'method' => 'drop_array',
		'array'  => array(0 => 'None', 1 => 'Ping and SNMP Uptime', 2 => 'SNMP Uptime', 3 => 'Ping', 7 => 'Stream Device'),
		'value'  => $scenario['value'],
	),
);

$vars = \cacti_fixture_source_block($root . '/settings.php', __NAMESPACE__,
	"/^(\t\/\* a Stream Device is set on the device itself.*?\n\t\}\n)/ms", array('form_array' => $form_array));

print json_encode(array_keys($vars['form_array']['availability_method']['array']));
