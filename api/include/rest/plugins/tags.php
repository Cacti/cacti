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
 * Built-in resources for the tags plugin: annotations (events) drawn on
 * graphs for a device, site, graph or everything.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_tags() : array {
	$r = [];

	$r['events'] = [
		'title'       => 'Graph Tags',
		'description' => 'Event annotations shown on graphs.',
		'realm'       => ['tags.php'],
		'from'        => 'plugin_tags_event AS t',
		'id'          => 't.id',
		'fields'      => [
			'id'          => ['sql' => 't.id',                      'type' => 'int',      'description' => 'Tag id.'],
			'type'        => ['sql' => 't.type',                    'type' => 'string',   'description' => 'Tag type.'],
			'description' => ['sql' => 't.description',             'type' => 'string',   'description' => 'Text shown on the graph.', 'search' => true],
			'tag_time'    => ['sql' => 'FROM_UNIXTIME(t.tag_time)', 'type' => 'datetime', 'description' => 'Time of the event.'],
			'target'      => ['sql' => 't.target',                  'type' => 'string',   'description' => 'Scope: all, site, device, graph or primary.', 'enum' => ['all', 'site', 'device', 'graph', 'primary'], 'ops' => ['eq', 'in']],
			'host_id'     => ['sql' => 't.host_id',                 'type' => 'int',      'description' => 'Device id for device tags.', 'link' => 'devices'],
			'graph_id'    => ['sql' => 't.graph_id',                'type' => 'int',      'description' => 'Graph id for graph tags.', 'link' => 'graphs'],
			'site_id'     => ['sql' => 't.site_id',                 'type' => 'int',      'description' => 'Site id for site tags.', 'link' => 'sites'],
			'color'       => ['sql' => 't.color',                   'type' => 'string',   'description' => 'Color.'],
			'enabled'     => ['sql' => "t.enabled = 'on'",          'type' => 'bool',     'description' => 'True when shown.'],
		],
		'default_sort' => '-tag_time',
	];

	return [
		'tag'       => 'Tags',
		'resources' => $r,
	];
}
