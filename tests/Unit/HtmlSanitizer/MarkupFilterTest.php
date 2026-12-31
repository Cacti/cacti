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
use Cacti\HtmlSanitizer\HtmlElementRegistry;
use Cacti\HtmlSanitizer\MarkupFilter;
use Cacti\HtmlSanitizer\SanitizerContext;
use Cacti\HtmlSanitizer\SanitizerPolicy;
use Cacti\HtmlSanitizer\UrlRule;

covers(MarkupFilter::class);
mutates(MarkupFilter::class);

function markup_filter_safe(): MarkupFilter {
	return new MarkupFilter(SanitizerPolicy::safeDefaults());
}

function markup_filter_clean_with(SanitizerPolicy $policy, string $html): string {
	return (new MarkupFilter($policy))->clean($html);
}

describe('element rules', function (): void {
	it('keeps only top-level text under the empty policy', function (): void {
		expect(markup_filter_clean_with(new SanitizerPolicy(), 'a<b>x</b>c'))->toBe('ac');
	});

	it('removes the tag but keeps the content of an unwrapped element', function (): void {
		expect(markup_filter_clean_with((new SanitizerPolicy())->forUnlistedElements(ElementRule::Unwrap), 'a<b>x<i>y</i></b>c'))->toBe('axyc');
	});

	it('keeps unlisted elements when the unlisted rule keeps them', function (): void {
		expect(markup_filter_clean_with((new SanitizerPolicy())->forUnlistedElements(ElementRule::Keep), '<x-widget>q</x-widget>'))->toBe('<x-widget>q</x-widget>');
	});

	it('unwraps a kept element whose parsed name is not a plain name', function (): void {
		expect(markup_filter_clean_with((new SanitizerPolicy())->forUnlistedElements(ElementRule::Keep), '<x.y>q</x.y>'))->toBe('q');
	});

	it('removes script, plaintext, style, svg and math whatever the policy says', function (string $html): void {
		$policy = (new SanitizerPolicy())->forUnlistedElements(ElementRule::Keep);

		foreach (['script', 'plaintext', 'style', 'svg', 'math'] as $element) {
			$policy = $policy->keepElement($element, ...HtmlElementRegistry::attributesFor($element));
		}

		expect(markup_filter_clean_with($policy, $html))->toBe('ok');
	})->with([
		'script'    => ['<script>alert(1)</script>ok'],
		'style'     => ['<style>p{}</style>ok'],
		'svg'       => ['<svg><g>x</g></svg>ok'],
		'math'      => ['<math><mi>x</mi></math>ok'],
		'plaintext' => ['ok<plaintext><b>x</b>'],
	]);

	it('renders void elements without an end tag', function (): void {
		expect(markup_filter_safe()->clean('<p>a<br>b<hr><img alt="x"></p>'))->toBe('<p>a<br>b</p><hr><img alt="x">');
	});

	it('keeps what follows a void element that libxml nests content in', function (string $element, string $expected): void {
		// libxml's HTML 4 parser does not know these HTML void elements and puts
		// the following content inside them; a browser reads it as siblings.
		$filter = new MarkupFilter(SanitizerPolicy::safeDefaults()->keepElement('i'));
		$output = $filter->clean('<p>a<' . $element . '>b<i>c</i></p>');

		expect($output)->toBe($expected)
			->and($filter->clean($output))->toBe($output);
	})->with([
		'kept source'   => ['source', '<p>a<source>b<i>c</i></p>'],
		'kept track'    => ['track', '<p>a<track>b<i>c</i></p>'],
		'kept wbr'      => ['wbr', '<p>a<wbr>b<i>c</i></p>'],
		'removed embed' => ['embed', '<p>ab<i>c</i></p>'],
	]);

	it('keeps what follows an unwrapped void element', function (): void {
		expect(markup_filter_clean_with(SanitizerPolicy::safeDefaults()->unwrapElement('wbr'), '<p>a<wbr>b</p>'))->toBe('<p>ab</p>');
	});

	it('counts a removed void element towards the depth bound of what follows it', function (): void {
		// embed is outside the safe set: removed, but what libxml nested in it stays one level deeper.
		expect(markup_filter_safe()->clean(str_repeat('<span>', 126) . '<embed><b>x</b>'))->toBe(str_repeat('<span>', 126) . '<b>x</b>' . str_repeat('</span>', 126))
			->and(markup_filter_safe()->clean(str_repeat('<span>', 127) . '<embed><b>x</b>'))->toBe(str_repeat('<span>', 127) . str_repeat('</span>', 127));
	});

	it('drops a void element and what libxml nests in it past the depth bound', function (): void {
		expect(markup_filter_safe()->clean(str_repeat('<span>', 128) . '<wbr>x'))->toBe(str_repeat('<span>', 128) . str_repeat('</span>', 128));
	});

	it('restructures to a stable result when unwrapping lifts block content into a paragraph', function (): void {
		$policy = (new SanitizerPolicy())->keepElement('p')->keepElement('div')->unwrapElement('x-b');

		expect(markup_filter_clean_with($policy, '<p><x-b><div>y</div></x-b></p>'))->toBe('<p></p><div>y</div>');
	});

	it('bounds nesting depth and drops deeper content', function (): void {
		$output = markup_filter_safe()->clean(str_repeat('<span>', 200) . 'deep');

		expect($output)->toBe(str_repeat('<span>', 128) . str_repeat('</span>', 128));
	});

	it('keeps content at the deepest permitted level', function (): void {
		$output = markup_filter_safe()->clean(str_repeat('<span>', 127) . 'deep');

		expect($output)->toBe(str_repeat('<span>', 127) . 'deep' . str_repeat('</span>', 127));
	});

	it('counts unwrapped elements towards the depth bound', function (): void {
		$policy = (new SanitizerPolicy())->unwrapElement('span')->keepElement('b');

		expect(markup_filter_clean_with($policy, str_repeat('<span>', 127) . '<b>x</b>'))->toBe('<b>x</b>')
			->and(markup_filter_clean_with($policy, str_repeat('<span>', 128) . '<b>x</b>'))->toBe('');
	});

	it('bounds nesting depth in the head context too', function (): void {
		$policy = (new SanitizerPolicy())->keepElement('title')->keepElement('b');

		expect((new MarkupFilter($policy))->clean('<title>' . str_repeat('<b>', 200) . 'x', SanitizerContext::Head))
			->toBe('<title>' . str_repeat('<b>', 127) . str_repeat('</b>', 127) . '</title>');
	});

	it('never emits comments, processing instructions or doctypes', function (): void {
		expect(markup_filter_safe()->clean('<!DOCTYPE html><!-- c --><?php x ?><b>ok</b>'))->toBe('<b>ok</b>');
	});
});

