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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Parse a systemd unit file into section => directive => list of values.
 *
 * @param string $path The unit file
 *
 * @return array<string, array<string, list<string>>>
 */
function queue_service_unit(string $path) : array {
	$unit    = [];
	$section = '';

	foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
		$line = trim($line);

		if ($line === '' || str_starts_with($line, '#')) {
			continue;
		}

		if (preg_match('/^\[(\w+)\]$/', $line, $match) === 1) {
			$section = $match[1];

			continue;
		}

		[$key, $value]            = explode('=', $line, 2);
		$unit[$section][$key][] = $value;
	}

	return $unit;
}

beforeEach(function () {
	$this->path = dirname(__DIR__, 4) . '/service/cacti-queue@.service';
	$this->unit = queue_service_unit($this->path);
});

it('starts the queue worker after a local database server without starting one', function () {
	$after = preg_split('/\s+/', implode(' ', $this->unit['Unit']['After']));
	$wants = preg_split('/\s+/', implode(' ', $this->unit['Unit']['Wants'] ?? []));

	expect($after)->toContain('mariadb.service')
		->and($after)->toContain('mysqld.service')
		->and($after)->toContain('mysql.service')
		->and($after)->toContain('network-online.target')
		->and($wants)->toBe(['network-online.target'])
		->and((string) file_get_contents($this->path))->toContain('Wants=mariadb.service');
});

it('confines the queue worker with systemd sandboxing', function () {
	$service = $this->unit['Service'];

	expect($service)->toMatchArray([
		'NoNewPrivileges'         => ['yes'],
		'PrivateTmp'              => ['yes'],
		'ProtectSystem'           => ['strict'],
		'ProtectHome'             => ['yes'],
		'PrivateDevices'          => ['yes'],
		'ProtectKernelTunables'   => ['yes'],
		'ProtectKernelModules'    => ['yes'],
		'ProtectKernelLogs'       => ['yes'],
		'ProtectControlGroups'    => ['yes'],
		'RestrictAddressFamilies' => ['AF_UNIX AF_INET AF_INET6'],
		'CapabilityBoundingSet'   => [''],
		'SystemCallFilter'        => ['@system-service'],
		'LockPersonality'         => ['yes'],
		'RestrictRealtime'        => ['yes'],
		'RestrictSUIDSGID'        => ['yes'],
	])->and($service['ReadWritePaths'])->toBe(['-/var/www/html/cacti/log -/var/www/html/cacti/rra']);
});

it('leaves executable memory allowed for the PCRE and opcache JIT compilers', function () {
	expect($this->unit['Service'])->not->toHaveKey('MemoryDenyWriteExecute')
		->and((string) file_get_contents($this->path))->toContain('MemoryDenyWriteExecute');
});

it('tells administrators to override the account and paths with a drop-in', function () {
	$source = (string) file_get_contents($this->path);

	expect($source)->toContain('systemd drop-in')
		->and($source)->toContain('ReadWritePaths')
		->and($this->unit['Service']['ExecStart'])->toBe(['/usr/bin/php /var/www/html/cacti/cli/queue_worker.php --queue=%i']);
});
