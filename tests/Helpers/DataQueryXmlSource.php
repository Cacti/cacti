<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * The production get_data_query_array(), which reads the XML file of a data
 * query from the resource directory below $config['base_path']. It is kept in
 * its own namespace, because the data query harness replaces it with the array
 * in $GLOBALS['xml'] for the other tests.
 */

namespace Cacti\Test\DataQuery\Xml;

$root = $GLOBALS['dq_source_root'];

\cacti_fixture_source_function($root . '/lib/data_query.php', 'get_data_query_array', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/data_query.php', 'calculate_or_set_index_order', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_path_is_within', __NAMESPACE__);

/**
 * Stands in for the setting reader; no path setting is needed by the fixture XML file.
 *
 * @param string $name The name of the setting.
 * @param bool $force Whether to bypass the cache, unused here.
 *
 * @return string An empty value.
 */
function read_config_option($name, $force = false) {
	return '';
}

/**
 * Stands in for the debug timer of a data query run.
 *
 * @param string $section The section of the debug output.
 * @param string $message The message.
 *
 * @return void No value is returned.
 */
function query_debug_timer_offset($section, $message) {
}

/**
 * Formats a message as the translation helper does without a translation.
 *
 * @param string ...$args The format followed by its values.
 *
 * @return string The formatted message.
 */
function __esc(...$args) {
	return vsprintf(array_shift($args), $args);
}

/**
 * Records a log line for the test to read.
 *
 * @param string $string The log line.
 * @param bool $output Whether the line is printed, unused here.
 * @param string $environ The facility, unused here.
 * @param int|string $level The level, unused here.
 *
 * @return void No value is returned.
 */
function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['dq_logs'][] = $string;
}

/**
 * Writes a data query array as an XML file below a new base path, points the
 * snmp_query row at it and has the harness read it with get_data_query_array().
 *
 * @param array $xml The data query, as get_data_query_array() returns it.
 * @param int $snmp_query_id The id of the data query.
 *
 * @return void No value is returned.
 */
function use_xml_file($xml, $snmp_query_id = 1) {
	$base = sys_get_temp_dir() . '/cacti-dq-xml-' . bin2hex(random_bytes(6));
	mkdir($base . '/resource/script_queries', 0700, true);
	file_put_contents($base . '/resource/script_queries/fixture.xml', '<query>' . xml_elements($xml) . '</query>');

	$GLOBALS['config']['base_path']    = $base;
	$GLOBALS['dq_xml_file']             = true;
	$GLOBALS['data_query_xml_arrays']   = array();

	\Cacti\Test\DataQuery\sql('UPDATE snmp_query SET xml_path = ? WHERE id = ?', array('<path_cacti>/resource/script_queries/fixture.xml', $snmp_query_id));

	register_shutdown_function(static function () use ($base) : void {
		@unlink($base . '/resource/script_queries/fixture.xml');
		@rmdir($base . '/resource/script_queries');
		@rmdir($base . '/resource');
		@rmdir($base);
	});
}

/**
 * Converts an array to XML elements, one element for each key.
 *
 * @param array $values The values, nested arrays become nested elements.
 *
 * @return string The XML elements.
 */
function xml_elements($values) {
	$xml = '';

	foreach ($values as $name => $value) {
		$xml .= "<$name>" . (is_array($value) ? xml_elements($value) : htmlspecialchars((string) $value, ENT_XML1)) . "</$name>";
	}

	return $xml;
}
