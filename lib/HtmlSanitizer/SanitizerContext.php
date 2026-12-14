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
 * Where the cleaned markup will be inserted, which decides how the WHATWG
 * parser will read it there.
 */
enum SanitizerContext: string {
	/** Flow content: inside body or any element that holds ordinary markup. */
	case Body = 'body';

	/** The children of head: only metadata elements survive, text does not. */
	case Head = 'head';

	/**
	 * The content of an escapable raw text element (title, textarea). The
	 * parser finds no tags there, only text and character references, so the
	 * whole input is encoded as text.
	 */
	case Text = 'text';
}
