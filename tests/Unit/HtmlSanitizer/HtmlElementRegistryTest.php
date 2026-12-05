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

use Cacti\HtmlSanitizer\HtmlElementRegistry;

covers(HtmlElementRegistry::class);
mutates(HtmlElementRegistry::class);

/*
 * These tests pin the registry contents on purpose: every list is security
 * policy, so adding or removing an entry must be a reviewed, visible change.
 */

it('lists the WHATWG global attributes without event handlers or microdata', function (): void {
	expect(HtmlElementRegistry::GLOBAL_ATTRIBUTES)->toBe([
		'accesskey', 'autocapitalize', 'autocorrect', 'autofocus', 'class', 'contenteditable', 'dir',
		'draggable', 'enterkeyhint', 'hidden', 'id', 'inert', 'inputmode', 'is', 'lang', 'nonce',
		'popover', 'role', 'slot', 'spellcheck', 'style', 'tabindex', 'title', 'translate',
		'writingsuggestions',
	]);
});

it('lists every HTML element with its element-specific attributes', function (): void {
	expect(HtmlElementRegistry::ELEMENTS)->toBe([
		'a'          => ['download', 'href', 'hreflang', 'ping', 'referrerpolicy', 'rel', 'target', 'type'],
		'abbr'       => [],
		'address'    => [],
		'area'       => ['alt', 'coords', 'download', 'href', 'ping', 'referrerpolicy', 'rel', 'shape', 'target'],
		'article'    => [],
		'aside'      => [],
		'audio'      => ['autoplay', 'controls', 'crossorigin', 'loop', 'muted', 'preload', 'src'],
		'b'          => [],
		'base'       => ['href', 'target'],
		'bdi'        => [],
		'bdo'        => [],
		'blockquote' => ['cite'],
		'body'       => [],
		'br'         => [],
		'button'     => ['command', 'commandfor', 'disabled', 'form', 'formaction', 'formenctype', 'formmethod', 'formnovalidate', 'formtarget', 'name', 'popovertarget', 'popovertargetaction', 'type', 'value'],
		'canvas'     => ['height', 'width'],
		'caption'    => [],
		'cite'       => [],
		'code'       => [],
		'col'        => ['span'],
		'colgroup'   => ['span'],
		'data'       => ['value'],
		'datalist'   => [],
		'dd'         => [],
		'del'        => ['cite', 'datetime'],
		'details'    => ['name', 'open'],
		'dfn'        => [],
		'dialog'     => ['closedby', 'open'],
		'div'        => [],
		'dl'         => [],
		'dt'         => [],
		'em'         => [],
		'embed'      => ['height', 'src', 'type', 'width'],
		'fieldset'   => ['disabled', 'form', 'name'],
		'figcaption' => [],
		'figure'     => [],
		'footer'     => [],
		'form'       => ['accept-charset', 'action', 'autocomplete', 'enctype', 'method', 'name', 'novalidate', 'rel', 'target'],
		'h1'         => [],
		'h2'         => [],
		'h3'         => [],
		'h4'         => [],
		'h5'         => [],
		'h6'         => [],
		'head'       => [],
		'header'     => [],
		'hgroup'     => [],
		'hr'         => [],
		'html'       => [],
		'i'          => [],
		'iframe'     => ['allow', 'allowfullscreen', 'height', 'loading', 'name', 'referrerpolicy', 'sandbox', 'src', 'srcdoc', 'width'],
		'img'        => ['alt', 'crossorigin', 'decoding', 'fetchpriority', 'height', 'ismap', 'loading', 'referrerpolicy', 'sizes', 'src', 'srcset', 'usemap', 'width'],
		'input'      => ['accept', 'alpha', 'alt', 'autocomplete', 'checked', 'colorspace', 'dirname', 'disabled', 'form', 'formaction', 'formenctype', 'formmethod', 'formnovalidate', 'formtarget', 'height', 'list', 'max', 'maxlength', 'min', 'minlength', 'multiple', 'name', 'pattern', 'placeholder', 'popovertarget', 'popovertargetaction', 'readonly', 'required', 'size', 'src', 'step', 'type', 'value', 'width'],
		'ins'        => ['cite', 'datetime'],
		'kbd'        => [],
		'label'      => ['for'],
		'legend'     => [],
		'li'         => ['value'],
		'link'       => ['as', 'blocking', 'color', 'crossorigin', 'disabled', 'fetchpriority', 'href', 'hreflang', 'imagesizes', 'imagesrcset', 'integrity', 'media', 'referrerpolicy', 'rel', 'sizes', 'type'],
		'main'       => [],
		'map'        => ['name'],
		'mark'       => [],
		'math'       => [],
		'menu'       => [],
		'meta'       => ['charset', 'content', 'http-equiv', 'media', 'name'],
		'meter'      => ['high', 'low', 'max', 'min', 'optimum', 'value'],
		'nav'        => [],
		'noscript'   => [],
		'object'     => ['data', 'form', 'height', 'name', 'type', 'width'],
		'ol'         => ['reversed', 'start', 'type'],
		'optgroup'   => ['disabled', 'label'],
		'option'     => ['disabled', 'label', 'selected', 'value'],
		'output'     => ['for', 'form', 'name'],
		'p'          => [],
		'picture'    => [],
		'pre'        => [],
		'progress'   => ['max', 'value'],
		'q'          => ['cite'],
		'rp'         => [],
		'rt'         => [],
		'ruby'       => [],
		's'          => [],
		'samp'       => [],
		'script'     => ['async', 'blocking', 'crossorigin', 'defer', 'fetchpriority', 'integrity', 'nomodule', 'referrerpolicy', 'src', 'type'],
		'search'     => [],
		'section'    => [],
		'select'     => ['autocomplete', 'disabled', 'form', 'multiple', 'name', 'required', 'size'],
		'slot'       => ['name'],
		'small'      => [],
		'source'     => ['height', 'media', 'sizes', 'src', 'srcset', 'type', 'width'],
		'span'       => [],
		'strong'     => [],
		'style'      => ['blocking', 'media'],
		'sub'        => [],
		'summary'    => [],
		'sup'        => [],
		'svg'        => [],
		'table'      => [],
		'tbody'      => [],
		'td'         => ['colspan', 'headers', 'rowspan'],
		'template'   => ['shadowrootclonable', 'shadowrootdelegatesfocus', 'shadowrootmode', 'shadowrootserializable'],
		'textarea'   => ['autocomplete', 'cols', 'dirname', 'disabled', 'form', 'maxlength', 'minlength', 'name', 'placeholder', 'readonly', 'required', 'rows', 'wrap'],
		'tfoot'      => [],
		'th'         => ['abbr', 'colspan', 'headers', 'rowspan', 'scope'],
		'thead'      => [],
		'time'       => ['datetime'],
		'title'      => [],
		'tr'         => [],
		'track'      => ['default', 'kind', 'label', 'src', 'srclang'],
		'u'          => [],
		'ul'         => [],
		'var'        => [],
		'video'      => ['autoplay', 'controls', 'crossorigin', 'height', 'loop', 'muted', 'playsinline', 'poster', 'preload', 'src', 'width'],
		'wbr'        => [],
	]);
});

