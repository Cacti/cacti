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

use Cacti\HtmlSanitizer\UrlRule;
use Cacti\HtmlSanitizer\UrlValidator;

covers(UrlValidator::class);
mutates(UrlValidator::class);

/**
 * @param array<string>      $schemes
 * @param array<string>|null $hosts
 */
function url_validator_subject(array $schemes = ['http', 'https', 'mailto'], ?array $hosts = null, bool $relative = false, bool $https = false): UrlValidator {
	return new UrlValidator(new UrlRule($schemes, $hosts, $relative), $https);
}

it('returns an allowed absolute URL unchanged', function (string $url): void {
	expect(url_validator_subject()->validate($url))->toBe($url);
})->with([
	'https with path, query and fragment' => ['https://example.com/a/b?c=d&e=f#g'],
	'http'                                => ['http://example.com'],
	'upper-case scheme and host'          => ['HTTPS://Example.COM/'],
	'mailto'                              => ['mailto:someone@example.com'],
	'userinfo and port'                   => ['https://user:pw@example.com:8443/x'],
	'IPv6 literal'                        => ['http://[::1]:8080/'],
	'upper-case IPv6 literal'             => ['http://[::ABCD]/'],
	'percent-encoded path'                => ['https://example.com/a%20b'],
]);

it('rejects a scheme that is not allowed', function (string $url): void {
	expect(url_validator_subject()->validate($url))->toBeNull();
})->with([
	'javascript'            => ['javascript:alert(1)'],
	'mixed-case javascript' => ['JaVaScRiPt:alert(1)'],
	'vbscript'              => ['vbscript:msgbox(1)'],
	'data'                  => ['data:text/html,<script>alert(1)</script>'],
	'ftp not allowed here'  => ['ftp://example.com/'],
]);

it('rejects characters a browser would strip or reinterpret', function (string $url): void {
	expect(url_validator_subject(relative: true)->validate($url))->toBeNull();
})->with([
	'tab inside the scheme'            => ["java\tscript:alert(1)"],
	'newline inside the scheme'        => ["java\nscript:alert(1)"],
	'carriage return'                  => ["https://exa\rmple.com/"],
	'leading C0 control'               => ["\x01https://example.com/"],
	'NUL'                              => ["https://exa\x00mple.com/"],
	'DEL'                              => ["https://example.com/\x7F"],
	'backslash'                        => ['https:\\\\evil.com/'],
	'leading space'                    => [' javascript:alert(1)'],
	'trailing space'                   => ['https://example.com/ '],
	'inner space'                      => ['/a b'],
	'no-break space'                   => ["https://exa\u{A0}mple.com/"],
	'ideographic space'                => ["https://exa\u{3000}mple.com/"],
	'line separator'                   => ["https://example.com/\u{2028}"],
	'zero-width space'                 => ["java\u{200B}script:alert(1)"],
	'byte order mark'                  => ["\u{FEFF}javascript:alert(1)"],
	'right-to-left override'           => ["https://example.com\u{202E}/"],
	'C1 control'                       => ["https://example.com/\u{85}"],
	'invalid UTF-8'                    => ["https://example.com/\xFF"],
	'combining grapheme joiner'        => ["https://exa\u{34F}mple.com/"],
	'Hangul choseong filler'           => ["https://exa\u{115F}mple.com/"],
	'Hangul jungseong filler'          => ["https://exa\u{1160}mple.com/"],
	'Khmer inherent vowel'             => ["https://exa\u{17B4}mple.com/"],
	'Mongolian variation selector'     => ["https://exa\u{180B}mple.com/"],
	'Mongolian vowel separator'        => ["https://exa\u{180E}mple.com/"],
	'braille blank'                    => ["https://exa\u{2800}mple.com/"],
	'Hangul filler'                    => ["https://exa\u{3164}mple.com/"],
	'variation selector 16'            => ["https://exa\u{FE0F}mple.com/"],
	'half-width Hangul filler'         => ["https://exa\u{FFA0}mple.com/"],
	'supplementary variation selector' => ["https://exa\u{E0100}mple.com/"],
]);

it('requires exactly two slashes and a host after a special scheme', function (string $url): void {
	expect(url_validator_subject(['http', 'https', 'ftp', 'ws', 'wss', 'mailto'])->validate($url))->toBeNull();
})->with([
	'http without slashes' => ['http:example.com'],
	'https single slash'   => ['https:/example.com'],
	'https three slashes'  => ['https:///example.com'],
	'empty host'           => ['https://'],
	'empty host with path' => ['https:///'],
	'userinfo only'        => ['https://user@/x'],
	'ftp'                  => ['ftp:example.com'],
	'ws'                   => ['ws:example.com'],
	'wss'                  => ['wss:example.com'],
]);