describe('attributes', function (): void {
	it('keeps listed attributes in source order and drops the rest', function (): void {
		expect(markup_filter_safe()->clean('<p id="i" title="t" class="c" lang="en">x</p>'))->toBe('<p title="t" lang="en">x</p>');
	});

	it('never emits event handler attributes even when kept by name', function (): void {
		$policy = (new SanitizerPolicy())->keepElement('p', 'onclick', 'ONMOUSEOVER', 'title')->setAttribute('p', 'onload', 'x');

		expect(markup_filter_clean_with($policy, '<p onclick="a()" onmouseover="b()" title="t">x</p>'))->toBe('<p title="t">x</p>');
	});

	it('drops attribute names outside the conservative pattern', function (): void {
		$policy = new SanitizerPolicy(
			elementRules: ['p' => ElementRule::Keep],
			attributes: ['p' => ['a.b' => true, '_c' => true, ':d' => true, 'title' => true]],
		);

		expect(markup_filter_clean_with($policy, '<p a.b="1" _c="2" :d="3" title="t">x</p>'))->toBe('<p title="t">x</p>');
	});

	it('keeps the first of duplicate attributes', function (): void {
		expect(markup_filter_safe()->clean('<p title="first" TITLE="second">x</p>'))->toBe('<p title="first">x</p>');
	});

	it('encodes attribute values and always double-quotes them', function (): void {
		expect(markup_filter_safe()->clean("<p title='a\"b`c<d>&amp;amp;'>x</p>"))->toBe('<p title="a&quot;b&#96;c&lt;d&gt;&amp;amp;">x</p>');
	});

	it('sets attribute values over input and appends missing ones', function (): void {
		$policy = SanitizerPolicy::safeDefaults()
			->setAttribute('a', 'rel', 'noopener noreferrer')
			->setAttribute('a', 'title', 'forced');

		expect(markup_filter_clean_with($policy, '<a title="mine" href="https://example.com/">x</a>'))
			->toBe('<a title="forced" href="https://example.com/" rel="noopener noreferrer">x</a>');
	});

	it('applies set attributes only to kept elements', function (): void {
		$policy = (new SanitizerPolicy())->unwrapElement('a')->setAttribute('a', 'rel', 'noopener');

		expect(markup_filter_clean_with($policy, '<a>x</a>'))->toBe('x');
	});

	it('validates set URL attributes like any other', function (): void {
		$policy = (new SanitizerPolicy())->keepElement('a')->setAttribute('a', 'href', 'javascript:alert(1)');

		expect(markup_filter_clean_with($policy, '<a>x</a>'))->toBe('<a>x</a>');
	});
});

