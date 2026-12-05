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

namespace Cacti\HtmlSanitizer;

/**
 * Element and attribute tables derived from the WHATWG HTML Living Standard
 * (element index, attribute index, global attributes, void elements).
 *
 * Obsolete elements (center, font, marquee, frame, frameset, applet, xmp,
 * plaintext, ...) are not in the registry: a policy can still name them
 * explicitly with keepElement(). Event handler content attributes (on*) are
 * never listed, and MarkupFilter refuses to emit them in any case.
 */
final class HtmlElementRegistry {
	/**
	 * Global attributes valid on every HTML element.
	 *
	 * Excluded: event handler content attributes (on*) because they run script;
	 * microdata attributes (itemid, itemprop, itemref, itemscope, itemtype)
	 * because they have no rendering effect and itemid/itemtype carry URLs.
	 * role is defined by ARIA in HTML and included as a plain token list.
	 *
	 * @var list<string>
	 */
	public const array GLOBAL_ATTRIBUTES = [
		'accesskey', 'autocapitalize', 'autocorrect', 'autofocus', 'class', 'contenteditable', 'dir',
		'draggable', 'enterkeyhint', 'hidden', 'id', 'inert', 'inputmode', 'is', 'lang', 'nonce',
		'popover', 'role', 'slot', 'spellcheck', 'style', 'tabindex', 'title', 'translate',
		'writingsuggestions',
	];

	/**
	 * Every element of the HTML namespace from the WHATWG element index, with
	 * its element-specific attributes (global attributes are added separately).
	 * svg and math are listed because the index lists them; they are foreign
	 * content and always removed.
	 *
	 * @var array<string, list<string>>
	 */
	public const array ELEMENTS = [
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
	];

	/**
	 * Void elements: they have no content and are rendered without an end tag.
	 *
	 * @var list<string>
	 */
	public const array VOID_ELEMENTS = [
		'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr',
	];

	/**
	 * Elements kept in the head context (metadata content plus noscript and template).
	 *
	 * @var list<string>
	 */
	public const array HEAD_ELEMENTS = [
		'base', 'link', 'meta', 'noscript', 'script', 'style', 'template', 'title',
	];

	/**
	 * Elements removed with their content whatever the policy says.
	 *
	 * - script: runs script.
	 * - plaintext: switches the browser parser to text for the rest of the document.
	 * - style: libxml parses its content as raw text, so its content cannot be both
	 *   entity-encoded and stable across re-sanitisation (and it is global CSS).
	 * - svg, math: foreign content; the browser parses their subtree with
	 *   different rules (CDATA, non-raw style), the classic mutation-XSS vector.
	 *
	 * @var list<string>
	 */
	public const array ALWAYS_REMOVED = ['math', 'plaintext', 'script', 'style', 'svg'];

	/**
	 * Registry elements that SanitizerPolicy::trustedMarkup() does not keep.
	 *
	 * - script, noscript, template, slot: scripting and shadow-tree plumbing.
	 * - iframe, embed, object: embed other browsing contexts or plugins.
	 * - base, link, meta, style, title, head, html, body: document-level behaviour
	 *   (URL resolution, external resources, refresh, global CSS, wrappers).
	 * - svg, math: foreign content (always removed anyway).
	 *
	 * @var list<string>
	 */
	public const array TRUSTED_EXCLUDED = [
		'base', 'body', 'embed', 'head', 'html', 'iframe', 'link', 'math', 'meta', 'noscript', 'object',
		'script', 'slot', 'style', 'svg', 'template', 'title',
	];

	/**
	 * Global attributes in the safe default set.
	 *
	 * Excluded: style (CSS injection); id, class (DOM clobbering and collisions with
	 * Cacti CSS/JS hooks; name is excluded per element for the same reason);
	 * tabindex, accesskey, autofocus, contenteditable, popover, inert, hidden,
	 * draggable and the input hints (interaction state, focus stealing, hiding or
	 * editing content); is, slot (custom element and shadow tree hooks); nonce
	 * (CSP bypass material). data-* and aria-* are not in the registry: a policy
	 * may keep a specific one by name with keepAttribute().
	 *
	 * @var list<string>
	 */
	public const array SAFE_GLOBAL_ATTRIBUTES = ['dir', 'lang', 'role', 'title', 'translate'];

	/**
	 * The safe default element set with its safe element-specific attributes.
	 *
	 * Included: text-level semantics, grouping and sectioning content, headings,
	 * lists, tables, figures, images, picture/source, audio/video/track, image maps,
	 * details/summary, ruby, time/data and edits.
	 *
	 * Excluded elements:
	 * - script, noscript, template, slot: scripting.
	 * - iframe, object, embed: embedded browsing contexts and plugins.
	 * - form, input, button, select, option, optgroup, textarea, datalist, output,
	 *   fieldset, legend, label, meter, progress: forms and controls (credential
	 *   phishing, form hijacking); meter/progress go with them as form-related widgets.
	 * - base, link, meta, style, title, head, html, body: document metadata/wrappers.
	 * - dialog: modal and interactive. canvas: needs script, renders nothing.
	 * - svg, math: foreign content.
	 *
	 * Excluded attributes: download, ping, referrerpolicy (side effects on navigation);
	 * name on map (DOM clobbering, so usemap cannot resolve: image maps are inert);
	 * autoplay, playsinline, crossorigin, fetchpriority (unsolicited playback or
	 * network behaviour); srcdoc, form*, http-equiv (other elements' features).
	 *
	 * @var array<string, list<string>>
	 */
	public const array SAFE_ELEMENTS = [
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
	];

	/**
	 * Returns every registry attribute for an element: the global attributes
	 * followed by its element-specific ones (only the globals for an unknown element).
	 *
	 * @param string $element Lower-case element name.
	 *
	 * @return list<string>
	 */
	public static function attributesFor(string $element): array {
		return [...self::GLOBAL_ATTRIBUTES, ...(self::ELEMENTS[$element] ?? [])];
	}
}
