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
 * Built-in resources for the webseer plugin. Any user information in a URL
 * (https://user:secret@host/) is removed, and debug output and
 * notification addresses are never published.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_webseer() : array {
	$realm = ['webseer.php'];
	$url   = "CASE WHEN LOCATE('@', SUBSTRING_INDEX(SUBSTRING_INDEX(u.url, '//', -1), '/', 1)) > 0 THEN CONCAT(SUBSTRING_INDEX(u.url, '//', 1), '//', SUBSTRING_INDEX(SUBSTRING_INDEX(u.url, '//', -1), '@', -1)) ELSE u.url END";

	$r = [];

	$r['urls'] = [
		'title'       => 'Web Service Checks',
		'description' => 'URLs and DNS checks and their latest result.',
		'realm'       => $realm,
		'from'        => 'plugin_webseer_urls AS u',
		'id'          => 'u.id',
		'fields'      => [
			'id'              => ['sql' => 'u.id',              'type' => 'int',      'description' => 'Check id.'],
			'display_name'    => ['sql' => 'u.display_name',    'type' => 'string',   'description' => 'Display name.', 'search' => true],
			'type'            => ['sql' => 'u.type',            'type' => 'string',   'description' => 'Check type (http, dns).'],
			'url'             => ['sql' => $url,                'type' => 'string',   'description' => 'URL checked, without any user information.', 'search' => true],
			'ip'              => ['sql' => 'u.ip',              'type' => 'string',   'description' => 'Address override.'],
			'enabled'         => ['sql' => "u.enabled = 'on'",  'type' => 'bool',     'description' => 'True when enabled.'],
			'poller_id'       => ['sql' => 'u.poller_id',       'type' => 'int',      'description' => 'Data collector id.', 'link' => 'pollers'],
			'result'          => ['sql' => 'u.result',          'type' => 'int',      'description' => 'Last result: 1 up, 0 down.', 'enum' => [0, 1]],
			'http_code'       => ['sql' => 'u.http_code',       'type' => 'int',      'description' => 'Last HTTP status code.'],
			'error'           => ['sql' => 'u.error',           'type' => 'string',   'description' => 'Last error.'],
			'failures'        => ['sql' => 'u.failures',        'type' => 'int',      'description' => 'Current consecutive failures.'],
			'downtrigger'     => ['sql' => 'u.downtrigger',     'type' => 'int',      'description' => 'Failures before the check is down.'],
			'triggered'       => ['sql' => 'u.triggered = 1',   'type' => 'bool',     'description' => 'True while the check is in the failed state.'],
			'lastcheck'       => ['sql' => 'u.lastcheck',       'type' => 'datetime', 'description' => 'Last run.'],
			'total_time'      => ['sql' => 'u.total_time',      'type' => 'float',    'description' => 'Total time, seconds.'],
			'namelookup_time' => ['sql' => 'u.namelookup_time', 'type' => 'float',    'description' => 'DNS lookup time, seconds.'],
			'connect_time'    => ['sql' => 'u.connect_time',    'type' => 'float',    'description' => 'Connect time, seconds.'],
			'redirect_time'   => ['sql' => 'u.redirect_time',   'type' => 'float',    'description' => 'Redirect time, seconds.'],
			'redirect_count'  => ['sql' => 'u.redirect_count',  'type' => 'int',      'description' => 'Redirects followed.'],
			'speed_download'  => ['sql' => 'u.speed_download',  'type' => 'int',      'description' => 'Download speed, bytes per second.'],
			'size_download'   => ['sql' => 'u.size_download',   'type' => 'int',      'description' => 'Downloaded bytes.'],
			'checkcert'       => ['sql' => "u.checkcert = 'on'", 'type' => 'bool',    'description' => 'True when the certificate is verified.'],
		],
		'default_fields' => ['id', 'display_name', 'type', 'url', 'enabled', 'result', 'http_code', 'total_time', 'lastcheck', 'triggered'],
		'default_sort'   => 'display_name',
		'children'       => [
			'log' => ['resource' => 'log', 'field' => 'url_id'],
		],
	];

	$r['log'] = [
		'title'       => 'Web Service Check Log',
		'description' => 'Result history of web service checks.',
		'realm'       => $realm,
		'from'        => 'plugin_webseer_urls_log AS l
			LEFT JOIN plugin_webseer_urls AS u
			ON u.id = l.url_id',
		'id'          => 'l.id',
		'cost'        => 2,
		'fields'      => [
			'id'              => ['sql' => 'l.id',              'type' => 'int',      'description' => 'Log id.'],
			'url_id'          => ['sql' => 'l.url_id',          'type' => 'int',      'description' => 'Check id.', 'link' => 'plugins/webseer/urls'],
			'display_name'    => ['sql' => 'u.display_name',    'type' => 'string',   'description' => 'Check name.', 'search' => true],
			'lastcheck'       => ['sql' => 'l.lastcheck',       'type' => 'datetime', 'description' => 'Run time.'],
			'result'          => ['sql' => 'l.result',          'type' => 'int',      'description' => 'Result: 1 up, 0 down.', 'enum' => [0, 1]],
			'http_code'       => ['sql' => 'l.http_code',       'type' => 'int',      'description' => 'HTTP status code.'],
			'error'           => ['sql' => 'l.error',           'type' => 'string',   'description' => 'Error.'],
			'total_time'      => ['sql' => 'l.total_time',      'type' => 'float',    'description' => 'Total time, seconds.'],
			'namelookup_time' => ['sql' => 'l.namelookup_time', 'type' => 'float',    'description' => 'DNS lookup time, seconds.'],
			'connect_time'    => ['sql' => 'l.connect_time',    'type' => 'float',    'description' => 'Connect time, seconds.'],
			'redirect_time'   => ['sql' => 'l.redirect_time',   'type' => 'float',    'description' => 'Redirect time, seconds.'],
			'redirect_count'  => ['sql' => 'l.redirect_count',  'type' => 'int',      'description' => 'Redirects followed.'],
			'size_download'   => ['sql' => 'l.size_download',   'type' => 'int',      'description' => 'Downloaded bytes.'],
			'speed_download'  => ['sql' => 'l.speed_download',  'type' => 'int',      'description' => 'Download speed, bytes per second.'],
		],
		'default_sort' => '-lastcheck',
	];

	return [
		'tag'       => 'Webseer',
		'resources' => $r,
	];
}
