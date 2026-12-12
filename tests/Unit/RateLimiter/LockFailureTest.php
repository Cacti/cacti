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

declare(strict_types = 1);

use Cacti\RateLimiter\Exception\LimiterException;
use Cacti\RateLimiter\Exception\StorageContentionException;
use Cacti\RateLimiter\Exception\StorageException;
use Cacti\RateLimiter\LockFailure;

mutates(LockFailure::class);

/** A PDOException as PDO raises it: SQLSTATE as the code, driver error number in errorInfo. */
function lf_error(string $sqlstate, int $number, string $message) : PDOException {
	$error            = new PDOException($message);
	$error->errorInfo = [$sqlstate, $number, $message];
	(new ReflectionProperty(Exception::class, 'code'))->setValue($error, $sqlstate);

	return $error;
}

it('treats a database that cannot be used as unavailable storage, so the attempt proceeds', function (Throwable $failure, string $reason) {
	$classified = LockFailure::classify($failure);

	expect($classified)->toBeInstanceOf(StorageException::class)
		->and($classified)->not->toBeInstanceOf(StorageContentionException::class)
		->and($classified->getMessage())->toBe('Limiter storage failed: ' . $reason)
		->and($classified->getPrevious())->toBe(($failure instanceof StorageException ? $failure->getPrevious() : null) ?? $failure);
})->with([
	'missing table'      => fn () => [lf_error('42S02', 1146, "Table 'cacti.rate_limiter_state' doesn't exist"), "Table 'cacti.rate_limiter_state' doesn't exist"],
	'wrapped missing'    => fn () => [new StorageException('Limiter storage failed: gone', previous: lf_error('42S02', 1146, "Table 'cacti.rate_limiter_state' doesn't exist")), "Table 'cacti.rate_limiter_state' doesn't exist"],
	'read only'          => fn () => [lf_error('25006', 1792, 'Cannot execute statement in a READ ONLY transaction'), 'Cannot execute statement in a READ ONLY transaction'],
	'read only server'   => fn () => [lf_error('HY000', 1290, 'The MariaDB server is running with the --read-only option'), 'The MariaDB server is running with the --read-only option'],
	'disk full'          => fn () => [lf_error('HY000', 1114, "The table 'rate_limiter_state' is full"), "The table 'rate_limiter_state' is full"],
	'connection lost'    => fn () => [lf_error('HY000', 2006, 'MySQL server has gone away'), 'MySQL server has gone away'],
	'node not ready'     => fn () => [lf_error('08S01', 1047, 'WSREP has not yet prepared node for application use'), 'WSREP has not yet prepared node for application use'],
	'duplicate key'      => fn () => [lf_error('23000', 1062, 'Duplicate entry'), 'Duplicate entry'],
	'no driver error'    => fn () => [new StorageException('Limiter storage failed: gone away'), 'Limiter storage failed: gone away'],
]);

it('treats a lock wait timeout or a deadlock that outlasted the retries as contention, so the attempt is refused', function (Throwable $failure, string $reason) {
	$classified = LockFailure::classify($failure);

	expect($classified)->toBeInstanceOf(StorageContentionException::class)
		->and($classified)->toBeInstanceOf(LimiterException::class)
		->and($classified->getMessage())->toBe('The limiter record is busy and the attempt cannot be counted: ' . $reason)
		->and($classified->getPrevious())->toBe($failure instanceof StorageException ? $failure->getPrevious() : $failure);
})->with([
	'lock wait timeout'  => fn () => [lf_error('HY000', 1205, 'Lock wait timeout exceeded'), 'Lock wait timeout exceeded'],
	'deadlock'           => fn () => [lf_error('40001', 1213, 'Deadlock found'), 'Deadlock found'],
	'wrapped deadlock'   => fn () => [new StorageException('Limiter storage failed: Deadlock found', previous: lf_error('40001', 1213, 'Deadlock found')), 'Deadlock found'],
]);
