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
 * Built-in support for well known Cacti plugins.
 *
 * Each file in includes/plugins/ describes the resources of one plugin in
 * the same format the restapi_resources hook uses. A built-in resource is
 * served when its plugin is installed and enabled, without any change to
 * that plugin. Definitions are checked against the live database schema on
 * every request: a resource whose tables are missing is skipped and fields
 * whose columns are missing are dropped, so older and newer plugin versions
 * keep working.
 */

/**
 * Database connections a built-in resource may name. The plugin's own
 * connect function is called and its connection global is used, so plugins
 * that keep their tables in a separate database (syslog, flowview) work.
 *
 * @return array<string,array{0:string,1:string}> name => [connect function, global]
 */
function rest_api_builtin_connections() : array {
	return [
		'syslog'   => ['syslog_connect', 'syslog_cnn'],
		'flowview' => ['flowview_connect', 'flowview_cnn'],
	];
}

/**
 * Plugins with built-in support, keyed by plugin directory.
 *
 * @return array<string,string> plugin => definition file
 */
function rest_api_builtin_catalog() : array {
	$out = [];

	foreach (glob(__DIR__ . '/plugins/*.php') ?: [] as $file) {
		$plugin = basename($file, '.php');

		if (preg_match('/^[a-z0-9_]{1,64}$/', $plugin) && $plugin !== 'index') {
			$out[$plugin] = $file;
		}
	}

	ksort($out);

	return $out;
}

/**
 * The device id and name columns of a table joined by rest_api_builtin_device_join().
 *
 * @param string $alias      Alias of the table with the host_id column.
 * @param string $collection Collection the device id links to.
 *
 * @return array<string,array<string,mixed>>
 */
function rest_api_builtin_device_fields(string $alias, string $collection = 'devices') : array {
	return [
		'host_id' => ['sql' => $alias . '.host_id', 'type' => 'int',    'description' => 'Device id.', 'link' => $collection],
		'device'  => ['sql' => 'h.description',     'type' => 'string', 'description' => 'Device description.', 'search' => true],
	];
}

/**
 * A table with the Cacti device of each row, as h.
 *
 * @param string $table Table with a host_id column.
 * @param string $alias Alias of that table.
 * @param string $join  INNER to leave out rows without a device, LEFT to keep them.
 *
 * @return string
 */
function rest_api_builtin_device_join(string $table, string $alias, string $join = 'INNER') : string {
	return "$table AS $alias
		$join JOIN host AS h
		ON h.id = $alias.host_id";
}

/**
 * Raw descriptor of one built-in plugin, without any schema checks.
 *
 * @param string $plugin Plugin directory name.
 *
 * @return array<string,mixed>|null
 */
function rest_api_builtin_descriptor(string $plugin) : ?array {
	$catalog = rest_api_builtin_catalog();

	if (!isset($catalog[$plugin])) {
		return null;
	}

	require_once($catalog[$plugin]);

	$function = 'rest_api_builtin_' . $plugin;

	if (!function_exists($function)) {
		return null;
	}

	$descriptor = $function();

	/** @var array<string,mixed>|null */
	return is_array($descriptor) ? $descriptor : null;
}

/**
 * Connection for a built-in resource, false for the Cacti database.
 *
 * @param string $name Connection name from rest_api_builtin_connections().
 *
 * @return mixed
 */
function rest_api_builtin_connection(string $name) : mixed {
	global $config;

	static $cache = [];

	$known = rest_api_builtin_connections();

	if ($name === '' || !isset($known[$name])) {
		return false;
	}

	if (!array_key_exists($name, $cache)) {
		[$function, $global] = $known[$name];

		$cache[$name] = false;
		$setup        = $config['base_path'] . '/plugins/' . $name . '/setup.php';

		if (!function_exists($function) && file_exists($setup)) {
			include_once($setup);
		}

		if (function_exists($function)) {
			ob_start();

			try {
				$function();
			} catch (Throwable $e) {
				cacti_log('WARNING: RESTAPI could not connect to the ' . $name . ' database: ' . $e->getMessage(), false, 'RESTAPI', POLLER_VERBOSITY_MEDIUM);
			}

			ob_end_clean();

			$cache[$name] = $GLOBALS[$global] ?? false;
		}
	}

	return $cache[$name];
}

