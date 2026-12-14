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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

namespace Cacti\Plugin;

/**
 * The steps one plugin upgrade ran and how it ended, for the audit log and
 * the administrator's message.
 */
final class PluginUpgradeReport {
	public const SUCCEEDED   = 'succeeded';
	public const ROLLED_BACK = 'rolled back';
	public const PARTIAL     = 'database partially upgraded';

	/** @var list<array{step: string, ok: bool}> */
	private array $steps = [];

	private string $state  = '';
	private string $failed = '';

	/**
	 * Records one step.
	 *
	 * @param string $step The step name.
	 * @param bool   $ok   Whether it succeeded.
	 */
	public function record(string $step, bool $ok) : void {
		$this->steps[] = ['step' => $step, 'ok' => $ok];

		if (!$ok && $this->failed === '') {
			$this->failed = $step;
		}
	}

	/**
	 * Sets how the upgrade ended.
	 *
	 * @param string $state One of the class constants.
	 */
	public function finish(string $state) : void {
		$this->state = $state;
	}

	/**
	 * Returns how the upgrade ended.
	 *
	 * @return string The state, empty while running.
	 */
	public function state() : string {
		return $this->state;
	}

	/**
	 * Returns the first step that failed.
	 *
	 * @return string The step, or an empty string.
	 */
	public function failedStep() : string {
		return $this->failed;
	}

	/**
	 * Summarises the steps for the log.
	 *
	 * @return string Steps as name:ok|failed, separated by commas.
	 */
	public function summary() : string {
		return implode(',', array_map(static fn (array $step) : string => $step['step'] . ':' . ($step['ok'] ? 'ok' : 'failed'), $this->steps));
	}
}
