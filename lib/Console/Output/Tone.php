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

namespace Cacti\Console\Output;

/**
 * The few colours the console uses, each an ECMA-48 SGR parameter string.
 *
 * Text is coloured by what it is, never by markup inside it: the console
 * picks the tone for each kind of message.
 */
enum Tone: string {
	/** Bold red, for "ERROR:". */
	case Error = '1;31';

	/** Yellow, for "WARNING:". */
	case Warning = '33';

	/** Cyan, for "NOTE:". */
	case Note = '36';

	/** Bold, for table headings. */
	case Heading = '1';

	/**
	 * Wrap $text in the tone and a reset (SGR 0).
	 */
	public function paint(string $text): string {
		return "\e[" . $this->value . 'm' . $text . "\e[0m";
	}
}
