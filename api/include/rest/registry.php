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
 * Core resources. Every column that can leave the API is listed here
 * explicitly; nothing is ever selected with *.
 *
 * @return array<string,array<string,mixed>>
 */
function rest_api_core_resources() : array {
	$r = [];

	$device_status = "CASE h.status WHEN 0 THEN 'unknown' WHEN 1 THEN 'down' WHEN 2 THEN 'recovering' WHEN 3 THEN 'up' ELSE 'unknown' END";

	$r['devices'] = [
		'title'       => 'Devices',
		'schema'      => 'Device',
		'description' => 'Monitored devices (hosts). SNMP credentials are never exposed.',
		'realm'       => ['host.php', 'graph_view.php'],
		'from'        => 'host AS h
			LEFT JOIN sites AS s
			ON s.id = h.site_id
			LEFT JOIN host_template AS ht
			ON ht.id = h.host_template_id
			LEFT JOIN poller AS p
			ON p.id = h.poller_id',
		'where'       => "h.deleted = ''",
		'id'          => 'h.id',
		'acl'         => ['device' => 'h.id'],
		'fields'      => [
			'id'                 => ['sql' => 'h.id',                     'type' => 'int',      'description' => 'Device id.'],
			'description'        => ['sql' => 'h.description',            'type' => 'string',   'description' => 'Device description (display name).', 'search' => true],
			'hostname'           => ['sql' => 'h.hostname',               'type' => 'string',   'description' => 'Hostname or IP address used for polling.', 'search' => true],
			'status'             => ['sql' => 'h.status',                 'type' => 'int',      'description' => 'Status code: 0 unknown, 1 down, 2 recovering, 3 up.', 'enum' => [0, 1, 2, 3]],
			'status_text'        => ['sql' => $device_status,             'type' => 'string',   'description' => 'Status as text.', 'enum' => ['unknown', 'down', 'recovering', 'up'], 'ops' => ['eq', 'in']],
			'disabled'           => ['sql' => "h.disabled = 'on'",        'type' => 'bool',     'description' => 'True when polling is disabled.'],
			'site_id'            => ['sql' => 'h.site_id',                'type' => 'int',      'description' => 'Site id.', 'link' => 'sites'],
			'site'               => ['sql' => 's.name',                   'type' => 'string',   'description' => 'Site name.'],
			'location'           => ['sql' => 'h.location',               'type' => 'string',   'description' => 'Location within the site.'],
			'host_template_id'   => ['sql' => 'h.host_template_id',       'type' => 'int',      'description' => 'Device template id.', 'link' => 'deviceTemplates'],
			'host_template'      => ['sql' => 'ht.name',                  'type' => 'string',   'description' => 'Device template name.'],
			'poller_id'          => ['sql' => 'h.poller_id',              'type' => 'int',      'description' => 'Data collector id.', 'link' => 'pollers'],
			'poller'             => ['sql' => 'p.name',                   'type' => 'string',   'description' => 'Data collector name.'],
			'external_id'        => ['sql' => 'h.external_id',            'type' => 'string',   'description' => 'External (CMDB) id.'],
			'availability'       => ['sql' => 'h.availability',           'type' => 'float',    'description' => 'Availability percentage.'],
			'availability_method'=> ['sql' => 'h.availability_method',    'type' => 'int',      'description' => 'Availability detection method code.'],
			'cur_time'           => ['sql' => 'h.cur_time',               'type' => 'float',    'description' => 'Last ping/SNMP response time in ms.'],
			'avg_time'           => ['sql' => 'h.avg_time',               'type' => 'float',    'description' => 'Average response time in ms.'],
			'min_time'           => ['sql' => 'h.min_time',               'type' => 'float',    'description' => 'Minimum response time in ms.'],
			'max_time'           => ['sql' => 'h.max_time',               'type' => 'float',    'description' => 'Maximum response time in ms.'],
			'polling_time'       => ['sql' => 'h.polling_time',           'type' => 'float',    'description' => 'Time spent polling the device, seconds.'],
			'total_polls'        => ['sql' => 'h.total_polls',            'type' => 'int',      'description' => 'Total polls.'],
			'failed_polls'       => ['sql' => 'h.failed_polls',           'type' => 'int',      'description' => 'Failed polls.'],
			'status_event_count' => ['sql' => 'h.status_event_count',     'type' => 'int',      'description' => 'Consecutive status events.'],
			'status_fail_date'   => ['sql' => 'h.status_fail_date',       'type' => 'datetime', 'description' => 'Last failure time.'],
			'status_rec_date'    => ['sql' => 'h.status_rec_date',        'type' => 'datetime', 'description' => 'Last recovery time.'],
			'status_last_error'  => ['sql' => 'h.status_last_error',      'type' => 'string',   'description' => 'Last polling error.', 'realm' => ['host.php']],
			'snmp_version'       => ['sql' => 'h.snmp_version',           'type' => 'int',      'description' => 'SNMP version (0 none, 1, 2, 3). Credentials are not exposed.'],
			'snmp_port'          => ['sql' => 'h.snmp_port',              'type' => 'int',      'description' => 'SNMP port.'],
			'snmp_sysName'       => ['sql' => 'h.snmp_sysName',           'type' => 'string',   'description' => 'SNMP sysName.', 'search' => true],
			'snmp_sysDescr'      => ['sql' => 'h.snmp_sysDescr',          'type' => 'string',   'description' => 'SNMP sysDescr.'],
			'snmp_sysLocation'   => ['sql' => 'h.snmp_sysLocation',       'type' => 'string',   'description' => 'SNMP sysLocation.'],
			'snmp_sysContact'    => ['sql' => 'h.snmp_sysContact',        'type' => 'string',   'description' => 'SNMP sysContact.'],
			'snmp_sysObjectID'   => ['sql' => 'h.snmp_sysObjectID',       'type' => 'string',   'description' => 'SNMP sysObjectID.'],
			'snmp_sysUpTime'     => ['sql' => 'h.snmp_sysUpTimeInstance', 'type' => 'int',      'description' => 'SNMP sysUpTime in hundredths of a second.'],
			'notes'              => ['sql' => 'h.notes',                  'type' => 'string',   'description' => 'Free text notes. Requires the Devices realm.', 'realm' => ['host.php'], 'ops' => []],
			'last_updated'       => ['sql' => 'h.last_updated',           'type' => 'datetime', 'description' => 'Last time the row changed.'],
		],
		'default_fields' => ['id', 'description', 'hostname', 'status', 'status_text', 'disabled', 'site_id', 'host_template_id', 'availability'],
		'default_sort'   => 'description',
		'children'       => [
			'graphs'       => ['resource' => 'graphs',       'field' => 'host_id'],
			'dataSources'  => ['resource' => 'dataSources', 'field' => 'host_id'],
			'treeItems'    => ['resource' => 'treeItems',   'field' => 'host_id'],
		],
	];

	$r['sites'] = [
		'title'       => 'Sites',
		'schema'      => 'Site',
		'description' => 'Physical or logical sites that group devices.',
		'realm'       => ['sites.php', 'graph_view.php'],
		'from'        => 'sites AS s',
		'id'          => 's.id',
		'acl'         => ['site' => 's.id'],
		'fields'      => [
			'id'           => ['sql' => 's.id',           'type' => 'int',    'description' => 'Site id.'],
			'name'         => ['sql' => 's.name',         'type' => 'string', 'description' => 'Site name.', 'search' => true],
			'address1'     => ['sql' => 's.address1',     'type' => 'string', 'description' => 'Address line 1.'],
			'address2'     => ['sql' => 's.address2',     'type' => 'string', 'description' => 'Address line 2.'],
			'city'         => ['sql' => 's.city',         'type' => 'string', 'description' => 'City.', 'search' => true],
			'state'        => ['sql' => 's.state',        'type' => 'string', 'description' => 'State or region.'],
			'postal_code'  => ['sql' => 's.postal_code',  'type' => 'string', 'description' => 'Postal code.'],
			'country'      => ['sql' => 's.country',      'type' => 'string', 'description' => 'Country.'],
			'timezone'     => ['sql' => 's.timezone',     'type' => 'string', 'description' => 'Time zone.'],
			'latitude'     => ['sql' => 's.latitude',     'type' => 'float',  'description' => 'Latitude.'],
			'longitude'    => ['sql' => 's.longitude',    'type' => 'float',  'description' => 'Longitude.'],
			'alternate_id' => ['sql' => 's.alternate_id', 'type' => 'string', 'description' => 'Alternate (external) id.'],
			'notes'        => ['sql' => 's.notes',        'type' => 'string', 'description' => 'Notes. Requires the Sites realm.', 'realm' => ['sites.php'], 'ops' => []],
		],
		'default_fields' => ['id', 'name', 'city', 'state', 'country'],
		'default_sort'   => 'name',
		'children'       => [
			'devices' => ['resource' => 'devices', 'field' => 'site_id'],
		],
	];

	$r['deviceTemplates'] = [
		'title'       => 'Device Templates',
		'schema'      => 'DeviceTemplate',
		'description' => 'Device templates.',
		'realm'       => ['host_templates.php', 'host.php', 'graph_view.php'],
		'from'        => 'host_template AS ht',
		'id'          => 'ht.id',
		'fields'      => [
			'id'    => ['sql' => 'ht.id',    'type' => 'int',    'description' => 'Template id.'],
			'name'  => ['sql' => 'ht.name',  'type' => 'string', 'description' => 'Template name.', 'search' => true],
			'class' => ['sql' => 'ht.class', 'type' => 'string', 'description' => 'Device class.'],
		],
		'default_fields' => ['id', 'name', 'class'],
		'default_sort'   => 'name',
		'children'       => [
			'devices' => ['resource' => 'devices', 'field' => 'host_template_id'],
		],
	];

	$r['graphs'] = [
		'title'       => 'Graphs',
		'schema'      => 'Graph',
		'description' => 'Graphs. Use /graphs/{id}:render for a rendered image and /graphs/{id}:export for the data series.',
		'realm'       => ['graph_view.php', 'graphs.php'],
		'from'        => 'graph_local AS gl
			INNER JOIN graph_templates_graph AS gtg
			ON gtg.local_graph_id = gl.id
			LEFT JOIN graph_templates AS gt
			ON gt.id = gl.graph_template_id
			LEFT JOIN host AS h
			ON h.id = gl.host_id',
		'id'          => 'gl.id',
		'acl'         => ['graph' => 'gl.id'],
		'fields'      => [
			'id'                => ['sql' => 'gl.id',                'type' => 'int',    'description' => 'Graph id (local_graph_id).'],
			'title'             => ['sql' => 'gtg.title_cache',      'type' => 'string', 'description' => 'Graph title.', 'search' => true],
			'host_id'           => ['sql' => 'gl.host_id',           'type' => 'int',    'description' => 'Device id, 0 when not tied to a device.', 'link' => 'devices'],
			'device'            => ['sql' => 'h.description',        'type' => 'string', 'description' => 'Device description.', 'search' => true],
			'graph_template_id' => ['sql' => 'gl.graph_template_id', 'type' => 'int',    'description' => 'Graph template id.', 'link' => 'graphTemplates'],
			'graph_template'    => ['sql' => 'gt.name',              'type' => 'string', 'description' => 'Graph template name.'],
			'snmp_query_id'     => ['sql' => 'gl.snmp_query_id',     'type' => 'int',    'description' => 'Data query id, 0 when not query based.', 'link' => 'dataQueries'],
			'snmp_index'        => ['sql' => 'gl.snmp_index',        'type' => 'string', 'description' => 'Data query index.'],
			'width'             => ['sql' => 'gtg.width',            'type' => 'int',    'description' => 'Default width in pixels.'],
			'height'            => ['sql' => 'gtg.height',           'type' => 'int',    'description' => 'Default height in pixels.'],
			'vertical_label'    => ['sql' => 'gtg.vertical_label',   'type' => 'string', 'description' => 'Vertical axis label.'],
		],
		'default_fields' => ['id', 'title', 'host_id', 'device', 'graph_template_id'],
		'default_sort'   => 'title',
	];

	$r['graphTemplates'] = [
		'title'       => 'Graph Templates',
		'schema'      => 'GraphTemplate',
		'description' => 'Graph templates.',
		'realm'       => ['graph_templates.php', 'graphs.php', 'graph_view.php'],
		'from'        => 'graph_templates AS gt',
		'id'          => 'gt.id',
		'fields'      => [
			'id'       => ['sql' => 'gt.id',              'type' => 'int',    'description' => 'Template id.'],
			'name'     => ['sql' => 'gt.name',            'type' => 'string', 'description' => 'Template name.', 'search' => true],
			'multiple' => ['sql' => "gt.multiple = 'on'", 'type' => 'bool',   'description' => 'True when a device may have several graphs from this template.'],
		],
		'default_fields' => ['id', 'name'],
		'default_sort'   => 'name',
		'children'       => [
			'graphs' => ['resource' => 'graphs', 'field' => 'graph_template_id'],
		],
	];

	$r['dataSources'] = [
		'title'       => 'Data Sources',
		'schema'      => 'DataSource',
		'description' => 'Data sources (RRD files). Data input values are never exposed.',
		'realm'       => ['data_sources.php'],
		'from'        => 'data_local AS dl
			INNER JOIN data_template_data AS dtd
			ON dtd.local_data_id = dl.id
			LEFT JOIN data_template AS dt
			ON dt.id = dl.data_template_id
			LEFT JOIN host AS h
			ON h.id = dl.host_id
			LEFT JOIN data_source_profiles AS dsp
			ON dsp.id = dtd.data_source_profile_id',
		'id'          => 'dl.id',
		'acl'         => ['device' => 'dl.host_id', 'device_allow_zero' => true],
		'fields'      => [
			'id'                     => ['sql' => 'dl.id',                      'type' => 'int',    'description' => 'Data source id (local_data_id).'],
			'name'                   => ['sql' => 'dtd.name_cache',             'type' => 'string', 'description' => 'Data source name.', 'search' => true],
			'host_id'                => ['sql' => 'dl.host_id',                 'type' => 'int',    'description' => 'Device id.', 'link' => 'devices'],
			'device'                 => ['sql' => 'h.description',              'type' => 'string', 'description' => 'Device description.'],
			'data_template_id'       => ['sql' => 'dl.data_template_id',        'type' => 'int',    'description' => 'Data template id.', 'link' => 'dataTemplates'],
			'data_template'          => ['sql' => 'dt.name',                    'type' => 'string', 'description' => 'Data template name.'],
			'snmp_query_id'          => ['sql' => 'dl.snmp_query_id',           'type' => 'int',    'description' => 'Data query id.', 'link' => 'dataQueries'],
			'snmp_index'             => ['sql' => 'dl.snmp_index',              'type' => 'string', 'description' => 'Data query index.'],
			'active'                 => ['sql' => "dtd.active = 'on'",          'type' => 'bool',   'description' => 'True when the data source is polled.'],
			'orphan'                 => ['sql' => 'dl.orphan = 1',              'type' => 'bool',   'description' => 'True when no graph uses the data source.'],
			'rrd_step'               => ['sql' => 'dtd.rrd_step',               'type' => 'int',    'description' => 'Polling step in seconds.'],
			'data_source_profile_id' => ['sql' => 'dtd.data_source_profile_id', 'type' => 'int',    'description' => 'Data source profile id.', 'link' => 'dataSourceProfiles'],
			'data_source_profile'    => ['sql' => 'dsp.name',                   'type' => 'string', 'description' => 'Data source profile name.'],
		],
		'default_fields' => ['id', 'name', 'host_id', 'data_template_id', 'active'],
		'default_sort'   => 'name',
		'children'       => [
			'items' => ['resource' => 'dataSourceItems', 'field' => 'data_source_id'],
		],
	];

	$ds_type = "CASE dtr.data_source_type_id WHEN 1 THEN 'GAUGE' WHEN 2 THEN 'COUNTER' WHEN 3 THEN 'DERIVE' WHEN 4 THEN 'ABSOLUTE' WHEN 5 THEN 'COMPUTE' WHEN 6 THEN 'DCOUNTER' WHEN 7 THEN 'DDERIVE' ELSE 'UNKNOWN' END";

	$r['dataSourceItems'] = [
		'title'       => 'Data Source Items',
		'schema'      => 'DataSourceItem',
		'description' => 'Individual RRD data source items (DS) inside a data source.',
		'realm'       => ['data_sources.php'],
		'from'        => 'data_template_rrd AS dtr
			INNER JOIN data_local AS dl
			ON dl.id = dtr.local_data_id',
		'where'       => 'dtr.local_data_id > 0',
		'id'          => 'dtr.id',
		'acl'         => ['device' => 'dl.host_id', 'device_allow_zero' => true],
		'fields'      => [
			'id'             => ['sql' => 'dtr.id',                  'type' => 'int',    'description' => 'Item id.'],
			'data_source_id' => ['sql' => 'dtr.local_data_id',       'type' => 'int',    'description' => 'Data source id.', 'link' => 'dataSources'],
			'name'           => ['sql' => 'dtr.data_source_name',    'type' => 'string', 'description' => 'RRD DS name.', 'search' => true],
			'type'           => ['sql' => $ds_type,                  'type' => 'string', 'description' => 'RRD DS type.', 'enum' => ['GAUGE', 'COUNTER', 'DERIVE', 'ABSOLUTE', 'COMPUTE', 'DCOUNTER', 'DDERIVE'], 'ops' => ['eq', 'in']],
			'minimum'        => ['sql' => 'dtr.rrd_minimum',         'type' => 'string', 'description' => 'Minimum value (U for unknown).', 'ops' => []],
			'maximum'        => ['sql' => 'dtr.rrd_maximum',         'type' => 'string', 'description' => 'Maximum value (U for unknown).', 'ops' => []],
			'heartbeat'      => ['sql' => 'dtr.rrd_heartbeat',       'type' => 'int',    'description' => 'Heartbeat in seconds.'],
		],
		'default_fields' => ['id', 'data_source_id', 'name', 'type', 'minimum', 'maximum'],
		'default_sort'   => 'id',
	];

	$r['dataTemplates'] = [
		'title'       => 'Data Templates',
		'schema'      => 'DataTemplate',
		'description' => 'Data source templates.',
		'realm'       => ['data_templates.php', 'data_sources.php'],
		'from'        => 'data_template AS dt',
		'id'          => 'dt.id',
		'fields'      => [
			'id'   => ['sql' => 'dt.id',   'type' => 'int',    'description' => 'Template id.'],
			'name' => ['sql' => 'dt.name', 'type' => 'string', 'description' => 'Template name.', 'search' => true],
		],
		'default_fields' => ['id', 'name'],
		'default_sort'   => 'name',
		'children'       => [
			'dataSources' => ['resource' => 'dataSources', 'field' => 'data_template_id'],
		],
	];

	$r['dataSourceProfiles'] = [
		'title'       => 'Data Source Profiles',
		'schema'      => 'DataSourceProfile',
		'description' => 'Data source profiles (step, heartbeat and retention).',
		'realm'       => ['data_source_profiles.php', 'data_sources.php'],
		'from'        => 'data_source_profiles AS dsp',
		'id'          => 'dsp.id',
		'fields'      => [
			'id'             => ['sql' => 'dsp.id',               'type' => 'int',    'description' => 'Profile id.'],
			'name'           => ['sql' => 'dsp.name',             'type' => 'string', 'description' => 'Profile name.', 'search' => true],
			'step'           => ['sql' => 'dsp.step',             'type' => 'int',    'description' => 'Step in seconds.'],
			'heartbeat'      => ['sql' => 'dsp.heartbeat',        'type' => 'int',    'description' => 'Heartbeat in seconds.'],
			'x_files_factor' => ['sql' => 'dsp.x_files_factor',   'type' => 'float',  'description' => 'RRD xff.'],
			'default'        => ['sql' => "dsp.`default` = 'on'", 'type' => 'bool',   'description' => 'True for the default profile.'],
		],
		'default_fields' => ['id', 'name', 'step', 'heartbeat', 'default'],
		'default_sort'   => 'name',
	];

	$r['dataQueries'] = [
		'title'       => 'Data Queries',
		'schema'      => 'DataQuery',
		'description' => 'Data queries (SNMP and script queries).',
		'realm'       => ['data_queries.php', 'host.php'],
		'from'        => 'snmp_query AS sq',
		'id'          => 'sq.id',
		'fields'      => [
			'id'            => ['sql' => 'sq.id',            'type' => 'int',    'description' => 'Data query id.'],
			'name'          => ['sql' => 'sq.name',          'type' => 'string', 'description' => 'Name.', 'search' => true],
			'description'   => ['sql' => 'sq.description',   'type' => 'string', 'description' => 'Description.'],
			'data_input_id' => ['sql' => 'sq.data_input_id', 'type' => 'int',    'description' => 'Data input method id.'],
		],
		'default_fields' => ['id', 'name', 'description'],
		'default_sort'   => 'name',
	];

	$r['trees'] = [
		'title'       => 'Trees',
		'schema'      => 'Tree',
		'description' => 'Graph trees the caller may view.',
		'realm'       => ['graph_view.php', 'tree.php'],
		'from'        => 'graph_tree AS gt',
		'id'          => 'gt.id',
		'acl'         => ['tree' => 'gt.id'],
		'fields'      => [
			'id'            => ['sql' => 'gt.id',            'type' => 'int',      'description' => 'Tree id.'],
			'name'          => ['sql' => 'gt.name',          'type' => 'string',   'description' => 'Tree name.', 'search' => true],
			'sequence'      => ['sql' => 'gt.sequence',      'type' => 'int',      'description' => 'Display order.'],
			'sort_type'     => ['sql' => 'gt.sort_type',     'type' => 'int',      'description' => 'Sort type code.'],
			'enabled'       => ['sql' => "gt.enabled = 'on'", 'type' => 'bool',     'description' => 'True when the tree is published.'],
			'last_modified' => ['sql' => 'gt.last_modified', 'type' => 'datetime', 'description' => 'Last modification time.'],
		],
		'default_fields' => ['id', 'name', 'sequence'],
		'default_sort'   => 'sequence',
		'children'       => [
			'items' => ['resource' => 'treeItems', 'field' => 'tree_id'],
		],
	];

	$item_type = "CASE WHEN gti.local_graph_id > 0 THEN 'graph' WHEN gti.host_id > 0 THEN 'device' WHEN gti.site_id > 0 THEN 'site' ELSE 'branch' END";

	$r['treeItems'] = [
		'title'       => 'Tree Items',
		'schema'      => 'TreeItem',
		'description' => 'Branches, devices, sites and graphs placed on graph trees.',
		'realm'       => ['graph_view.php', 'tree.php'],
		'from'        => 'graph_tree_items AS gti
			LEFT JOIN graph_templates_graph AS gtg
			ON gtg.local_graph_id = gti.local_graph_id
			AND gti.local_graph_id > 0
			LEFT JOIN host AS h
			ON h.id = gti.host_id
			LEFT JOIN sites AS s
			ON s.id = gti.site_id',
		'id'          => 'gti.id',
		'acl'         => [
			'tree'              => 'gti.graph_tree_id',
			'graph'             => 'gti.local_graph_id',
			'graph_allow_zero'  => true,
			'device'            => 'gti.host_id',
			'device_allow_zero' => true,
		],
		'fields'      => [
			'id'                 => ['sql' => 'gti.id',                 'type' => 'int',    'description' => 'Item id.'],
			'tree_id'            => ['sql' => 'gti.graph_tree_id',      'type' => 'int',    'description' => 'Tree id.', 'link' => 'trees'],
			'parent_id'          => ['sql' => 'gti.parent',             'type' => 'int',    'description' => 'Parent branch id, 0 for the tree root.'],
			'position'           => ['sql' => 'gti.position',           'type' => 'int',    'description' => 'Position within the parent.'],
			'type'               => ['sql' => $item_type,               'type' => 'string', 'description' => 'Item type.', 'enum' => ['branch', 'device', 'site', 'graph'], 'ops' => ['eq', 'in']],
			'title'              => ['sql' => "COALESCE(NULLIF(gti.title, ''), gtg.title_cache, h.description, s.name, '')", 'type' => 'string', 'description' => 'Display title.', 'search' => true],
			'local_graph_id'     => ['sql' => 'gti.local_graph_id',     'type' => 'int',    'description' => 'Graph id for graph items.', 'link' => 'graphs'],
			'host_id'            => ['sql' => 'gti.host_id',            'type' => 'int',    'description' => 'Device id for device items.', 'link' => 'devices'],
			'site_id'            => ['sql' => 'gti.site_id',            'type' => 'int',    'description' => 'Site id for site items.', 'link' => 'sites'],
			'host_grouping_type' => ['sql' => 'gti.host_grouping_type', 'type' => 'int', 'description' => 'Device grouping (1 graph template, 2 data query index).'],
			'sort_children_type' => ['sql' => 'gti.sort_children_type', 'type' => 'int', 'description' => 'Child sort type code.'],
		],
		'default_fields' => ['id', 'tree_id', 'parent_id', 'position', 'type', 'title', 'local_graph_id', 'host_id', 'site_id'],
		'default_sort'   => 'tree_id,parent_id,position',
	];

	$poller_status = "CASE p.status WHEN 0 THEN 'new' WHEN 1 THEN 'running' WHEN 2 THEN 'idle' WHEN 3 THEN 'down' WHEN 4 THEN 'disabled' WHEN 5 THEN 'recovering' WHEN 6 THEN 'heartbeat' ELSE 'unknown' END";

	$r['pollers'] = [
		'title'       => 'Data Collectors',
		'schema'      => 'Poller',
		'description' => 'Data collectors (pollers). Database connection settings are never exposed.',
		'realm'       => ['pollers.php'],
		'from'        => 'poller AS p',
		'id'          => 'p.id',
		'fields'      => [
			'id'            => ['sql' => 'p.id',                   'type' => 'int',      'description' => 'Collector id.'],
			'name'          => ['sql' => 'p.name',                 'type' => 'string',   'description' => 'Name.', 'search' => true],
			'hostname'      => ['sql' => 'p.hostname',             'type' => 'string',   'description' => 'Hostname of the collector.'],
			'status'        => ['sql' => 'p.status',               'type' => 'int',      'description' => 'Status code.'],
			'status_text'   => ['sql' => $poller_status,           'type' => 'string',   'description' => 'Status as text.', 'ops' => ['eq', 'in']],
			'disabled'      => ['sql' => "p.disabled = 'on'",      'type' => 'bool',     'description' => 'True when disabled.'],
			'timezone'      => ['sql' => 'p.timezone',             'type' => 'string',   'description' => 'Time zone.'],
			'total_time'    => ['sql' => 'p.total_time',           'type' => 'float',    'description' => 'Last cycle run time, seconds.'],
			'avg_time'      => ['sql' => 'p.avg_time',             'type' => 'float',    'description' => 'Average run time, seconds.'],
			'max_time'      => ['sql' => 'p.max_time',             'type' => 'float',    'description' => 'Maximum run time, seconds.'],
			'min_time'      => ['sql' => 'p.min_time',             'type' => 'float',    'description' => 'Minimum run time, seconds.'],
			'total_polls'   => ['sql' => 'p.total_polls',          'type' => 'int',      'description' => 'Polling cycles completed.'],
			'processes'     => ['sql' => 'p.processes',            'type' => 'int',      'description' => 'Configured processes.'],
			'threads'       => ['sql' => 'p.threads',              'type' => 'int',      'description' => 'Configured threads.'],
			'snmp'          => ['sql' => 'p.snmp',                 'type' => 'int',      'description' => 'SNMP items last cycle.'],
			'script'        => ['sql' => 'p.script',               'type' => 'int',      'description' => 'Script items last cycle.'],
			'server'        => ['sql' => 'p.server',               'type' => 'int',      'description' => 'Script server items last cycle.'],
			'last_update'   => ['sql' => 'p.last_update',          'type' => 'datetime', 'description' => 'Last status update.'],
			'last_status'   => ['sql' => 'p.last_status',          'type' => 'datetime', 'description' => 'Last heartbeat.'],
			'last_sync'     => ['sql' => 'p.last_sync',            'type' => 'datetime', 'description' => 'Last full sync.'],
			'requires_sync' => ['sql' => "p.requires_sync = 'on'", 'type' => 'bool',     'description' => 'True when a sync is pending.'],
		],
		'default_fields' => ['id', 'name', 'hostname', 'status_text', 'disabled', 'total_time', 'last_update'],
		'default_sort'   => 'id',
		'children'       => [
			'devices' => ['resource' => 'devices', 'field' => 'poller_id'],
		],
	];

	$r['aggregateGraphs'] = [
		'title'       => 'Aggregate Graphs',
		'schema'      => 'AggregateGraph',
		'description' => 'Aggregate graphs. Each has a graph id usable with /graphs/{id}:render.',
		'realm'       => ['aggregate_graphs.php', 'graph_view.php'],
		'from'        => 'aggregate_graphs AS ag
			LEFT JOIN graph_templates_graph AS gtg
			ON gtg.local_graph_id = ag.local_graph_id',
		'id'          => 'ag.id',
		'acl'         => ['graph' => 'ag.local_graph_id'],
		'fields'      => [
			'id'                    => ['sql' => 'ag.id',                    'type' => 'int',      'description' => 'Aggregate id.'],
			'local_graph_id'        => ['sql' => 'ag.local_graph_id',        'type' => 'int',      'description' => 'Graph id.', 'link' => 'graphs'],
			'title'                 => ['sql' => 'gtg.title_cache',          'type' => 'string',   'description' => 'Graph title.', 'search' => true],
			'aggregate_template_id' => ['sql' => 'ag.aggregate_template_id', 'type' => 'int',      'description' => 'Aggregate template id.'],
			'graph_template_id'     => ['sql' => 'ag.graph_template_id',     'type' => 'int',      'description' => 'Source graph template id.', 'link' => 'graphTemplates'],
			'graph_type'            => ['sql' => 'ag.graph_type',            'type' => 'int',      'description' => 'Graph type code.'],
			'total'                 => ['sql' => 'ag.total',                 'type' => 'int',      'description' => 'Totaling mode code.'],
			'order_type'            => ['sql' => 'ag.order_type',            'type' => 'int',      'description' => 'Order type code.'],
			'created'               => ['sql' => 'ag.created',               'type' => 'datetime', 'description' => 'Creation time.'],
		],
		'default_fields' => ['id', 'local_graph_id', 'title', 'graph_template_id'],
		'default_sort'   => 'title',
	];

	$plugin_status = 'CASE pc.status ' . implode(' ', array_map(function (int $code, string $text): string {
		return 'WHEN ' . $code . " THEN '" . $text . "'";
	}, array_keys(rest_api_plugin_status_names()), rest_api_plugin_status_names())) . " ELSE 'unknown' END";

	$r['plugins'] = [
		'title'       => 'Plugins',
		'schema'      => 'Plugin',
		'description' => 'Cacti plugins known to this server. The API collections a plugin publishes are under plugins/{plugin}/, as listed by /v1/. Requires the Plugin Management permission.',
		'realm'       => ['plugins.php'],
		'from'        => 'plugin_config AS pc',
		'id'          => 'pc.directory',
		'id_pattern'  => '/^[a-z0-9_]{1,64}$/',
		'fields'      => [
			'id'           => ['sql' => 'pc.directory',   'type' => 'string', 'description' => 'Plugin directory, which is also its id: plugins/thold.', 'search' => true],
			'display_name' => ['sql' => 'pc.name',        'type' => 'string', 'description' => 'Plugin name.', 'search' => true],
			'status'       => ['sql' => 'pc.status',      'type' => 'int',    'description' => 'Cacti plugin status code: 1 installed and active, 4 installed but disabled, 0 not installed; negative codes are load errors.'],
			'status_text'  => ['sql' => $plugin_status,   'type' => 'string', 'description' => 'Status as text.', 'enum' => array_values(array_unique(rest_api_plugin_status_names())), 'ops' => ['eq', 'in']],
			'enabled'      => ['sql' => 'pc.status = 1',  'type' => 'bool',   'description' => 'True when the plugin is installed and active.'],
			'version'      => ['sql' => 'pc.version',     'type' => 'string', 'description' => 'Installed version.'],
			'author'       => ['sql' => 'pc.author',      'type' => 'string', 'description' => 'Author.'],
			'homepage'     => ['sql' => 'pc.webpage',     'type' => 'string', 'description' => 'Home page.', 'ops' => []],
		],
		'default_fields' => ['id', 'display_name', 'status_text', 'enabled', 'version'],
		'default_sort'   => 'id',
	];

	$key_status = "CASE WHEN k.revoked != '' THEN 'revoked'
		WHEN k.grace_until IS NOT NULL THEN IF(k.grace_until > NOW(), 'grace', 'expired')
		WHEN k.expires IS NOT NULL AND k.expires <= NOW() THEN 'expired'
		WHEN k.expires IS NOT NULL AND k.expires <= NOW() + INTERVAL " . rest_api_setting_int('rest_api_key_reminder_days', 0, 365) . " DAY THEN 'expiring'
		ELSE 'active' END";

	$r['keys'] = [
		'title'        => 'API Keys',
		'schema'       => 'Key',
		'description'  => 'The calling account\'s own API keys, to spot keys that are expiring or unused. Secrets are never returned, only the public prefix.',
		'realm'        => ['rest_api.php'],
		'from'         => 'rest_api_keys AS k',
		'id'           => 'k.id',
		'acl_callback' => 'rest_api_acl_own_keys',
		'fields'       => [
			'id'            => ['sql' => 'k.id',                      'type' => 'int',      'description' => 'Key id.'],
			'display_name'  => ['sql' => 'k.name',                    'type' => 'string',   'description' => 'Key name.', 'search' => true],
			'prefix'        => ['sql' => "CONCAT('cacti_', k.prefix)", 'type' => 'string',   'description' => 'Public prefix that starts the key.'],
			'status'        => ['sql' => $key_status,                 'type' => 'string',   'description' => 'active, expiring (within the reminder period), grace (renewed, old key still valid), expired or revoked.', 'enum' => ['active', 'expiring', 'grace', 'expired', 'revoked'], 'ops' => ['eq', 'in']],
			'scopes'        => ['sql' => 'k.scopes',                  'type' => 'string',   'description' => 'Collections the key may read, comma separated; * for all.'],
			'allowed_cidrs' => ['sql' => 'k.allowed_cidrs',           'type' => 'string',   'description' => 'Networks the key may be used from; empty for any.', 'ops' => []],
			'created'       => ['sql' => 'k.created',                 'type' => 'datetime', 'description' => 'Creation time.'],
			'expires'       => ['sql' => 'k.expires',                 'type' => 'datetime', 'description' => 'Expiry time; null when the key does not expire.'],
			'grace_until'   => ['sql' => 'k.grace_until',             'type' => 'datetime', 'description' => 'End of the grace period of a renewed key.'],
			'last_used'     => ['sql' => 'k.last_used',               'type' => 'datetime', 'description' => 'Last successful use.'],
			'last_ip'       => ['sql' => 'k.last_ip',                 'type' => 'string',   'description' => 'Address of the last use.'],
			'use_count'     => ['sql' => 'k.use_count',               'type' => 'int',      'description' => 'Successful requests made with the key.'],
			'rotated_to'    => ['sql' => 'k.rotated_to',              'type' => 'int',      'description' => 'Id of the key that replaced this one, 0 if none.', 'link' => 'keys'],
			'revoked_at'    => ['sql' => 'k.revoked_at',              'type' => 'datetime', 'description' => 'Revocation time.'],
		],
		'default_fields' => ['id', 'display_name', 'prefix', 'status', 'expires', 'last_used'],
		'default_sort'   => 'id',
	];

	$r['operations'] = [
		'title'        => 'Operations',
		'schema'       => 'Operation',
		'description'  => 'Long-running operations (AIP-151) started through the API, such as a device reindex. Each is returned as a google.longrunning.Operation; poll it until done is true. Administrators see every operation, others their own.',
		'realm'        => ['rest_api.php'],
		'from'         => 'rest_api_operations AS o',
		'id'           => 'o.id',
		'acl_callback' => 'rest_api_acl_own_operations',
		'row_format'   => 'rest_api_operation_document_for_viewer',
		'fields'       => [
			'id'               => ['sql' => 'o.id',                  'type' => 'int',      'description' => 'Operation id.'],
			'verb'             => ['sql' => 'o.verb',                'type' => 'string',   'description' => 'What the operation does, such as device.reindex.', 'ops' => ['eq', 'in']],
			'target'           => ['sql' => 'o.target',              'type' => 'string',   'description' => 'Resource name the operation acts on, such as devices/12.'],
			'state'            => ['sql' => 'o.state',               'type' => 'string',   'description' => 'queued, running, succeeded, failed or cancelled.', 'enum' => ['queued', 'running', 'succeeded', 'failed', 'cancelled'], 'ops' => ['eq', 'in']],
			'done'             => ['sql' => "o.state IN ('succeeded', 'failed', 'cancelled')", 'type' => 'bool', 'description' => 'True once the operation has finished.'],
			'progress'         => ['sql' => 'o.progress',            'type' => 'int',      'description' => 'Progress in percent.'],
			'cancel_requested' => ['sql' => "o.cancel_requested = 'on'", 'type' => 'bool', 'description' => 'True when cancellation was requested.'],
			'created'          => ['sql' => 'o.created',             'type' => 'datetime', 'description' => 'Creation time.'],
			'started'          => ['sql' => 'o.started',             'type' => 'datetime', 'description' => 'Start time.'],
			'ended'            => ['sql' => 'o.ended',               'type' => 'datetime', 'description' => 'End time.'],
			'result'           => ['sql' => 'o.result',              'type' => 'string',   'description' => 'Response of a finished operation.', 'ops' => [], 'sort' => false],
			'error'            => ['sql' => 'o.error',               'type' => 'string',   'description' => 'Error of a failed operation.', 'ops' => [], 'sort' => false],
		],
		'default_sort' => 'id desc',
	];

	foreach ($r as $name => &$res) {
		$res['name']   = $name;
		$res['path']   = $name;
		$res['scope']  = $name;
		$res['plugin'] = '';
	}

	return $r;
}