it('accepts a special scheme followed by a host', function (string $url): void {
	expect(url_validator_subject(['ftp', 'ws', 'wss'])->validate($url))->toBe($url);
})->with([
	'ftp' => ['ftp://example.com/'],
	'ws'  => ['ws://example.com/'],
	'wss' => ['wss://example.com/'],
]);

it('rejects a percent-encoded host', function (): void {
	expect(url_validator_subject()->validate('https://ex%61mple.com/'))->toBeNull()
		->and(url_validator_subject(hosts: ['example.com'])->validate('https://ex%61mple.com/'))->toBeNull();
});

it('matches allowed hosts label-wise and case-insensitively', function (string $url, bool $allowed): void {
	$expected = $allowed ? $url : null;

	expect(url_validator_subject(['http', 'https', 'mailto', 'ssh'], ['example.com', 'cacti.net', '[::1]'], true)->validate($url))->toBe($expected);
})->with([
	'exact host'                   => ['https://example.com/', true],
	'second listed host'           => ['https://cacti.net/', true],
	'subdomain'                    => ['https://www.example.com/', true],
	'upper-case host'              => ['https://EXAMPLE.com/', true],
	'port and userinfo'            => ['https://user:pw@example.com:8080/x', true],
	'empty port'                   => ['https://example.com:/x', true],
	'IPv6 literal with port'       => ['http://[::1]:8080/', true],
	'scheme-relative'              => ['//example.com/x', true],
	'query directly after host'    => ['https://example.com?x', true],
	'fragment directly after host' => ['https://example.com#x', true],
	'suffix without a dot'         => ['https://evilexample.com/', false],
	'allowed host as a prefix'     => ['https://example.com.evil.com/', false],
	'userinfo hides the host'      => ['https://example.com@evil.com/', false],
	'at sign in the query'         => ['https://evil.com/?@example.com', false],
	'at sign in the fragment'      => ['https://evil.com#@example.com', false],
	'non-numeric port'             => ['https://example.com:abc/', false],
	'trailing dot'                 => ['https://example.com./', false],
	'scheme-relative other host'   => ['//evil.com/', false],
	'non-special scheme with host' => ['ssh://evil.com/', false],
	'non-special allowed host'     => ['ssh://example.com/', true],
	'hostless scheme'              => ['mailto:someone@evil.com', true],
]);

it('lets a hostless data URL bypass host restrictions', function (): void {
	expect(url_validator_subject(['data'], ['example.com'])->validate('data:image/png;base64,AAAA'))->toBe('data:image/png;base64,AAAA');
});

it('rejects relative references unless relative URLs are allowed', function (string $url): void {
	expect(url_validator_subject()->validate($url))->toBeNull()
		->and(url_validator_subject(relative: true)->validate($url))->toBe($url);
})->with([
	'path'            => ['a/b'],
	'absolute path'   => ['/a/b'],
	'query'           => ['?q=1'],
	'fragment'        => ['#top'],
	'empty'           => [''],
	'dot segment'     => ['./a:b'],
	'colon later'     => ['a/b:c'],
	'colon in query'  => ['?x:y'],
	'colon in anchor' => ['#a:b'],
	'scheme-relative' => ['//example.com/x'],
]);

it('rejects a relative reference whose first segment contains a colon', function (string $url): void {
	expect(url_validator_subject(relative: true)->validate($url))->toBeNull();
})->with([
	'digit first'           => ['1a:b'],
	'hyphen first'          => ['-x:y'],
	'percent-encoded colon' => ['%6aavascript:alert(1)'],
]);

it('rejects malformed scheme-relative references', function (string $url): void {
	expect(url_validator_subject(relative: true)->validate($url))->toBeNull();
})->with([
	'three slashes' => ['///example.com/'],
	'no host'       => ['//'],
]);

it('upgrades http to https when asked', function (): void {
	$validator = url_validator_subject(https: true);

	expect($validator->validate('http://example.com/x'))->toBe('https://example.com/x')
		->and($validator->validate('HTTP://example.com/'))->toBe('https://example.com/')
		->and($validator->validate('https://example.com/'))->toBe('https://example.com/')
		->and($validator->validate('mailto:a@example.com'))->toBe('mailto:a@example.com')
		->and(url_validator_subject()->validate('http://example.com/'))->toBe('http://example.com/');
});

