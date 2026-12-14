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

/*
 * .github/workflows/reusable-plugin-tests.yml loads its scripts from the
 * Cacti/cacti commit named by tools_ref. A moving branch there would let the
 * scripts change under a caller that pinned the workflow itself, so the input
 * has no default and the first step accepts only a full commit SHA.
 */

use Symfony\Component\Yaml\Yaml;

const REUSABLE_PLUGIN_WORKFLOW = __DIR__ . '/../../../.github/workflows/reusable-plugin-tests.yml';

/** @return array<string, mixed> */
function reusable_plugin_workflow() : array {
	return Yaml::parseFile(REUSABLE_PLUGIN_WORKFLOW);
}

/**
 * Runs the workflow's "Validate inputs" step the way the runner does.
 *
 * @param array<string, string> $env
 *
 * @return array{status: int, output: string}
 */
function reusable_plugin_validate(array $env) : array {
	$steps  = reusable_plugin_workflow()['jobs']['plugin-tests']['steps'];
	$script = null;

	foreach ($steps as $step) {
		if (($step['name'] ?? '') === 'Validate inputs') {
			$script = $step['run'];
		}
	}

	expect($script)->toBeString();

	$env += [
		'PATH'               => (string) getenv('PATH'),
		'PLUGIN_DIR'         => 'maint',
		'E2E_PREFIX'         => '',
		'COVERAGE_THRESHOLD' => '100',
	];

	// proc_open() drops empty variables from its environment array, and the
	// runner sets an empty input as an empty variable, so pass them to env.
	$command = ['env', '-i'];

	foreach ($env as $name => $value) {
		$command[] = $name . '=' . $value;
	}

	$process = proc_open(array_merge($command, ['bash', '-e', '-c', $script]), [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);

	if (!is_resource($process)) {
		throw new RuntimeException('Cannot start bash');
	}

	$output = (string) stream_get_contents($pipes[1]);
	fclose($pipes[1]);

	return ['status' => proc_close($process), 'output' => $output];
}

describe('the reusable plugin test workflow', function () {
	it('requires the caller to name the tooling commit', function () {
		$input = reusable_plugin_workflow()['on']['workflow_call']['inputs']['tools_ref'];

		expect($input['required'])->toBeTrue()
			->and($input)->not->toHaveKey('default');
	});

	it('checks out the shared tooling at the requested commit', function () {
		$checkouts = array_values(array_filter(
			reusable_plugin_workflow()['jobs']['plugin-tests']['steps'],
			fn (array $step) => ($step['with']['path'] ?? '') === 'ci-tools'
		));

		expect($checkouts)->toHaveCount(1)
			->and($checkouts[0]['with']['repository'])->toBe('Cacti/cacti')
			->and($checkouts[0]['with']['ref'])->toBe('${{ inputs.tools_ref }}');
	});

	it('accepts a full commit SHA as the tooling ref', function () {
		$run = reusable_plugin_validate(['TOOLS_REF' => str_repeat('0123456789', 4)]);

		expect($run['status'])->toBe(0, $run['output']);
	});

	it('rejects a tooling ref that can move', function (string $ref) {
		$run = reusable_plugin_validate(['TOOLS_REF' => $ref]);

		expect($run['status'])->not->toBe(0)
			->and($run['output'])->toContain('tools_ref must be a full commit SHA');
	})->with([
		'branch'        => 'develop',
		'tag'           => 'release/1.2.31',
		'short SHA'     => '0123456',
		'upper case'    => str_repeat('ABCDEF0123', 4),
		'trailing text' => str_repeat('0123456789', 4) . "\nx",
		'empty'         => '',
	]);
});