/**
 * Core table names that plugin resources may join to, in addition to the
 * tables the plugin itself created.
 *
 * @return array<string>
 */
function rest_api_plugin_join_tables() : array {
	return ['host', 'sites', 'host_template', 'graph_local', 'graph_templates', 'graph_templates_graph', 'graph_tree', 'graph_tree_items', 'data_local', 'data_template', 'data_template_data', 'poller'];
}

/**
 * Default filter operators for a field type.
 *
 * @param string $type Field type.
 *
 * @return array<string>
 */
function rest_api_default_ops(string $type) : array {
	return match ($type) {
		'int'      => ['eq', 'ne', 'in', 'gt', 'gte', 'lt', 'lte'],
		'float'    => ['eq', 'gt', 'gte', 'lt', 'lte'],
		'bool'     => ['eq'],
		'datetime' => ['gt', 'gte', 'lt', 'lte'],
		default    => ['eq', 'ne', 'in', 'like'],
	};
}

/**
 * Fill in defaults so every consumer sees a complete definition.
 *
 * @param array<mixed> $res Resource definition.
 *
 * @return RestApiResource
 */
function rest_api_normalize_resource(array $res) : array {
	$res['realm']          = (array) ($res['realm'] ?? []);
	$res['acl']            = $res['acl'] ?? [];
	$res['where']          = $res['where'] ?? '';
	$res['children']       = $res['children'] ?? [];
	$res['cost']           = max(1, min(50, rest_api_int($res['cost'] ?? 1)));
	$res['item']           = ($res['item'] ?? true) !== false;
	$res['connection']     = rest_api_str($res['connection'] ?? '');
	$res['description']    = $res['description'] ?? '';
	$res['title']          = $res['title'] ?? ucwords((string) preg_replace('/(?<=[a-z0-9])([A-Z])/', ' $1', str_replace('-', ' ', rest_api_str($res['name']))));

	unset($res['links']);

	// AIP-122 collection identifiers are lowerCamelCase; older kebab-case
	// definitions (data-sources) are accepted and converted.
	$children = [];

	foreach ((array) $res['children'] as $child => $rel) {
		$rel                                             = (array) $rel;
		$rel['resource']                                 = rest_api_json_name(rest_api_str($rel['resource']));
		$children[rest_api_json_name((string) $child)]   = $rel;
	}

	$res['children'] = $children;
	$fields          = (array) $res['fields'];

	// AIP-122 reserves "name" for the resource name (devices/12), so a column
	// called name is published as display_name (AIP-148).
	if (isset($fields['name'])) {
		$renamed = [];

		foreach ($fields as $fname => $field) {
			if ($fname === 'name') {
				if (!isset($fields['display_name'])) {
					$renamed['display_name'] = (array) $field + ['source' => 'name'];
				}
			} else {
				$renamed[$fname] = $field;
			}
		}

		$fields = $renamed;

		if (!empty($res['default_fields'])) {
			$res['default_fields'] = array_values(array_unique(array_map(function (mixed $name): string {
				return $name === 'name' ? 'display_name' : rest_api_str($name);
			}, (array) $res['default_fields'])));
		}
	}

	foreach ($fields as $fname => $field) {
		$field                = (array) $field;
		$field['type']        = $field['type'] ?? 'string';
		$field['description'] = $field['description'] ?? '';
		$field['realm']       = isset($field['realm']) ? (array) $field['realm'] : [];
		$field['ops']         = array_key_exists('ops', $field) ? (array) $field['ops'] : rest_api_default_ops(rest_api_str($field['type']));
		$field['sort']        = $field['sort'] ?? true;
		$field['search']      = $field['search'] ?? false;

		if (isset($field['link'])) {
			$field['link'] = rest_api_json_name(rest_api_str($field['link']));
		}

		$fields[$fname] = $field;
	}

	$res['fields'] = $fields;

	if (empty($res['default_fields'])) {
		$res['default_fields'] = array_keys($res['fields']);
	}

	$res['default_sort'] = rest_api_order_by_normalize(rest_api_str($res['default_sort'] ?? ''));

	/** @var RestApiResource */
	return $res;
}