/**
 * Connection a resource's queries must use, false for the Cacti database.
 *
 * @param array<string,mixed> $res Resource.
 *
 * @return mixed
 */
function rest_api_resource_connection(array $res) : mixed {
	if (empty($res['connection'])) {
		return false;
	}

	return rest_api_builtin_connection(rest_api_str($res['connection']));
}

/**
 * Tables and their aliases used in a FROM clause.
 *
 * @param string $from FROM clause.
 *
 * @return array<string,string> alias => table
 */
function rest_api_from_tables(string $from) : array {
	preg_match_all('/(?:^|\bJOIN)\s+`?([a-zA-Z0-9_]+)`?(?:\s+(?:AS\s+)?`?([a-zA-Z0-9_]+)`?)?/i', ' ' . trim($from), $matches, PREG_SET_ORDER);

	$out = [];

	foreach ($matches as $m) {
		$alias = $m[2] ?? '';

		if ($alias === '' || in_array(strtoupper($alias), ['ON', 'LEFT', 'RIGHT', 'INNER', 'JOIN', 'USING', 'WHERE'], true)) {
			$alias = $m[1];
		}

		$out[$alias] = $m[1];
	}

	return $out;
}

/**
 * Column references (alias.column) in an SQL expression.
 *
 * @param string $sql Expression.
 *
 * @return array<int,array{0:string,1:string}> [alias, column]
 */
function rest_api_sql_column_refs(string $sql) : array {
	$sql = preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "''", $sql);

	preg_match_all('/\b([a-zA-Z_][a-zA-Z0-9_]*)\.`?([a-zA-Z_][a-zA-Z0-9_]*)`?/', (string) $sql, $matches, PREG_SET_ORDER);

	$out = [];

	foreach ($matches as $m) {
		$out[] = [$m[1], $m[2]];
	}

	return $out;
}

/**
 * Columns of the given tables, read with one query per connection.
 *
 * @param array<string> $tables Table names.
 * @param string        $cname  Connection name ('' for Cacti).
 *
 * @return array<string,array<string,bool>> table => [column => true]
 */
function rest_api_builtin_schema(array $tables, string $cname) : array {
	static $cache = [];

	$missing = array_values(array_diff(array_unique($tables), array_keys($cache[$cname] ?? [])));

	if (cacti_sizeof($missing)) {
		// Cacti's PHPDoc types $db_conn as bool|resource, but a connection is a PDO object.
		$cnn  = rest_api_builtin_connection($cname);
		$rows = rest_api_rows(db_fetch_assoc_prepared('SELECT TABLE_NAME AS t, COLUMN_NAME AS c
			FROM information_schema.COLUMNS
			WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME IN (' . implode(', ', array_fill(0, count($missing), '?')) . ')',
			$missing, true, $cnn)); // @phpstan-ignore argument.type

		foreach ($missing as $table) {
			$cache[$cname][$table] = [];
		}

		foreach ((array) $rows as $row) {
			$cache[$cname][$row['t']][$row['c']] = true;
		}
	}

	return array_intersect_key($cache[$cname] ?? [], array_flip($tables));
}

/**
 * Fit a built-in resource to the installed schema.
 *
 * @param array<mixed>                     $res    Resource definition.
 * @param array<string,array<string,bool>> $schema table => columns (empty array when the table is missing).
 *
 * @return array{0:array<mixed>|null,1:string} [resource or null, reason when unavailable]
 */