it('lists the void elements that render without an end tag', function (): void {
	expect(HtmlElementRegistry::VOID_ELEMENTS)->toBe([
		'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr',
	]);
});

it('lists the elements that may appear in a head context', function (): void {
	expect(HtmlElementRegistry::HEAD_ELEMENTS)->toBe([
		'base', 'link', 'meta', 'noscript', 'script', 'style', 'template', 'title',
	]);
});

it('lists the elements that are removed whatever the policy says', function (): void {
	expect(HtmlElementRegistry::ALWAYS_REMOVED)->toBe(['math', 'plaintext', 'script', 'style', 'svg']);
});

it('lists the elements excluded from trusted markup', function (): void {
	expect(HtmlElementRegistry::TRUSTED_EXCLUDED)->toBe([
		'base', 'body', 'embed', 'head', 'html', 'iframe', 'link', 'math', 'meta', 'noscript', 'object',
		'script', 'slot', 'style', 'svg', 'template', 'title',
	]);
});

it('lists the safe global attributes', function (): void {
	expect(HtmlElementRegistry::SAFE_GLOBAL_ATTRIBUTES)->toBe(['dir', 'lang', 'role', 'title', 'translate']);
});

it('lists the safe elements with their safe element-specific attributes', function (): void {
	expect(HtmlElementRegistry::SAFE_ELEMENTS)->toBe([
		'a'          => ['href', 'hreflang', 'rel', 'target'],
		'abbr'       => [],
		'address'    => [],
		'area'       => ['alt', 'coords', 'href', 'rel', 'shape', 'target'],
		'article'    => [],
		'aside'      => [],
		'audio'      => ['controls', 'loop', 'muted', 'preload', 'src'],
		'b'          => [],
		'bdi'        => [],
		'bdo'        => [],
		'blockquote' => ['cite'],
		'br'         => [],
		'caption'    => [],
		'cite'       => [],
		'code'       => [],
		'col'        => ['span'],
		'colgroup'   => ['span'],
		'data'       => ['value'],
		'dd'         => [],
		'del'        => ['cite', 'datetime'],
		'details'    => ['open'],
		'dfn'        => [],
		'div'        => [],
		'dl'         => [],
		'dt'         => [],
		'em'         => [],
		'figcaption' => [],
		'figure'     => [],
		'footer'     => [],
		'h1'         => [],
		'h2'         => [],
		'h3'         => [],
		'h4'         => [],
		'h5'         => [],
		'h6'         => [],
		'header'     => [],
		'hgroup'     => [],
		'hr'         => [],
		'i'          => [],
		'img'        => ['alt', 'decoding', 'height', 'ismap', 'loading', 'sizes', 'src', 'srcset', 'usemap', 'width'],
		'ins'        => ['cite', 'datetime'],
		'kbd'        => [],
		'li'         => ['value'],
		'main'       => [],
		'map'        => [],
		'mark'       => [],
		'menu'       => [],
		'nav'        => [],
		'ol'         => ['reversed', 'start', 'type'],
		'p'          => [],
		'picture'    => [],
		'pre'        => [],
		'q'          => ['cite'],
		'rp'         => [],
		'rt'         => [],
		'ruby'       => [],
		's'          => [],
		'samp'       => [],
		'search'     => [],
		'section'    => [],
		'small'      => [],
		'source'     => ['height', 'media', 'sizes', 'src', 'srcset', 'type', 'width'],
		'span'       => [],
		'strong'     => [],
		'sub'        => [],
		'summary'    => [],
		'sup'        => [],
		'table'      => [],
		'tbody'      => [],
		'td'         => ['colspan', 'headers', 'rowspan'],
		'tfoot'      => [],
		'th'         => ['abbr', 'colspan', 'headers', 'rowspan', 'scope'],
		'thead'      => [],
		'time'       => ['datetime'],
		'tr'         => [],
		'track'      => ['default', 'kind', 'label', 'src', 'srclang'],
		'u'          => [],
		'ul'         => [],
		'var'        => [],
		'video'      => ['controls', 'height', 'loop', 'muted', 'poster', 'preload', 'src', 'width'],
		'wbr'        => [],
	]);
});

it('keeps every safe element and safe attribute inside the registry', function (): void {
	foreach (HtmlElementRegistry::SAFE_ELEMENTS as $element => $attributes) {
		expect(HtmlElementRegistry::ELEMENTS)->toHaveKey($element);
		expect(array_diff($attributes, HtmlElementRegistry::ELEMENTS[$element]))->toBe([]);
	}

	expect(array_diff(HtmlElementRegistry::SAFE_GLOBAL_ATTRIBUTES, HtmlElementRegistry::GLOBAL_ATTRIBUTES))->toBe([]);
});

it('combines global and element-specific attributes', function (): void {
	expect(HtmlElementRegistry::attributesFor('q'))->toBe([...HtmlElementRegistry::GLOBAL_ATTRIBUTES, 'cite'])
		->and(HtmlElementRegistry::attributesFor('x-unknown'))->toBe(HtmlElementRegistry::GLOBAL_ATTRIBUTES);
});
