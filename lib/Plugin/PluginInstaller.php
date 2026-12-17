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

use Psr\Log\LoggerInterface;

require_once __DIR__ . '/PluginException.php';
require_once __DIR__ . '/PluginResult.php';
require_once __DIR__ . '/PluginArchive.php';
require_once __DIR__ . '/PluginPreflight.php';
require_once __DIR__ . '/PluginUpgradePlan.php';
require_once __DIR__ . '/PluginUpgradeReport.php';
require_once dirname(__DIR__) . '/CactiFilesystem.php';
require_once dirname(__DIR__) . '/CactiProcessLock.php';

/**
 * Places plugin files on disk: load from the repository, restore from an
 * archive, archive, and install.
 *
 * A new copy is never written over the live plugin. It is extracted into
 * plugins/.staging/<name>-<random>, checked, and only then swapped in by
 * renaming directories, after the current copy has been archived. If any step
 * fails the live plugin is left as it was and the staging copy is removed.
 * Every operation on one plugin holds a per-plugin lock, and each one is
 * recorded through the PSR-3 logger, which also writes to the Cacti log.
 */
final class PluginInstaller {
	/** The staging directory under the plugins directory. */
	public const STAGING = '.staging';

	/** The file listing the paths a placed release shipped. */
	public const MANIFEST = '.cacti_release_files';

	/** Marks a failure the plugin reported before changing anything. */
	private const REFUSED = 1;

	/** Marks a swap that left no plugin directory in place. */
	private const DIRECTORY_MISSING = 2;

	/** Marks an exact restore whose final tree failed verification. */
	private const UNVERIFIED = 3;

	private \Closure $lockFactory;
	private LoggerInterface $logger;
	private \Closure $rename;
	private \Closure $schemaSignature;
	private \Closure $effectiveUser;

