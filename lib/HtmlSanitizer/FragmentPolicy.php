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
 * The places where Cacti deliberately renders HTML that an administrator wrote,
 * each with its own policy.
 *
 * Both start from SanitizerPolicy::safeDefaults(), accept links to http, https,
 * mailto and tel URLs, and set rel="noopener noreferrer" on every a and area
 * element, so a followed link gets no handle on the Cacti window and no
 * Referer naming the Cacti page. Elements outside the safe set lose their tags
 * but keep their text, so legacy formatting such as <font> or an unfilled
 * placeholder such as <PASSWORD> does not take the rest of the message with
 * it. Script, style, svg, math and plaintext are still removed with their
 * content.
 *
 * Anything that is meant to be plain text is escaped by its caller
 * instead and does not belong here.
 */
enum FragmentPolicy: string {
	/**
	 * The Basic Auth login failure message (basic_auth_fail_message), shown on
	 * a Cacti page, where a path such as /cacti/images/logo.png resolves
	 * against this install: relative links and images are accepted.
	 */
	case LoginFailureMessage = 'login_failure_message';

	/**
	 * The account notification e-mail bodies (secnotify_newuser_message and
	 * secnotify_chpass_message). A mail client reads them outside Cacti and has
	 * no Cacti base URL, so a relative URL either goes nowhere or resolves
	 * against the client's own origin (webmail). Links and images must
	 * therefore be absolute; with no Base URL configured, Cacti's own path-only
	 * links lose their target, and in-page #anchor links lose theirs too.
	 *
	 * Because paths do not work, a logo is commonly sent inline instead, so
	 * resource URLs (images, and equally video posters and media sources) may
	 * also be cid: (RFC 2392, a part of the same message) or data: URLs of the
	 * raster types in EMAIL_IMAGE_TYPES, at most EMAIL_IMAGE_BYTES each. A
	 * raster image carries no script; image/svg+xml is a document that can,
	 * and every other type is refused too. Links accept neither.
	 */
	case AccountEmail = 'account_email';

	/** Raster image types an e-mail may embed as a data: URL. */
	private const array EMAIL_IMAGE_TYPES = ['image/png', 'image/gif', 'image/jpeg', 'image/webp'];

	/**
	 * Largest data: URL in an e-mail, in bytes, per URL: the most the
	 * varchar(4096) settings column can hold in utf8mb4, so no image a stored
	 * template can carry is refused, and a quarter of the 64 KiB input limit,
	 * so one image cannot fill it. Several images still share that limit,
	 * beyond which the output is cut.
	 */
	private const int EMAIL_IMAGE_BYTES = 16384;

	/**
	 * Characters a substituted value must not carry literally. HtmlEncoder
	 * covers '&', '<', '>', '"', "'" and '`'. An unquoted attribute value
	 * also ends at ASCII whitespace (WHATWG "attribute value (unquoted)
	 * state"; libxml ends it at space, tab, LF and CR), so whitespace is
	 * encoded too. '=' ends an attribute name: a placeholder the template
	 * puts in attribute-name position (<a <USERNAME>>) would otherwise turn
	 * "href=..." into a live attribute; encoded, the whole value stays one
	 * name the policy does not keep. A form feed is a control character
	 * libxml cannot hold, so it reaches the output as U+FFFD.
	 */
	private const array UNQUOTED_VALUE_DELIMITERS = ["\t" => '&#9;', "\n" => '&#10;', "\f" => '&#12;', "\r" => '&#13;', ' ' => '&#32;', '=' => '&#61;'];

	/**
	 * Returns the policy of this fragment.
	 */
	public function policy(): SanitizerPolicy {
		$policy = SanitizerPolicy::safeDefaults()
			->forUnlistedElements(ElementRule::Unwrap)
			->setAttribute('a', 'rel', 'noopener noreferrer')
			->setAttribute('area', 'rel', 'noopener noreferrer');

		$result = match ($this) {
			self::LoginFailureMessage => $policy
				->withNavigationUrls(new UrlRule(['http', 'https', 'mailto', 'tel'], relative: true))
				->withResourceUrls(new UrlRule(['http', 'https'], relative: true)),
			self::AccountEmail => $policy
				->withNavigationUrls(new UrlRule(['http', 'https', 'mailto', 'tel']))
				->withResourceUrls(new UrlRule(['http', 'https', 'cid', 'data'], dataTypes: self::EMAIL_IMAGE_TYPES, dataBytes: self::EMAIL_IMAGE_BYTES)),
		};

		return $result;
	}

	/**
	 * Cleans administrator-supplied markup for this fragment.
	 *
	 * @param string $html The stored markup.
	 */
	public function render(string $html): string {
		return (new MarkupFilter($this->policy()))->clean($html);
	}

	/**
	 * Substitutes placeholders such as <USERNAME> in a stored template, then
	 * cleans the result.
	 *
	 * Each value is encoded first: markup characters and quotes become
	 * character references, and so do whitespace and '=', so a value placed in
	 * text or in an attribute value, quoted or unquoted (href=<PWDRESETLINK>),
	 * cannot add markup or attributes. The parser decodes the references
	 * again, so text reads as the value and a URL is checked as the value; a
	 * URL holding whitespace is refused. A placeholder the template puts where
	 * a tag or attribute name goes (<<USERNAME>>, <a <USERNAME>>) still names
	 * one, and an empty value left in an unquoted attribute lets the next
	 * template word become the value; the result is cleaned like any other
	 * markup, so the policy still decides what is kept. strtr() replaces in
	 * one pass, so a value is never read as another placeholder.
	 *
	 * @param string                $template     The stored markup with placeholders.
	 * @param array<string, string> $placeholders Placeholder => raw value.
	 */
	public function renderTemplate(string $template, array $placeholders): string {
		$encoded = array_map(static fn (string $value): string => strtr(HtmlEncoder::encode($value), self::UNQUOTED_VALUE_DELIMITERS), $placeholders);

		return $this->render(strtr($template, $encoded));
	}
}
