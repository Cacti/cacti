<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// The real function writes with an upsert that only MySQL accepts.
if (!function_exists('update_replication_crc')) {
	function update_replication_crc(int $poller_id, string $variable) : void {
	}
}