describe('URL attributes', function (): void {
	it('applies the navigation rule to attributes a reader follows', function (string $element, string $attribute): void {
		$policy = (new SanitizerPolicy())->keepElement($element, $attribute);

		expect(markup_filter_clean_with($policy, "<{$element} {$attribute}=\"mailto:a@example.com\">x</{$element}>"))
			->toBe("<{$element} {$attribute}=\"mailto:a@example.com\">x</{$element}>")
			->and(markup_filter_clean_with($policy, "<{$element} {$attribute}=\"javascript:alert(1)\">x</{$element}>"))
			->toBe("<{$element}>x</{$element}>");
	})->with([
		'a href'              => ['a', 'href'],
		'cite on any element' => ['x-c', 'cite'],
		'form action'         => ['form', 'action'],
		'button formaction'   => ['button', 'formaction'],
		'blockquote cite'     => ['blockquote', 'cite'],
		'longdesc'            => ['x-l', 'longdesc'],
	]);

	it('applies the navigation rule to href on area', function (): void {
		$policy = (new SanitizerPolicy())->keepElement('map')->keepElement('area', 'href');

		expect(markup_filter_clean_with($policy, '<map><area href="mailto:a@example.com"></map>'))->toBe('<map><area href="mailto:a@example.com"></map>');
	});

	it('applies the resource rule to attributes the browser fetches', function (string $attribute): void {
		$policy = (new SanitizerPolicy())->keepElement('x-m', $attribute);

		expect(markup_filter_clean_with($policy, "<x-m {$attribute}=\"https://example.com/m\">x</x-m>"))
			->toBe("<x-m {$attribute}=\"https://example.com/m\">x</x-m>")
			->and(markup_filter_clean_with($policy, "<x-m {$attribute}=\"mailto:a@example.com\">x</x-m>"))
			->toBe('<x-m>x</x-m>');
	})->with(['src', 'poster', 'data', 'background', 'lowsrc', 'codebase', 'archive', 'classid', 'ping', 'manifest', 'xlink:href', 'href']);

	it('validates every srcset candidate', function (string $value, string $expected): void {
		$policy = (new SanitizerPolicy())->keepElement('img', 'srcset')->keepElement('link', 'imagesrcset')->withResourceUrls(new UrlRule(['https', 'data']));

		expect(markup_filter_clean_with($policy, '<img srcset="' . $value . '">'))->toBe($expected === '' ? '<img>' : '<img srcset="' . $expected . '">')
			->and(markup_filter_clean_with($policy, '<link imagesrcset="' . $value . '">'))->toBe($expected === '' ? '<link>' : '<link imagesrcset="' . $expected . '">');
	})->with([
		'single URL'               => ['https://e.com/a.png', 'https://e.com/a.png'],
		'density and width'        => ['https://e.com/a.png 1x, https://e.com/b.png 640w', 'https://e.com/a.png 1x, https://e.com/b.png 640w'],
		'bad candidate removed'    => ['https://e.com/a.png 1x, javascript:alert(1) 2x', 'https://e.com/a.png 1x'],
		'fractional density'       => ['https://e.com/a.png 1.5x,https://e.com/b.png .5x', 'https://e.com/a.png 1.5x, https://e.com/b.png .5x'],
		'trailing comma on URL'    => ['https://e.com/a.png, https://e.com/b.png 2x', 'https://e.com/a.png, https://e.com/b.png 2x'],
		'data URL keeps its comma' => ['data:image/png;base64,AAAA 1x', 'data:image/png;base64,AAAA 1x'],
		'invalid descriptor'       => ['https://e.com/a.png 1q, https://e.com/b.png 2x', 'https://e.com/b.png 2x'],
		'extra whitespace'         => ['  https://e.com/a.png   2x  ,  ', 'https://e.com/a.png 2x'],
		'no valid candidate'       => ['javascript:alert(1) 1x', ''],
		'only separators'          => [' , , ', ''],
	]);
});