/**
 * Convert a definition's default_sort to AIP-132 order_by syntax. Plugins
 * may write "-time,host" (minus for descending) or "time desc, host".
 *
 * @param string $sort Sort definition.
 *
 * @return string
 */
function rest_api_order_by_normalize(string $sort) : string {
	$out = [];

	foreach (array_filter(array_map('trim', explode(',', $sort)), 'rest_api_is_nonempty_string') as $item) {
		$desc = $item[0] === '-';
		$item = ltrim($item, '+-');

		if ($item === 'name' || str_starts_with($item, 'name ')) {
			$item = 'display_name' . substr($item, 4);
		}

		$out[] = $item . ($desc ? ' desc' : '');
	}

	return cacti_sizeof($out) ? implode(', ', $out) : 'id';
}

/**
 * Validate a plugin supplied resource. Plugin definitions are checked much
 * more strictly than core ones; any error rejects the whole resource.
 *
 * @param string       $plugin  Plugin directory name.
 * @param string       $name    Resource name.
 * @param array<mixed> $res     Resource definition.
 * @param bool         $builtin Definition ships with restapi (tables need not be registered as owned by the plugin).
 *
 * @return array<string> Error messages, empty when valid.
 */
function rest_api_validate_plugin_resource(string $plugin, string $name, array $res, bool $builtin = false) : array {
	$errors = [];
	$unsafe = '/(;|--|\/\*|\*\/|#|\b(select|union|insert|update|delete|drop|alter|create|grant|sleep|benchmark|load_file|outfile|dumpfile|information_schema|performance_schema)\b|\bmysql\.)/i';

	if (!preg_match('/^[a-z][a-zA-Z0-9]{0,63}$/', $name)) {
		$errors[] = 'resource name must be lowerCamelCase, matching ^[a-z][a-zA-Z0-9]{0,63}$';
	}

	if (empty($res['realm'])) {
		$errors[] = 'realm is required';
	} else {
		foreach ((array) $res['realm'] as $realm) {
			if (!is_string($realm) || rest_api_realm_id($realm) === null) {
				$errors[] = 'realm "' . (is_string($realm) ? $realm : '?') . '" is not a registered realm file';
			}
		}
	}

	$collection_only = (($res['item'] ?? true) === false);

	if (empty($res['fields']) || !is_array($res['fields'])) {
		$errors[] = 'at least one field is required';
	} elseif (!$collection_only && !isset($res['fields']['id'])) {
		$errors[] = 'an "id" field is required (or set item => false for a collection without item endpoints)';
	}

	foreach ((array) ($res['key'] ?? []) as $ref) {
		if (!is_string($ref) || !rest_api_is_safe_sql_ref($ref)) {
			$errors[] = 'key entries must be plain column references';
		}
	}

	$is_handler = !empty($res['handler']);

	if ($is_handler) {
		if (!is_string($res['handler']) || !function_exists($res['handler'])) {
			$errors[] = 'handler must be the name of an existing function';
		}
	} else {
		if (empty($res['from']) || !is_string($res['from'])) {
			$errors[] = 'from is required unless a handler is given';
		} else {
			if (preg_match($unsafe, $res['from']) || strpos($res['from'], ',') !== false) {
				$errors[] = 'from contains a forbidden token (use explicit JOINs, no subqueries or comments)';
			}

			preg_match_all('/(?:^|\bJOIN)\s+`?([a-z0-9_]+)`?/i', ' ' . trim($res['from']), $tables);

			$allowed = rest_api_plugin_join_tables();

			foreach (array_unique($tables[1]) as $table) {
				if ($builtin || in_array($table, $allowed, true)) {
					continue;
				}

				$owned = db_fetch_cell_prepared('SELECT COUNT(*)
					FROM plugin_db_changes
					WHERE plugin = ?
					AND `table` = ?
					AND method = "create"',
					[$plugin, $table]);

				if (empty($owned)) {
					$errors[] = 'table "' . $table . '" is not owned by plugin ' . $plugin . ' and is not an allowed core table';
				}
			}
		}

		if (empty($res['id']) || !rest_api_is_safe_sql_ref(rest_api_str($res['id']))) {
			$errors[] = 'id must be a plain column reference such as u.id';
		}

		if (!empty($res['where']) && (!is_string($res['where']) || preg_match($unsafe, $res['where']) || preg_match(REST_API_DENY_PATTERN, $res['where']))) {
			$errors[] = 'where contains a forbidden token';
		}
	}

	$acl = (array) ($res['acl'] ?? []);

	foreach (['device', 'graph', 'tree', 'site'] as $type) {
		if (!empty($acl[$type]) && !rest_api_is_safe_sql_ref(rest_api_str($acl[$type]))) {
			$errors[] = 'acl.' . $type . ' must be a plain column reference';
		}
	}

	if (!empty($res['acl_callback']) && (!is_string($res['acl_callback']) || !function_exists($res['acl_callback']))) {
		$errors[] = 'acl_callback must be the name of an existing function';
	}

	foreach ((array) ($res['fields'] ?? []) as $fname => $field) {
		if (!is_string($fname) || !preg_match('/^[a-z][a-zA-Z0-9_]{0,63}$/', $fname)) {
			$errors[] = 'field name "' . rest_api_str($fname) . '" is invalid';

			continue;
		}

		if (preg_match(REST_API_DENY_PATTERN, $fname)) {
			$errors[] = 'field "' . $fname . '" matches the sensitive name pattern and may not be published';
		}

		if (!is_array($field) || !in_array($field['type'] ?? 'string', ['int', 'float', 'string', 'bool', 'datetime'], true)) {
			$errors[] = 'field "' . $fname . '" has an invalid type';

			continue;
		}

		if (!$is_handler) {
			if (empty($field['sql']) || !is_string($field['sql'])) {
				$errors[] = 'field "' . $fname . '" needs an sql expression';
			} elseif (preg_match($unsafe, $field['sql']) || preg_match(REST_API_DENY_PATTERN, $field['sql'])) {
				$errors[] = 'field "' . $fname . '" sql references a forbidden token or sensitive column';
			}
		}

		foreach ((array) ($field['ops'] ?? []) as $op) {
			if (!in_array($op, ['eq', 'ne', 'in', 'like', 'gt', 'gte', 'lt', 'lte'], true)) {
				$errors[] = 'field "' . $fname . '" has an unknown operator "' . rest_api_str($op) . '"';
			}
		}
	}

	return $errors;
}

