<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

test('replication removes only the poller items that the main server no longer has', function () {
	$output = [];
	$status = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/fixtures/Core/Poller/ReplicateStalePollerItems.php') . ' 2>&1', $output, $status);
	expect($status)->toBe(0, implode("\n", $output));
	expect(json_decode(implode("\n", $output), true))->toBe([
		'failed read'  => [1208, '1:in,1:new,1:out,2:Value,3:value,4:,5:in,1600:Saved', false],
		'failed check' => [1208, '1:in,1:new,1:out,2:Value,3:value,4:,5:in,1600:Saved', true],
		'kept'         => [6, '1:in,1:new,2:Value,4:,5:in,1600:Saved', false],
	]);
})->skip(!getenv('PROCESS_DB_HOST'), 'Set PROCESS_DB_HOST to a disposable server with CREATE DATABASE permission');

test('a full replication removes stale poller items right after the update', function () {
	$source = file_get_contents(dirname(__DIR__, 2) . '/lib/poller.php');

	expect($source)->toMatch('/replicate_out_table\(\$rcnn_id, \$data, \'poller_item\'.*?;\s+\/\/ [^\n]+\s+replicate_out_stale_poller_items\(\$rcnn_id, \$data, \$remote_poller_id\);/');
});