describe('special attribute rules', function (): void {
	it('keeps only valid browsing context keywords and names in target', function (string $target, ?string $expected): void {
		$output = markup_filter_safe()->clean('<a target="' . $target . '">x</a>');

		expect($output)->toBe($expected === null ? '<a>x</a>' : '<a target="' . $expected . '">x</a>');
	})->with([
		'blank'                      => ['_blank', '_blank'],
		'self in upper case'         => ['_SELF', '_SELF'],
		'parent'                     => ['_parent', '_parent'],
		'top'                        => ['_top', '_top'],
		'name'                       => ['graphs', 'graphs'],
		'name with underscore later' => ['a_b', 'a_b'],
		'unknown keyword'            => ['_evil', null],
		'keyword prefix'             => ['_blankx', null],
		'keyword suffix'             => ['x_blank', 'x_blank'],
		'less-than sign'             => ['a&lt;b', null],
		'tab character'              => ['a&#9;b', null],
		'delete character'           => ['a&#x7F;b', null],
		'empty'                      => ['', null],
	]);

	it('applies target rules on area too but not on other elements', function (): void {
		$policy = (new SanitizerPolicy())->keepElement('map')->keepElement('area', 'target')->keepElement('x-t', 'target');

		expect(markup_filter_clean_with($policy, '<map><area target="_evil"></map><x-t target="_evil">x</x-t>'))->toBe('<map><area></map><x-t target="_evil">x</x-t>');
	});

	it('removes the opener link type', function (string $rel, ?string $expected): void {
		$output = markup_filter_safe()->clean('<a rel="' . $rel . '">x</a>');

		expect($output)->toBe($expected === null ? '<a>x</a>' : '<a rel="' . $expected . '">x</a>');
	})->with([
		'opener only'           => ['opener', null],
		'mixed case opener'     => ["noopener\tOpEnEr  nofollow", 'noopener nofollow'],
		'whitespace only'       => [' ', null],
		'unrelated link types'  => ['nofollow external', 'nofollow external'],
	]);

	it('validates the URL of a meta refresh', function (string $httpEquiv, string $content, ?string $expected): void {
		$policy = (new SanitizerPolicy())->keepElement('meta', 'content');

		expect(markup_filter_clean_with($policy, '<meta http-equiv="' . $httpEquiv . '" content="' . $content . '">'))
			->toBe($expected === null ? '<meta>' : '<meta content="' . $expected . '">');
	})->with([
		'delay only'              => ['refresh', '5', '5'],
		'safe URL'                => ['refresh', '0;url=https://e.com/', '0;url=https://e.com/'],
		'spaced and quoted URL'   => ['Refresh', "0 ; URL = 'https://e.com/'", '0;url=https://e.com/'],
		'comma separator'         => [' REFRESH ', '1, https://e.com/', '1;url=https://e.com/'],
		'empty URL'               => ['refresh', '3;', '3'],
		'script URL'              => ['refresh', '0;url=javascript:alert(1)', null],
		'not a refresh value'     => ['refresh', 'soon', null],
		'not a refresh header'    => ['content-language', 'javascript:x', 'javascript:x'],
		'unclosed quote'          => ['refresh', "0;url='https://e.com/", null],
		'bare quoted URL'         => ['refresh', '0 ; &quot;https://e.com/', null],
	]);

	it('keeps a refresh URL inside the host allow-list', function (): void {
		$policy = (new SanitizerPolicy())->keepElement('meta', 'http-equiv', 'content')->withNavigationUrls(new UrlRule(['http', 'https'], ['good.com'], relative: true));

		expect(markup_filter_clean_with($policy, "<meta http-equiv=\"refresh\" content=\"0;url='//evil.com/\">"))->toBe('<meta http-equiv="refresh">')
			->and(markup_filter_clean_with($policy, '<meta http-equiv="refresh" content="0;url=&quot;//evil.com/">'))->toBe('<meta http-equiv="refresh">')
			->and(markup_filter_clean_with($policy, '<meta http-equiv="refresh" content="0;url=//good.com/">'))->toBe('<meta http-equiv="refresh" content="0;url=//good.com/">');
	});

	it('decides refresh handling from the http-equiv value that is emitted', function (): void {
		$setRefresh = (new SanitizerPolicy())->keepElement('meta', 'content')->setAttribute('meta', 'http-equiv', 'refresh');
		$setOther   = (new SanitizerPolicy())->keepElement('meta', 'content')->setAttribute('meta', 'http-equiv', 'content-language');

		expect(markup_filter_clean_with($setRefresh, '<meta content="0;url=javascript:alert(1)">'))->toBe('<meta http-equiv="refresh">')
			->and(markup_filter_clean_with($setOther, '<meta http-equiv="refresh" content="0;url=javascript:x">'))
			->toBe('<meta content="0;url=javascript:x" http-equiv="content-language">');
	});

	it('never emits srcdoc, even when kept or set', function (): void {
		$policy = (new SanitizerPolicy())->keepElement('iframe', ...HtmlElementRegistry::attributesFor('iframe'))->setAttribute('x-f', 'srcdoc', '<b>x</b>')->keepElement('x-f');

		expect(markup_filter_clean_with($policy, '<iframe srcdoc="&lt;script&gt;alert(1)&lt;/script&gt;" title="t"></iframe><x-f></x-f>'))
			->toBe('<iframe title="t"></iframe><x-f></x-f>');
	});
});

