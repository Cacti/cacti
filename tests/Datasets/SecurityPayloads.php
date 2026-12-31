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

namespace Cacti\Tests\Datasets;

/**
 * Hostile input shared by the security tests. Pass a set to with():
 *
 *     test('...', function (string $payload) { ... })->with(SecurityPayloads::sql());
 *
 * These are methods, not dataset() calls, because Pest scopes a dataset to the
 * directory of the file that registers it, and core loads tests/Pest.php from
 * include/tests.
 */
final class SecurityPayloads {
	/** @return array<string, array{string}> */
	public static function sql(): array {
		return [
			'boolean tautology'      => ["' OR 1=1-- "],
			'stacked statement'      => ['1; DROP TABLE host-- '],
			'union select'           => ["' UNION SELECT username, password FROM user_auth-- "],
			'time delay'             => ["1' AND SLEEP(5)-- "],
			'comment truncation'     => ["admin'-- "],
			'sort direction'         => ['ASC, (SELECT CASE WHEN (1=1) THEN 1 ELSE 2 END)'],
			'identifier breakout'    => ['id` FROM user_auth-- '],
			'backslash before quote' => ["\\' OR 1=1-- "],
		];
	}

	/** @return array<string, array{string}> */
	public static function html(): array {
		return [
			'script element'          => ['<script>alert(1)</script>'],
			'double quoted attribute' => ['" onmouseover="alert(1)" autofocus="'],
			'single quoted attribute' => ["' onfocus='alert(1)' x='"],
			'backtick attribute'      => ['`onmouseover=alert(1)`'],
			'image error handler'     => ['<img src=x onerror=alert(1)>'],
			'closing title'           => ['</title><svg onload=alert(1)>'],
		];
	}

	/** @return array<string, array{string}> */
	public static function shell(): array {
		return [
			'command separator'    => ['x; id'],
			'pipe'                 => ['x | id'],
			'command substitution' => ['$(id)'],
			'backticks'            => ['`id`'],
			'single quote'         => ["x'; id; '"],
			'double quote'         => ['x" id "'],
			'line feed'            => ["x\nid"],
			'variable'             => ['$HOME'],
			'leading option'       => ['--help'],
		];
	}

	/** @return array<string, array{string}> */
	public static function offSiteUrls(): array {
		return [
			'other host'               => ['https://attacker.example/'],
			'protocol relative'        => ['//attacker.example/'],
			'host in user information' => ['https://cacti.example@attacker.example/'],
			'host as a prefix'         => ['https://cacti.example.attacker.example/'],
			'javascript'               => ['javascript:alert(1)'],
			'mixed case javascript'    => ['JaVaScRiPt:alert(1)'],
			'data'                     => ['data:text/html,<script>alert(1)</script>'],
			'header injection'         => ["/index.php\r\nSet-Cookie: x=1"],
			'encoded other host'       => ['%2F%2Fattacker.example%2F'],
			'encoded header injection' => ['%2Findex.php%0D%0ASet-Cookie%3A%20x%3D1'],
			'path traversal'           => ['/cacti/../admin.php'],
		];
	}
}