/**
 * Fingerprint of the security relevant parts of a definition. A change
 * requires the administrator to approve the resource again.
 *
 * @param array<mixed> $res Resource definition.
 *
 * @return string
 */
function rest_api_resource_fingerprint(array $res) : string {
	$parts = [
		'realm'   => $res['realm'] ?? [],
		'from'    => $res['from'] ?? '',
		'where'   => $res['where'] ?? '',
		'id'      => $res['id'] ?? '',
		'acl'     => $res['acl'] ?? [],
		'acl_cb'  => $res['acl_callback'] ?? '',
		'handler' => $res['handler'] ?? '',
		'fields'  => [],
	];

	foreach ((array) ($res['fields'] ?? []) as $fname => $field) {
		$field                   = (array) $field;
		$parts['fields'][$fname] = [$field['sql'] ?? '', $field['type'] ?? '', $field['realm'] ?? []];
	}

	return hash('sha256', (string) json_encode($parts));
}

/**
 * Approval rows keyed by plugin/resource. A row saved before collection ids
 * became lowerCamelCase (foo-bar) is renamed to the current id (fooBar), so
 * its approval still applies and no stale row is left. When a row with the
 * current id exists already, it always wins and the old row is deleted: it
 * holds the administrator's later decision, and an unapproved current row
 * may be a revocation that an older approval must not undo.
 *
 * @param array<int,RestApiRow> $rows Rows of rest_api_plugin_resources.
 *
 * @return array<string,RestApiRow>
 */