describe('contexts', function (): void {
	it('keeps only head elements in the head context', function (): void {
		$policy = (new SanitizerPolicy())->keepElement('title')->keepElement('meta', 'name', 'content')->keepElement('p')->keepElement('x-foo');

		expect((new MarkupFilter($policy))->clean('<title>T</title><x-foo>a</x-foo><meta name="a" content="b"><p>x</p>', SanitizerContext::Head))
			->toBe('<title>T</title><meta name="a" content="b">');
	});

	it('drops text in the head context', function (): void {
		$policy = (new SanitizerPolicy())->keepElement('title');

		expect((new MarkupFilter($policy))->clean("\n<title>T</title>\n", SanitizerContext::Head))->toBe('<title>T</title>');
	});

	it('encodes everything as text in an escapable raw text context', function (): void {
		$filter = markup_filter_safe();

		expect($filter->clean('<b>&amp;</b>', SanitizerContext::Text))->toBe('&lt;b&gt;&amp;amp;&lt;/b&gt;')
			->and($filter->clean(' a ', SanitizerContext::Text))->toBe(' a ');
	});

	it('cleans body content in the body context', function (): void {
		expect(markup_filter_safe()->clean('<b>x</b><script>y</script>', SanitizerContext::Body))->toBe('<b>x</b>');
	});
});

