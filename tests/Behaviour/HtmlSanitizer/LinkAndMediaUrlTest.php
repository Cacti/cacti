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

use Cacti\HtmlSanitizer\MarkupFilter;
use Cacti\HtmlSanitizer\SanitizerPolicy;
use Cacti\HtmlSanitizer\UrlRule;

function link_media_behaviour_links(SanitizerPolicy $policy, string $href): string {
	return (new MarkupFilter($policy->keepElement('a', 'href')))->clean('<a href="' . htmlspecialchars($href, ENT_QUOTES) . '">x</a>');
}

test('Links to web and mail addresses are kept and script URLs are removed', function (): void {
	// Given the default link schemes
	$policy = new SanitizerPolicy();

	// When links with several schemes are cleaned
	// Then web and mail links keep their address and the others lose it
	expect(link_media_behaviour_links($policy, 'https://example.org/a?b=c'))->toBe('<a href="https://example.org/a?b=c">x</a>')
		->and(link_media_behaviour_links($policy, 'mailto:ops@example.org'))->toBe('<a href="mailto:ops@example.org">x</a>')
		->and(link_media_behaviour_links($policy, 'javascript:run()'))->toBe('<a>x</a>')
		->and(link_media_behaviour_links($policy, 'data:text/html,hi'))->toBe('<a>x</a>');
});

test('A scheme disguised with whitespace, controls or entities is not accepted', function (string $href): void {
	// Given the default link schemes
	$policy = new SanitizerPolicy();

	// When a link hides a script scheme
	$output = link_media_behaviour_links($policy, $href);

	// Then the address is removed
	expect($output)->toBe('<a>x</a>');
})->with([
	'tab inside the scheme'        => ["java\tscript:run()"],
	'leading space'                => [' javascript:run()'],
	'leading control character'    => ["\x01javascript:run()"],
	'upper case scheme'            => ['JAVASCRIPT:run()'],
	'zero-width space'             => ["java\u{200B}script:run()"],
	'backslash host separator'     => ['https:\\\\example.org'],
]);

test('Entity-encoded markup in an attribute is decoded before the URL check', function (): void {
	// Given the safe defaults
	$filter = new MarkupFilter(SanitizerPolicy::safeDefaults());

	// When the scheme is written with character references
	$output = $filter->clean('<a href="&#106;avascript&colon;run()">x</a>');

	// Then the decoded script URL is still removed
	expect($output)->toBe('<a>x</a>');
});

test('Links can be limited to a list of hosts and their subdomains', function (): void {
	// Given links limited to example.org
	$policy = (new SanitizerPolicy())->withNavigationUrls(new UrlRule(['https'], ['example.org']));

	// When links to several hosts are cleaned
	// Then only example.org and its subdomains keep their address
	expect(link_media_behaviour_links($policy, 'https://example.org/'))->toBe('<a href="https://example.org/">x</a>')
		->and(link_media_behaviour_links($policy, 'https://docs.example.org/'))->toBe('<a href="https://docs.example.org/">x</a>')
		->and(link_media_behaviour_links($policy, 'https://example.org.evil.test/'))->toBe('<a>x</a>')
		->and(link_media_behaviour_links($policy, 'https://example.org@evil.test/'))->toBe('<a>x</a>');
});

test('Relative links are removed unless the navigation rule accepts them', function (): void {
	// Given a policy with and without relative links
	$strict  = new SanitizerPolicy();
	$relaxed = (new SanitizerPolicy())->withNavigationUrls(new UrlRule(['https'], relative: true));

	// When a path-only link is cleaned
	// Then only the relaxed policy keeps it
	expect(link_media_behaviour_links($strict, '/cacti/index.php'))->toBe('<a>x</a>')
		->and(link_media_behaviour_links($relaxed, '/cacti/index.php'))->toBe('<a href="/cacti/index.php">x</a>');
});

test('Plain HTTP addresses are upgraded when the policy asks for it', function (): void {
	// Given a policy that upgrades insecure URLs
	$policy = (new SanitizerPolicy())->upgradeInsecureUrls();

	// When an http link is cleaned
	$output = link_media_behaviour_links($policy, 'http://example.org/x');

	// Then it points to the https address
	expect($output)->toBe('<a href="https://example.org/x">x</a>');
});

test('Images follow the resource rule independently of links', function (): void {
	// Given links to any web host but images only from cdn.example.org
	$policy = (new SanitizerPolicy())->keepElement('img', 'src', 'alt')->withResourceUrls(new UrlRule(['https'], ['cdn.example.org']));

	// When images from two hosts are cleaned
	$output = (new MarkupFilter($policy))->clean('<img src="https://cdn.example.org/a.png" alt="a"><img src="https://tracker.test/p.gif" alt="b">');

	// Then the second image loses its source
	expect($output)->toBe('<img src="https://cdn.example.org/a.png" alt="a"><img alt="b">');
});

test('Data URLs for images are only accepted when the resource rule lists data', function (): void {
	// Given the default resource rule and one that adds data
	$image   = '<img src="data:image/png;base64,iVBORw0KGgo=">';
	$default = (new SanitizerPolicy())->keepElement('img', 'src');
	$data    = $default->withResourceUrls(new UrlRule(['https', 'data']));

	// When an inline image is cleaned
	// Then only the policy with data keeps it
	expect((new MarkupFilter($default))->clean($image))->toBe('<img>')
		->and((new MarkupFilter($data))->clean($image))->toBe('<img src="data:image/png;base64,iVBORw0KGgo=">');
});
