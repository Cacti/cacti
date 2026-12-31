<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * ReportIt's report functions, global as the plugin's are. Each records its
 * call in $GLOBALS['reportit_calls'] so a test can see which actions the
 * Reports page dispatched. The test files that use them share one process,
 * so they load these from here rather than each declaring its own copy.
 */

if (!function_exists('api_reportit_delete_report')) {
	function api_reportit_delete_report($id) {
		$GLOBALS['reportit_calls'][] = "delete $id";
	}
}

if (!function_exists('api_reportit_take_ownership')) {
	function api_reportit_take_ownership($id, $user) {
		$GLOBALS['reportit_calls'][] = "own $id $user";
	}
}

if (!function_exists('api_reportit_duplicate_report')) {
	function api_reportit_duplicate_report($id, $name) {
		$GLOBALS['reportit_calls'][] = "duplicate $id $name";
	}
}