function rest_api_builtin_fit(array $res, array $schema) : array {
	$aliases = rest_api_from_tables(rest_api_str($res['from'] ?? ''));

	foreach ($aliases as $table) {
		if (empty($schema[$table])) {
			return [null, 'table ' . $table . ' not found'];
		}
	}

	$known = function (string $sql) use ($aliases, $schema): bool {
		foreach (rest_api_sql_column_refs($sql) as [$alias, $column]) {
			if (isset($aliases[$alias]) && empty($schema[$aliases[$alias]][$column])) {
				return false;
			}
		}

		return true;
	};

	foreach (['where', 'id'] as $part) {
		if (!empty($res[$part]) && !$known(rest_api_str($res[$part]))) {
			return [null, 'the installed version lacks a column used by ' . $part];
		}
	}

	foreach ((array) ($res['acl'] ?? []) as $sql) {
		if (!$known(rest_api_str($sql))) {
			return [null, 'the installed version lacks a column used for permissions'];
		}
	}

	$dropped = [];
	$fields  = (array) $res['fields'];

	foreach ($fields as $name => $field) {
		if (!$known(rest_api_str(((array) $field)['sql'] ?? ''))) {
			$dropped[] = $name;

			unset($fields[$name]);
		}
	}

	if (!isset($fields['id']) && ($res['item'] ?? true) !== false) {
		return [null, 'the installed version lacks the id column'];
	}

	if (!cacti_sizeof($fields)) {
		return [null, 'no known columns'];
	}

	$res['fields'] = $fields;

	if (!empty($res['default_fields'])) {
		$res['default_fields'] = array_values(array_intersect(rest_api_str_list($res['default_fields']), array_keys($fields)));
	}

	if (!empty($res['default_sort']) && !isset($fields[ltrim(explode(',', rest_api_str($res['default_sort']))[0], '-')])) {
		unset($res['default_sort']);
	}

	$res['_dropped'] = $dropped;

	return [$res, ''];
}

/**
 * Paths an administrator has hidden. Paths saved before collection ids
 * became lowerCamelCase (plugins/thold/notification-lists) are read as
 * their current path, so a hidden collection stays hidden and the next
 * Hide or Show saves the list in the current form.
 *
 * @return array<string>
 */
function rest_api_builtin_hidden() : array {
	$paths = [];

	foreach (array_filter(array_map('trim', explode(',', rest_api_str(read_config_option('rest_api_builtin_hidden'))))) as $path) {
		$parts = explode('/', $path);

		// the plugin directory keeps its own name; only the collection ids were renamed
		foreach ($parts as $i => $part) {
			if ($i > 1) {
				$parts[$i] = rest_api_json_name($part);
			}
		}

		$paths[] = implode('/', $parts);
	}

	return array_values(array_unique($paths));
}

/**
 * Built-in resources for every enabled plugin with built-in support.
 *
 * @param bool $include_unavailable Return hidden and unavailable resources too (admin view).
 *
 * @return array<string,array<mixed>> Keyed by path.
 */
function rest_api_builtin_resources(bool $include_unavailable = false) : array {
	static $cache = null;

	if ($cache === null) {
		$cache  = [];
		$hidden = rest_api_builtin_hidden();
		$global = rest_api_setting('rest_api_builtin_plugins') == 'on';

		foreach (array_keys(rest_api_builtin_catalog()) as $plugin) {
			if (!api_plugin_is_enabled($plugin)) {
				continue;
			}

			$descriptor = rest_api_builtin_descriptor($plugin);

			if ($descriptor === null) {
				continue;
			}

			$cname = rest_api_str($descriptor['connection'] ?? '');
			$defs  = (array) ($descriptor['resources'] ?? []);

			$tables = [];

			foreach ($defs as $res) {
				$tables = array_merge($tables, array_values(rest_api_from_tables(rest_api_str(((array) $res)['from'] ?? ''))));
			}

			$schema = rest_api_builtin_schema($tables, $cname);

			foreach ($defs as $name => $res) {
				$name          = (string) $name;
				$res           = (array) $res;
				$res['realm']  = $res['realm'] ?? ($descriptor['realm'] ?? []);
				$path          = 'plugins/' . $plugin . '/' . $name;

				[$fitted, $reason] = rest_api_builtin_fit($res, $schema);

				$errors = [];

				if ($fitted !== null) {
					$errors = rest_api_validate_plugin_resource($plugin, $name, $fitted, true);
				}

				if ($fitted === null) {
					$fitted = $res;
				}

				$why = $reason !== '' ? $reason : implode('; ', $errors);

				$fitted['name']       = $name;
				$fitted['plugin']     = $plugin;
				$fitted['path']       = $path;
				$fitted['scope']      = 'plugin:' . $plugin;
				$fitted['tag']        = $descriptor['tag'] ?? $plugin;
				$fitted['schema']     = $fitted['schema'] ?? (str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $plugin))) . '.' . ucfirst($name));
				$fitted['connection'] = $cname;
				$fitted['_builtin']   = true;
				$fitted['_reason']    = $why;
				$fitted['_hidden']    = !$global || in_array($path, $hidden, true);
				$fitted['_approved']  = $why === '' && !$fitted['_hidden'];
				$fitted['_errors']    = $errors;
				$fitted['_dropped']   = $fitted['_dropped'] ?? [];

				if ($why === '') {
					$fitted = rest_api_normalize_resource($fitted);
				} else {
					cacti_log('NOTE: RESTAPI built-in resource ' . $path . ' unavailable: ' . $fitted['_reason'], false, 'RESTAPI', POLLER_VERBOSITY_MEDIUM);
				}

				$cache[$path] = $fitted;
			}
		}
	}

	if ($include_unavailable) {
		return $cache;
	}

	return array_filter($cache, function (array $res): bool {
		return !empty($res['_approved']);
	});
}

