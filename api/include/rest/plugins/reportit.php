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
 * Built-in resources for the reportit plugin. Callers see public reports
 * and their own; holders of the Manage Reports realm see all. E-mail
 * settings are never published.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_reportit() : array {
	$r = [];

	$r['reports'] = [
		'title'        => 'Reports',
		'description'  => 'ReportIt reports with their schedule and last run.',
		'realm'        => ['view.php', 'reportit.php'],
		'from'         => 'plugin_reportit_reports AS rr
			LEFT JOIN plugin_reportit_templates AS rt
			ON rt.id = rr.template_id
			LEFT JOIN user_auth AS ua
			ON ua.id = rr.user_id',
		'id'           => 'rr.id',
		'acl_callback' => 'rest_api_builtin_reportit_acl',
		'fields'       => [
			'id'              => ['sql' => 'rr.id',                'type' => 'int',      'description' => 'Report id.'],
			'name'            => ['sql' => 'rr.name',              'type' => 'string',   'description' => 'Report name.', 'search' => true],
			'enabled'         => ['sql' => "rr.enabled = 'on'",    'type' => 'bool',     'description' => 'True when scheduled.'],
			'public'          => ['sql' => "rr.public = 'on'",     'type' => 'bool',     'description' => 'True when visible to every report viewer.'],
			'owner'           => ['sql' => 'ua.username',          'type' => 'string',   'description' => 'Owner.'],
			'template_id'     => ['sql' => 'rr.template_id',       'type' => 'int',      'description' => 'Report template id.', 'link' => 'plugins/reportit/templates'],
			'template'        => ['sql' => 'rt.description',       'type' => 'string',   'description' => 'Report template.'],
			'site_id'         => ['sql' => 'rr.site_id',           'type' => 'int',      'description' => 'Site filter.', 'link' => 'sites'],
			'preset_timespan' => ['sql' => 'rr.preset_timespan',   'type' => 'string',   'description' => 'Reporting period.'],
			'start_date'      => ['sql' => 'rr.start_date',        'type' => 'string',   'description' => 'Fixed period start.'],
			'end_date'        => ['sql' => 'rr.end_date',          'type' => 'string',   'description' => 'Fixed period end.'],
			'sliding'         => ['sql' => "rr.sliding = 'on'",    'type' => 'bool',     'description' => 'True for a sliding period.'],
			'state'           => ['sql' => 'rr.state',             'type' => 'int',      'description' => 'Run state.'],
			'next_start'      => ['sql' => 'rr.next_start',        'type' => 'datetime', 'description' => 'Next run.'],
			'last_started'    => ['sql' => 'rr.last_started',      'type' => 'datetime', 'description' => 'Last run.'],
			'last_runtime'    => ['sql' => 'rr.last_runtime',      'type' => 'float',    'description' => 'Last run time, seconds.'],
			'last_status'     => ['sql' => 'rr.last_status',       'type' => 'string',   'description' => 'Last run status.'],
		],
		'default_fields' => ['id', 'name', 'enabled', 'public', 'owner', 'template', 'preset_timespan', 'last_started', 'last_status'],
		'default_sort'   => 'name',
	];

	$r['templates'] = [
		'title'       => 'Report Templates',
		'description' => 'ReportIt report templates.',
		'realm'       => ['templates.php', 'reportit.php'],
		'from'        => 'plugin_reportit_templates AS rt',
		'id'          => 'rt.id',
		'fields'      => [
			'id'               => ['sql' => 'rt.id',               'type' => 'int',    'description' => 'Template id.'],
			'name'             => ['sql' => 'rt.name',             'type' => 'string', 'description' => 'Template name.', 'search' => true],
			'description'      => ['sql' => 'rt.description',      'type' => 'string', 'description' => 'Description.', 'search' => true],
			'enabled'          => ['sql' => "rt.enabled = 'on'",   'type' => 'bool',   'description' => 'True when enabled.'],
			'locked'           => ['sql' => "rt.locked = 'on'",    'type' => 'bool',   'description' => 'True when locked.'],
			'data_template_id' => ['sql' => 'rt.data_template_id', 'type' => 'int',    'description' => 'Data template id.', 'link' => 'dataTemplates'],
			'author'           => ['sql' => 'rt.author',           'type' => 'string', 'description' => 'Author.'],
			'version'          => ['sql' => 'rt.version',          'type' => 'string', 'description' => 'Version.'],
		],
		'default_sort' => 'description',
	];

	return [
		'tag'       => 'ReportIt',
		'resources' => $r,
	];
}

/**
 * Public reports and the caller's own, or everything for report managers.
 *
 * @param int $user_id Caller.
 *
 * @return string
 */
function rest_api_builtin_reportit_acl(int $user_id) : string {
	if (rest_api_user_has_realm($user_id, ['templates.php'])) {
		return '1 = 1';
	}

	return "rr.public = 'on' OR rr.user_id = " . (int) $user_id;
}
