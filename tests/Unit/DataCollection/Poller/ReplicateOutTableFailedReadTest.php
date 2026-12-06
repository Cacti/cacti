<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* replicate_out() hands replicate_out_table() the result of reading a source table.  An empty
 * result clears the collector's copy; a failed read (false) must leave it as it is. */

namespace ReplicateOutTableFailedReadTest;

/** Run the fixture in its own PHP process, so its database stand-ins stay out of this suite. */
function results() {
	static $results = null;

	if ($results === null) {
		$output = array();
		$status = 0;
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/fixtures/Core/Poller/ReplicateOutTableFailedRead.php') . ' 2>&1', $output, $status);

		expect($status)->toBe(0, implode("\n", $output));

		$results = json_decode(implode("\n", $output), true);
	}

	return $results;
}

test('a failed source read leaves the collector table untouched and is logged', function () {
	expect(results()['failed']['statements'])->toBe(array())
		->and(implode("\n", results()['failed']['log']))->toContain('user_auth_group')
		->and(implode("\n", results()['failed']['log']))->toContain('Remote Poller 2');
});

test('an empty source table still clears the collector table', function () {
	expect(results()['empty']['statements'])->toBe(array('TRUNCATE TABLE user_auth_group'));
});