/**
 * One row per plugin resource, whoever publishes it: restapi's built-in
 * definitions (publisher "api") and resources other plugins publish through
 * the restapi_resources hook (publisher "plugin"), sorted by plugin and path.
 *
 * @param array<int,RestApiRow>             $hook_rows Rows of rest_api_plugin_resources, with the approver's username.
 * @param array<string,array<string,mixed>> $published Hook resources from rest_api_plugin_resources(true), keyed by path.
 * @param array<string,array<mixed>>        $builtin   Built-in resources from rest_api_builtin_resources(true), keyed by path.
 * @param string                            $plugin    Plugin to keep, '' for all.
 * @param string                            $publisher api or plugin to keep, '' for both.
 *
 * @return array<int,array{plugin:string,path:string,publisher:string,realm:string,fields:string,status:string,detail:string,source:array<mixed>}> Rows with plugin, path, publisher, realm, fields, status, detail and the source row.
 */
function rest_api_resource_rows(array $hook_rows, array $published, array $builtin, string $plugin = '', string $publisher = '') : array {
	$rows = [];

	foreach ($builtin as $path => $res) {
		if ($res['_reason'] !== '') {
			$status = 'unavailable';
			$detail = rest_api_str($res['_reason']);
		} else {
			$status = $res['_hidden'] ? 'hidden' : 'served';
			$detail = cacti_sizeof($res['_dropped']) ? __('Not in this plugin version: %s', implode(', ', rest_api_str_list($res['_dropped'])), 'restapi') : '';
		}

		$rows[] = [
			'plugin'    => rest_api_str($res['plugin']),
			'path'      => (string) $path,
			'publisher' => 'api',
			'realm'     => implode(', ', rest_api_str_list($res['realm'])),
			'fields'    => implode(', ', rest_api_json_names(array_keys((array) ($res['fields'] ?? [])))),
			'status'    => $status,
			'detail'    => $detail,
			'source'    => $res,
		];
	}

	foreach ($hook_rows as $row) {
		$path = 'plugins/' . $row['plugin'] . '/' . $row['resource'];
		$res  = $published[$path] ?? null;

		if ($res === null || !api_plugin_is_enabled((string) $row['plugin'])) {
			$status = 'disabled';
		} elseif ($row['last_error'] !== '') {
			$status = 'invalid';
		} elseif ($row['approved'] === 'on' && $row['approved_fp'] === $row['fingerprint']) {
			$status = 'approved';
		} elseif ($row['approved'] === 'on') {
			$status = 'changed';
		} else {
			$status = 'pending';
		}

		$rows[] = [
			'plugin'    => (string) $row['plugin'],
			'path'      => $path,
			'publisher' => 'plugin',
			'realm'     => $res !== null ? implode(', ', rest_api_str_list($res['realm'])) : '',
			'fields'    => $res !== null && isset($res['fields']) ? implode(', ', rest_api_json_names(array_keys((array) $res['fields']))) : '',
			'status'    => $status,
			'detail'    => $status === 'invalid' ? (string) $row['last_error'] : '',
			'source'    => $row,
		];
	}

	$rows = array_values(array_filter($rows, function (array $row) use ($plugin, $publisher): bool {
		return ($plugin === '' || $row['plugin'] === $plugin) && ($publisher === '' || $row['publisher'] === $publisher);
	}));

	usort($rows, function (array $a, array $b): int {
		return [$a['plugin'], $a['path'], $a['publisher']] <=> [$b['plugin'], $b['path'], $b['publisher']];
	});

	return $rows;
}