it('rejects a host whose compatibility form contains a URL delimiter', function (string $url, ?array $hosts): void {
	expect(url_validator_subject(hosts: $hosts)->validate($url))->toBeNull();
})->with([
	'full-width solidus before an allowed suffix' => ["https://evil.example\u{FF0F}.good.example/", ['good.example']],
	'full-width commercial at'                    => ["https://good.example\u{FF20}evil.example/", null],
	'full-width number sign'                      => ["https://evil.example\u{FF03}.good.example/", null],
	'full-width colon'                            => ["https://good.example\u{FF1A}8080/", null],
	'full-width question mark'                    => ["https://good.example\u{FF1F}x/", null],
	'full-width percent sign'                     => ["https://good.example\u{FF05}41/", null],
	'full-width square bracket'                   => ["https://\u{FF3B}::1\u{FF3D}/", null],
]);

it('matches allowed hosts against the compatibility form a browser resolves', function (): void {
	$validator = url_validator_subject(hosts: ['good.example']);

	expect($validator->validate("https://\u{FF47}\u{FF4F}\u{FF4F}\u{FF44}.example/"))->toBe("https://\u{FF47}\u{FF4F}\u{FF4F}\u{FF44}.example/")
		->and($validator->validate("https://\u{FF25}VIL.example/"))->toBeNull()
		->and(url_validator_subject()->validate('https://bücher.example/'))->toBe('https://bücher.example/');
});

it('reads a host in a file URL only after two slashes', function (string $url, ?array $hosts, bool $accepted): void {
	expect(url_validator_subject(['file'], $hosts)->validate($url))->toBe($accepted ? $url : null);
})->with([
	'path without a host, any host'       => ['file:/etc/motd', null, true],
	'bare path without a host, any host'  => ['file:etc/motd', null, true],
	'empty host, any host'                => ['file:///etc/motd', null, true],
	'named host, any host'                => ['file://share.example/x', null, true],
	'path without a host, host list'      => ['file:/etc/motd', ['share.example'], false],
	'empty host, host list'               => ['file:///etc/motd', ['share.example'], false],
	'listed host'                         => ['file://share.example/x', ['share.example'], true],
	'unlisted host'                       => ['file://other.example/x', ['share.example'], false],
]);

it('treats an empty host as this machine only for file URLs', function (): void {
	expect(url_validator_subject(['http', 'ssh'])->validate('ssh:///x'))->toBeNull()
		->and(url_validator_subject(relative: true)->validate('///x'))->toBeNull()
		->and(url_validator_subject(['ssh'])->validate('ssh:x'))->toBe('ssh:x');
});

it('accepts data URLs of the listed media types only', function (string $url, bool $accepted): void {
	$validator = new UrlValidator(new UrlRule(['data', 'https'], dataTypes: ['image/png', 'image/gif']), false);

	expect($validator->validate($url))->toBe($accepted ? $url : null);
})->with([
	'listed type'                  => ['data:image/png;base64,AAAA', true],
	'second listed type'           => ['data:image/gif,GIF89a', true],
	'upper-case type'              => ['data:Image/PNG;base64,AAAA', true],
	'parameters before base64'     => ['data:image/png;name=a.png;base64,AAAA', true],
	'unlisted type'                => ['data:image/svg+xml;base64,AAAA', false],
	'listed type as a prefix'      => ['data:image/pngx;base64,AAAA', false],
	'listed type as a suffix'      => ['data:ximage/png;base64,AAAA', false],
	'no media type'                => ['data:;base64,AAAA', false],
	'no comma'                     => ['data:image/png;base64', false],
	'listed type only after comma' => ['data:text/html,image/png,x', false],
	'other schemes are unaffected' => ['https://example.com/a.png', true],
]);

it('accepts data URLs of any media type when no type list is given', function (): void {
	expect(url_validator_subject(['data'])->validate('data:text/plain,hi'))->toBe('data:text/plain,hi');
});

it('refuses data URLs longer than the size bound', function (): void {
	$validator = new UrlValidator(new UrlRule(['data', 'https'], dataBytes: 20), false);

	expect($validator->validate('data:image/png,12345'))->toBe('data:image/png,12345')
		->and($validator->validate('data:image/png,123456'))->toBeNull()
		->and($validator->validate('https://example.com/a-long-path.png'))->toBe('https://example.com/a-long-path.png');
});
