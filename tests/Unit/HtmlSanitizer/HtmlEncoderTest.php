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

use Cacti\HtmlSanitizer\HtmlEncoder;

covers(HtmlEncoder::class);
mutates(HtmlEncoder::class);

it('encodes every markup-significant character', function (): void {
	expect(HtmlEncoder::encode('<a href="x" title=\'y\'>&amp;`'))
		->toBe('&lt;a href=&quot;x&quot; title=&apos;y&apos;&gt;&amp;amp;&#96;');
});

it('leaves plain and non-ASCII text untouched', function (): void {
	expect(HtmlEncoder::encode("plain héllo \u{2603} \u{A0}"))->toBe("plain héllo \u{2603} \u{A0}");
});

it('substitutes invalid UTF-8 sequences instead of returning an empty string', function (): void {
	expect(HtmlEncoder::encode("a\xFFb"))->toBe("a\u{FFFD}b");
});

it('encodes the empty string to the empty string', function (): void {
	expect(HtmlEncoder::encode(''))->toBe('');
});

/*
 * Parity corpus: lib/html.php loads cleanly in isolation, so the test calls
 * the real html_escape_attr() rather than copying expected literals. The
 * corpus is valid UTF-8 only: html_escape_attr() does not pass ENT_SUBSTITUTE,
 * and the sanitizer never encodes invalid UTF-8 (it rejects such input first).
 */
it('matches html_escape_attr() byte for byte', function (string $input): void {
	require_once __DIR__ . '/../../../lib/html.php';

	expect(HtmlEncoder::encode($input))->toBe(html_escape_attr($input));
})->with([
	'ascii text'             => ['plain text'],
	'double quote'           => ['say "hi"'],
	'single quote'           => ["it's"],
	'backtick'               => ['`cmd`'],
	'ampersand'              => ['a & b'],
	'existing entity'        => ['&amp; &lt; &#39; &#x27;'],
	'angle brackets'         => ['<script>alert(1)</script>'],
	'mixed quotes'           => ['"\'`<>&'],
	'non-ASCII'              => ["caf\u{E9} \u{4E2D}\u{6587} \u{1F600}"],
	'no-break space'         => ["a\u{A0}b"],
	'control characters'     => ["a\x01b\x7Fc"],
	'newline and tab'        => ["a\nb\tc\r"],
	'equals and slash'       => ['a=b/c'],
	'percent and hash'       => ['%3Cx%3E#frag'],
	'unicode quotes'         => ["\u{201C}x\u{201D}"],
	'full-width brackets'    => ["\u{FF1C}script\u{FF1E}"],
	'single character'       => ['x'],
	'entity-like without ;'  => ['&amp &lt'],
	'numeric references'     => ['&#0; &#x0; &#96;'],
	'backslash'              => ['a\\b'],
]);
