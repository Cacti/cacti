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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Built-in resources for the servcheck plugin. Credentials, scripts, SSH
 * commands, LDAP searches, notification addresses and raw responses are
 * never published.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_servcheck() : array {
	$realm = ['servcheck_test.php'];

	$r = [];

	$r['tests'] = [
		'title'       => 'Service Checks',
		'description' => 'Service checks (HTTP, DNS, LDAP, SMTP, SNMP, ...) and their latest result.',
		'realm'       => $realm,
		'from'        => 'plugin_servcheck_test AS t',
		'id'          => 't.id',
		'fields'      => [
			'id'                 => ['sql' => 't.id',                 'type' => 'int',      'description' => 'Check id.'],
			'name'               => ['sql' => 't.name',               'type' => 'string',   'description' => 'Check name.', 'search' => true],
			'type'               => ['sql' => 't.type',               'type' => 'string',   'description' => 'Service and protocol, for example web_http or dns_dns.'],
			'enabled'            => ['sql' => "t.enabled = 'on'",     'type' => 'bool',     'description' => 'True when enabled.'],
			'hostname'           => ['sql' => 't.hostname',           'type' => 'string',   'description' => 'Target host.', 'search' => true],
			'ipaddress'          => ['sql' => 't.ipaddress',          'type' => 'string',   'description' => 'Target address override.'],
			'path'               => ['sql' => 't.path',               'type' => 'string',   'description' => 'Path or resource checked.'],
			'poller_id'          => ['sql' => 't.poller_id',          'type' => 'int',      'description' => 'Data collector id.', 'link' => 'pollers'],
			'how_often'          => ['sql' => 't.how_often',          'type' => 'int',      'description' => 'Run every n polling cycles.'],
			'downtrigger'        => ['sql' => 't.downtrigger',        'type' => 'int',      'description' => 'Failures before the check is down.'],
			'failures'           => ['sql' => 't.failures',           'type' => 'int',      'description' => 'Current consecutive failures.'],
			'triggered'          => ['sql' => 't.triggered = 1',      'type' => 'bool',     'description' => 'True while the check is in the failed state.'],
			'stats_ok'           => ['sql' => 't.stats_ok',           'type' => 'int',      'description' => 'Successful runs.'],
			'stats_bad'          => ['sql' => 't.stats_bad',          'type' => 'int',      'description' => 'Failed runs.'],
			'last_check'         => ['sql' => 't.last_check',         'type' => 'datetime', 'description' => 'Last run.'],
			'last_result'        => ['sql' => 't.last_result',        'type' => 'string',   'description' => 'Last result (ok, failed, ...).'],
			'last_result_search' => ['sql' => 't.last_result_search', 'type' => 'string',   'description' => 'Last search string result.'],
			'last_error'         => ['sql' => 't.last_error',         'type' => 'string',   'description' => 'Last error.'],
			'last_duration'      => ['sql' => 't.last_duration',      'type' => 'float',    'description' => 'Last run duration, seconds.'],
			'checkcert'          => ['sql' => "t.checkcert = 'on'",   'type' => 'bool',     'description' => 'True when the certificate is verified.'],
			'external_id'        => ['sql' => 't.external_id',        'type' => 'string',   'description' => 'External id.'],
			'notes'              => ['sql' => 't.notes',              'type' => 'string',   'description' => 'Notes.', 'ops' => []],
		],
		'default_fields' => ['id', 'name', 'type', 'enabled', 'hostname', 'last_check', 'last_result', 'last_duration', 'failures', 'triggered'],
		'default_sort'   => 'name',
		'children'       => [
			'results' => ['resource' => 'results', 'field' => 'test_id'],
		],
	];

	$r['results'] = [
		'title'       => 'Service Check Results',
		'description' => 'Result history of service checks.',
		'realm'       => $realm,
		'from'        => 'plugin_servcheck_log AS l
			LEFT JOIN plugin_servcheck_test AS t
			ON t.id = l.test_id',
		'id'          => 'l.id',
		'cost'        => 2,
		'fields'      => [
			'id'            => ['sql' => 'l.id',            'type' => 'int',      'description' => 'Result id.'],
			'test_id'       => ['sql' => 'l.test_id',       'type' => 'int',      'description' => 'Check id.', 'link' => 'plugins/servcheck/tests'],
			'test'          => ['sql' => 't.name',          'type' => 'string',   'description' => 'Check name.', 'search' => true],
			'last_check'    => ['sql' => 'l.last_check',    'type' => 'datetime', 'description' => 'Run time.'],
			'attempt'       => ['sql' => 'l.attempt',       'type' => 'int',      'description' => 'Attempt number.'],
			'result'        => ['sql' => 'l.result',        'type' => 'string',   'description' => 'Result.'],
			'result_search' => ['sql' => 'l.result_search', 'type' => 'string',   'description' => 'Search string result.'],
			'error'         => ['sql' => 'l.error',         'type' => 'string',   'description' => 'Error.'],
			'duration'      => ['sql' => 'l.duration',      'type' => 'float',    'description' => 'Duration, seconds.'],
			'cert_expire'   => ['sql' => 'l.cert_expire',   'type' => 'datetime', 'description' => 'Certificate expiry.'],
		],
		'default_sort' => '-last_check',
	];

	return [
		'tag'       => 'Servcheck',
		'resources' => $r,
	];
}
