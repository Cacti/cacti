<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Console\Command;

// Loaded only by the isolated native installer tests.
function register_process_start(string $type, string $name, int $id, int $timeout): bool {
	return !$GLOBALS['installerLocked'];
}

function unregister_process(string $type, string $name, int $id): void {
	$GLOBALS['installerReleased'][] = [$type, $name, $id];
}

function install_verify_schema_columns(bool $upgrade, array &$drift): string {
	$drift = ['automation_devices.sysUptime'];

	return $GLOBALS['schemaError'] ?? '';
}

function install_verify_authentication(array &$warnings): string {
	$warnings = ['realms_without_provider' => [1009]];

	return '';
}

function db_switch_remote_to_main(): void {
	$GLOBALS['installerSwitched'] = true;
}

function cacti_log(string $text, bool $output, string $section): void {
	$GLOBALS['installerLog'][] = [$section, $text];
}

function log_install_high(string $section, string $text, bool $background = false): void {
	$GLOBALS['installerLog'][] = [$section, $text];
}

function log_install_always(string $section, string $text, bool $background = false): void {
	$GLOBALS['installerLog'][] = [$section, $text];
}

function log_install_debug(string $section, string $text, bool $background = false): void {
	$GLOBALS['installerLog'][] = [$section, $text];
}

final class InstallerDouble {
	public const STEP_INSTALL_CONFIRM = 10;
	public const STEP_COMPLETE        = 98;
	public const MODE_INSTALL         = 1;
	public const MODE_POLLER          = 2;
	public const MODE_UPGRADE         = 3;
	public const MODE_DOWNGRADE       = 4;
	public static array $options      = [];
	public static array $errors       = [];
	public static array $found        = [];
	public static ?string $started    = null;
	public static bool $success       = true;
	public static int $mode           = self::MODE_UPGRADE;
	public static int $end            = self::STEP_COMPLETE;
	private int $step;

	public function __construct(array $options) {
		self::$options = $options;
		$this->step    = $options['Step'];
	}

	public function getErrors(): array {
		return self::$errors;
	}

	public function getMode(): int {
		return self::$mode;
	}

	public function getStep(): int {
		return $this->step;
	}

	public function getUpgradePlan(): \Cacti\Installer\UpgradePlan {
		return new \Cacti\Installer\UpgradePlan('1.2.31', CACTI_VERSION, [CACTI_VERSION]);
	}

	public static function beginInstall(string $time, self $installer): bool {
		self::$started   = $time;
		self::$errors    = [...self::$errors, ...self::$found];
		$installer->step = self::$end;

		return self::$success;
	}

	public static function getCompletionWarnings(): array {
		return ['Collector synchronization needs attention'];
	}
}

// A command's version flag also runs before global.php has loaded these APIs.
function defined(string $constant): bool {
	if (!empty($GLOBALS['installerColdStart']) && in_array($constant, ['CACTI_VERSION_FULL', 'COPYRIGHT_YEARS'], true)) {
		return false;
	}

	return \defined($constant);
}

function function_exists(string $name): bool {
	return ($name !== 'get_cacti_cli_version' || empty($GLOBALS['installerColdStart'])) && \function_exists($name);
}