function rest_api_plugin_resource_approvals(array $rows) : array {
	$approvals = [];
	$legacy    = [];

	foreach ($rows as $row) {
		$resource = rest_api_str($row['resource']);

		if ($resource === rest_api_json_name($resource)) {
			$approvals[rest_api_str($row['plugin']) . '/' . $resource] = $row;
		} else {
			$legacy[] = $row;
		}
	}

	foreach ($legacy as $row) {
		$plugin  = rest_api_str($row['plugin']);
		$old     = rest_api_str($row['resource']);
		$current = rest_api_json_name($old);
		$key     = $plugin . '/' . $current;

		if (isset($approvals[$key])) {
			db_execute_prepared('DELETE FROM rest_api_plugin_resources
				WHERE plugin = ?
				AND resource = ?',
				[$plugin, $old]);

			continue;
		}

		db_execute_prepared('UPDATE rest_api_plugin_resources
			SET resource = ?
			WHERE plugin = ?
			AND resource = ?',
			[$current, $plugin, $old]);

		$approvals[$key] = ['resource' => $current] + $row;
	}

	return $approvals;
}

/**
 * Collect plugin resources through the restapi_resources hook, validate
 * them and record their approval state.
 *
 * @param bool $include_unapproved Return pending and invalid resources too.
 *
 * @return array<string,array<string,mixed>> Keyed by path.
 */
