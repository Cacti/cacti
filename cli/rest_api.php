#!/usr/bin/env php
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

require(__DIR__ . '/../include/cli_check.php');
require_once(CACTI_PATH_BASE . '/api/include/rest/loader.php');

$parms = rest_api_str_list($_SERVER['argv'] ?? []);
array_shift($parms);

$opts = [];

foreach ($parms as $parameter) {
	if (strpos($parameter, '=') !== false) {
		[$arg, $value] = explode('=', $parameter, 2);
	} else {
		$arg   = $parameter;
		$value = true;
	}

	$opts[ltrim($arg, '-')] = $value;
}

// without a value these would be read as 1, which is a valid id; an empty one is usually an unset shell variable
foreach (['user', 'name', 'days', 'scopes', 'cidrs', 'revoke-key', 'reason'] as $option) {
	if (isset($opts[$option]) && ($opts[$option] === true || trim((string) $opts[$option]) === '')) {
		rest_api_cli_fail('--' . $option . ' needs a value, such as --' . $option . '=<value>');
	}
}

foreach (['days', 'revoke-key'] as $option) {
	if (isset($opts[$option]) && !ctype_digit((string) $opts[$option])) {
		rest_api_cli_fail('--' . $option . ' must be a whole number');
	}
}

if (!cacti_sizeof($opts) || isset($opts['help']) || isset($opts['h']) || isset($opts['H'])) {
	rest_api_cli_usage();

	exit(0);
}

if (isset($opts['version']) || isset($opts['v']) || isset($opts['V'])) {
	print 'Cacti REST API utility, Version ' . CACTI_VERSION . PHP_EOL;

	exit(0);
}

if (isset($opts['create-key']) || isset($opts['revoke-key'])) {
	// an administrator may prepare keys while the API is off, but not where the main server would not see them
	$blocked = rest_api_change_blocked('revoke');

	if ($blocked !== '') {
		rest_api_cli_fail($blocked);
	}
}

if (isset($opts['create-key'])) {
	$user = rest_api_cli_user((string) ($opts['user'] ?? ''));

	$scopes = rest_api_scopes_normalize((string) ($opts['scopes'] ?? '*'));
	$cidrs  = rest_api_cidrs_normalize((string) ($opts['cidrs'] ?? ''));

	if ($scopes === false) {
		rest_api_cli_fail('--scopes must be * or a comma separated list of collections and plugin:<name> entries');
	}

	if ($cidrs === false) {
		rest_api_cli_fail('--cidrs must be IP addresses or CIDR ranges');
	}

	$new = rest_api_key_create((int) $user['id'], (string) ($opts['name'] ?? 'CLI key'), (int) ($opts['days'] ?? rest_api_setting('rest_api_key_default_days')), $scopes, $cidrs, 0);

	if ($new === false) {
		rest_api_cli_fail('the key could not be created');
	}

	if (!rest_api_user_can_use_api((int) $user['id'])) {
		fwrite(STDERR, 'WARNING: user ' . $user['username'] . ' lacks the "REST API User" realm; the key will be refused until it is granted.' . PHP_EOL);
	}

	print $new['token'] . PHP_EOL;

	exit(0);
}

if (isset($opts['list-keys'])) {
	$where  = '';
	$params = [];

	if (isset($opts['user'])) {
		$user   = rest_api_cli_user((string) $opts['user']);
		$where  = 'WHERE k.user_id = ?';
		$params = [$user['id']];
	}

	$keys = rest_api_rows(db_fetch_assoc_prepared("SELECT k.*, ua.username
		FROM rest_api_keys AS k
		LEFT JOIN user_auth AS ua
		ON ua.id = k.user_id
		$where
		ORDER BY k.id",
		$params));

	printf("%-5s %-16s %-24s %-15s %-19s %-19s %-9s %s\n", 'ID', 'USER', 'NAME', 'PREFIX', 'EXPIRES', 'LAST USED', 'STATUS', 'SCOPES');

	foreach ($keys as $key) {
		printf("%-5d %-16s %-24s %-15s %-19s %-19s %-9s %s\n", $key['id'], mb_substr((string) $key['username'], 0, 16), mb_substr((string) $key['name'], 0, 24), 'cacti_' . $key['prefix'], (string) $key['expires'], (string) $key['last_used'], rest_api_key_status($key), $key['scopes']);
	}

	exit(0);
}

