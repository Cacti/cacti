<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

function healthsample_register(CactiHealth $health): CactiHealth {
	$labels = ['complete' => ['healthy', __('Complete')], 'missed' => ['warning', __('Warning'), __('Scheduler')]];

	if (read_config_option('healthsample_broken')) {
		throw new RuntimeException('private test registration error');
	}

	if (read_config_option('healthsample_exhaust')) {
		for ($n = 0; $n < 6; $n++) {
			$health->register('healthsample.wait' . $n, static function (): string {
				sleep(15);

				return 'complete';
			}, $labels);
		}
	}

	$health->register('healthsample.daily', static function (int $collector): string {
		$due = (int) read_config_option('healthsample_next_' . $collector);

		return $due > 0 && time() >= $due ? 'missed' : 'complete';
	}, $labels);

	$health->register('healthsample.failure', static function (): string {
		if (read_config_option('healthsample_fail')) {
			print 'private test output';

			throw new RuntimeException('private test exception');
		}

		return 'complete';
	}, $labels);

	$health->register('healthsample.slow', static function (): string {
		if (read_config_option('healthsample_fail')) {
			touch(CACTI_PATH_CACHE . '/healthsample-ready');
			sleep(15);
		}

		return 'complete';
	}, $labels);

	$health->register('healthsample.after', static fn (): string => 'complete', $labels, read_config_option('healthsample_expire') ? 1 : 600);

	return $health;
}
