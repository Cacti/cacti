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
 * Native command wrapper for cli/rebuild_poller_cache.php (poller:rebuild-cache).
 */
final class RebuildPollerCacheCommand extends ScriptBackedCommand {
	protected const VERSION_FORMAT = 'Cacti Rebuild poller cache Tool, Version %s %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'poller:rebuild-cache',
			Text::__('Rebuild the Cacti poller cache in parallel.'),
			'rebuild_poller_cache',
			[
				new Setting('host-id', Text::__('Limit rebuild to a specific host ID.'), 'ID', ''),
				new Setting('host-template-id', Text::__('Limit rebuild to a device template ID.'), 'ID', ''),
				new Setting('data-template-id', Text::__('Limit rebuild to a data template ID.'), 'ID', ''),
				new Setting('type', Text::__('Process role: rmaster or child.'), 'TYPE', ''),
				new Setting('threads', Text::__('Number of worker threads.'), 'N', ''),
				new Setting('child', Text::__('Child thread index.'), 'N', ''),
				new Flag('force', Text::__('Force rebuild execution.')),
				new Flag('quiet', Text::__('Suppress non-error output.'), ['q']),
				CommandOptions::debugOutput(),
			]
		);
	}
}