function rest_api_plugin_resources(bool $include_unapproved = false) : array {
	static $cache = null;

	if ($cache === null) {
		$cache = [];

		$data = api_plugin_hook_function('restapi_resources', []);

		if (!is_array($data)) {
			$data = [];
		}

		$approvals = rest_api_plugin_resource_approvals(rest_api_rows(db_fetch_assoc('SELECT plugin, resource, fingerprint, approved, approved_fp, last_error
			FROM rest_api_plugin_resources')));

		$auto = rest_api_setting('rest_api_plugin_auto_approve') == 'on';

		foreach ($data as $plugin => $descriptor) {
			if (!is_string($plugin) || !preg_match('/^[a-z0-9_]{1,64}$/', $plugin) || !is_array($descriptor)) {
				continue;
			}

			if (!api_plugin_is_enabled($plugin)) {
				continue;
			}

			$contract = rest_api_int($descriptor['contract'] ?? 0);

			foreach ((array) ($descriptor['resources'] ?? []) as $name => $res) {
				$name   = rest_api_json_name((string) $name);
				$res    = is_array($res) ? $res : [];
				$errors = [];

				if ($contract !== REST_API_PLUGIN_CONTRACT) {
					$errors[] = 'unsupported contract ' . $contract . ' (this restapi supports ' . REST_API_PLUGIN_CONTRACT . ')';
				}

				$res['realm'] = $res['realm'] ?? ($descriptor['realm'] ?? []);
				$errors       = array_merge($errors, rest_api_validate_plugin_resource($plugin, $name, $res));
				$fingerprint  = rest_api_resource_fingerprint($res);
				$key          = $plugin . '/' . $name;
				$row          = $approvals[$key] ?? null;
				$error_text   = mb_substr(implode('; ', $errors), 0, 512);

				if ($row === null) {
					$auto_ok = ($auto && !cacti_sizeof($errors));

					db_execute_prepared('INSERT INTO rest_api_plugin_resources
						(plugin, resource, fingerprint, approved, approved_fp, approved_at, last_error)
						VALUES (?, ?, ?, ?, ?, ?, ?)',
						[$plugin, $name, $fingerprint, $auto_ok ? 'on' : '', $auto_ok ? $fingerprint : '', $auto_ok ? date('Y-m-d H:i:s') : null, $error_text]);

					$row = ['approved' => $auto_ok ? 'on' : '', 'approved_fp' => $auto_ok ? $fingerprint : ''];
				} elseif ($row['fingerprint'] !== $fingerprint || $row['last_error'] !== $error_text) {
					db_execute_prepared('UPDATE rest_api_plugin_resources
						SET fingerprint = ?, last_error = ?
						WHERE plugin = ?
						AND resource = ?',
						[$fingerprint, $error_text, $plugin, $name]);
				}

				if (cacti_sizeof($errors)) {
					cacti_log('WARNING: RESTAPI rejected resource ' . $key . ': ' . $error_text, false, 'RESTAPI', POLLER_VERBOSITY_MEDIUM);
				}

				$approved = !cacti_sizeof($errors) && $row['approved'] == 'on' && $row['approved_fp'] === $fingerprint;

				$res['name']         = $name;
				$res['plugin']       = $plugin;
				$res['path']         = 'plugins/' . $plugin . '/' . $name;
				$res['scope']        = 'plugin:' . $plugin;
				$res['tag']          = $descriptor['tag'] ?? $plugin;
				$res['schema']       = $res['schema'] ?? (str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $plugin))) . '.' . ucfirst($name));
				$res['_approved']    = $approved;
				$res['_errors']      = $errors;
				$res['_fingerprint'] = $fingerprint;

				if (!cacti_sizeof($errors)) {
					$res = rest_api_normalize_resource($res);
				}

				$cache['plugins/' . $key] = $res;
			}
		}
	}

	if ($include_unapproved) {
		return $cache;
	}

	return array_filter($cache, function (array $res): bool {
		return !empty($res['_approved']);
	});
}

