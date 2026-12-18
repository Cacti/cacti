<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

namespace Cacti\Console\Command;

use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native command wrapper for cli/splice_rrd.php (rrd:splice).
 */
final class SpliceRrdCommand extends ScriptBackedCommand {
	protected const VERSION_FORMAT = 'Cacti RRDfile Splicer Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'rrd:splice',
			Text::__('Splice historical data from an old RRDfile into a new RRDfile.'),
			'splice_rrd',
			[
				new Setting('oldrrd', Text::__('Source RRDfile containing historical data.'), 'FILE', ''),
				new Setting('newrrd', Text::__('Target RRDfile to merge data into.'), 'FILE', ''),
				new Setting('finrrd', Text::__('Destination output RRDfile path.'), 'FILE', ''),
				new Setting('owner', Text::__('File owner for the resulting RRDfile.'), 'USER', '', ['R']),
				new Flag('backup', Text::__('Create a backup of the new RRDfile.'), ['B']),
				new Flag('overwrite', Text::__('Overwrite --newrrd in place.'), ['O']),
				new Flag('dryrun', Text::__('Simulate splicing without writing.'), ['D']),
				CommandOptions::debugOutput(),
			]
		);
	}
}
