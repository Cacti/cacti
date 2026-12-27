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
 * Built-in resources for the thold plugin. Notification commands, e-mail
 * addresses, e-mail bodies and trigger commands are never published.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_thold() : array {
	$view  = ['thold_graph.php', 'thold.php'];
	$type  = "CASE td.thold_type WHEN 0 THEN 'high_low' WHEN 1 THEN 'baseline' WHEN 2 THEN 'time_based' ELSE 'unknown' END";
	// a baseline threshold keeps its alert in bl_alert, which may be stale in one that was changed to another type
	$state = "CASE CASE td.thold_type WHEN 1 THEN td.bl_alert ELSE td.thold_alert END WHEN 2 THEN 'high' WHEN 1 THEN 'low' ELSE 'normal' END";

	// the condition thold itself uses to pick the thresholds to check
	$enabled = "td.thold_per_enabled = 'on' AND (td.thold_template_id = 0 OR td.template_enabled <> 'on' OR td.thold_enabled = 'on')";

	$status = "CASE tl.status WHEN 0 THEN 'restoral' WHEN 1 THEN 'trigger_alert' WHEN 2 THEN 'alert_retrigger' WHEN 3 THEN 'notify_warning' WHEN 4 THEN 'notify_alert' WHEN 5 THEN 'notify_restoral' WHEN 6 THEN 'trigger_warning' WHEN 7 THEN 'restoral_to_warning' WHEN 8 THEN 'warning_retrigger' WHEN 99 THEN 'acknowledged' ELSE 'unknown' END";

	$r = [];

	$r['thresholds'] = [
		'title'       => 'Thresholds',
		'description' => 'Thresholds and their current state. Row permissions follow the graph the threshold belongs to.',
		'realm'       => $view,
		'from'        => rest_api_builtin_device_join('thold_data', 'td', 'LEFT'),
		'id'          => 'td.id',
		'acl'         => ['graph' => 'td.local_graph_id'],
		'fields'      => [
			'id'                 => ['sql' => 'td.id',                     'type' => 'int',      'description' => 'Threshold id.'],
			'name'               => ['sql' => 'td.name_cache',             'type' => 'string',   'description' => 'Threshold name with variables substituted.', 'search' => true],
			'enabled'            => ['sql' => $enabled,                    'type' => 'bool',     'description' => 'True when the threshold is enabled, by itself and by the template it follows.'],
			...rest_api_builtin_device_fields('td'),
			'local_graph_id'     => ['sql' => 'td.local_graph_id',         'type' => 'int',      'description' => 'Graph id.', 'link' => 'graphs'],
			'local_data_id'      => ['sql' => 'td.local_data_id',          'type' => 'int',      'description' => 'Data source id.', 'link' => 'dataSources'],
			'graph_template_id'  => ['sql' => 'td.graph_template_id',      'type' => 'int',      'description' => 'Graph template id.', 'link' => 'graphTemplates'],
			'data_template_id'   => ['sql' => 'td.data_template_id',       'type' => 'int',      'description' => 'Data template id.', 'link' => 'dataTemplates'],
			'data_source_name'   => ['sql' => 'td.data_source_name',       'type' => 'string',   'description' => 'RRD data source name.'],
			'thold_template_id'  => ['sql' => 'td.thold_template_id',      'type' => 'int',      'description' => 'Threshold template id (0 when not templated).', 'link' => 'plugins/thold/templates'],
			'template_enabled'   => ['sql' => "td.template_enabled = 'on'", 'type' => 'bool',    'description' => 'True when the threshold follows its template.'],
			'thold_type'         => ['sql' => 'td.thold_type',             'type' => 'int',      'description' => 'Type code: 0 high/low, 1 baseline deviation, 2 time based.', 'enum' => [0, 1, 2]],
			'type_text'          => ['sql' => $type,                       'type' => 'string',   'description' => 'Type as text.', 'enum' => ['high_low', 'baseline', 'time_based'], 'ops' => ['eq', 'in']],
			'thold_hi'           => ['sql' => 'td.thold_hi',               'type' => 'string',   'description' => 'High alert threshold (blank when unset).'],
			'thold_low'          => ['sql' => 'td.thold_low',              'type' => 'string',   'description' => 'Low alert threshold (blank when unset).'],
			'thold_fail_trigger' => ['sql' => 'td.thold_fail_trigger',     'type' => 'int',      'description' => 'Breaches needed before alerting.'],
			'thold_fail_count'   => ['sql' => 'td.thold_fail_count',       'type' => 'int',      'description' => 'Current consecutive breaches.'],
			'warning_hi'         => ['sql' => 'td.thold_warning_hi',       'type' => 'string',   'description' => 'High warning threshold.'],
			'warning_low'        => ['sql' => 'td.thold_warning_low',      'type' => 'string',   'description' => 'Low warning threshold.'],
			'time_hi'            => ['sql' => 'td.time_hi',                'type' => 'string',   'description' => 'Time based high threshold.'],
			'time_low'           => ['sql' => 'td.time_low',               'type' => 'string',   'description' => 'Time based low threshold.'],
			'time_fail_trigger'  => ['sql' => 'td.time_fail_trigger',      'type' => 'int',      'description' => 'Time based breaches needed.'],
			'time_fail_length'   => ['sql' => 'td.time_fail_length',       'type' => 'int',      'description' => 'Time based window length.'],
			'thold_alert'        => ['sql' => 'td.thold_alert',            'type' => 'int',      'description' => 'Alert state code: 0 normal, 1 low, 2 high.', 'enum' => [0, 1, 2]],
			'state'              => ['sql' => $state,                      'type' => 'string',   'description' => 'Alert state as text.', 'enum' => ['normal', 'low', 'high'], 'ops' => ['eq', 'in']],
			'bl_alert'           => ['sql' => 'td.bl_alert',               'type' => 'int',      'description' => 'Baseline alert state.'],
			'bl_fail_count'      => ['sql' => 'td.bl_fail_count',          'type' => 'int',      'description' => 'Baseline consecutive breaches.'],
			'lastread'           => ['sql' => 'td.lastread',               'type' => 'string',   'description' => 'Last value read.'],
			'oldvalue'           => ['sql' => 'td.oldvalue',               'type' => 'string',   'description' => 'Previous value.'],
			'lasttime'           => ['sql' => 'td.lasttime',               'type' => 'datetime', 'description' => 'Time of the last reading.'],
			'lastchanged'        => ['sql' => 'td.lastchanged',            'type' => 'datetime', 'description' => 'Time the state last changed.'],
			'repeat_alert'       => ['sql' => 'td.repeat_alert',           'type' => 'int',      'description' => 'Re-alert cycle in polling intervals.'],
			'acknowledged'       => ['sql' => "td.acknowledgment <> 'on'", 'type' => 'bool',     'description' => 'False while an alert waits for someone to acknowledge it, true otherwise.'],
			'exempt'             => ['sql' => "td.exempt = 'on'",          'type' => 'bool',     'description' => 'True when the threshold is not checked on weekends.'],
			'notify_alert'       => ['sql' => 'td.notify_alert',           'type' => 'int',      'description' => 'Alert notification list id.', 'link' => 'plugins/thold/notificationLists'],
			'notify_warning'     => ['sql' => 'td.notify_warning',         'type' => 'int',      'description' => 'Warning notification list id.', 'link' => 'plugins/thold/notificationLists'],
			'data_type'          => ['sql' => 'td.data_type',              'type' => 'int',      'description' => 'Data manipulation: 0 exact, 1 CDEF, 2 percentage, 3 RPN expression, 4 upper and lower bytes.'],
			'cdef'               => ['sql' => 'td.cdef',                   'type' => 'int',      'description' => 'CDEF id when data_type is 1.'],
			'percent_ds'         => ['sql' => 'td.percent_ds',             'type' => 'string',   'description' => 'Data source used for percentages.'],
			'expression'         => ['sql' => 'td.expression',             'type' => 'string',   'description' => 'RPN expression when data_type is 3.'],
			'units_suffix'       => ['sql' => 'td.units_suffix',           'type' => 'string',   'description' => 'Units suffix.'],
			'decimals'           => ['sql' => 'td.decimals',               'type' => 'int',      'description' => 'Decimal places.'],
			'external_id'        => ['sql' => 'td.external_id',            'type' => 'string',   'description' => 'External id.'],
			'notes'              => ['sql' => 'td.notes',                  'type' => 'string',   'description' => 'Notes. Requires the Configure Thresholds realm.', 'realm' => ['thold.php'], 'ops' => []],
		],
		'default_fields' => ['id', 'name', 'enabled', 'host_id', 'device', 'local_graph_id', 'type_text', 'thold_hi', 'thold_low', 'lastread', 'state', 'lasttime'],
		'default_sort'   => 'name',
		'children'       => [
			'log' => ['resource' => 'log', 'field' => 'threshold_id'],
		],
	];

	$r['log'] = [
		'title'       => 'Threshold Log',
		'description' => 'Threshold breach, notification and restoral history. Row permissions follow the graph the threshold belongs to.',
		'realm'       => $view,
		'from'        => rest_api_builtin_device_join('plugin_thold_log', 'tl', 'LEFT'),
		'id'          => 'tl.id',
		'acl'         => ['graph' => 'tl.local_graph_id'],
		'cost'        => 2,
		'fields'      => [
			'id'              => ['sql' => 'tl.id',                  'type' => 'int',      'description' => 'Log entry id.'],
			'time'            => ['sql' => 'FROM_UNIXTIME(tl.time)', 'type' => 'datetime', 'description' => 'Event time.'],
			...rest_api_builtin_device_fields('tl'),
			'local_graph_id'  => ['sql' => 'tl.local_graph_id',      'type' => 'int',      'description' => 'Graph id.', 'link' => 'graphs'],
			'threshold_id'    => ['sql' => 'tl.threshold_id',        'type' => 'int',      'description' => 'Threshold id.', 'link' => 'plugins/thold/thresholds'],
			'threshold_value' => ['sql' => 'tl.threshold_value',     'type' => 'string',   'description' => 'Threshold value that was crossed.'],
			'current'         => ['sql' => 'tl.current',             'type' => 'string',   'description' => 'Measured value.'],
			'status'          => ['sql' => 'tl.status',              'type' => 'int',      'description' => 'Status code (thold ST_* constants, 99 acknowledged).', 'enum' => [0, 1, 2, 3, 4, 5, 6, 7, 8, 99]],
			'status_text'     => ['sql' => $status,                  'type' => 'string',   'description' => 'Status as text.', 'ops' => ['eq', 'in']],
			'type'            => ['sql' => 'tl.type',                'type' => 'int',      'description' => 'Threshold type code, 99 for an acknowledgment.'],
			'description'     => ['sql' => 'tl.description',         'type' => 'string',   'description' => 'Event description.', 'search' => true],
		],
		'default_sort' => '-time',
	];

	$r['templates'] = [
		'title'       => 'Threshold Templates',
		'description' => 'Threshold templates.',
		'realm'       => ['thold_templates.php', 'thold.php'],
		'from'        => 'thold_template AS tt',
		'id'          => 'tt.id',
		'fields'      => [
			'id'                   => ['sql' => 'tt.id',                   'type' => 'int',    'description' => 'Template id.'],
			'name'                 => ['sql' => 'tt.name',                 'type' => 'string', 'description' => 'Template name.', 'search' => true],
			'suggested_name'       => ['sql' => 'tt.suggested_name',       'type' => 'string', 'description' => 'Name pattern for thresholds created from the template.'],
			'enabled'              => ['sql' => "tt.thold_enabled = 'on'", 'type' => 'bool',   'description' => 'True when thresholds from the template are enabled.'],
			'data_template_id'     => ['sql' => 'tt.data_template_id',     'type' => 'int',    'description' => 'Data template id.', 'link' => 'dataTemplates'],
			'data_template_name'   => ['sql' => 'tt.data_template_name',   'type' => 'string', 'description' => 'Data template name.'],
			'data_source_name'     => ['sql' => 'tt.data_source_name',     'type' => 'string', 'description' => 'RRD data source name.'],
			'data_source_friendly' => ['sql' => 'tt.data_source_friendly', 'type' => 'string', 'description' => 'Data source display name.'],
			'thold_type'           => ['sql' => 'tt.thold_type',           'type' => 'int',    'description' => 'Type code: 0 high/low, 1 baseline deviation, 2 time based.', 'enum' => [0, 1, 2]],
			'thold_hi'             => ['sql' => 'tt.thold_hi',             'type' => 'string', 'description' => 'High alert threshold.'],
			'thold_low'            => ['sql' => 'tt.thold_low',            'type' => 'string', 'description' => 'Low alert threshold.'],
			'thold_fail_trigger'   => ['sql' => 'tt.thold_fail_trigger',   'type' => 'int',    'description' => 'Breaches needed before alerting.'],
			'warning_hi'           => ['sql' => 'tt.thold_warning_hi',     'type' => 'string', 'description' => 'High warning threshold.'],
			'warning_low'          => ['sql' => 'tt.thold_warning_low',    'type' => 'string', 'description' => 'Low warning threshold.'],
			'repeat_alert'         => ['sql' => 'tt.repeat_alert',         'type' => 'int',    'description' => 'Re-alert cycle.'],
			'notify_alert'         => ['sql' => 'tt.notify_alert',         'type' => 'int',    'description' => 'Alert notification list id.'],
			'notify_warning'       => ['sql' => 'tt.notify_warning',       'type' => 'int',    'description' => 'Warning notification list id.'],
			'data_type'            => ['sql' => 'tt.data_type',            'type' => 'int',    'description' => 'Data manipulation code.'],
			'units_suffix'         => ['sql' => 'tt.units_suffix',         'type' => 'string', 'description' => 'Units suffix.'],
			'external_id'          => ['sql' => 'tt.external_id',          'type' => 'string', 'description' => 'External id.'],
			'notes'                => ['sql' => 'tt.notes',                'type' => 'string', 'description' => 'Notes.', 'ops' => []],
		],
		'default_fields' => ['id', 'name', 'enabled', 'data_template_name', 'data_source_name', 'thold_type', 'thold_hi', 'thold_low'],
		'default_sort'   => 'name',
	];

	$r['notificationLists'] = [
		'title'       => 'Notification Lists',
		'description' => 'Notification lists. Member e-mail addresses are not published.',
		'realm'       => ['notify_lists.php'],
		'from'        => 'plugin_notification_lists AS nl',
		'id'          => 'nl.id',
		'fields'      => [
			'id'          => ['sql' => 'nl.id',             'type' => 'int',    'description' => 'List id.'],
			'name'        => ['sql' => 'nl.name',           'type' => 'string', 'description' => 'List name.', 'search' => true],
			'enabled'     => ['sql' => "nl.enabled = 'on'", 'type' => 'bool',   'description' => 'True when enabled.'],
			'description' => ['sql' => 'nl.description',    'type' => 'string', 'description' => 'Description.'],
		],
		'default_sort' => 'name',
	];

	return [
		'tag'       => 'Thold',
		'resources' => $r,
	];
}
