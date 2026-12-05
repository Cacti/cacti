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
 * What MarkupFilter does with an element of a given name.
 */
enum ElementRule: string {
	/** Emit the element with its kept attributes and its cleaned children. */
	case Keep = 'keep';

	/** Emit the cleaned children only, without the element's own tags. */
	case Unwrap = 'unwrap';

	/** Emit nothing for the element or anything inside it. */
	case Remove = 'remove';
}
