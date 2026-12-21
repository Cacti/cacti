<?php
declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once __DIR__ . '/exporter.php';

function cacti_exporter_configuration_cli(array $argv, array $profiles, string $prefix): int {
	global $data_source_types;
	$script    = basename($argv[0] ?? 'configure_exporter.php');
	$arguments = array_slice($argv, 1);

	if (count($arguments) === 1 && in_array($arguments[0], ['--version', '-V', '-v'], true)) {
		print 'Cacti Exporter Configuration Utility, Version ' . get_cacti_cli_version() . ', ' . COPYRIGHT_YEARS . PHP_EOL;

		return 0;
	}

	if (!$arguments || array_intersect($arguments, ['--help', '-H', '-h'])) {
		print "Configure an exporter on the data collector assigned to the device.\n";
		print "Usage: {$script} --host-id=ID --profile=PROFILE --url=https://HOST:PORT/metrics [--bearer-env=ENV_NAME] [--allow-http]\n";
		print "       {$script} --host-id=ID --profile=PROFILE --remove\n";

		return 0;
	}
	$options = [];

	foreach ($arguments as $argument) {
		$parts = explode('=', $argument, 2);
		$key   = $parts[0];

		if (!in_array($key, ['--host-id', '--profile', '--url', '--bearer-env', '--allow-http', '--remove'], true) || isset($options[$key])) {
			fwrite(STDERR, "Unknown or duplicate option. Use --help.\n");

			return 1;
		}
		$options[$key] = $parts[1] ?? true;
	}
	$id      = $options['--host-id'] ?? '';
	$profile = $options['--profile'] ?? '';

	if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,9}$/D', $id) || (float) $id > 2147483647 ||
		!is_string($profile) || !isset($profiles[$profile])) {
		fwrite(STDERR, "A valid host ID and supported profile are required.\n");

		return 1;
	}
	$collector_id = cacti_exporter_poller_id();

	if ($collector_id < 1) {
		fwrite(STDERR, "A valid local data collector identity is required.\n");

		return 1;
	}
	$host = db_fetch_row_prepared('SELECT id, poller_id FROM host WHERE id = ?', [(int) $id]);

	if (!is_array($host) || !$host || (int) $host['poller_id'] !== $collector_id) {
		fwrite(STDERR, "Device missing or assigned to another data collector. Run this command on its assigned collector.\n");

		return 1;
	}
	$key = $prefix . $id . '_' . $profile;

	if (isset($options['--remove'])) {
		if (count($options) !== 3 || $options['--remove'] !== true) {
			fwrite(STDERR, "--remove cannot be combined with endpoint options.\n");

			return 1;
		}

		if (!cacti_exporter_write_setting($key, null)) {
			fwrite(STDERR, "Exporter configuration removal failed.\n");

			return 1;
		}
		print "Exporter configuration removed; existing graphs will receive unknown samples.\n";

		return 0;
	}
	// Match the DST capability map used by native RRD creation. Help and removal
	// must remain available even when an administrator selected an old mode.
	$requires_dderive = array_filter($profiles[$profile]['fields'] ?? [], static fn (array $field): bool => ($field['rrd_type'] ?? '') === 'DDERIVE');

	if ($requires_dderive && ($data_source_types[7] ?? null) !== 'DDERIVE') {
		fwrite(STDERR, "Fractional cumulative exporter metrics require configured RRDtool 1.5+ with DDERIVE.\n");

		return 1;
	}
	$config = ['url' => $options['--url'] ?? null, 'allow_http' => isset($options['--allow-http'])];

	if (isset($options['--bearer-env'])) {
		$config['bearer_env'] = $options['--bearer-env'];
	}

	if ((isset($options['--allow-http']) && $options['--allow-http'] !== true) || !cacti_exporter_validate_config($config)) {
		fwrite(STDERR, "Invalid endpoint. Use HTTPS without credentials or query strings; cleartext requires --allow-http and forbids bearer authentication.\n");

		return 1;
	}
	$value = cacti_exporter_serialize_config($config);

	if ($value === null) {
		fwrite(STDERR, "Serialized exporter configuration exceeds the supported size or encoding.\n");

		return 1;
	}

	if (!cacti_exporter_write_setting($key, $value)) {
		fwrite(STDERR, "Exporter configuration save failed; transactional local settings are required.\n");

		return 1;
	}
	print "Exporter configuration saved. Run the exporter data query to discover accessible metrics.\n";

	return 0;
}
