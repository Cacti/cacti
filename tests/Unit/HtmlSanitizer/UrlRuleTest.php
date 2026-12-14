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
use Cacti\HtmlSanitizer\InvalidRuleException;
use Cacti\HtmlSanitizer\UrlRule;

covers(UrlRule::class);
mutates(UrlRule::class);

it('accepts absolute URLs on any host and no relative references by default', function (): void {
	$rule = new UrlRule(['https']);

	expect($rule->schemes)->toBe(['https'])
		->and($rule->hosts)->toBeNull()
		->and($rule->relative)->toBeFalse()
		->and($rule->dataTypes)->toBeNull()
		->and($rule->dataBytes)->toBeNull();
});

it('stores schemes and hosts in lower case as lists', function (): void {
	$rule = new UrlRule(['a' => 'HTTPS', 'b' => 'Tel', 'web+cacti', 'a.b-c'], ['x' => 'Example.COM', '[::1]', 'my_host-1.example', '10.0.0.1'], true);

	expect($rule->schemes)->toBe(['https', 'tel', 'web+cacti', 'a.b-c'])
		->and($rule->hosts)->toBe(['example.com', '[::1]', 'my_host-1.example', '10.0.0.1'])
		->and($rule->relative)->toBeTrue();
});

it('allows an empty host list, which no host matches', function (): void {
	expect((new UrlRule(['https'], []))->hosts)->toBe([]);
});

it('refuses malformed schemes and hosts', function (array $schemes, ?array $hosts, string $message): void {
	expect(fn () => new UrlRule($schemes, $hosts))->toThrow(InvalidRuleException::class, $message);
})->with([
	'scheme with a colon'        => [['https:'], null, '"https:" cannot be used as a URL scheme.'],
	'scheme starting with digit' => [['1x'], null, '"1x" cannot be used as a URL scheme.'],
	'empty scheme'               => [[''], null, '"" cannot be used as a URL scheme.'],
	'host with a slash'          => [['https'], ['example.com/'], '"example.com/" cannot be used as a URL host.'],
	'empty host'                 => [['https'], [''], '"" cannot be used as a URL host.'],
	'percent-encoded host'       => [['https'], ['ex%61mple.com'], '"ex%61mple.com" cannot be used as a URL host.'],
	'empty label'                => [['https'], ['a..b'], '"a..b" cannot be used as a URL host.'],
	'unclosed literal'           => [['https'], ['[::1'], '"[::1" cannot be used as a URL host.'],
]);

it('stores data URL media types in lower case as a list, with a size bound', function (): void {
	$rule = new UrlRule(['data'], dataTypes: ['x' => 'IMAGE/PNG', 'image/svg+xml', 'application/vnd.a-b.c_d'], dataBytes: 0);

	expect($rule->dataTypes)->toBe(['image/png', 'image/svg+xml', 'application/vnd.a-b.c_d'])
		->and($rule->dataBytes)->toBe(0);
});

it('refuses malformed data URL media types and a negative size bound', function (?array $types, ?int $bytes, string $message): void {
	expect(fn () => new UrlRule(['data'], dataTypes: $types, dataBytes: $bytes))->toThrow(InvalidRuleException::class, $message);
})->with([
	'no subtype'        => [['image'], null, '"image" cannot be used as a data URL media type.'],
	'parameter'         => [['image/png;base64'], null, '"image/png;base64" cannot be used as a data URL media type.'],
	'empty type'        => [['/png'], null, '"/png" cannot be used as a data URL media type.'],
	'wildcard'          => [['image/*'], null, '"image/*" cannot be used as a data URL media type.'],
	'space'             => [['image/ png'], null, '"image/ png" cannot be used as a data URL media type.'],
	'negative bound'    => [null, -1, 'A data URL size bound cannot be negative; -1 bytes was requested.'],
]);
