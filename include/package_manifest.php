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

declare(strict_types = 1);

/**
 * Read a compressed package for the manifest without adding the defaults
 * or decoding the public key as the importer's detail view would do.
 *
 * @return array<string, mixed>|null
 */
function package_manifest_read(string $file) : ?array {
	$data = file_get_contents("compress.zlib://$file");

	if ($data === false || $data === '') {
		return null;
	}

	$xml = simplexml_load_string($data);

	if ($xml === false) {
		return null;
	}

	$package = xml_to_array($xml);

	if (!is_array($package) || !is_array($package['info'] ?? null)) {
		return null;
	}

	return $package;
}
