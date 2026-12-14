<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\RrdRestoreFileOwnership;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * rrdtool_restore_file_ownership() gives an RRDfile back the owner, group and mode it had before
 * 'rrdtool tune' replaced it. It must not follow a symbolic link, including one that replaces the
 * path after the first check. The production function runs against recorded filesystem calls.
 */

$root = dirname(__DIR__, 3);

function check($condition, $message) {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

function reset_fixture($stat) {
	$GLOBALS['fixture_stat']  = $stat;
	$GLOBALS['fixture_swap']  = array();
	$GLOBALS['fixture_nlink'] = array();
	$GLOBALS['fixture_calls'] = array();
	$GLOBALS['fixture_log']   = array();
}

function cacti_log($message, $output = false, $logopt = 'WEBUI') {
	$GLOBALS['fixture_log'][] = $message;
}

function lstat($path) {
	return isset($GLOBALS['fixture_stat'][$path]) ? $GLOBALS['fixture_stat'][$path] + array('nlink' => $GLOBALS['fixture_nlink'][$path] ?? 1) : false;
}

function clearstatcache($clear_realpath_cache = false, $filename = '') {
}

// a path in fixture_swap reports a regular file that many times, then a symbolic link
function is_link($path) {
	if (($GLOBALS['fixture_swap'][$path] ?? 0) > 0) {
		$GLOBALS['fixture_swap'][$path]--;

		return false;
	}

	return isset($GLOBALS['fixture_swap'][$path]);
}

function is_file($path) {
	return isset($GLOBALS['fixture_stat'][$path]);
}

function fileowner($path) {
	return $GLOBALS['fixture_stat'][$path]['uid'];
}

function filegroup($path) {
	return $GLOBALS['fixture_stat'][$path]['gid'];
}

function fileperms($path) {
	return $GLOBALS['fixture_stat'][$path]['mode'];
}

function chown($path, $uid) {
	throw new \RuntimeException('chown() follows a symbolic link');
}

function chgrp($path, $gid) {
	throw new \RuntimeException('chgrp() follows a symbolic link');
}

function lchown($path, $uid) {
	$GLOBALS['fixture_calls'][]            = 'lchown';
	$GLOBALS['fixture_stat'][$path]['uid'] = $uid;

	return true;
}

function lchgrp($path, $gid) {
	$GLOBALS['fixture_calls'][]            = 'lchgrp';
	$GLOBALS['fixture_stat'][$path]['gid'] = $gid;

	return true;
}

function chmod($path, $mode) {
	$GLOBALS['fixture_calls'][]             = 'chmod';
	$GLOBALS['fixture_stat'][$path]['mode'] = 0100000 | $mode;

	return true;
}

\cacti_fixture_source_function($root . '/lib/rrd.php', 'rrdtool_restore_file_ownership', __NAMESPACE__);

$before = array('uid' => 48, 'gid' => 48, 'mode' => 0100660);

// An RRDfile that stays a regular file gets its owner, group and mode back.
reset_fixture(array('/rra/a.rrd' => array('uid' => 1000, 'gid' => 1000, 'mode' => 0100600)));
check(rrdtool_restore_file_ownership('/rra/a.rrd', $before) === true, 'a regular file is restored');
check($GLOBALS['fixture_calls'] === array('lchown', 'lchgrp', 'chmod'), 'the owner and group are set without following a link, then the mode');
check($GLOBALS['fixture_stat']['/rra/a.rrd'] === $before, 'the owner, group and mode are restored');

// A symbolic link is left alone from the first check.
reset_fixture(array('/rra/b.rrd' => array('uid' => 1000, 'gid' => 1000, 'mode' => 0100600)));
$GLOBALS['fixture_swap'] = array('/rra/b.rrd' => 0);
check(rrdtool_restore_file_ownership('/rra/b.rrd', $before) === false, 'a symbolic link is not restored');
check($GLOBALS['fixture_calls'] === array(), 'nothing is changed through a symbolic link');
check(preg_grep('/no longer a regular file/', $GLOBALS['fixture_log']) !== array(), 'a symbolic link is logged');

// A path replaced by a symbolic link after the first check is not given a mode, and its target keeps its own.
reset_fixture(array('/rra/c.rrd' => array('uid' => 1000, 'gid' => 1000, 'mode' => 0100600)));
$GLOBALS['fixture_swap'] = array('/rra/c.rrd' => 1);
check(rrdtool_restore_file_ownership('/rra/c.rrd', $before) === false, 'a path replaced by a symbolic link is not restored');
check(!in_array('chmod', $GLOBALS['fixture_calls'], true) && $GLOBALS['fixture_stat']['/rra/c.rrd']['mode'] === 0100600, 'a symbolic link is not given a mode');
check(preg_grep('/no longer a regular file/', $GLOBALS['fixture_log']) !== array(), 'a path replaced by a symbolic link is logged');

// An RRDfile with another hard link is not changed, because the link shares its inode.
reset_fixture(array('/rra/d.rrd' => array('uid' => 1000, 'gid' => 1000, 'mode' => 0100600)));
$GLOBALS['fixture_nlink'] = array('/rra/d.rrd' => 2);
check(rrdtool_restore_file_ownership('/rra/d.rrd', $before) === false, 'a hard-linked RRDfile is not restored');
check($GLOBALS['fixture_calls'] === array() && $GLOBALS['fixture_stat']['/rra/d.rrd']['mode'] === 0100600, 'a hard-linked RRDfile is not changed');
check(preg_grep('/no longer a regular file/', $GLOBALS['fixture_log']) !== array(), 'a hard-linked RRDfile is logged');

// Only the permission bits are restored, never setuid, setgid or sticky.
reset_fixture(array('/rra/e.rrd' => array('uid' => 48, 'gid' => 48, 'mode' => 0100600)));
check(rrdtool_restore_file_ownership('/rra/e.rrd', array('uid' => 48, 'gid' => 48, 'mode' => 0107660)) === true, 'a mode with special bits is restored');
check($GLOBALS['fixture_stat']['/rra/e.rrd']['mode'] === 0100660, 'the setuid, setgid and sticky bits are not restored');

print json_encode(array('passed' => 'rrd-restore-file-ownership')) . "\n";