	/**
	 * @param string               $pluginsPath     The plugins directory.
	 * @param \Closure|null        $lockFactory     Returns the lock for a plugin name, or false.
	 * @param LoggerInterface|null $logger          The audit logger.
	 * @param \Closure|null        $rename          Replaces rename() for the swap, so tests can fail it.
	 * @param int                  $maxPluginBytes  The largest plugin directory that is archived before it is replaced.
	 * @param int                  $maxArchiveBytes The largest compressed archive kept, so every archive can be restored.
	 * @param \Closure|null        $schemaSignature Returns a fingerprint of the database columns, to tell whether a failed upgrade changed them.
	 * @param \Closure|null        $effectiveUser   Returns the user id this process runs as.
	 */
	public function __construct(private string $pluginsPath = CACTI_PATH_PLUGINS, ?\Closure $lockFactory = null, ?LoggerInterface $logger = null, ?\Closure $rename = null, private int $maxPluginBytes = PluginArchive::MAX_SOURCE_BYTES, private int $maxArchiveBytes = PluginArchive::MAX_ARCHIVE_BYTES, ?\Closure $schemaSignature = null, ?\Closure $effectiveUser = null) {
		$this->lockFactory = $lockFactory ?? plugin_operation_lock(...);
		$this->logger      = $logger ?? new \Cacti\Logging\Logger('PLUGIN');
		$this->rename      = $rename ?? static fn (string $from, string $to) : bool => @rename($from, $to);

		$this->effectiveUser = $effectiveUser ?? static fn () : int => function_exists('posix_geteuid') ? posix_geteuid() : -1;

		$this->schemaSignature = $schemaSignature ?? static fn () : string => (string) db_fetch_cell("SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS(':', TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COALESCE(COLUMN_DEFAULT, '')))), 0))
			FROM information_schema.COLUMNS
			WHERE TABLE_SCHEMA = DATABASE()");
	}

	/**
	 * Places a fetched plugin release or branch from plugin_available.
	 *
	 * An older version than the one installed is placed only when
	 * $allowDowngrade is set, because the database changes the newer version
	 * made are not reverted.
	 *
	 * @param string $plugin         The plugin directory name.
	 * @param string $tag            The release tag or branch.
	 * @param bool   $allowDowngrade Whether the administrator confirmed a downgrade.
	 *
	 * @return PluginResult The outcome.
	 */
	public function load(string $plugin, string $tag, bool $allowDowngrade = false) : PluginResult {
		$source = 'available:' . $tag;

		$row = db_fetch_row_prepared('SELECT plugin, tag_name, is_branch, archive, published_at
			FROM plugin_available
			WHERE plugin = ?
			AND tag_name = ?',
			[$plugin, $tag]);

		// The table collates case-insensitively, so the stored row must match
		// the request exactly before its flags are trusted.
		if (!is_array($row) || ($row['plugin'] ?? null) !== $plugin || ($row['tag_name'] ?? null) !== $tag) {
			return $this->refuse('load', $plugin, $source, __('Plugin \'%s\' was not loaded. Its downloaded archive could not be found.', $plugin));
		}

		$branch = (int) $row['is_branch'] !== 0;

		// The list hides branches unless they are allowed, but the request
		// names the tag, so the setting is enforced here as well.
		if ($branch && read_config_option('github_allow_unsafe') !== 'on') {
			return $this->refuse('load', $plugin, $source, __('Plugin \'%s\' was not loaded. Installing from a development branch is disabled; enable Unsafe Plugin Installs under Configuration > Settings > General to allow it.', $plugin));
		}

		$archive = base64_decode((string) ($row['archive'] ?? ''), true);

		if ($archive === false || $archive === '') {
			return $this->refuse('load', $plugin, $source, __('Plugin \'%s\' was not loaded. Its downloaded archive could not be found.', $plugin));
		}

		$updated = $branch ? date('Y-m-d H:i:s') : (string) $row['published_at'];

		// A release must contain the version its tag names.
		return $this->deploy($plugin, $archive, $source, true, null, $branch ? null : $tag, $allowDowngrade, $updated);
	}

	/**
	 * Places a plugin copy saved in plugin_archive.
	 *
	 * @param string $plugin The plugin directory name.
	 * @param int    $id     The archive id.
	 *
	 * @return PluginResult The outcome.
	 */
	public function restore(string $plugin, int $id) : PluginResult {
		$source = 'archive:' . $id;

		$row = db_fetch_row_prepared('SELECT archive, dir_md5sum, last_updated
			FROM plugin_archive
			WHERE plugin = ?
			AND id = ?',
			[$plugin, $id]);

		$archive = is_array($row) && isset($row['archive']) ? base64_decode((string) $row['archive'], true) : false;

		if ($archive === false || $archive === '') {
			return $this->refuse('restore', $plugin, $source, __('Plugin \'%s\' was not restored. The archive could not be found.', $plugin));
		}

		// The restore dialog already warns that it may go back a version.
		return $this->deploy($plugin, $archive, $source, false, (string) $row['dir_md5sum'], null, true, (string) $row['last_updated']);
	}

	/**
	 * Saves a copy of the plugin directory in plugin_archive.
	 *
	 * @param string $plugin The plugin directory name.
	 * @param string $note   The administrator's note.
	 *
	 * @return PluginResult The outcome.
	 */
	public function archive(string $plugin, string $note = '') : PluginResult {
		return $this->locked('archive', $plugin, 'directory', function () use ($plugin, $note) : PluginResult {
			$version   = $this->installedVersion($plugin) ?? '';
			$directory = $this->pluginsPath . '/' . $plugin;

			// A copy restore would refuse is not worth keeping, so it is held to
			// the same INFO and setup.php check. A missing directory is left to
			// archiveCurrent() to report. The automatic snapshot before a
			// replacement does not check, so a broken directory can still be
			// repaired by deploying over it.
			if (!is_link($directory) && is_dir($directory)) {
				try {
					$this->verify($plugin, $directory);
				} catch (PluginException) {
					throw new PluginException(__('The Plugin \'%s\' cannot be archived because its directory has no INFO or setup.php file, or its INFO name does not match.', $plugin));
				}
			}

			$id = $this->archiveCurrent($plugin, $note);

			return new PluginResult(true, __('The Plugin \'%s\' has been archived successfully.', $plugin), $version, 'archive:' . $id);
		});
	}

	/**
	 * Installs a plugin that is already on disk.
	 *
	 * The INFO file is checked first, including the plugins it requires, and
	 * then the plugin's own install hook runs through api_plugin_install().
	 *
	 * @param string $plugin The plugin directory name.
	 *
	 * @return PluginResult The outcome.
	 */
	public function install(string $plugin) : PluginResult {
		return $this->locked('install', $plugin, 'directory', function () use ($plugin) : PluginResult {
			$info   = $this->readInfo($this->pluginsPath . '/' . $plugin);
			$errors = $this->preflight($info, true);

			if ($errors !== []) {
				throw new PluginException(__('Plugin \'%s\' cannot be installed. %s', $plugin, implode(' ', $errors)));
			}

			if (!api_plugin_install($plugin)) {
				throw new PluginException(__('Plugin \'%s\' installation failed. Review the Cacti log.', $plugin));
			}

			// A fresh install records the version on disk; nothing is pending.
			PluginUpgradePlan::clear($plugin);

			return new PluginResult(true, __('Plugin \'%s\' has been installed.', $plugin), '', (string) ($info['version'] ?? ''));
		});
	}

	/**
	 * Uninstalls a plugin under its lock, so it cannot run while the plugin's
	 * files are being replaced.
	 *
	 * @param string $plugin The plugin directory name.
	 * @param bool   $tables Whether to drop the tables the plugin created.
	 *
	 * @return PluginResult The outcome.
	 */
	public function uninstall(string $plugin, bool $tables = true) : PluginResult {
		// Force Uninstall also clears rows whose directory name was never a
		// valid plugin name, so any name the Plugins page accepts is allowed.
		return $this->locked('uninstall', $plugin, 'directory', function () use ($plugin, $tables) : PluginResult {
			$version = $this->installedVersion($plugin) ?? '';

			api_plugin_uninstall($plugin, $tables);
			PluginUpgradePlan::clear($plugin);

			if ($this->installedVersion($plugin) !== null) {
				throw new PluginException(__('Plugin \'%s\' could not be uninstalled. Check the Cacti log.', $plugin));
			}

			return new PluginResult(true, __('Plugin \'%s\' has been uninstalled.', $plugin), $version);
		}, '', true);
	}

	/**
	 * Stages, checks and swaps in a plugin archive.
	 *
	 * @param string      $plugin           The plugin directory name.
	 * @param string      $archive          The tar or tar.gz bytes.
	 * @param string      $source           Where the archive came from, for the log.
	 * @param bool        $repositoryLayout Whether entries sit under one top-level directory, as in a repository tarball.
	 * @param string|null $expectedChecksum The dir_md5sum the plugin must match, or null to skip that check.
	 * @param string|null $releaseTag       The release tag the INFO version must match, or null to skip that check.
	 * @param bool        $allowDowngrade   Whether an older version than the installed one may be placed.
	 * @param string|null $lastUpdated      The plugin_config last_updated value to record, or null to leave it.
	 *
	 * @return PluginResult The outcome.
	 */
	public function deploy(string $plugin, string $archive, string $source, bool $repositoryLayout, ?string $expectedChecksum = null, ?string $releaseTag = null, bool $allowDowngrade = true, ?string $lastUpdated = null) : PluginResult {
		$hash = hash('sha256', $archive);

		return $this->locked('deploy', $plugin, $source, function () use ($plugin, $archive, $repositoryLayout, $expectedChecksum, $releaseTag, $allowDowngrade, $lastUpdated) : PluginResult {
			$this->refuseForeignRoot($plugin);

			/** @var \ArrayObject<string, int|null> $held */
			$held = new \ArrayObject(['status' => null]);

			try {
				$result = $this->place($plugin, $archive, $repositoryLayout, $expectedChecksum, $releaseTag, $allowDowngrade, true, fn (string $to) => $held['status'] = $this->holdForUpgrade($plugin, $to));
			} catch (\Throwable $e) {
				if ($e instanceof PluginException && $e->getCode() === self::DIRECTORY_MISSING) {
					// The plugin directory is gone; nothing may run until it is back.
					$this->restoreStatus($plugin, 7);
				} elseif ($held['status'] !== null) {
					// The files were not replaced; give the plugin back its status.
					$this->restoreStatus($plugin, (int) $held['status']);
				}

				throw $e;
			}

			if ($lastUpdated !== null) {
				db_execute_prepared('UPDATE plugin_config
					SET last_updated = ?
					WHERE directory = ?',
					[$lastUpdated, $plugin]);
			}

			try {
				return $this->awaitUpgrade($plugin, $result, $held['status'] === null ? null : (int) $held['status']);
			} catch (\Throwable $e) {
				// The files are already in place; say so rather than report a failure.
				$this->logger->error(sprintf('Plugin %s upgrade could not be scheduled: %s', $plugin, $e::class));

				return new PluginResult(true, $result->message . ' ' . __('The Upgrade could not be scheduled; check the Cacti log and run Upgrade from the command line.'), $result->fromVersion, $result->toVersion, $result->archiveId);
			}
		}, $hash);
	}

	/**
	 * Runs a plugin's upgrade after its files changed, rolling back on failure.
	 *
	 * The plugin's upgrade step is plugin_<name>_upgrade(string $old_version,
	 * string $new_version): bool. A plugin that keeps the older
	 * plugin_<name>_upgrade() with no required arguments, or only upgrades
	 * itself from plugin_<name>_check_config(), runs that unchanged and keeps
	 * its own version bookkeeping. Any exception, or false from the two
	 * argument form, restores the archive taken before the new files went in
	 * and the previous plugin_config row. Database changes the step made are
	 * not undone; the plugin is then left disabled and reported as partially
	 * upgraded.
	 *
	 * @param string $plugin The plugin directory name.
	 *
	 * @return PluginResult The outcome.
	 */
	public function upgrade(string $plugin) : PluginResult {
		return $this->locked('upgrade', $plugin, 'directory', function () use ($plugin) : PluginResult {
			$row = db_fetch_row_prepared('SELECT version, status FROM plugin_config WHERE directory = ?', [$plugin]);

			if (!is_array($row) || !isset($row['version'])) {
				throw new PluginException(__('Plugin \'%s\' is not installed, so it cannot be upgraded.', $plugin));
			}

			// A failed upgrade puts the previous files back, so this is checked first.
			$this->refuseForeignRoot($plugin);

			$info    = $this->readInfo($this->pluginsPath . '/' . $plugin);
			$to      = (string) ($info['version'] ?? '');
			$pending = $this->currentPlan($plugin, $row);
			$prior   = (int) $row['status'] === 3 ? 4 : (int) $row['status'];
			$plan    = new PluginUpgradePlan($plugin, (string) $row['version'], $to, $pending->archiveId ?? 0, $pending->priorStatus ?? $prior);

			if ($plan->fromVersion === $plan->toVersion) {
				PluginUpgradePlan::clear($plugin);
				$this->restoreStatus($plugin, $plan->priorStatus);

				return new PluginResult(true, __('Plugin \'%s\' is already at version %s.', $plugin, $to), $to, $to);
			}

			// The new version can need plugins the old one did not. Nothing has
			// run yet, so the plugin keeps its status and the plan for a retry.
			$errors = $this->preflight($info, true);

			if ($errors !== []) {
				throw new PluginException(__('Plugin \'%s\' cannot be upgraded. %s', $plugin, implode(' ', $errors)));
			}

			$report  = new PluginUpgradeReport();
			$before  = $this->fingerprint();
			$step    = 'hook';
			$started = false;
			$kept    = false;

			try {
				$style = $this->runUpgradeHook($plugin, $plan, $started);
				$report->record('hook:' . $style, true);

				// A plugin on the older contract records its own version, often
				// only when one of its pages loads; recording it here would mark
				// that pending work as done.
				if ($style === 'contract' || $style === 'none') {
					$step = 'register';
					api_plugin_upgrade_register($plugin);

					if ($this->installedVersion($plugin) !== $to) {
						throw new PluginException(__('The new version was not recorded.'));
					}

					$report->record('register', true);
				}

				$step = 'status';
				$this->restoreStatus($plugin, $plan->priorStatus);
				$report->record('status', true);
			} catch (\Throwable $e) {
				$report->record($step, false);

				// Once the plugin's own code has run, its database work cannot be
				// ruled out unless it refused before changing anything, so the
				// failure counts as partial. An unknown fingerprint does too.
				$after   = $this->fingerprint();
				$refused = $e instanceof PluginException && $e->getCode() === self::REFUSED;
				$partial = ($started && !$refused) || $before             === '' || $after === '' || $before !== $after;

				throw new PluginException($this->rollBack($plan, $report, $partial, $e, $kept));
			} finally {
				if (!$kept) {
					PluginUpgradePlan::clear($plugin);
				}
			}

			$report->finish(PluginUpgradeReport::SUCCEEDED);
			$this->logger->notice(sprintf('Plugin upgrade plugin=%s from=%s to=%s steps=%s state=%s', $plugin, $plan->fromVersion, $plan->toVersion, $report->summary(), $report->state()));

			$recorded = $this->installedVersion($plugin) ?? '';

			// A step on the older contract can return without doing its work, for
			// example on the command line, so do not report that as upgraded.
			if ($recorded !== $plan->toVersion) {
				return new PluginResult(true, __('Plugin \'%s\' files are at version %s, but the plugin still records version %s. It finishes the upgrade itself when one of its pages is opened.', $plugin, $plan->toVersion, $recorded), $plan->fromVersion, $plan->toVersion);
			}

			return new PluginResult(true, __('Plugin \'%s\' was upgraded from %s to %s.', $plugin, $plan->fromVersion, $plan->toVersion), $plan->fromVersion, $plan->toVersion);
		});
	}

	/**
	 * Marks an installed plugin whose files changed version as awaiting upgrade.
	 *
	 * Its hooks are switched off until the upgrade runs, so the new code does
	 * not run against the old database. The upgrade itself runs in a later
	 * request or process, which loads the new setup.php.
	 *
	 * @param string       $plugin The plugin directory name.
	 * @param PluginResult $result The outcome of placing the files.
	 * @param int|null     $held   The status the plugin had before holdForUpgrade() switched it off.
	 *
	 * @return PluginResult The outcome, telling the administrator to upgrade when needed.
	 */
	private function awaitUpgrade(string $plugin, PluginResult $result, ?int $held = null) : PluginResult {
		$row = db_fetch_row_prepared('SELECT version, status FROM plugin_config WHERE directory = ?', [$plugin]);

		if (!$result->ok || !is_array($row) || !isset($row['version'])) {
			return $result;
		}

		// Loading twice before upgrading keeps the first plan's rollback point.
		$pending = $this->currentPlan($plugin, $row);

		// Files back at the recorded version need no upgrade; undo a pending one.
		if ((string) $row['version'] === $result->toVersion) {
			if ($pending !== null) {
				PluginUpgradePlan::clear($plugin);
				$this->restoreStatus($plugin, $pending->priorStatus);
			}

			return $result;
		}

		// Status 3 without a plan has nothing to return to; treat it as installed.
		$current = $held ?? (int) $row['status'];

		(new PluginUpgradePlan(
			$plugin,
			$pending->fromVersion ?? (string) $row['version'],
			$result->toVersion,
			$pending->archiveId ?? $result->archiveId,
			$pending->priorStatus ?? ($current === 3 ? 4 : $current)
		))->save();

		$this->holdForUpgrade($plugin, $result->toVersion);

		return new PluginResult(true, $result->message . ' ' . __('Run Upgrade to finish moving Plugin \'%s\' to version %s.', $plugin, $result->toVersion), $result->fromVersion, $result->toVersion, $result->archiveId);
	}

	/**
	 * Loads the plugin's new setup.php and runs its upgrade step.
	 *
	 * @param string            $plugin  The plugin directory name.
	 * @param PluginUpgradePlan $plan    The versions on either side.
	 * @param bool              $started Set once the plugin's own code starts running.
	 *
	 * @throws PluginException When the step reports failure.
	 *
	 * @return string Which step ran: contract, legacy, check_config or none.
	 */
	private function runUpgradeHook(string $plugin, PluginUpgradePlan $plan, bool &$started) : string {
		// Legacy setup.php files read $config at file level.
		global $config;

		$setup = $this->pluginsPath . '/' . $plugin . '/setup.php';

		if (!is_file($setup)) {
			throw new PluginException(__('Plugin setup file not found.'));
		}

		$started = true;

		require_once $setup;

		$function = 'plugin_' . $plugin . '_upgrade';

		if (function_exists($function)) {
			$required = (new \ReflectionFunction($function))->getNumberOfRequiredParameters();

			if ($required !== 0 && $required !== 2) {
				throw new PluginException(__('The plugin upgrade step must take no arguments or the old and new versions.'), self::REFUSED);
			}

			if ($required === 2) {
				// false is the contract's way to refuse before changing anything.
				if ($function($plan->fromVersion, $plan->toVersion) === false) {
					throw new PluginException(__('The plugin upgrade step reported a failure.'), self::REFUSED);
				}

				return 'contract';
			}

			// The older hook's return value never meant success or failure.
			$function();

			return 'legacy';
		}

		$check = 'plugin_' . $plugin . '_check_config';

		if (function_exists($check)) {
			$check();

			return 'check_config';
		}

		return 'none';
	}

	/**
	 * Puts back the previous files and plugin_config row after a failed upgrade.
	 *
	 * The archive is restored exactly, without carrying over files from the
	 * failed version. When it cannot be, the plugin stays Awaiting Upgrade
	 * with its hooks off and the plan is kept, so the failed version never
	 * runs and the administrator can retry; a partial upgrade leaves the
	 * plugin disabled by error.
	 *
	 * @param PluginUpgradePlan   $plan    The upgrade that failed.
	 * @param PluginUpgradeReport $report  The steps so far.
	 * @param bool                $partial Whether the database may have changed before the failure.
	 * @param \Throwable          $error   What failed.
	 * @param bool                $kept    Set when the plan is kept for a retry.
	 *
	 * @return string The message for the administrator.
	 */
	private function rollBack(PluginUpgradePlan $plan, PluginUpgradeReport $report, bool $partial, \Throwable $error, bool &$kept) : string {
		$plugin        = $plan->plugin;
		$files         = false;
		$stuck         = null;
		$failedArchive = 0;

		if ($plan->archiveId > 0) {
			$row = db_fetch_row_prepared('SELECT archive, dir_md5sum FROM plugin_archive WHERE plugin = ? AND id = ?', [$plugin, $plan->archiveId]);

			try {
				$failedArchive = $this->place($plugin, (string) base64_decode((string) ($row['archive'] ?? ''), true), false, (string) ($row['dir_md5sum'] ?? ''), null, true, false)->archiveId;
				$files         = true;
			} catch (PluginException $e) {
				$stuck = in_array($e->getCode(), [self::DIRECTORY_MISSING, self::UNVERIFIED], true) ? $e : null;
			} catch (\Throwable) {
				$files = false;
			}
		}

		$report->record('restore files', $files);

		db_execute_prepared('UPDATE plugin_config SET version = ? WHERE directory = ?', [$plan->fromVersion, $plugin]);

		if ($stuck !== null) {
			// The swap went part way: the directory is missing, or holds the
			// previous files unverified. Neither may run; an administrator decides.
			$this->restoreStatus($plugin, 7);
		} elseif (!$files) {
			// The failed version's files are still in place. Keep the plugin
			// Awaiting Upgrade, which cannot be enabled, with the plan for a retry.
			$kept = true;
			$this->restoreStatus($plugin, 3);
		} else {
			$this->restoreStatus($plugin, $partial ? 7 : $plan->priorStatus);
		}

		$report->finish($partial ? PluginUpgradeReport::PARTIAL : PluginUpgradeReport::ROLLED_BACK);

		$this->logger->error(sprintf('Plugin upgrade plugin=%s from=%s to=%s steps=%s state=%s error=%s', $plugin, $plan->fromVersion, $plan->toVersion, $report->summary(), $report->state(), $error::class));

		$message = $error instanceof PluginException ? $error->getMessage() . ' ' : '';
		$failed  = __('Plugin \'%s\' upgrade from %s to %s failed at step \'%s\'.', $plugin, $plan->fromVersion, $plan->toVersion, $report->failedStep());

		if ($stuck !== null) {
			return $message . $failed . ' ' . $stuck->getMessage() . ' ' . __('The plugin was disabled; check its directory before enabling it.');
		}

		if (!$files) {
			$restore = $plan->archiveId > 0 ? __('The previous files could not be restored from archive %d.', $plan->archiveId) : __('There was no archive of the previous files to restore.');

			$state   = $partial ? __('Its database may be partially upgraded. ') : '';

			return $message . $failed . ' ' . $restore . ' ' . $state . __('The plugin was left disabled with the new files in place; fix the cause and run Upgrade again, or restore an archive.');
		}

		// The exact restore drops files added while the upgrade was pending;
		// the archive taken of the failed version still holds them.
		$kept_in = $failedArchive > 0 ? ' ' . __('Files added since the upgrade was scheduled are in archive %d.', $failedArchive) : '';

		if ($partial) {
			return $message . $failed . $kept_in . ' ' . __('The previous files were restored, but the plugin\'s database changes are not rolled back, so it may be partially upgraded and was left disabled. Plugin upgrade steps should be safe to run again; fix the cause, then load the new version again or re-enable the plugin.');
		}

		return $message . $failed . $kept_in . ' ' . __('The previous files and status were restored.');
	}

	/**
	 * Switches off an installed plugin whose version is about to change.
	 *
	 * Called just before the new files go in, so the new code never runs
	 * with the plugin's hooks on against the old database.
	 *
	 * @param string $plugin The plugin directory name.
	 * @param string $to     The version being placed.
	 *
	 * @throws PluginException When the status cannot be written.
	 *
	 * @return int|null The status the plugin had, or null when it was left alone.
	 */
	private function holdForUpgrade(string $plugin, string $to) : ?int {
		$row = db_fetch_row_prepared('SELECT version, status FROM plugin_config WHERE directory = ?', [$plugin]);

		if (!is_array($row) || !isset($row['version']) || (string) $row['version'] === $to) {
			return null;
		}

		if (db_execute_prepared('UPDATE plugin_config SET status = 3 WHERE directory = ?', [$plugin]) === false) {
			throw new PluginException(__('Plugin \'%s\' could not be switched off before its files changed.', $plugin));
		}

		api_plugin_disable_hooks_all($plugin);

		return (int) $row['status'];
	}

	/**
	 * Returns the stored upgrade plan if it still describes the plugin.
	 *
	 * A plan is discarded when the plugin is no longer Awaiting Upgrade or
	 * the recorded version moved since it was made.
	 *
	 * @param string               $plugin The plugin directory name.
	 * @param array<string, mixed> $row    The plugin_config version and status.
	 *
	 * @return PluginUpgradePlan|null The plan, or null when there is none.
	 */
	private function currentPlan(string $plugin, array $row) : ?PluginUpgradePlan {
		$plan = PluginUpgradePlan::load($plugin);

		if ($plan !== null && ((int) $row['status'] !== 3 || $plan->fromVersion !== (string) $row['version'])) {
			PluginUpgradePlan::clear($plugin);

			return null;
		}

		return $plan;
	}

	/**
	 * Fingerprints the database columns, or returns an empty string when it cannot.
	 *
	 * @return string The fingerprint.
	 */
	private function fingerprint() : string {
		try {
			return (string) ($this->schemaSignature)();
		} catch (\Throwable) {
			return '';
		}
	}

	/**
	 * Refuses to replace another user's plugin files as root.
	 *
	 * The new files would belong to root, and the web server could then not
	 * read a private one such as config.php.
	 *
	 * @param string $plugin The plugin directory name.
	 *
	 * @throws PluginException When run as root over a directory root does not own.
	 */
	private function refuseForeignRoot(string $plugin) : void {
		$directory = $this->pluginsPath . '/' . $plugin;

		if (($this->effectiveUser)() !== 0 || !is_dir($directory)) {
			return;
		}

		$owner = (int) fileowner($directory);

		if ($owner !== 0) {
			$account = function_exists('posix_getpwuid') ? posix_getpwuid($owner) : false;

			throw new PluginException(__('Plugin \'%s\' files belong to user %s. Run this command as that user, not as root.', $plugin, $account === false ? (string) $owner : $account['name']));
		}
	}

	/**
	 * Sets a plugin's status and matches its hooks to it.
	 *
	 * @param string $plugin The plugin directory name.
	 * @param int    $status The plugin_config status.
	 */
	private function restoreStatus(string $plugin, int $status) : void {
		db_execute_prepared('UPDATE plugin_config SET status = ? WHERE directory = ?', [$status, $plugin]);

		if ($status === 1) {
			api_plugin_enable_hooks($plugin);
		} elseif ($status === 4) {
			// An installed, disabled plugin keeps only its configuration hooks.
			api_plugin_enable_hooks($plugin);
			api_plugin_disable_hooks($plugin);
		} else {
			api_plugin_disable_hooks_all($plugin);
		}
	}

	/**
	 * Stages, checks and swaps in a plugin archive; the caller holds the lock.
	 *
	 * @param string        $plugin           The plugin directory name.
	 * @param string        $archive          The tar or tar.gz bytes.
	 * @param bool          $repositoryLayout Whether entries sit under one top-level directory.
	 * @param string|null   $expectedChecksum The dir_md5sum the plugin must match, or null to skip that check.
	 * @param string|null   $releaseTag       The release tag the INFO version must match, or null to skip that check.
	 * @param bool          $allowDowngrade   Whether an older version than the installed one may be placed.
	 * @param bool          $keepLocal        Whether to keep local files from the current copy; false restores the archive exactly.
	 * @param \Closure|null $beforeSwap       Called with the new version just before the swap.
	 *
	 * @throws PluginException When the archive is refused or cannot be placed.
	 *
	 * @return PluginResult The outcome, with the id of the archive taken of the previous files.
	 */
	private function place(string $plugin, string $archive, bool $repositoryLayout, ?string $expectedChecksum, ?string $releaseTag, bool $allowDowngrade, bool $keepLocal = true, ?\Closure $beforeSwap = null) : PluginResult {
		$target  = $this->pluginsPath . '/' . $plugin;
		$from    = $this->readInfo($target)['version'] ?? $this->installedVersion($plugin) ?? '';
		$staging = '';
		$retired = '';

		try {
			$files    = $this->relativeEntries(PluginArchive::entries($archive), $repositoryLayout);
			$expanded = array_sum(array_map(static fn (array $entry) : int => strlen($entry['data']), $files));
			$errors   = PluginPreflight::filesystemErrors($this->pluginsPath, $expanded);

			if ($errors !== []) {
				throw new PluginException(implode(' ', $errors));
			}

			$staging = $this->createStaging($plugin);

			// A repository release's recorded modes are not trusted; Cacti's own
			// snapshots record the modes the plugin had.
			$directoryModes = $this->extract($files, $staging, !$repositoryLayout);

			$info = $this->verify($plugin, $staging);
			$to   = (string) ($info['version'] ?? '');

			if ($expectedChecksum !== null) {
				$this->verifyChecksum($staging, $expectedChecksum);
			}

			if ($releaseTag !== null && !plugin_release_matches_version($releaseTag, $to)) {
				throw new PluginException(__('The plugin archive contains version %s, not release %s.', $to !== '' ? $to : __('Unknown'), $releaseTag));
			}

			$errors = $this->preflight($info, false);

			if ($errors !== []) {
				throw new PluginException(implode(' ', $errors));
			}

			$installed = $this->installedVersion($plugin);

			if (!$allowDowngrade && $installed !== null && $to !== '' && cacti_version_compare($to, $installed, '<')) {
				throw new PluginException(__('Plugin \'%s\' %s is older than the installed %s. Confirm the downgrade to continue; database changes made by the newer version are not reverted.', $plugin, $to, $installed));
			}

			if (is_link($target)) {
				throw new PluginException(__('The plugin directory is a symbolic link and was not replaced.'));
			}

			$archiveId = 0;

			// A release's directories get their default mode before local files
			// come in, so carryOver() can give directories in both copies their
			// live mode. A snapshot's recorded modes go on afterwards, so a
			// read-only directory it recorded can still receive local files.
			if ($repositoryLayout) {
				self::applyDirectoryModes($directoryModes);
				$directoryModes = [];
			}

			if (is_dir($target)) {
				$archiveId = $this->archiveCurrent($plugin, __('Automatic archive before replacing version %s', $from !== '' ? $from : __('Unknown')));

				if ($keepLocal) {
					$this->carryOver($target, $staging, $repositoryLayout);
				}
			}

			// Record what a repository release shipped, so the next replacement
			// keeps only the files that are local rather than this release's own.
			// An archive snapshot keeps the list it was taken with, if any; with
			// none, every file in it counts as local.
			if ($keepLocal && $repositoryLayout) {
				$shipped = array_column(array_filter($files, static fn (array $entry) : bool => $entry['type'] === 'file' && $entry['path'] !== self::MANIFEST), 'path');
				\CactiFilesystem::dumpFile($staging . '/' . self::MANIFEST, implode("\n", $shipped) . "\n");
			}

			self::applyDirectoryModes($directoryModes);

			if ($beforeSwap !== null) {
				$beforeSwap($to);
			}

			$retired = $this->swap($target, $staging);
			$staging = '';

			// An exact restore must leave exactly the archived tree in place.
			if (!$keepLocal && $expectedChecksum !== null && !self::checksumMatches($target, $expectedChecksum)) {
				throw new PluginException(__('The restored plugin directory does not match its archive.'), self::UNVERIFIED);
			}

			return new PluginResult(true, __('Plugin \'%s\' files were updated from %s to %s.', $plugin, $from !== '' ? $from : __('none'), $to !== '' ? $to : __('Unknown')), $from, $to, $archiveId);
		} finally {
			// The staging copy goes whether the swap happened or not.
			$this->removeLeftover($staging);

			// The retired copy goes only while the new copy is in place.
			if (is_dir($target) && !is_link($target)) {
				$this->removeLeftover($retired);
			}
		}
	}

	/**
	 * Removes a staging or retired copy, logging rather than failing when it
	 * cannot be removed; by then the operation's outcome is already settled.
	 *
	 * @param string $directory The directory, or an empty string for none.
	 */
	private function removeLeftover(string $directory) : void {
		if ($directory === '' || !file_exists($directory)) {
			return;
		}

		try {
			// A read-only directory copied from the plugin cannot be emptied
			// until its owner may write to it again.
			if (is_dir($directory) && !is_link($directory)) {
				foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $file) {
					if ($file->isDir() && !$file->isLink()) {
						@chmod($file->getPathname(), ($file->getPerms() & 0777) | 0700);
					}
				}

				@chmod($directory, (fileperms($directory) & 0777) | 0700);
			}

			\CactiFilesystem::remove($directory);
		} catch (\Throwable $e) {
			$this->logger->warning(sprintf('Plugin staging copy %s could not be removed: %s', basename($directory), $e::class));
		}
	}

