<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

$spikekillSource = file_get_contents(__DIR__ . '/../../../lib/spikekill.php');

if ($spikekillSource === false) {
	throw new RuntimeException('Unable to read lib/spikekill.php');
}

test('SpikeKill dump and backup names use the system random source', function () use ($spikekillSource) {
	$start = strpos($spikekillSource, 'public function remove_spikes()');
	$end   = strpos($spikekillSource, 'execute the dump command', $start);

	expect($start)->not->toBeFalse();
	expect($end)->not->toBeFalse();

	$body = substr($spikekillSource, $start, $end - $start);

	expect($body)->toContain('$this->seed = bin2hex(random_bytes(8));');
	expect($body)->toContain("'.dump.' . \$this->seed");
	expect($body)->toContain("'.backup.' . \$this->seed . '.rrd'");
	expect($spikekillSource)->not->toContain('mt_rand(');
});