if (isset($opts['revoke-key'])) {
	if (!rest_api_key_revoke((int) $opts['revoke-key'], 0, (string) ($opts['reason'] ?? 'revoked from the command line'))) {
		rest_api_cli_fail('no active key with that id');
	}

	print 'Key ' . (int) $opts['revoke-key'] . ' revoked' . PHP_EOL;

	exit(0);
}

if (isset($opts['validate'])) {
	$bad = 0;

	foreach (rest_api_plugin_resources(true) as $path => $res) {
		if (cacti_sizeof($res['_errors'])) {
			$bad++;
			print 'INVALID  /' . $path . PHP_EOL;

			foreach (rest_api_str_list($res['_errors']) as $error) {
				print '         - ' . $error . PHP_EOL;
			}
		} else {
			print ($res['_approved'] ? 'APPROVED ' : 'PENDING  ') . '/' . $path . PHP_EOL;
		}
	}

	if (!cacti_sizeof(rest_api_plugin_resources(true))) {
		print 'No plugin publishes resources.' . PHP_EOL;
	}

	foreach (rest_api_builtin_resources(true) as $path => $res) {
		if ($res['_reason'] !== '') {
			print 'BUILT-IN UNAVAILABLE /' . $path . ': ' . rest_api_str($res['_reason']) . PHP_EOL;
		} else {
			print 'BUILT-IN ' . ($res['_hidden'] ? 'HIDDEN   ' : 'SERVED   ') . '/' . $path . (cacti_sizeof($res['_dropped']) ? ' (not in this plugin version: ' . implode(', ', rest_api_str_list($res['_dropped'])) . ')' : '') . PHP_EOL;
		}
	}

	exit($bad > 0 ? 1 : 0);
}

if (isset($opts['maintenance'])) {
	rest_api_maintenance(true);

	print 'Maintenance complete' . PHP_EOL;

	exit(0);
}

if (isset($opts['docs'])) {
	print rest_api_cli_markdown();

	exit(0);
}

if (isset($opts['run-operations'])) {
	// Cacti's process table, which keeps the worker to one at a time
	require_once(CACTI_PATH_LIBRARY . '/poller.php');

	print 'Operations finished: ' . rest_api_operations_worker(300) . PHP_EOL;

	exit(0);
}

rest_api_cli_usage();

exit(1);

/**
 * @return void
 */
function rest_api_cli_usage() : void {
	print 'Cacti REST API utility' . PHP_EOL . PHP_EOL;
	print 'usage: rest_api.php --create-key --user=<name|id> [--name=<label>] [--days=<n>] [--scopes=<a,b|*>] [--cidrs=<list>]' . PHP_EOL;
	print '           For administrators: works while the API is off and is not held to Maximum Keys per User' . PHP_EOL;
	print '       rest_api.php --list-keys [--user=<name|id>]' . PHP_EOL;
	print '       rest_api.php --revoke-key=<id> [--reason=<text>]' . PHP_EOL;
	print '       rest_api.php --validate        Check plugin resources (hook published and built-in)' . PHP_EOL;
	print '       rest_api.php --maintenance     Run the hourly housekeeping now' . PHP_EOL;
	print '       rest_api.php --docs            Print the column reference as Markdown' . PHP_EOL;
	print '       rest_api.php --run-operations  Run queued long-running operations now' . PHP_EOL;
	print '       rest_api.php --version' . PHP_EOL;
}

/**
 * @param string $message Error.
 *
 * @return never
 */
function rest_api_cli_fail(string $message) : never {
	fwrite(STDERR, 'ERROR: ' . $message . PHP_EOL);

	exit(1);
}

/**
 * @param string $who Username or id.
 *
 * @return RestApiRow
 */
function rest_api_cli_user(string $who) : array {
	if ($who === '') {
		rest_api_cli_fail('--user is required');
	}

	$user = rest_api_row(db_fetch_row_prepared('SELECT id, username, enabled
		FROM user_auth
		WHERE ' . (ctype_digit($who) ? 'id' : 'username') . ' = ?',
		[$who]));

	if (!cacti_sizeof($user)) {
		rest_api_cli_fail('no such user: ' . $who);
	}

	return $user;
}

/**
 * Markdown column reference of every core resource and every built-in
 * plugin resource (as seen by an account holding every realm, with the
 * newest plugin schema).
 *
 * @return string
 */