	/**
	 * Runs one operation under the plugin's lock and records the outcome.
	 *
	 * @param string   $operation The operation name, for the log.
	 * @param string   $plugin    The plugin directory name.
	 * @param string   $source    Where the files came from, for the log.
	 * @param \Closure $work      The operation; returns a result or throws.
	 * @param string   $hash      The archive's SHA-256, for the log.
	 *
	 * @return PluginResult The outcome.
	 */
	private function locked(string $operation, string $plugin, string $source, \Closure $work, string $hash = '', bool $anyName = false) : PluginResult {
		$valid = $anyName ? preg_match('/^[A-Za-z0-9 _-]{1,64}$/D', $plugin) === 1 : plugin_valid_directory_name($plugin);

		if (!$valid) {
			return $this->refuse($operation, $plugin, $source, __('The plugin name is not valid.'), $hash);
		}

		$lock = null;
		/** @var \ArrayObject<string, \CactiProcessLock|null> $held */
		$held = new \ArrayObject(['lock' => null]);

		try {
			$lock = ($this->lockFactory)($plugin);

			if (!$lock instanceof \CactiProcessLock || !$lock->acquire()) {
				$lock = null;

				return $this->refuse($operation, $plugin, $source, __('Another operation on Plugin \'%s\' is in progress. Try again shortly.', $plugin), $hash);
			}

			// A fatal error skips finally; release the lock at shutdown instead
			// of leaving the plugin blocked until the lock expires.
			$held['lock'] = $lock;
			register_shutdown_function(static function () use ($held) : void {
				$pending = $held->offsetGet('lock');

				if ($pending instanceof \CactiProcessLock) {
					$pending->release();
				}
			});

			$result = $work();
		} catch (PluginException $e) {
			$result = PluginResult::failed($e->getMessage(), $this->installedVersion($plugin) ?? '');
		} catch (\Throwable $e) {
			$this->logger->error(sprintf('Plugin %s of %s raised %s', $operation, $plugin, $e::class));
			$result = PluginResult::failed(__('Plugin \'%s\' could not be updated. The current files were left in place. Check the Cacti log.', $plugin), $this->installedVersion($plugin) ?? '');
		} finally {
			$held['lock'] = null;
			$lock?->release();
		}

		$this->audit($operation, $plugin, $source, $hash, $result);

		return $result;
	}

