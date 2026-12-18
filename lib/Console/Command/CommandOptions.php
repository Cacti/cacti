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

use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/** Shared option definitions used by more than one command. */
final class CommandOptions {
	/** @param string $valueFor the setting that receives VALUE of --version=VALUE */
	public static function version(string $valueFor = ''): Flag {
		return new Flag('version', Text::__('Show the command version.'), ['V', 'v'], $valueFor);
	}

	public static function debug(): Flag {
		return new Flag('debug', Text::__('Display verbose output during execution.'), ['d']);
	}

	public static function debugOutput(): Flag {
		return new Flag('debug', Text::__('Enable debug output.'), ['d']);
	}

	public static function listHosts(): Flag {
		return new Flag('list-hosts', Text::__('List existing hosts.'));
	}

	public static function quiet(): Flag {
		return new Flag('quiet', Text::__('Suppress headers when listing.'), ['q']);
	}

	public static function listGraphTemplates(): Flag {
		return new Flag('list-graph-templates', Text::__('List existing graph templates.'));
	}

	public static function hostId(): Setting {
		return new Setting('host-id', Text::__('Numerical ID of the host.'), 'ID', '');
	}

	public static function quietOutput(): Flag {
		return new Flag('quiet', Text::__('Batch mode output.'), ['q']);
	}

	public static function hostSelection(): Setting {
		return new Setting('host-id', Text::__("Device ID, 'all', or comma-separated IDs."), 'ID|all', '');
	}
}
