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
 * Regression corpus of parser-differential and mutation-XSS shaped inputs,
 * named by the behaviour they pin. Each entry is [input, expected output]
 * under the corpus policy: the safe defaults plus the raw text, form and
 * foreign-content elements, so their handling is exercised rather than
 * simply removed.
 */

use Cacti\HtmlSanitizer\SanitizerPolicy;

function html_sanitizer_corpus_policy(): SanitizerPolicy {
	$policy = SanitizerPolicy::safeDefaults();

	foreach (['noscript', 'xmp', 'noembed', 'noframes', 'iframe', 'textarea', 'title', 'style', 'script', 'plaintext', 'svg', 'math', 'form', 'select', 'option'] as $element) {
		$policy = $policy->keepElement($element);
	}

	return $policy;
}

/**
 * @return array<string, array{string, string}>
 */
function html_sanitizer_corpus(): array {
	return [
		'comment cannot hide markup'                                            => ['<!-- <img src=x onerror=alert(1)> -->ok', 'ok'],
		'conditional comment is removed'                                        => ['<!--[if IE]><b>x</b><![endif]-->ok', 'ok'],
		'cdata section stays text'                                              => ['<![CDATA[<img src=x onerror=alert(1)>]]>', '&lt;![CDATA[<img>]]&gt;'],
		'processing instruction is removed'                                     => ['<?xml version="1.0"?>ok', 'ok'],
		'doctype in input is ignored'                                           => ['<!DOCTYPE html>ok', 'ok'],
		'closing noscript tag in an attribute stays encoded'                    => ['<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>', '<noscript><p title="&lt;/noscript&gt;&lt;img src=x onerror=alert(1)&gt;"></p></noscript>'],
		'nested raw text closers stay encoded'                                  => ['<xmp><p title="</xmp><img src=x onerror=alert(1)>">x</p></xmp>', '<xmp><p title="&lt;/xmp&gt;&lt;img src=x onerror=alert(1)&gt;">x</p></xmp>'],
		'textarea closer in attribute stays encoded'                            => ['<textarea><p title="</textarea><img src=x onerror=alert(1)>"></p></textarea>', '<textarea><p title="&lt;/textarea&gt;&lt;img src=x onerror=alert(1)&gt;"></p></textarea>'],
		'title closer in text stays encoded'                                    => ['<title>&lt;/title&gt;&lt;img src=x onerror=alert(1)&gt;</title>', '<title>&lt;/title&gt;&lt;img src=x onerror=alert(1)&gt;</title>'],
		'iframe children are sanitised like any content'                        => ['<iframe><img src=x onerror=alert(1)></iframe>', '<iframe><img></iframe>'],
		'noembed and noframes closers stay text'                                => ['<noembed>&lt;/noembed&gt;</noembed><noframes>&lt;/noframes&gt;</noframes>', '<noembed>&lt;/noembed&gt;</noembed><noframes>&lt;/noframes&gt;</noframes>'],
		'style is always removed'                                               => ['<style>*{x:expression(alert(1))}</style>ok', 'ok'],
		'script is always removed'                                              => ['<script>alert(1)</script>ok', 'ok'],
		'encoded script markup stays text'                                      => ['&lt;script&gt;alert(1)&lt;/script&gt;', '&lt;script&gt;alert(1)&lt;/script&gt;'],
		'plaintext is always removed'                                           => ['ok<plaintext><b>x</b>', 'ok'],
		'svg and math are removed'                                              => ['<svg><script>alert(1)</script></svg><math><mi>x</mi></math>ok', 'ok'],
		'svg foreign object is removed'                                         => ['<svg><foreignObject><p>x</p></foreignObject></svg>ok', 'ok'],
		'math style closer is removed'                                          => ['<math><style><img src=x onerror=alert(1)></style></math>ok', 'ok'],
		'attribute value cannot close the tag'                                  => ['<p title=\'"><img src=x onerror=alert(1)>\'>x</p>', '<p title="&quot;&gt;&lt;img src=x onerror=alert(1)&gt;">x</p>'],
		'backtick attribute value'                                              => ['<p title=`x`>y</p>', '<p title="&#96;x&#96;">y</p>'],
		'event handler is removed'                                              => ['<p onclick="alert(1)" title="t">x</p>', '<p title="t">x</p>'],
		'upper-case event handler is removed'                                   => ['<P ONMOUSEOVER=alert(1)>x</P>', '<p>x</p>'],
		'scheme split by a tab is rejected'                                     => ['<a href="java&#x09;script:alert(1)">x</a>', '<a>x</a>'],
		'scheme split by a newline is rejected'                                 => ['<a href="java&#x0A;script:alert(1)">x</a>', '<a>x</a>'],
		'entity-encoded scheme is rejected'                                     => ['<a href="&#106;&#97;vascript:alert(1)">x</a>', '<a>x</a>'],
		'upper-case scheme is rejected'                                         => ['<a href="JAVASCRIPT:alert(1)">x</a>', '<a>x</a>'],
		'leading space before scheme is rejected'                               => ['<a href=" javascript:alert(1)">x</a>', '<a>x</a>'],
		'zero-width space in scheme is rejected'                                => ["<a href=\"java\u{200B}script:alert(1)\">x</a>", '<a>x</a>'],
		'data image is rejected by default'                                     => ['<img src="data:image/svg+xml;base64,PHN2Zz4=">', '<img>'],
		'vbscript is rejected'                                                  => ['<a href="vbscript:msgbox(1)">x</a>', '<a>x</a>'],
		'backslash host is rejected'                                            => ['<a href="https:\\\\evil.com/">x</a>', '<a>x</a>'],
		'safe link is kept and encoded'                                         => ['<a href="https://example.com/?a=1&b=2">x</a>', '<a href="https://example.com/?a=1&amp;b=2">x</a>'],
		'full-width brackets stay text'                                         => ["\u{FF1C}script\u{FF1E}alert(1)\u{FF1C}/script\u{FF1E}", "\u{FF1C}script\u{FF1E}alert(1)\u{FF1C}/script\u{FF1E}"],
		'unclosed tags are closed'                                              => ['<b><i>x', '<b><i>x</i></b>'],
		'stray end tags are dropped'                                            => ['</b>x</i>', 'x'],
		'nested forms are flattened'                                            => ['<form><form>x</form></form>', '<form></form><form>x</form>'],
		'nested tables are kept'                                                => ['<table><tr><td><table><tr><td>x</td></tr></table></td></tr></table>', '<table><tr><td><table><tr><td>x</td></tr></table></td></tr></table>'],
		'stray table content stays in place'                                    => ['<table><td>x</td><b>y</b></table>', '<table><td>x</td><b>y</b></table>'],
		'nested anchors are split'                                              => ['<a><a>x</a></a>', '<a></a><a>x</a>'],
		'deep nesting is bounded'                                               => [str_repeat('<b>', 300) . 'x', str_repeat('<b>', 128) . str_repeat('</b>', 128)],
		'lone less-than stays text'                                             => ['a < b', 'a &lt; b'],
		'double less-than stays text'                                           => ['<<b>x</b>', '&lt;<b>x</b>'],
		'entity text round-trips encoded'                                       => ['&amp;lt;script&amp;gt;', '&amp;lt;script&amp;gt;'],
		'unknown entity stays literal'                                          => ['&foo; &nbsp;', "&amp;foo; \u{A0}"],
		'NUL reference becomes replacement'                                     => ['a&#0;b', "a\u{FFFD}b"],
		'document wrappers are unwrapped'                                       => ['<html><body><p>x</p></body></html>', '<p>x</p>'],
		'head markup in a body is flattened'                                    => ['<head><title>x</title></head><p>y</p>', '<title>x</title><p>y</p>'],
		'base element is dropped when not allowed'                              => ['<base href="https://evil.com/"><a href="x">y</a>', '<a>y</a>'],
		'meta refresh is dropped when meta is not allowed'                      => ['<meta http-equiv="refresh" content="0;url=javascript:alert(1)">ok', 'ok'],
		'form action script URL is removed'                                     => ['<form action="javascript:alert(1)"><b>x</b></form>', '<form><b>x</b></form>'],
		'option markup is sanitised'                                            => ['<select><option><img src=x onerror=alert(1)></option></select>', '<select><option><img></option></select>'],
		'clobbering attributes are removed'                                     => ['<img name="x" id="y" class="z" alt="a">', '<img alt="a">'],
		'style attribute is removed'                                            => ['<p style="background:url(javascript:alert(1))">x</p>', '<p>x</p>'],
		'bad srcset candidate is removed'                                       => ['<img srcset="https://e.com/a.png 1x, javascript:alert(1) 2x">', '<img srcset="https://e.com/a.png 1x">'],
		'opener link type is removed'                                           => ['<a href="https://e.com/" target="_blank" rel="opener">x</a>', '<a href="https://e.com/" target="_blank">x</a>'],
		'dangling markup target is removed'                                     => ['<a target="x<b">y</a>', '<a>y</a>'],
		'mixed-case names are lowered'                                          => ['<DiV TiTlE=x>y</dIv>', '<div title="x">y</div>'],
		'invalid UTF-8 yields nothing'                                          => ["<b>\xC3\x28</b>", ''],
		'unknown elements are dropped'                                          => ['<x-widget>secret</x-widget>ok', 'ok'],
		'self-closing paragraph with slash attributes'                          => ['<p/title="x"/>y</p>', '<p></p>y'],
	];
}