	/**
	 * Records and returns a refused operation.
	 *
	 * @param string $operation The operation name.
	 * @param string $plugin    The plugin directory name.
	 * @param string $source    Where the files came from.
	 * @param string $message   The reason.
	 * @param string $hash      The archive's SHA-256, if any.
	 *
	 * @return PluginResult The failed result.
	 */
	private function refuse(string $operation, string $plugin, string $source, string $message, string $hash = '') : PluginResult {
		$result = PluginResult::failed($message);

		$this->audit($operation, $plugin, $source, $hash, $result);

		return $result;
	}

	/**
	 * Writes one audit line: who, which plugin, versions, source, hash and result.
	 *
	 * @param string       $operation The operation name.
	 * @param string       $plugin    The plugin directory name.
	 * @param string       $source    Where the files came from.
	 * @param string       $hash      The archive's SHA-256, if any.
	 * @param PluginResult $result    The outcome.
	 */
	private function audit(string $operation, string $plugin, string $source, string $hash, PluginResult $result) : void {
		$fields = [
			'user'   => plugin_operation_actor(),
			'plugin' => $plugin,
			'from'   => $result->fromVersion,
			'to'     => $result->toVersion,
			'source' => $source,
			'sha256' => $hash,
			'result' => $result->ok ? 'success' : 'failure',
		];

		$line = 'Plugin ' . $operation;

		foreach ($fields as $name => $value) {
			$line .= ' ' . $name . '=' . ($value === '' ? '-' : preg_replace('/[^A-Za-z0-9_.:@+-]/', '_', substr($value, 0, 128)));
		}

		if ($result->ok) {
			$this->logger->notice($line);
		} else {
			$this->logger->warning($line . ' reason=' . preg_replace('/[\r\n]+/', ' ', $result->message));
		}
	}

