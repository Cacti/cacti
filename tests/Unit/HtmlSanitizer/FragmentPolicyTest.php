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
use Cacti\HtmlSanitizer\ElementRule;
use Cacti\HtmlSanitizer\FragmentPolicy;
use Cacti\HtmlSanitizer\UrlRule;

covers(FragmentPolicy::class);
mutates(FragmentPolicy::class);

it('keeps safe formatting and absolute links in every fragment and sets the link relation', function (FragmentPolicy $fragment): void {
	expect($fragment->render('<p>Call <strong>IT</strong> or see <a href="https://help.example.org/x">help</a>.</p>'))
		->toBe('<p>Call <strong>IT</strong> or see <a href="https://help.example.org/x" rel="noopener noreferrer">help</a>.</p>');
})->with(FragmentPolicy::cases());

it('sets the link relation on image map areas too', function (FragmentPolicy $fragment): void {
	expect($fragment->render('<map><area href="https://help.example.org/x" rel="opener" alt="Help"></map>'))
		->toBe('<map><area href="https://help.example.org/x" rel="noopener noreferrer" alt="Help"></map>');
})->with(FragmentPolicy::cases());

it('removes active content from every fragment', function (FragmentPolicy $fragment): void {
	expect($fragment->render('<p onclick="x()">Hi<script>x()</script><a href="javascript:x()">y</a><iframe src="https://example.org/"></iframe><form><input></form><style>p{}</style></p>'))
		->toBe('<p>Hi<a rel="noopener noreferrer">y</a></p>');
})->with(FragmentPolicy::cases());

it('keeps plain text as the same text', function (FragmentPolicy $fragment): void {
	expect($fragment->render('Contact IT & Security if 2 < 3'))->toBe('Contact IT &amp; Security if 2 &lt; 3');
})->with(FragmentPolicy::cases());

it('accepts paths on the Cacti page and refuses them in e-mails, for links and images alike', function (): void {
	$html = '<a href="/cacti/index.php">home</a><img src="/cacti/images/logo.png" alt="Logo">';

	expect(FragmentPolicy::LoginFailureMessage->render($html))->toBe('<a href="/cacti/index.php" rel="noopener noreferrer">home</a><img src="/cacti/images/logo.png" alt="Logo">')
		->and(FragmentPolicy::AccountEmail->render($html))->toBe('<a rel="noopener noreferrer">home</a><img alt="Logo">');
});

it('builds every fragment on the safe defaults with unlisted elements unwrapped', function (FragmentPolicy $fragment): void {
	$policy = $fragment->policy();

	expect($policy->ruleFor('p'))->toBe(ElementRule::Keep)
		->and($policy->ruleFor('body'))->toBe(ElementRule::Unwrap)
		->and($policy->setAttributes)->toBe(['a' => ['rel' => 'noopener noreferrer'], 'area' => ['rel' => 'noopener noreferrer']])
		->and($policy->unlistedElements)->toBe(ElementRule::Unwrap)
		->and($policy->upgradeInsecure)->toBeFalse();
})->with(FragmentPolicy::cases());

it('gives the login page relative URLs and the e-mails absolute URLs only', function (): void {
	expect(FragmentPolicy::LoginFailureMessage->policy()->navigationUrls)->toEqual(new UrlRule(['http', 'https', 'mailto', 'tel'], relative: true))
		->and(FragmentPolicy::LoginFailureMessage->policy()->resourceUrls)->toEqual(new UrlRule(['http', 'https'], relative: true))
		->and(FragmentPolicy::AccountEmail->policy()->navigationUrls)->toEqual(new UrlRule(['http', 'https', 'mailto', 'tel']))
		->and(FragmentPolicy::AccountEmail->policy()->resourceUrls)->toEqual(new UrlRule(
			['http', 'https', 'cid', 'data'],
			dataTypes: ['image/png', 'image/gif', 'image/jpeg', 'image/webp'],
			dataBytes: 16384,
		));
});

it('substitutes template placeholders with their values encoded as text', function (): void {
	$body = FragmentPolicy::AccountEmail->renderTemplate(
		'Hello <b><USERNAME></b>, <a href="<PWDRESETLINK>">reset</a> at <CACTIURL>',
		[
			'<USERNAME>'     => 'o\'brien <i>&amp;</i> <CACTIURL>',
			'<PWDRESETLINK>' => 'https://cacti.example.org/auth_resetpassword.php?action=formreset&hash=abc',
			'<CACTIURL>'     => 'https://cacti.example.org/',
		]
	);

	expect($body)->toBe('Hello <b>o&apos;brien &lt;i&gt;&amp;amp;&lt;/i&gt; &lt;CACTIURL&gt;</b>, '
		. '<a href="https://cacti.example.org/auth_resetpassword.php?action=formreset&amp;hash=abc" rel="noopener noreferrer">reset</a> at https://cacti.example.org/');
});