/**
 * Every servable resource keyed by path (devices, plugins/apcupsd/ups, ...).
 *
 * @return array<string,RestApiResource>
 */
function rest_api_registry() : array {
	static $registry = null;

	if ($registry === null) {
		$registry = [];

		foreach (rest_api_core_resources() as $res) {
			$res = rest_api_normalize_resource($res);

			$registry[$res['path']] = $res;
		}

		foreach (rest_api_plugin_resources() as $path => $res) {
			if (!isset($registry[$path])) {
				$registry[$path] = $res;
			}
		}

		// A plugin's own approved definition takes precedence over the built-in one.
		foreach (rest_api_builtin_resources() as $path => $res) {
			if (!isset($registry[$path])) {
				$registry[$path] = $res;
			}
		}
	}

	/** @var array<string,RestApiResource> */
	return $registry;
}

/**
 * Look up a resource by path, scoped to a plugin for child lookups.
 *
 * @param string $name   Resource name or path.
 * @param string $plugin Plugin of the parent, '' for core.
 *
 * @return RestApiResource|null
 */
function rest_api_resource(string $name, string $plugin = '') : ?array {
	$registry = rest_api_registry();
	$path     = ($plugin !== '' ? 'plugins/' . $plugin . '/' . $name : $name);

	return $registry[$path] ?? null;
}