	/**
	 * Maps archive entries to paths relative to the plugin directory.
	 *
	 * A repository tarball puts every entry under one top-level directory,
	 * which is removed, and its hidden top-level entries such as .github are
	 * skipped, as the earlier loader did.
	 *
	 * @param list<array{path: string, type: string, data: string, mode: int}> $entries          The archive entries.
	 * @param bool                                                             $repositoryLayout Whether to remove the top-level directory.
	 *
	 * @throws PluginException When a repository tarball has entries outside its top-level directory.
	 *
	 * @return list<array{path: string, type: string, data: string, mode: int}> The relative entries.
	 */
	private function relativeEntries(array $entries, bool $repositoryLayout) : array {
		if (!$repositoryLayout) {
			return $entries;
		}

		$top      = null;
		$relative = [];

		foreach ($entries as $entry) {
			$parts = explode('/', $entry['path'], 2);

			if ($top === null) {
				$top = $parts[0];
			}

			if ($parts[0] !== $top) {
				throw new PluginException(__('The plugin archive does not have the expected layout.'));
			}

			if (!isset($parts[1]) || $parts[1] === '') {
				if ($entry['type'] !== 'dir') {
					throw new PluginException(__('The plugin archive does not have the expected layout.'));
				}

				continue;
			}

			// A '..' segment is not hidden; it is left for the containment check to refuse.
			if (str_starts_with($parts[1], '.') && !str_starts_with($parts[1], '../') && $parts[1] !== '..' && $parts[1] !== '.htaccess') {
				continue;
			}

			$entry['path'] = $parts[1];
			$relative[]    = $entry;
		}

		return $relative;
	}

