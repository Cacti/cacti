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

use Cacti\Console\CactiBootstrap;
use Cacti\Console\Help;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/removespikes.php (rrd:remove-spikes).
 */
final class RemoveSpikesCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Spike Remover Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'rrd:remove-spikes',
			Text::__('Programmatically remove spikes from Cacti RRDfiles.'),
			'removespikes',
			[
				new Setting('rrdfile', Text::__('Path to the RRDfile to de-spike.'), 'FILE', '', ['R']),
				new Setting('method', Text::__('Spike removal method: stddev|fill|float|absolute.'), 'METHOD', '', ['M']),
				new Setting('avgnan', Text::__('Spike replacement method: last|avg|nan.'), 'TYPE', '', ['A']),
				new Setting('stddev', Text::__('Allowed standard deviations +/-.'), 'N', '', ['S']),
				new Setting('outlier-start', Text::__('Incident start timestamp or datetime.'), 'TIME', ''),
				new Setting('outlier-end', Text::__('Incident end timestamp or datetime.'), 'TIME', ''),
				new Setting('number', Text::__('Maximum number of spikes to remove.'), 'N', '', ['n']),
				new Setting('absmax', Text::__('Absolute maximum value to remove.'), 'VAL', ''),
				new Setting('dsfilter', Text::__('Filter Data Sources inside the RRDfile.'), 'FILTER', ''),
				new Flag('dryrun', Text::__('Report changes without modifying the RRDfile.'), ['D']),
				new Flag('html', Text::__('Format output for HTML.')),
				new Flag('backup', Text::__('Back up the original RRDfile.')),
				CommandOptions::debug(),
				new Setting('user', Text::__('Deprecated and ignored.'), 'ID', '', ['U']),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		// removespikes.php printed its help when it was given nothing
		if (InvocationArgv::toArgv($in) === []) {
			$out->result(implode("\n", Help::command('cacti', $this->spec())));

			return 0;
		}

		if ($in->given('user')) {
			$out->warn('WARNING: The user --user and -U are deprecated');
		}

		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/spikekill.php';

		if (POLLER_ID > 1) {
			$out->fail('FATAL: This utility is designed for the main Data Collector only');

			return 1;
		}

		ini_set('memory_limit', '-1');

		$method = match ((string) read_config_option('spikekill_method', true)) {
			'2'     => 'float',
			'3'     => 'fill',
			'4'     => 'absolute',
			default => 'stddev',
		};

		$numspike = read_config_option('spikekill_number', true);
		$stddev   = read_config_option('spikekill_deviations', true);
		$avgnan   = read_config_option('spikekill_avgnan', true);
		$absmax   = read_config_option('spikekill_absmax', true);
		$dsfilter = read_config_option('spikekill_dsfilter', true);

		$rrdfile = (string) $in->setting('rrdfile');

		if ((string) $in->setting('method') !== '') {
			$method = (string) $in->setting('method');
		}

		if ((string) $in->setting('avgnan') !== '') {
			$avgnan = cacti_strtolower((string) $in->setting('avgnan'));
		}

		if ((string) $in->setting('stddev') !== '') {
			$stddev = (string) $in->setting('stddev');
		}

		if ((string) $in->setting('number') !== '') {
			$numspike = (string) $in->setting('number');
		}

		if ((string) $in->setting('absmax') !== '') {
			$absmax = (string) $in->setting('absmax');
		}

		if ((string) $in->setting('dsfilter') !== '') {
			$dsfilter = (string) $in->setting('dsfilter');
		}

		$outStart = (string) $in->setting('outlier-start');
		$outEnd   = (string) $in->setting('outlier-end');

		if ($outStart !== '' && !is_numeric($outStart)) {
			$parsed = strtotime($outStart);

			if ($parsed === false) {
				$out->fail("ERROR: The outlier start value '$outStart' is invalid.  Use either a timestamp or a datetime format.");

				return 1;
			}

			$outStart = (string) $parsed;
		}

		if ($outEnd !== '' && !is_numeric($outEnd)) {
			$parsed = strtotime($outEnd);

			if ($parsed === false) {
				$out->fail("ERROR: The outlier end value '$outEnd' is invalid.  Use either a timestamp or a datetime format.");

				return 1;
			}

			$outEnd = (string) $parsed;
		}

		$spiker         = new \spikekill($rrdfile, $method, $avgnan, $stddev, $outStart, $outEnd, $numspike, $dsfilter, $absmax);
		$spiker->debug  = $in->flag('debug');
		$spiker->html   = $in->flag('html');
		$spiker->backup = $in->flag('backup');
		$spiker->dryrun = $in->flag('dryrun');

		if (!$spiker->remove_spikes()) {
			$out->fail('ERROR: Remove Spikes experienced errors');
			$out->fail($spiker->get_errors());

			return 1;
		}

		$out->line(rtrim($spiker->get_output(), "\n"));

		return 0;
	}
}