/**
 * True when the user may use the resource with the given key scopes.
 *
 * @param RestApiResource $res     Resource.
 * @param int             $user_id User id.
 * @param string          $scopes  Key scopes ('*' for session use).
 *
 * @return bool
 */
function rest_api_resource_allowed(array $res, int $user_id, string $scopes = '*') : bool {
	if (!rest_api_scope_allows($scopes, $res['scope'])) {
		return false;
	}

	return rest_api_user_has_realm($user_id, $res['realm']);
}

/**
 * Fields of a resource visible to the user (field level realms applied).
 *
 * @param RestApiResource $res     Resource.
 * @param int             $user_id User id.
 *
 * @return array<string,RestApiField>
 */
function rest_api_resource_fields(array $res, int $user_id) : array {
	$fields = [];

	foreach ($res['fields'] as $name => $field) {
		if (cacti_sizeof($field['realm']) && !rest_api_user_has_realm($user_id, $field['realm'])) {
			continue;
		}

		$fields[$name] = $field;
	}

	return $fields;
}

/**
 * Resources available to a user, keyed by path.
 *
 * @param int    $user_id User id.
 * @param string $scopes  Key scopes.
 *
 * @return array<string,RestApiResource>
 */
function rest_api_user_resources(int $user_id, string $scopes = '*') : array {
	$out = [];

	foreach (rest_api_registry() as $path => $res) {
		if (rest_api_resource_allowed($res, $user_id, $scopes)) {
			$out[$path] = $res;
		}
	}

	return $out;
}

/**
 * Scope choices shown when creating a key.
 *
 * @param int $user_id User id.
 *
 * @return array<string,string> scope => label
 */
function rest_api_scope_choices(int $user_id) : array {
	$choices = [];

	foreach (rest_api_user_resources($user_id) as $res) {
		if ($res['plugin'] === '') {
			$choices[$res['scope']] = $res['title'];
		} else {
			$choices[$res['scope']] = __('Plugin: %s', $res['tag'] ?? '');
		}
	}

	return $choices;
}

/**
 * Approve or hide a resource a plugin publishes. An approval holds for the
 * definition the administrator was shown: one that changed since, or does
 * not pass validation, is not approved.
 *
 * @param bool   $approve     Approve; false to hide.
 * @param string $plugin      Plugin.
 * @param string $resource    Resource.
 * @param string $fingerprint Fingerprint of the definition shown.
 * @param int    $user_id     Administrator.
 *
 * @return bool True when the resource was changed.
 */
function rest_api_resource_review(bool $approve, string $plugin, string $resource, string $fingerprint, int $user_id) : bool {
	if ($approve) {
		db_execute_prepared('UPDATE rest_api_plugin_resources
			SET approved = "on", approved_fp = fingerprint, approved_by = ?, approved_at = NOW()
			WHERE plugin = ?
			AND resource = ?
			AND fingerprint = ?
			AND last_error = ""',
			[$user_id, $plugin, $resource, $fingerprint]);
	} else {
		db_execute_prepared('UPDATE rest_api_plugin_resources
			SET approved = "", approved_fp = "", approved_by = ?, approved_at = NOW()
			WHERE plugin = ?
			AND resource = ?',
			[$user_id, $plugin, $resource]);
	}

	if (db_affected_rows() < 1) {
		return false;
	}

	rest_api_audit($approve ? 'resource.approve' : 'resource.unapprove', 0, 0, $user_id, ['resource' => $plugin . '/' . $resource]);

	return true;
}