	/**
	 * Creates a private staging directory for one plugin.
	 *
	 * @param string $plugin The plugin directory name.
	 *
	 * @throws PluginException When the staging area is unusable.
	 *
	 * @return string The new staging directory.
	 */
	private function createStaging(string $plugin) : string {
		$root = $this->pluginsPath . '/' . self::STAGING;

		if (is_link($root)) {
			throw new PluginException(__('The plugin staging directory is a symbolic link.'));
		}

		\CactiFilesystem::mkdir($root, 0700);

		// The staging area sits under the web root; deny it to web clients.
		if (is_link($root . '/.htaccess')) {
			throw new PluginException(__('The plugin staging directory is a symbolic link.'));
		}

		if (!file_exists($root . '/.htaccess')) {
			\CactiFilesystem::dumpFile($root . '/.htaccess', "Require all denied\n");
		}

		$this->sweepStaging($root, $plugin);

		$directory = $root . '/' . $plugin . '-' . bin2hex(random_bytes(16));

		\CactiFilesystem::mkdir($directory, 0700);
		chmod($directory, 0700);

		// A fatal error skips finally blocks; remove the copy at shutdown too,
		// unless the plugin directory is missing. The new version then stays
		// for recovery until the sweep, and can be fetched again after that.
		$target = $this->pluginsPath . '/' . $plugin;

		register_shutdown_function(function () use ($directory, $target) : void {
			if (is_dir($target)) {
				$this->removeLeftover($directory);
			}
		});

		return $directory;
	}

	/**
	 * Removes staging copies an interrupted operation left behind.
	 *
	 * Only staging copies (<plugin>-<32 hex digits>) are swept. A retired
	 * copy (.old) is never swept: after a failed rollback it can be the only
	 * copy of the previous plugin, and a rename keeps its original age. A
	 * staging copy goes only when it is older than the lock lifetime and its
	 * plugin's lock is free, so no running operation still owns it.
	 *
	 * @param string $root    The staging root.
	 * @param string $current The plugin whose lock this operation already holds.
	 */
	private function sweepStaging(string $root, string $current) : void {
		foreach (glob($root . '/*') ?: [] as $leftover) {
			if (!preg_match('/^([A-Za-z0-9_]{1,64})-[0-9a-f]{32}$/D', basename($leftover), $match)) {
				continue;
			}

			$changed = @lstat($leftover);

			if (!is_array($changed) || $changed['mtime'] >= time() - PLUGIN_OPERATION_LOCK_TTL) {
				continue;
			}

			if ($match[1] === $current) {
				$this->removeLeftover($leftover);

				continue;
			}

			try {
				$lock = ($this->lockFactory)($match[1]);

				if ($lock instanceof \CactiProcessLock && $lock->acquire()) {
					try {
						$this->removeLeftover($leftover);
					} finally {
						$lock->release();
					}
				}
			} catch (\Throwable $e) {
				$this->logger->warning(sprintf('Plugin staging copy %s was not swept: %s', basename($leftover), $e::class));
			}
		}
	}

	/**
	 * Writes archive entries into the staging directory.
	 *
	 * @param list<array{path: string, type: string, data: string, mode: int}> $files   The relative entries.
	 * @param string                                                           $staging The staging directory.
	 * @param bool                                                             $trusted Whether the archive's recorded modes are applied as they are.
	 *
	 * @throws PluginException When an entry escapes the directory or would be written through a link.
	 *
	 * @return array<string, int> Directory modes still to apply with applyDirectoryModes(), so files can be added first.
	 */
	private function extract(array $files, string $staging, bool $trusted) : array {
		// Everything is created private, then given its final mode, so no file
		// is ever more open than that mode.
		$umask = umask(0077);
		$modes = [];

		try {
			foreach ($files as $entry) {
				$path = validate_relative_path_within($entry['path'], $staging);

				if (!is_string($path) || plugin_write_blocked_by_symlink($path, $entry['path'])) {
					throw new PluginException(__('The plugin archive contains a path outside the plugin directory.'));
				}

				if ($entry['type'] === 'dir') {
					\CactiFilesystem::mkdir($path, 0700);
					$modes[$path] = self::entryMode($entry, $trusted, $umask);

					continue;
				}

				// A parent the archive names no entry for gets the default mode.
				for ($parent = dirname($path); $parent !== $staging && !is_dir($parent); $parent = dirname($parent)) {
					$modes[$parent] ??= self::entryMode(['path' => '', 'type' => 'dir', 'data' => '', 'mode' => 0755], false, $umask);
				}

				\CactiFilesystem::mkdir(dirname($path), 0700);
				\CactiFilesystem::dumpFile($path, $entry['data']);
				chmod($path, self::entryMode($entry, $trusted, $umask));
			}
		} finally {
			umask($umask);
		}

		return $modes;
	}

