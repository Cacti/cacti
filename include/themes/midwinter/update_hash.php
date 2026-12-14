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

// a maintenance script for developers: run it from the command line only
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

function file_search(string $folder, array $pattern_array) : array {
	$return = [];
	$iti    = new RecursiveDirectoryIterator($folder);

	foreach (new RecursiveIteratorIterator($iti) as $file) {
		$fileParts = explode('.', $file);

		if (in_array(strtolower(array_pop($fileParts)), $pattern_array, true)) {
			$return[] = $file;
		}
	}

	return $return;
}

function file_hash(array $match) : string {
	global $cssFile;
	$md5File = dirname($cssFile) . '/' . $match[2];
	$md5Real = realpath($md5File);

	if ($md5Real === false || !is_file($md5Real)) {
		return $match[0];
	}
	$md5Hash = md5_file($md5Real);

	return $match[1] . $match[2] . '?' . $md5Hash . $match[4];
}

function file_update(string $cssFile) : void {
	$fileContents = file($cssFile);
	$patterns     = [];

	// @import url('file'), @import url("file"), @import 'file' and @import "file"
	$patterns['/(@import url\(\')([^?]*)(\?.*)*(\'\))/'] = 'file_hash';
	$patterns['/(@import url\(")([^?]*)(\?.*)*("\))/']   = 'file_hash';
	$patterns['/(@import \')([^?]*)(\?.*)*(\')/']        = 'file_hash';
	$patterns['/(@import ")([^?]*)(\?.*)*(")/']          = 'file_hash';

	$fileUpdated = preg_replace_callback_array($patterns, $fileContents);

	if ($fileContents != $fileUpdated) {
		print 'file_update(' . $cssFile . ")\n";
		file_put_contents($cssFile, $fileUpdated);
	}
}

global $cssFile;
$cssFiles   = file_search(__DIR__ . '/css', ['css']);
$cssFiles[] = __DIR__ . '/main.css';
$cssFiles[] = __DIR__ . '/billboard.midwinter.css';

// Child themes import midwinter's main.css, so its hash changes whenever a
// midwinter stylesheet does. Refresh them after midwinter, so each child picks
// up the new hash in the same run.
foreach (glob(dirname(__DIR__) . '/*/parent') ?: [] as $parentFile) {
	$childDir = dirname($parentFile);

	if (is_file($childDir . '/main.css')) {
		$cssFiles   = array_merge($cssFiles, file_search($childDir . '/css', ['css']));
		$cssFiles[] = $childDir . '/main.css';
	}
}

foreach ($cssFiles as $cssFile) {
	file_update($cssFile);
}

print PHP_EOL;