describe('input handling', function (): void {
	it('escapes bare less-than signs only before the libxml 2.14 tokenizer', function (): void {
		// Newer tokenizers display an inserted &lt; literally in raw text.
		$escape = new ReflectionMethod(MarkupFilter::class, 'escapeBareLessThan');
		$input  = '<xmp>1 < 2</xmp>';

		expect($escape->invoke(null, $input, 21399))->toBe('<xmp>1 &lt; 2</xmp>')
			->and($escape->invoke(null, $input, 21400))->toBe($input)
			->and($escape->invoke(null, $input, 21401))->toBe($input);
	});

	it('keeps a less-than sign that opens no markup as text', function (string $input, string $expected): void {
		$filter = markup_filter_safe();
		$output = $filter->clean($input);

		expect($output)->toBe($expected)
			->and($filter->clean($output))->toBe($output);
	})->with([
		'before a space'      => ['Access denied. Users < 5 years old.', 'Access denied. Users &lt; 5 years old.'],
		'before a digit'      => ['1 <2', '1 &lt;2'],
		'before an operator'  => ['a <= b <- c', 'a &lt;= b &lt;- c'],
		'at the end of input' => ['x <', 'x &lt;'],
		'before non-ASCII'    => ["a <\u{00E9} b", "a &lt;\u{00E9} b"],
	]);

	it('sanitises tags, attributes and comments beside a less-than sign', function (): void {
		$input = 'a <= b <b title="x < y" onclick="alert(1)">bold</b><!-- <i>hidden</i> --> <script>alert(1)</script>c';

		expect(markup_filter_safe()->clean($input))->toBe('a &lt;= b <b title="x &lt; y">bold</b> c');
	});

	it('never cuts the output of a less-than sign in half at the length limit', function (): void {
		expect(markup_filter_clean_with((new SanitizerPolicy())->limitInputBytes(5), '<<<<<'))->toBe('&lt;');
	});

	it('never turns an escaped less-than sign into markup', function (string $input, string $expected): void {
		$filter = markup_filter_safe();
		$output = $filter->clean($input);

		expect($output)->toBe($expected)
			->and($output)->not->toMatch('/<(?!\/?(?:img|b)>)/')
			->and($filter->clean($output))->toBe($output);
	})->with([
		'space before the name'        => ['< img src=x onerror=alert(1)>', '&lt; img src=x onerror=alert(1)&gt;'],
		'doubled before a tag'         => ['<<img src=x onerror=alert(1)>', '&lt;<img>'],
		'doubled before a space'       => ['<< script>alert(1)</script>', '&lt;&lt; script&gt;alert(1)'],
		'space before an end tag'      => ['< /b>x', '&lt; /b&gt;x'],
		'percent-encoded name'         => ['<%73cript>alert(1)</script>', '&lt;%73cript&gt;alert(1)'],
		'character reference for name' => ['<&#115;cript>alert(1)</script>', '&lt;script&gt;alert(1)'],
	]);

	it('truncates input to the maximum length', function (): void {
		$policy = SanitizerPolicy::safeDefaults()->limitInputBytes(10);

		expect(markup_filter_clean_with($policy, '<b>xyz</b>tail'))->toBe('<b>xyz</b>');
	});

	it('shrinks the input until the output fits the maximum length', function (): void {
		$filter = new MarkupFilter(SanitizerPolicy::safeDefaults()->limitInputBytes(20000));
		$output = $filter->clean('x' . str_repeat('<', 5999));

		expect($output)->toBe('x' . str_repeat('&lt;', 4999))
			->and($filter->clean($output))->toBe($output);
	});

	it('returns nothing when no non-empty prefix fits the limit', function (): void {
		expect(markup_filter_clean_with((new SanitizerPolicy())->limitInputBytes(3), '<<'))->toBe('');
	});

	it('finds the fitting prefix when dropped content follows text that overflows the limit', function (): void {
		$input  = str_repeat("'", 3333) . 'aaa' . '<!--' . str_repeat('x', 16660);
		$filter = new MarkupFilter(SanitizerPolicy::safeDefaults()->limitInputBytes(20000));
		$once   = $filter->clean($input);

		expect($once)->toBe(str_repeat('&apos;', 3333) . 'aa')
			->and($filter->clean($once))->toBe($once);
	});

	it('bounds the prefix search to a logarithmic number of renders', function (): void {
		// A linear shrink once took seconds here; count the work instead of timing it.
		$search  = new ReflectionMethod(MarkupFilter::class, 'fittingPrefix');
		$filter  = markup_filter_safe();
		$renders = 0;
		$render  = static function (string $prefix) use ($filter, &$renders): string {
			$renders++;

			return $filter->clean($prefix);
		};
		$input = str_repeat("'", 3333) . 'aaa' . '<!--' . str_repeat('x', 16660);

		expect($search->invoke(null, $input, 20000, $render))->toBe(str_repeat('&apos;', 3333) . 'aa')
			->and($renders)->toBeLessThanOrEqual((int) ceil(log(strlen($input), 2)));
	});
	it('keeps short limits stable', function (): void {
		$filter = new MarkupFilter(SanitizerPolicy::safeDefaults()->limitInputBytes(6));
		$output = $filter->clean('<b>xyz</b>');

		expect(strlen($output))->toBeLessThanOrEqual(6)
			->and($filter->clean($output))->toBe($output);
	});

	it('lets output grow past the input length while it stays within the limit', function (): void {
		expect(markup_filter_clean_with((new SanitizerPolicy())->limitInputBytes(PHP_INT_MAX), str_repeat('<', 30000)))->toBe(str_repeat('&lt;', 30000));
	});

	it('searches for the fitting prefix from the empty prefix', function (): void {
		// The prefix "a" fits a 5 byte limit; "a&" (a&amp;) does not.
		expect(markup_filter_clean_with((new SanitizerPolicy())->limitInputBytes(5), 'a&&&&'))->toBe('a');
	});

	it('pins the prefix the binary search settles on', function (): void {
		// Output length is not monotone in the prefix: '"a<' gives 11 bytes but
		// '"a</b>-' gives 8. From the empty prefix the search probes lengths 4, 6
		// and 7 and finds the longest fitting prefix; a search started below 0
		// would probe 3 first and settle on '"a'.
		expect(markup_filter_clean_with(SanitizerPolicy::safeDefaults()->limitInputBytes(8), '"a</b>--'))->toBe('&quot;a-');
	});
	it('limits text context output the same way', function (): void {
		$filter = new MarkupFilter((new SanitizerPolicy())->limitInputBytes(5));

		expect($filter->clean('a&&&&', SanitizerContext::Text))->toBe('a')
			->and($filter->clean('a&', SanitizerContext::Text))->toBe('a')
			->and($filter->clean('ab&', SanitizerContext::Text))->toBe('ab');
	});

	it('truncates on a UTF-8 character boundary', function (): void {
		$policy = (new SanitizerPolicy())->limitInputBytes(4);

		expect(markup_filter_clean_with($policy, "ab\u{2603}c"))->toBe('ab')
			->and((new MarkupFilter($policy))->clean("ab\u{2603}c", SanitizerContext::Text))->toBe('ab');
	});

	it('applies the default limit of 64 KiB', function (): void {
		expect(SanitizerPolicy::DEFAULT_INPUT_BYTES)->toBe(65536)
			->and(strlen(markup_filter_clean_with(new SanitizerPolicy(), str_repeat('a', 65537))))->toBe(65536)
			->and(strlen(markup_filter_clean_with(new SanitizerPolicy(), str_repeat('a', 65536))))->toBe(65536);
	});

	it('returns an empty string for a zero limit', function (): void {
		expect(markup_filter_clean_with((new SanitizerPolicy())->limitInputBytes(0), 'abc'))->toBe('');
	});

	it('returns an empty string for invalid UTF-8 in every context', function (SanitizerContext $context): void {
		expect(markup_filter_safe()->clean("<b>a\xFFb</b>", $context))->toBe('');
	})->with(SanitizerContext::cases());

	it('judges the encoding on the input that is kept after the cut', function (): void {
		expect(markup_filter_clean_with((new SanitizerPolicy())->limitInputBytes(2), "ab\xFF"))->toBe('ab');
	});

	it('replaces NUL characters and references with U+FFFD', function (string $input, string $expected): void {
		expect(markup_filter_safe()->clean($input))->toBe($expected);
	})->with([
		'raw NUL'                => ["a\x00b", "a\u{FFFD}b"],
		'decimal reference'      => ['a&#0;b', "a\u{FFFD}b"],
		'padded decimal'         => ['a&#000b', "a\u{FFFD}b"],
		'hex reference'          => ['a&#x0;b', "a\u{FFFD}b"],
		'upper-case hex padded'  => ['a&#X00;b', "a\u{FFFD}b"],
		'NUL in an attribute'    => ['<p title="&#0;">x</p>', "<p title=\"\u{FFFD}\">x</p>"],
		'decimal non-NUL'        => ['&#0065;', 'A'],
		'hex non-NUL'            => ['&#x0041;', 'A'],
		'hex NUL then letter'    => ['&#x0g', "\u{FFFD}g"],
		'backspace'              => ['a&#x8;b', "a\u{FFFD}b"],
		'tab'                    => ['a&#x9;b', "a\tb"],
		'line feed'              => ['a&#xA;b', "a\nb"],
		'vertical tab'           => ['a&#xB;b', "a\u{FFFD}b"],
		'form feed'              => ['a&#12;b', "a\u{FFFD}b"],
		'carriage return'        => ['a&#xD;b', "a\rb"],
		'shift out'              => ['a&#xE;b', "a\u{FFFD}b"],
		'unit separator'         => ['a&#x1F;b', "a\u{FFFD}b"],
		'space'                  => ['a&#x20;b', 'a b'],
		'last before surrogates' => ['&#xD7FF;', "\u{D7FF}"],
		'first surrogate'        => ['a&#xD800;b', "a\u{FFFD}b"],
		'last surrogate'         => ['a&#xDFFF;b', "a\u{FFFD}b"],
		'first private use'      => ['&#xE000;', "\u{E000}"],
		'replacement character'  => ['&#xFFFD;', "\u{FFFD}"],
		'non-character FFFE'     => ['a&#xFFFE;b', "a\u{FFFD}b"],
		'non-character FFFF'     => ['a&#xFFFF;b', "a\u{FFFD}b"],
		'first supplementary'    => ['&#x10000;', "\u{10000}"],
		'last code point'        => ['&#x10FFFF;', "\u{10FFFF}"],
		'beyond Unicode'         => ['a&#x110000;b', "a\u{FFFD}b"],
		'overflowing decimal'    => ['a&#4294967296;b', "a\u{FFFD}b"],
		'padded valid decimal'   => ['&#000000065;', 'A'],
		'largest decimal'        => ['&#1114111;', "\u{10FFFF}"],
		'first decimal beyond'   => ['a&#1114112;b', "a\u{FFFD}b"],
		'overflowing hex'        => ['a&#xFFFFFFFFFFFFFFFFFF;b', "a\u{FFFD}b"],
		'out-of-range in a URL'  => ['<a href="https://e.com/&#4294967296;x">y</a>', "<a href=\"https://e.com/\u{FFFD}x\">y</a>"],
	]);

	it('returns an empty string for whitespace-only input', function (): void {
		expect(markup_filter_safe()->clean(" \n\t "))->toBe('')
			->and(markup_filter_safe()->clean(''))->toBe('');
	});

	it('restores the caller libxml error mode and leaves the error buffer empty', function (): void {
		$previous = libxml_use_internal_errors(false);

		try {
			markup_filter_safe()->clean('<p><x>');

			expect(libxml_use_internal_errors(true))->toBeFalse()
				->and(libxml_get_errors())->toBe([]);

			libxml_use_internal_errors(true);
			markup_filter_safe()->clean('<p><x>');

			expect(libxml_use_internal_errors(true))->toBeTrue()
				->and(libxml_get_errors())->toBe([]);
		} finally {
			libxml_use_internal_errors($previous);
		}
	});
});
