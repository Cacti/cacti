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

/*
 * CactiPath::below() joins path pieces and CactiPath::rootOf() and
 * startsAtRoot() say where a path begins. Callers build plugin and cache
 * paths from them, so a join must never let a later piece replace the base.
 */

require_once dirname(__DIR__, 4) . '/lib/CactiPath.php';

describe('below', function () : void {
	it('joins pieces with one slash and tidies the result', function (array $pieces, string $expected) : void {
		expect(CactiPath::below(...$pieces))->toBe($expected);
	})->with([
		'plain'                     => [['/var/www', 'cacti', 'log'], '/var/www/cacti/log'],
		'slashes at the seams'      => [['/var/', '/log/', 'x.txt'], '/var/log/x.txt'],
		'empty pieces are left out' => [['/var', '', 'log'], '/var/log'],
		'no pieces'                 => [[], ''],
		'only empty pieces'         => [['', ''], ''],
		'dot segments resolve'      => [['/a/b', '../c'], '/a/c'],
		'relative base'             => [['rra', 'x.rrd'], 'rra/x.rrd'],
	]);

	it('does not let an absolute piece replace the base', function () : void {
		expect(CactiPath::below('/srv/cacti', '/etc/passwd'))->toBe('/srv/cacti/etc/passwd');
	});

	it('cannot climb above the root of an absolute base', function () : void {
		expect(CactiPath::below('/srv', '../../../etc'))->toBe('/etc');
	});

	it('joins onto a stream scheme without a doubled slash', function () : void {
		expect(CactiPath::below('https://', 'host', 'p'))->toBe('https://host/p');
	});
});

describe('rootOf and startsAtRoot', function () : void {
	it('names the root of a Unix path', function () : void {
		expect(CactiPath::rootOf('/a/b'))->toBe('/')
			->and(CactiPath::rootOf('a/b'))->toBe('')
			->and(CactiPath::rootOf(''))->toBe('');
	});

	it('does not count a URL scheme as a root', function () : void {
		expect(CactiPath::rootOf('https://example.test/x'))->toBe('');
	});

	it('reads a drive letter only for a Windows separator', function (string $path, string $separator, bool $expected) : void {
		expect(CactiPath::startsAtRoot($path, $separator))->toBe($expected);
	})->with([
		'drive on windows'            => ['C:\\data', '\\', true],
		'drive with slash on windows' => ['C:/data', '\\', true],
		'drive on unix is a name'     => ['C:/data', '/', false],
		'relative on windows'         => ['data\\x', '\\', false],
		'rooted on unix'              => ['/data', '/', true],
		'bare drive'                  => ['D:', '\\', true],
	]);
});

describe('tidy with a Windows separator', function () : void {
	it('turns backslashes into slashes and resolves dot segments', function () : void {
		expect(CactiPath::tidy('C:\\a\\.\\b\\..\\c', '\\'))->toBe('C:/a/c');
	});

	it('keeps a backslash as part of a Unix file name', function () : void {
		expect(CactiPath::tidy('/tmp/a\\b', '/'))->toBe('/tmp/a\\b');
	});

	it('cannot climb out of a drive root', function () : void {
		expect(CactiPath::tidy('C:\\..\\..\\x', '\\'))->toBe('C:/x');
	});

	it('keeps leading dot-dot segments of a relative path', function () : void {
		expect(CactiPath::tidy('../a/../../b'))->toBe('../../b');
	});
});