it('keeps a substituted value inside an unquoted attribute value', function (): void {
	// A form feed is a control character libxml cannot hold, so it reads as U+FFFD.
	$body = FragmentPolicy::LoginFailureMessage->renderTemplate(
		'<a href=<USERNAME>>profile</a> <a href=/cacti/x title=<USERNAME>>x</a>',
		['<USERNAME>' => "jo title=added\tlang=xx\nhreflang=yy\fdir=rtl\rtranslate=no"]
	);

	expect($body)->toBe('<a rel="noopener noreferrer">profile</a> '
		. "<a href=\"/cacti/x\" title=\"jo title=added\tlang=xx\nhreflang=yy\u{FFFD}dir=rtl\rtranslate=no\" rel=\"noopener noreferrer\">x</a>");
});

it('reads an encoded value as the same text', function (): void {
	expect(FragmentPolicy::AccountEmail->renderTemplate('<p>User <USERNAME></p>', ['<USERNAME>' => 'a b=c']))->toBe('<p>User a b=c</p>');
});

it('leaves a template without placeholders as a cleaned fragment', function (): void {
	expect(FragmentPolicy::AccountEmail->renderTemplate('<p>Hi<script>x()</script></p>', []))->toBe('<p>Hi</p>');
});

it('keeps the content of elements it does not know, without their tags', function (FragmentPolicy $fragment): void {
	expect($fragment->render('<p>Your password is <PASSWORD>. <font color="red">Red</font> <center>Centre</center> end</p>'))
		->toBe('<p>Your password is . Red Centre end</p>');
})->with(FragmentPolicy::cases());

it('keeps the rest of a template after a placeholder Cacti does not fill in', function (): void {
	expect(FragmentPolicy::AccountEmail->renderTemplate('Hi <USERNAME>, your password is <PASSWORD>. Reset: <a href="<PWDRESETLINK>">link</a> end', [
		'<USERNAME>'     => 'joe',
		'<PWDRESETLINK>' => 'https://cacti.example.org/r',
	]))->toBe('Hi joe, your password is . Reset: <a href="https://cacti.example.org/r" rel="noopener noreferrer">link</a> end');
});

it('keeps a value placed where an attribute name goes from adding a live attribute', function (): void {
	// '=' is what ends an attribute name; encoded, the value stays part of a name
	// the policy does not keep (libxml then reads the '/' as closing the tag).
	expect(FragmentPolicy::AccountEmail->renderTemplate('<a <USERNAME>>x</a>', ['<USERNAME>' => 'href=https://evil.example/']))
		->toBe('<a rel="noopener noreferrer"></a>x');
});

it('keeps telephone links in every fragment', function (FragmentPolicy $fragment): void {
	expect($fragment->render('<a href="tel:+1-555-0100">Call</a>'))->toBe('<a href="tel:+1-555-0100" rel="noopener noreferrer">Call</a>');
})->with(FragmentPolicy::cases());

it('shows attached and inline raster images in e-mails only', function (string $src): void {
	$html = '<img src="' . $src . '" alt="Logo">';

	expect(FragmentPolicy::AccountEmail->render($html))->toBe($html)
		->and(FragmentPolicy::LoginFailureMessage->render($html))->toBe('<img alt="Logo">');
})->with([
	'attachment reference' => ['cid:logo@cacti.example'],
	'png'                  => ['data:image/png;base64,iVBORw0KGgo='],
	'gif'                  => ['data:image/gif;base64,R0lGODlhAQABAAAAACw='],
	'jpeg'                 => ['data:image/jpeg;base64,/9j/4AAQ'],
	'webp'                 => ['data:IMAGE/WEBP;base64,UklGRg=='],
]);

it('refuses data URLs of any other type or over the size bound in e-mails', function (string $src): void {
	expect(FragmentPolicy::AccountEmail->render('<img src="' . $src . '" alt="x">'))->toBe('<img alt="x">');
})->with([
	'svg image'        => ['data:image/svg+xml;base64,PHN2Zz4='],
	'html'             => ['data:text/html;base64,PGI+'],
	'no media type'    => ['data:;base64,AAAA'],
	'octet stream'     => ['data:application/octet-stream;base64,AAAA'],
	'png prefix trick' => ['data:image/pngx;base64,AAAA'],
	'over 16 KiB'      => ['data:image/png;base64,' . str_repeat('A', 16384)],
]);

it('accepts an inline image of exactly the size bound in e-mails', function (): void {
	$src = 'data:image/png;base64,' . str_repeat('A', 16384 - 22);

	expect(FragmentPolicy::AccountEmail->render('<img src="' . $src . '">'))->toBe('<img src="' . $src . '">');
});

it('does not accept attachment or data URLs as e-mail links', function (): void {
	expect(FragmentPolicy::AccountEmail->render('<a href="cid:x@y">a</a><a href="data:image/png;base64,AAAA">b</a>'))
		->toBe('<a rel="noopener noreferrer">a</a><a rel="noopener noreferrer">b</a>');
});

it('keeps the fallback image of a picture element in e-mails', function (): void {
	$html = '<picture><source srcset="https://cacti.example/logo.webp" type="image/webp"><img src="cid:logo@cacti.example" alt="Cacti"></picture><p>Welcome</p>';

	expect(FragmentPolicy::AccountEmail->render($html))->toBe($html);
});
