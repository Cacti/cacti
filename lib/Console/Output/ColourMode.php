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
 * When the console colours its output; --color=WHEN on the command line.
 */
enum ColourMode: string {
	/** Colour a terminal unless NO_COLOR is set or TERM is "dumb". */
	case Auto = 'auto';

	case Always = 'always';

	case Never = 'never';

	/**
	 * Whether text written to $stream is coloured.
	 */
	public function colours(Stream $stream): bool {
		return match ($this) {
			self::Always => true,
			self::Never  => false,
			self::Auto   => $stream->isTerminal() && (string) getenv('NO_COLOR') === '' && getenv('TERM') !== 'dumb',
		};
	}
}
