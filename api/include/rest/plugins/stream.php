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
 * Built-in resources for the stream plugin (telemetry streamed from
 * Telegraf, statsd and similar providers). Receiver credentials are never
 * published.
 *
 * @return array<string,mixed>
 */
function rest_api_builtin_stream() : array {
	$r = [];

	$counts = function (string $a): array {
		return [
			'records'       => ['sql' => $a . '.records',       'type' => 'int',      'description' => 'Records received.'],
			'classes'       => ['sql' => $a . '.classes',       'type' => 'int',      'description' => 'Metric classes seen.'],
			'metrics'       => ['sql' => $a . '.metrics',       'type' => 'int',      'description' => 'Metrics seen.'],
			'devices'       => ['sql' => $a . '.devices',       'type' => 'int',      'description' => 'Devices matched to Cacti devices.'],
			'data_sources'  => ['sql' => $a . '.data_sources',  'type' => 'int',      'description' => 'Data sources fed.'],
			'last_observed' => ['sql' => $a . '.last_observed', 'type' => 'datetime', 'description' => 'Last data received.'],
		];
	};

	$r['providers'] = [
		'title'       => 'Stream Providers',
		'description' => 'Telemetry providers (Telegraf, statsd, ...) and their volume.',
		'realm'       => ['stream_providers.php'],
		'from'        => 'stream_providers AS p',
		'id'          => 'p.id',
		'fields'      => [
			'id'       => ['sql' => 'p.id',             'type' => 'int',    'description' => 'Provider id.'],
			'name'     => ['sql' => 'p.name',           'type' => 'string', 'description' => 'Provider name.', 'search' => true],
			'provider' => ['sql' => 'p.provider',       'type' => 'string', 'description' => 'Provider type.'],
			'method'   => ['sql' => 'p.method',         'type' => 'string', 'description' => 'Transport method.'],
			'enabled'  => ['sql' => "p.enabled = 'on'", 'type' => 'bool',   'description' => 'True when enabled.'],
			'feeds'    => ['sql' => 'p.feeds',          'type' => 'int',    'description' => 'Feeds.'],
		] + $counts('p'),
		'default_sort' => 'name',
		'children'     => [
			'receivers' => ['resource' => 'receivers', 'field' => 'provider_id'],
			'hosts'     => ['resource' => 'hosts', 'field' => 'provider_id'],
		],
	];

	$r['receivers'] = [
		'title'       => 'Stream Receivers',
		'description' => 'Receivers (listeners, brokers, topics) per provider. Credentials are not published.',
		'realm'       => ['stream_receivers.php'],
		'from'        => 'stream_receivers AS rc',
		'id'          => 'rc.id',
		'fields'      => [
			'id'          => ['sql' => 'rc.id',             'type' => 'int',    'description' => 'Receiver id.'],
			'name'        => ['sql' => 'rc.name',           'type' => 'string', 'description' => 'Receiver name.', 'search' => true],
			'provider_id' => ['sql' => 'rc.provider_id',    'type' => 'int',    'description' => 'Provider id.', 'link' => 'plugins/stream/providers'],
			'poller_id'   => ['sql' => 'rc.poller_id',      'type' => 'int',    'description' => 'Data collector id.', 'link' => 'pollers'],
			'enabled'     => ['sql' => "rc.enabled = 'on'", 'type' => 'bool',   'description' => 'True when enabled.'],
			'server'      => ['sql' => 'rc.server',         'type' => 'string', 'description' => 'Server or bind address.'],
			'port'        => ['sql' => 'rc.port',           'type' => 'int',    'description' => 'Port.'],
			'topic'       => ['sql' => 'rc.topic',          'type' => 'string', 'description' => 'Topic or subject.'],
			'templates'   => ['sql' => 'rc.templates',      'type' => 'int',    'description' => 'Templates.'],
			'graphs'      => ['sql' => 'rc.graphs',         'type' => 'int',    'description' => 'Graphs.'],
		] + $counts('rc'),
		'default_sort' => 'name',
	];

	$r['hosts'] = [
		'title'       => 'Stream Hosts',
		'description' => 'Hosts that sent telemetry, and the Cacti device each is matched to.',
		'realm'       => ['stream_metrics.php'],
		'item'        => false,
		'from'        => 'stream_hosts AS sh',
		'id'          => 'sh.provider_id',
		'key'         => ['sh.receiver_id', 'sh.host'],
		'fields'      => [
			'provider_id'   => ['sql' => 'sh.provider_id',   'type' => 'int',      'description' => 'Provider id.', 'link' => 'plugins/stream/providers'],
			'receiver_id'   => ['sql' => 'sh.receiver_id',   'type' => 'int',      'description' => 'Receiver id.', 'link' => 'plugins/stream/receivers'],
			'host'          => ['sql' => 'sh.host',          'type' => 'string',   'description' => 'Host name reported by the agent.', 'search' => true],
			'host_id'       => ['sql' => 'sh.host_id',       'type' => 'int',      'description' => 'Matched Cacti device id (0 when unmanaged).', 'link' => 'devices'],
			'host_tags'     => ['sql' => 'sh.host_tags',     'type' => 'string',   'description' => 'Host tags.'],
			'records'       => ['sql' => 'sh.records',       'type' => 'int',      'description' => 'Records received.'],
			'classes'       => ['sql' => 'sh.classes',       'type' => 'int',      'description' => 'Metric classes.'],
			'metrics'       => ['sql' => 'sh.metrics',       'type' => 'int',      'description' => 'Metrics.'],
			'class_names'   => ['sql' => 'sh.class_names',   'type' => 'string',   'description' => 'Metric class names.'],
			'last_observed' => ['sql' => 'sh.last_observed', 'type' => 'datetime', 'description' => 'Last data received.'],
		],
		'default_sort' => 'host',
	];

	$r['metrics'] = [
		'title'       => 'Stream Latest Metrics',
		'description' => 'The most recent value of every streamed metric. Filter on host, class or field.',
		'realm'       => ['stream_metrics.php'],
		'item'        => false,
		'cost'        => 2,
		'from'        => 'stream_metrics_last AS m',
		'id'          => 'm.provider_id',
		'key'         => ['m.receiver_id', 'm.host', 'm.class', 'm.class_index', 'm.field'],
		'fields'      => [
			'provider_id'   => ['sql' => 'm.provider_id',   'type' => 'int',      'description' => 'Provider id.', 'link' => 'plugins/stream/providers'],
			'receiver_id'   => ['sql' => 'm.receiver_id',   'type' => 'int',      'description' => 'Receiver id.', 'link' => 'plugins/stream/receivers'],
			'host'          => ['sql' => 'm.host',          'type' => 'string',   'description' => 'Host name reported by the agent.', 'search' => true],
			'host_id'       => ['sql' => 'm.host_id',       'type' => 'int',      'description' => 'Matched Cacti device id.', 'link' => 'devices'],
			'class'         => ['sql' => 'm.class',         'type' => 'string',   'description' => 'Metric class (measurement).', 'search' => true],
			'class_index'   => ['sql' => 'm.class_index',   'type' => 'string',   'description' => 'Instance within the class.'],
			'field'         => ['sql' => 'm.field',         'type' => 'string',   'description' => 'Field.', 'search' => true],
			'dstype'        => ['sql' => 'm.dstype',        'type' => 'string',   'description' => 'Data source type.'],
			'interval_time' => ['sql' => 'm.interval_time', 'type' => 'int',      'description' => 'Interval code.'],
			'tags'          => ['sql' => 'm.tags',          'type' => 'string',   'description' => 'Tags.'],
			'value'         => ['sql' => 'm.value',         'type' => 'string',   'description' => 'Latest value.'],
			'last_observed' => ['sql' => 'm.last_observed', 'type' => 'datetime', 'description' => 'Time of the value.'],
		],
		'default_sort' => 'host,class,field',
	];

	$r['collectorEvents'] = [
		'title'       => 'Stream Collector Events',
		'description' => 'Hosts moving between data collectors.',
		'realm'       => ['stream_metrics.php'],
		'from'        => 'stream_collector_events AS e',
		'id'          => 'e.id',
		'fields'      => [
			'id'             => ['sql' => 'e.id',                  'type' => 'int',      'description' => 'Event id.'],
			'host_id'        => ['sql' => 'e.host_id',             'type' => 'int',      'description' => 'Device id.', 'link' => 'devices'],
			'time'           => ['sql' => 'FROM_UNIXTIME(e.time)', 'type' => 'datetime', 'description' => 'Event time.'],
			'event'          => ['sql' => 'e.event',               'type' => 'string',   'description' => 'Event.'],
			'from_poller_id' => ['sql' => 'e.from_poller_id',      'type' => 'int',      'description' => 'Previous data collector.', 'link' => 'pollers'],
			'to_poller_id'   => ['sql' => 'e.to_poller_id',        'type' => 'int',      'description' => 'New data collector.', 'link' => 'pollers'],
			'detail'         => ['sql' => 'e.detail',              'type' => 'string',   'description' => 'Detail.'],
		],
		'default_sort' => '-time',
	];

	return [
		'tag'       => 'Stream',
		'resources' => $r,
	];
}
