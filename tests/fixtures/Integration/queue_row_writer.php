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

/*
 * A concurrent writer for QueueDatabaseTransportIntegrationTest. It locks one
 * queue_messages row, prints "locked", waits until the parent's UPDATE is
 * blocked on that lock, then gives the row a new reservation token and
 * commits. Usage: php queue_row_writer.php <row-id>
 */

if (PHP_SAPI !== 'cli') {
	exit(1);
}

$dsn = (string) getenv('CACTI_QUEUE_TEST_DSN');
$db  = new PDO($dsn, (string) (getenv('CACTI_QUEUE_TEST_USER') ?: 'root'), (string) (getenv('CACTI_QUEUE_TEST_PASSWORD') ?: ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$id  = (int) ($argv[1] ?? 0);

$db->beginTransaction();
$db->prepare('SELECT id FROM queue_messages WHERE id = ? FOR UPDATE')->execute([$id]);

print "locked\n";
fflush(STDOUT);

// Wait until another session is blocked on this row's lock.
$waiting  = $db->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE 'UPDATE queue_messages%'");
$deadline = microtime(true) + 10;

do {
	usleep(20000);
	$waiting->execute();
	$blocked = (int) $waiting->fetchColumn();
} while ($blocked === 0 && microtime(true) < $deadline);

$db->prepare("UPDATE queue_messages SET reservation_token = REPEAT('z', 48) WHERE id = ?")->execute([$id]);
$db->commit();

print $blocked > 0 ? "changed\n" : "timeout\n";