function rest_api_cli_markdown() : string {
	$out  = "# Resource and Column Reference\n\n";
	$out .= 'Generated by `php cli/rest_api.php --docs` from the resource registry. ';
	$out .= 'Paths are relative to `/api/public/index.php/v1`. A caller only sees the resources and fields their Cacti realms allow; ';
	$out .= "fields marked with a realm need that realm in addition to the resource realm.\n\n";
	$out .= "`/plugins/...` resources are built-in plugin support: they are served only while that plugin is enabled, and columns an older plugin version lacks are left out.\n\n";
	$out .= 'Every row of a collection with a Get method has a `name` such as `devices/12` (AIP-122); a column called name is published as `displayName`. Fields are listed by their JSON names; requests may also use the snake_case names. ';
	$out .= 'The Filters column lists the AIP-160 comparators a field accepts in `filter`: `=` (with `*` wildcards on strings), `!=`, `<`, `<=`, `>`, `>=`, ';
	$out .= '`:` for a case insensitive substring of a string, `:*` for a non-empty value, and `= null` / `!= null` for a missing value. Combine them with `AND`, `OR`, `NOT` and parentheses, ';
	$out .= "for example `filter=status = 3 AND description:core`. A bare word searches the Search fields. Default order is in `orderBy` syntax.\n\n";

	$registry = [];

	foreach (rest_api_core_resources() as $res) {
		$registry[] = rest_api_normalize_resource($res);
	}

	foreach (array_keys(rest_api_builtin_catalog()) as $plugin) {
		$descriptor = rest_api_builtin_descriptor($plugin);

		foreach ((array) ($descriptor['resources'] ?? []) as $name => $res) {
			$res          = (array) $res;
			$res['name']  = $name;
			$res['realm'] = $res['realm'] ?? ($descriptor['realm'] ?? []);
			$res['path']  = 'plugins/' . $plugin . '/' . $name;
			$res['title'] = $res['title'] ?? $name;

			$registry[] = rest_api_normalize_resource($res);
		}
	}

	$out .= "| Resource | Path | Realms (any of) | Default order | Related |\n|---|---|---|---|---|\n";

	foreach ($registry as $res) {
		$out .= '| ' . $res['title'] . ' | `/' . $res['path'] . '` | ' . implode(', ', $res['realm']) . ' | `' . rest_api_openapi_order_text($res['default_sort']) . '` | ' . implode(', ', array_map(function (int|string $c) use ($res): string {
			return '`/' . $res['path'] . '/{id}/' . $c . '`';
		}, array_keys($res['children']))) . " |\n";
	}

	foreach ($registry as $res) {
		$paths = $res['item'] ? '`GET /' . $res['path'] . '` (List), `GET /' . $res['path'] . '/{id}` (Get)' : '`GET /' . $res['path'] . '` (List only)';

		if ($res['path'] === 'graphs') {
			$paths .= ', `GET /graphs/{id}:render`, `GET /graphs/{id}:export`, `GET /graphs/{id}:listColumns`';
		} elseif ($res['path'] === 'graphTemplates') {
			$paths .= ', `GET /graphTemplates/{id}:listColumns`';
		}

		$out .= "\n## " . $res['title'] . "\n\n" . $paths . "\n\n" . $res['description'] . "\n\n";
		$out .= "| Field | Type | Default | Filters | Sort | Search | Description |\n|---|---|---|---|---|---|---|\n";

		foreach ($res['fields'] as $name => $field) {
			$desc = $field['description'];

			if (!empty($field['enum'])) {
				$desc .= ' Values: ' . implode(', ', $field['enum']) . '.';
			}

			if (cacti_sizeof($field['realm'])) {
				$desc .= ' Realm: ' . implode(', ', $field['realm']) . '.';
			}

			if (!empty($field['link'])) {
				$desc .= ' See `/' . $field['link'] . '`.';
			}

			$out .= '| `' . rest_api_json_name((string) $name) . '` | ' . $field['type'] . ' | ' . (in_array($name, $res['default_fields'], true) ? 'yes' : '') . ' | ' . implode(' ', array_map(function (string $symbol): string {
				return '`' . $symbol . '`';
			}, rest_api_filter_symbols($field['ops'], $field['type']))) . ' | ' . ($field['sort'] ? 'yes' : '') . ' | ' . ($field['search'] ? 'yes' : '') . ' | ' . str_replace('|', '\\|', $desc) . " |\n";
		}
	}

	return $out;
}
