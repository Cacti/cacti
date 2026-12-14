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
 * Encodes text and attribute values exactly like html_escape_attr() in
 * lib/html.php does for UTF-8, plus ENT_SUBSTITUTE.
 *
 * Every '<', '>', '&', '"', "'" and '`' is encoded and existing entities are
 * double-encoded, so emitted text can never start a tag, comment or character
 * reference and a double-quoted attribute value can never be closed early.
 */
final class HtmlEncoder {
	/**
	 * Encodes a string for use as HTML text or a double-quoted attribute value.
	 *
	 * @param string $value Raw UTF-8 text; invalid sequences become U+FFFD.
	 */
	public static function encode(string $value): string {
		return str_replace('`', '&#96;', htmlspecialchars($value, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8', true));
	}
}