	/**
	 * Applies directory modes deepest first, after every file is written, so
	 * a read-only directory does not stop its own entries from being written.
	 *
	 * @param array<string, int> $modes Directory => mode.
	 */
	private static function applyDirectoryModes(array $modes) : void {
		krsort($modes);

		foreach ($modes as $directory => $mode) {
			chmod($directory, $mode);
		}
	}

	/**
	 * Returns the mode an extracted entry gets.
	 *
	 * A snapshot Cacti took keeps its recorded mode. Anything else gets 0755
	 * for directories and 0644 for files, as the earlier loader wrote them, limited by
	 * the process umask, so a downloaded release can never make a plugin file
	 * group or world writable.
	 *
	 * @param array{path: string, type: string, data: string, mode: int} $entry   The archive entry.
	 * @param bool                                                       $trusted Whether the recorded mode is applied as it is.
	 * @param int                                                        $umask   The process umask.
	 *
	 * @return int The permission bits.
	 */
	private static function entryMode(array $entry, bool $trusted, int $umask) : int {
		if ($trusted) {
			return $entry['mode'];
		}

		$mode = $entry['type'] === 'dir' ? 0755 : 0644;

		return $mode & ~$umask;
	}

	/**
	 * Checks that the staged copy is a plugin with the expected name.
	 *
	 * @param string $plugin  The plugin directory name.
	 * @param string $staging The staging directory.
	 *
	 * @throws PluginException When INFO or setup.php is missing or the name differs.
	 *
	 * @return array<string, string> The INFO keys.
	 */
	private function verify(string $plugin, string $staging) : array {
		foreach (['INFO', 'setup.php'] as $required) {
			if (is_link($staging . '/' . $required) || !is_file($staging . '/' . $required)) {
				throw new PluginException(__('The plugin archive does not contain the required file %s.', $required));
			}
		}

		$info = $this->readInfo($staging);

		if (strtolower($info['name'] ?? '') !== strtolower($plugin)) {
			throw new PluginException(__('The plugin archive is for a plugin named \'%s\', not \'%s\'.', $info['name'] ?? '', $plugin));
		}

		return $info;
	}

	/**
	 * Checks the staged copy against the checksum recorded when it was archived.
	 *
	 * @param string $staging  The staging directory.
	 * @param string $expected The recorded dir_md5sum.
	 *
	 * @throws PluginException When the checksum is missing or differs.
	 */
	private function verifyChecksum(string $staging, string $expected) : void {
		if (!self::checksumMatches($staging, $expected)) {
			throw new PluginException(__('The plugin archive does not match its recorded checksum and was not restored.'));
		}
	}

	/**
	 * Whether a directory has the recorded checksum.
	 *
	 * @param string $directory The directory.
	 * @param string $expected  The recorded dir_md5sum.
	 *
	 * @return bool True when it matches.
	 */
	private static function checksumMatches(string $directory, string $expected) : bool {
		if ($expected === '') {
			return false;
		}

		if (hash_equals($expected, self::directoryChecksum($directory))) {
			return true;
		}

		// Archives taken before directoryChecksum() recorded an md5sum_path() value.
		require_once CACTI_PATH_LIBRARY . '/poller.php';

		return md5sum_path($directory) === $expected;
	}

