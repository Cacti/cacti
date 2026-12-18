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
 * Resolve a reported page parameter to a known Cacti script basename.
 *
 * Accepts either a bare script filename or a local URL containing a query
 * string, strips the path to its basename, and verifies it is either a
 * registered Cacti realm page or an existing top-level PHP script under
 * the Cacti installation directory.
 *
 * @param mixed                $raw_page    Raw page parameter from the request; only a string can name a page
 * @param array<string, mixed> $known_pages Map of registered Cacti script filenames
 * @param string               $base_path   Filesystem path to the Cacti installation root
 *
 * @return string|null Validated script basename, or null when unrecognized
 */
function help_resolve_error_page(mixed $raw_page, array $known_pages, string $base_path) : ?string {
	if (!is_string($raw_page) || str_contains($raw_page, "\0")) {
		return null;
	}

	$raw_page = trim($raw_page);

	if ($raw_page === '') {
		return null;
	}

	$path = parse_url($raw_page, PHP_URL_PATH);

	if (!is_string($path) || $path === '') {
		return null;
	}

	$candidate = basename($path);

	if (preg_match('/^[a-zA-Z0-9_]+\.php$/', $candidate) !== 1) {
		return null;
	}

	if (array_key_exists($candidate, $known_pages)) {
		return $candidate;
	}

	$root = rtrim($base_path, '/\\');

	if ($root !== '' && is_file($root . '/' . $candidate)) {
		return $candidate;
	}

	return null;
}

/**
 * Validate that a reported HTTP error status is within the 4xx/5xx range.
 *
 * @param int $status HTTP error status code
 */
function help_error_status_is_valid(int $status) : bool {
	return $status >= 400 && $status <= 599;
}

/**
 * Reduce a requested help page to a bare documentation page name.
 *
 * The help icon sends names such as Devices.html, so only letters, digits,
 * underscores, dots and dashes are kept, and a .html or .md ending is dropped.
 *
 * @param string $raw_page Raw page parameter from the request
 *
 * @return string|null Page name without extension, or null when nothing usable remains
 */
function help_doc_page_name(string $raw_page) : ?string {
	$page = preg_replace('/[^A-Za-z0-9_.\-]/', '', basename($raw_page));
	$page = preg_replace('/\.(html|md)$/i', '', (string) $page);

	if (!is_string($page) || preg_match('/[A-Za-z0-9]/', $page) !== 1) {
		return null;
	}

	return $page;
}

/**
 * Return the address of a help page.
 *
 * Help opens on www.cacti.net/docs unless only local documentation is used,
 * in which case the page must exist in the docs folder as .html or .md.
 *
 * @param string $page       Page name from help_doc_page_name()
 * @param bool   $local_only Whether Local Page Help Only is enabled
 * @param string $docs_path  Filesystem path to the local docs folder
 * @param string $docs_url   URL of the local docs folder, ending in a slash
 *
 * @return string|null Help page address, or null when the local page is missing
 */
function help_doc_location(string $page, bool $local_only, string $docs_path, string $docs_url) : ?string {
	if (!$local_only) {
		return 'https://www.cacti.net/docs/' . $page . '.html';
	}

	$docs_path = rtrim($docs_path, '/\\');

	foreach (['.html', '.md'] as $extension) {
		if ($docs_path !== '' && is_file($docs_path . '/' . $page . $extension)) {
			return $docs_url . $page . $extension;
		}
	}

	return null;
}