	/**
	 * Returns a checksum of the files under a directory.
	 *
	 * Paths are sorted, because the order a directory lists its entries in
	 * differs between filesystems and an archive can be restored on another one.
	 * Links are left out, as they are from an archive, and so is a checkout's
	 * .git, because the plugin list takes this checksum of every plugin.
	 * The dir_md5sum column holds 32 characters, so the hash is shortened.
	 *
	 * @param string $directory The directory.
	 *
	 * @return string The checksum, or an empty string when the directory cannot be read.
	 */
	public static function directoryChecksum(string $directory) : string {
		if (!is_dir($directory) || !is_readable($directory)) {
			return '';
		}

		$files    = [];
		$filter   = new \RecursiveCallbackFilterIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), static fn (\SplFileInfo $file) : bool => !$file->isLink() && $file->getFilename() !== '.git');
		$iterator = new \RecursiveIteratorIterator($filter, \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD);

		foreach ($iterator as $file) {
			if ($file->isFile()) {
				$files[] = substr($file->getPathname(), strlen($directory)) . "\0" . ($file->isReadable() ? hash_file('sha256', $file->getPathname()) : '');
			}
		}

		sort($files, SORT_STRING);

		return substr(hash('sha256', implode("\n", $files)), 0, 32);
	}

	/**
	 * Reads a plugin directory's INFO file.
	 *
	 * @param string $directory The plugin directory.
	 *
	 * @return array<string, string> The INFO keys, empty when there is no file.
	 */
	private function readInfo(string $directory) : array {
		$file = $directory . '/INFO';

		if (!is_file($file) || is_link($file)) {
			return [];
		}

		// Parse exactly as plugin_load_info_file() does, so the values checked
		// here are the values Cacti uses once the plugin is in place.
		$sections = @parse_ini_string((string) file_get_contents($file), true, INI_SCANNER_RAW);
		$info     = is_array($sections) && isset($sections['info']) && is_array($sections['info']) ? $sections['info'] : [];

		return array_map(strval(...), array_filter($info, is_scalar(...)));
	}

	/**
	 * Runs the INFO checks for a plugin.
	 *
	 * @param array<string, string> $info         The INFO keys.
	 * @param bool                  $dependencies Whether to check the plugins it requires.
	 *
	 * @return list<string> Problems; empty when the plugin fits.
	 */
	private function preflight(array $info, bool $dependencies) : array {
		if (!$dependencies) {
			unset($info['requires']);
		}

		return (new PluginPreflight($info, fn (string $name) : ?string => $this->installedVersion($name)))->errors();
	}

	/**
	 * Returns an installed plugin's recorded version.
	 *
	 * @param string $plugin The plugin directory name.
	 *
	 * @return string|null The version, or null when it is not installed.
	 */
	private function installedVersion(string $plugin) : ?string {
		$version = db_fetch_cell_prepared('SELECT version FROM plugin_config WHERE directory = ?', [$plugin]);

		return is_string($version) && $version !== '' ? $version : null;
	}

	/**
	 * Archives the plugin directory as it is now.
	 *
	 * @param string $plugin The plugin directory name.
	 * @param string $note   The archive note.
	 *
	 * @throws PluginException When the directory cannot be archived.
	 *
	 * @return int The archive id.
	 */
	private function archiveCurrent(string $plugin, string $note) : int {
		$directory = $this->pluginsPath . '/' . $plugin;

		if (is_link($directory) || !is_dir($directory)) {
			throw new PluginException(__('The Plugin \'%s\' archiving process has failed due to the plugin directory being missing.', $plugin));
		}

		[$size, $count] = self::treeSize($directory);

		if ($size > $this->maxPluginBytes || $count > PluginArchive::MAX_ENTRIES) {
			throw new PluginException(__('Plugin \'%s\' is too large to archive, so it was not changed. Move its data out of the plugin directory first.', $plugin));
		}

		$archive = PluginArchive::build($directory);

		// The archive is stored base64 encoded in one statement, which the
		// server refuses beyond max_allowed_packet.
		if (strlen($archive) > min($this->maxArchiveBytes, self::packetLimit())) {
			throw new PluginException(__('Plugin \'%s\' is too large to archive, so it was not changed. Move its data out of the plugin directory first.', $plugin));
		}

		$checksum = $this->archiveChecksum($plugin, $archive);

		$info   = $this->readInfo($directory);
		$config = db_fetch_row_prepared('SELECT name, author, webpage, version
			FROM plugin_config
			WHERE directory = ?',
			[$plugin]);
		$config = is_array($config) ? $config : [];

		$saved = db_execute_prepared('INSERT INTO plugin_archive
			(plugin, description, author, webpage, version, requires, compat, user_id, dir_md5sum, last_updated, archive_note, archive)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
			[
				$plugin,
				$config['name'] ?? ($info['longname'] ?? $plugin),
				$config['author'] ?? ($info['author'] ?? ''),
				$config['webpage'] ?? ($info['homepage'] ?? ''),
				$config['version'] ?? ($info['version'] ?? ''),
				$info['requires'] ?? '',
				$info['compat'] ?? '',
				(int) ($_SESSION[SESS_USER_ID] ?? 0),
				$checksum,
				date('Y-m-d H:i:s'),
				$note,
				base64_encode($archive),
			]);

		if (!$saved) {
			throw new PluginException(__('The Plugin \'%s\' archiving process has failed.  Check the Cacti log for errors.', $plugin));
		}

		return (int) db_fetch_insert_id();
	}

	/**
	 * Returns the checksum a restore of this archive will produce.
	 *
	 * The live directory can change while it is archived, so the checksum is
	 * taken from the archive extracted the way a restore extracts it.
	 *
	 * @param string $plugin  The plugin directory name.
	 * @param string $archive The archive bytes.
	 *
	 * @return string The checksum.
	 */
	private function archiveChecksum(string $plugin, string $archive) : string {
		$copy = $this->createStaging($plugin);

		try {
			self::applyDirectoryModes($this->extract(PluginArchive::entries($archive), $copy, true));

			return self::directoryChecksum($copy);
		} finally {
			$this->removeLeftover($copy);
		}
	}

	/**
	 * Adds up the size of the regular files under a directory, ignoring links.
	 *
	 * @param string $directory The directory.
	 *
	 * @return array{int, int} The size in bytes and the number of entries.
	 */
	private static function treeSize(string $directory) : array {
		$size  = 0;
		$count = 0;

		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $file) {
			if ($file->isLink()) {
				continue;
			}

			$count++;

			if ($file->isFile()) {
				$size += $file->getSize();
			}
		}

		return [$size, $count];
	}

	/**
	 * Returns the largest archive the database accepts in one statement.
	 *
	 * @return int Bytes before base64 encoding, PHP_INT_MAX when unknown.
	 */
	private static function packetLimit() : int {
		try {
			$packet = (int) db_fetch_cell('SELECT @@max_allowed_packet');
		} catch (\Throwable) {
			$packet = 0;
		}

		// Base64 grows the data by a third; leave room for the other columns.
		return $packet > 0 ? max(0, intdiv(($packet - 1048576) * 3, 4)) : PHP_INT_MAX;
	}

	/**
	 * Copies files the new copy does not ship from the current plugin directory.
	 *
	 * The earlier loader wrote archive files over the live directory, so local
	 * files such as config.php and plugin data stayed. Copying what the archive
	 * does not replace keeps that behaviour. Every path that exists in both
	 * copies takes the current copy's permissions, so a file an administrator
	 * made private stays private.
	 *
	 * @param string $current   The live plugin directory.
	 * @param string $staging   The staging directory.
	 * @param bool   $liveModes Whether paths in both copies take the live copy's mode, as they do for a release.
	 */
	private function carryOver(string $current, string $staging, bool $liveModes) : void {
		$modes    = [];
		$shipped  = self::shippedFiles($current);
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($current, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ($iterator as $file) {
			/** @var \SplFileInfo $file */
			$relative    = substr($file->getPathname(), strlen($current) + 1);
			$destination = $staging . '/' . $relative;

			if ($file->isLink()) {
				if (!file_exists($destination) && !is_link($destination)) {
					symlink((string) readlink($file->getPathname()), $destination);
				}

				continue;
			}

			// The release list belongs to the copy it describes and is never carried.
			if ($relative === self::MANIFEST) {
				continue;
			}

			// A file the replaced release shipped is not local; the new release
			// decides whether it exists, but keeps the mode set on the live copy.
			if (!$file->isDir() && isset($shipped[$relative])) {
				if ($liveModes && is_file($destination) && !is_link($destination)) {
					chmod($destination, $file->getPerms() & 0777);
				}

				continue;
			}

			$copied = !file_exists($destination);

			if ($copied) {
				if ($file->isDir()) {
					\CactiFilesystem::mkdir($destination, 0700);
				} elseif (!@copy($file->getPathname(), $destination)) {
					throw new PluginException(__('A local plugin file could not be kept.'));
				}
			}

			// A snapshot already holds the modes it was taken with; only what is
			// copied from the live copy, or a release's untrusted modes, take the
			// live copy's mode. A file and a directory of the same name keep the
			// staged type.
			if (!$copied && !$liveModes) {
				continue;
			}

			if ($file->isDir() && is_dir($destination)) {
				$modes[$destination] = $file->getPerms() & 0777;
			} elseif (!$file->isDir() && is_file($destination)) {
				chmod($destination, $file->getPerms() & 0777);
			}
		}

		// Directory modes go last, deepest first, so a read-only directory
		// does not stop its own contents from being copied.
		foreach (array_reverse($modes, true) as $directory => $mode) {
			chmod($directory, $mode);
		}
	}

	/**
	 * Reads the list of files the release in a plugin directory shipped.
	 *
	 * @param string $directory The plugin directory.
	 *
	 * @return array<string, true> The shipped relative paths; empty when no list was recorded.
	 */
	private static function shippedFiles(string $directory) : array {
		$file = $directory . '/' . self::MANIFEST;

		if (!is_file($file) || is_link($file)) {
			return [];
		}

		$paths = array_filter(explode("\n", (string) file_get_contents($file)), static fn (string $path) : bool => $path !== '');

		return array_fill_keys($paths, true);
	}

	/**
	 * Replaces the live plugin directory with the staged copy.
	 *
	 * @param string $target  The live plugin directory.
	 * @param string $staging The staging directory.
	 *
	 * @throws PluginException When either rename fails; the live copy is put back.
	 *
	 * @return string The retired copy to remove, or an empty string.
	 */
	private function swap(string $target, string $staging) : string {
		$retired = '';

		// The new root takes the mode of the directory it replaces, once it is
		// in place, so a failed swap never leaves an unremovable staging copy.
		$mode = is_dir($target) ? fileperms($target) & 0777 : 0755;

		if (is_dir($target)) {
			$retired = $staging . '.old';

			if (!($this->rename)($target, $retired)) {
				throw new PluginException(__('The current plugin directory could not be moved aside.'));
			}
		}

		if (!($this->rename)($staging, $target)) {
			if ($retired !== '' && !($this->rename)($retired, $target)) {
				// Both copies are intact; say where the previous one is.
				$this->logger->critical(sprintf('Plugin %s could not be put back; its previous files are in %s', basename($target), $retired));

				throw new PluginException(__('The new plugin directory could not be moved into place, and the previous one could not be put back. Its files are in %s; move them to %s by hand.', $retired, $target), self::DIRECTORY_MISSING);
			}

			throw new PluginException(__('The new plugin directory could not be moved into place.'));
		}

		chmod($target, $mode);

		return $retired;
	}
}
