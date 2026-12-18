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

namespace Cacti\Console;

use Cacti\Console\Command\AddDataQueryCommand;
use Cacti\Console\Command\AddDatasourceCommand;
use Cacti\Console\Command\AddDeviceCommand;
use Cacti\Console\Command\AddGraphsCommand;
use Cacti\Console\Command\AddGraphTemplateCommand;
use Cacti\Console\Command\AddGroupCommand;
use Cacti\Console\Command\AddGroupPermsCommand;
use Cacti\Console\Command\AddPermsCommand;
use Cacti\Console\Command\AddSiteCommand;
use Cacti\Console\Command\AddTreeCommand;
use Cacti\Console\Command\AnalyzeDatabaseCommand;
use Cacti\Console\Command\ApplyAutomationRulesCommand;
use Cacti\Console\Command\AuditDatabaseCommand;
use Cacti\Console\Command\AuditGraphTemplateInputsCommand;
use Cacti\Console\Command\BatchGapFixCommand;
use Cacti\Console\Command\ChangeDeviceCommand;
use Cacti\Console\Command\CloneDeviceTemplateCommand;
use Cacti\Console\Command\Command;
use Cacti\Console\Command\ConvertTablesCommand;
use Cacti\Console\Command\CopyUserCommand;
use Cacti\Console\Command\FetchPluginsCommand;
use Cacti\Console\Command\FixMediumintCommand;
use Cacti\Console\Command\FloatRrdfilesCommand;
use Cacti\Console\Command\GenerateKeyCommand;
use Cacti\Console\Command\GenManifestCommand;
use Cacti\Console\Command\HostUpdateTemplateCommand;
use Cacti\Console\Command\ImportPackageCommand;
use Cacti\Console\Command\ImportTemplateCommand;
use Cacti\Console\Command\InputWhitelistCommand;
use Cacti\Console\Command\InstallCactiCommand;
use Cacti\Console\Command\CapturedScriptCommand;
use Cacti\Console\Command\Md5SumCommand;
use Cacti\Console\Command\MigratePollerCommand;
use Cacti\Console\Command\PluginManageCommand;
use Cacti\Console\Command\PollerDataSourcesReapplyNamesCommand;
use Cacti\Console\Command\PollerGraphsReapplyNamesCommand;
use Cacti\Console\Command\PollerOutputEmptyCommand;
use Cacti\Console\Command\PollerReindexHostsCommand;
use Cacti\Console\Command\PollerReplicateCommand;
use Cacti\Console\Command\PushOutHostsCommand;
use Cacti\Console\Command\RebuildPollerCacheCommand;
use Cacti\Console\Command\RefreshCsrfCommand;
use Cacti\Console\Command\RemoveBrokenGraphsCommand;
use Cacti\Console\Command\RemoveDeviceCommand;
use Cacti\Console\Command\RemoveGraphsCommand;
use Cacti\Console\Command\RemoveSpikesCommand;
use Cacti\Console\Command\ReorderDataQueryCommand;
use Cacti\Console\Command\RepairDatabaseCommand;
use Cacti\Console\Command\RepairGraphsCommand;
use Cacti\Console\Command\RepairTemplatesCommand;
use Cacti\Console\Command\RrdresizeCommand;
use Cacti\Console\Command\ShowPermsCommand;
use Cacti\Console\Command\SpliceRrdCommand;
use Cacti\Console\Command\SqlTableToPhpCommand;
use Cacti\Console\Command\StructureRraPathsCommand;
use Cacti\Console\Command\UpdateHeartbeatCommand;
use Cacti\Console\Command\UpdateTrafficLegendsCommand;
use Cacti\Console\Command\UpgradeDatabaseCommand;
use Cacti\Console\Command\VersionCommand;
use Cacti\Console\Output\Stream;
use Cacti\Console\Signal\PcntlSignalTrap;

/**
 * Builds the application bin/cacti runs: native commands where migrated and
 * CapturedScriptCommand for the remaining cli/ scripts, each registered by its
 * command name from LegacyCommandMap and by its script basename.
 */
final class NativeApplication {
	/**
	 * @param list<string> $argv
	 * @param resource     $stdin
	 * @param resource     $stdout
	 * @param resource     $stderr
	 */
	public static function launch(string $root, array $argv, mixed $stdin, mixed $stdout, mixed $stderr): int {
		return self::create($root)->run($argv, new Stream($stdout), new Stream($stderr), new Stream($stdin));
	}

	public static function create(string $root): Application {
		$version     = @file_get_contents($root . '/include/cacti_version');
		$application = new Application('Cacti', $version === false ? 'unknown' : trim($version), PcntlSignalTrap::whenAvailable());
		$native      = self::nativeCommands($root);

		foreach (LegacyCommandMap::commands() as $script => $command) {
			$application->add($native[$script] ?? new CapturedScriptCommand($command, $script, $root));
		}

		return $application;
	}

	/**
	 * @return array<string, Command>
	 */
	private static function nativeCommands(string $root): array {
		return [
			'add_data_query'                    => new AddDataQueryCommand($root),
			'add_datasource'                    => new AddDatasourceCommand($root),
			'add_device'                        => new AddDeviceCommand($root),
			'add_graph_template'                => new AddGraphTemplateCommand($root),
			'add_graphs'                        => new AddGraphsCommand($root),
			'add_group'                         => new AddGroupCommand($root),
			'add_group_perms'                   => new AddGroupPermsCommand($root),
			'add_perms'                         => new AddPermsCommand($root),
			'add_site'                          => new AddSiteCommand($root),
			'add_tree'                          => new AddTreeCommand($root),
			'analyze_database'                  => new AnalyzeDatabaseCommand($root),
			'apply_automation_rules'            => new ApplyAutomationRulesCommand($root),
			'audit_database'                    => new AuditDatabaseCommand($root),
			'audit_graph_template_inputs'       => new AuditGraphTemplateInputsCommand($root),
			'batchgapfix'                       => new BatchGapFixCommand($root),
			'change_device'                     => new ChangeDeviceCommand($root),
			'clone_device_template'             => new CloneDeviceTemplateCommand($root),
			'convert_tables'                    => new ConvertTablesCommand($root),
			'copy_user'                         => new CopyUserCommand($root),
			'fetch_plugins'                     => new FetchPluginsCommand($root),
			'fix_mediumint'                     => new FixMediumintCommand($root),
			'float_rrdfiles'                    => new FloatRrdfilesCommand($root),
			'genkey'                            => new GenerateKeyCommand($root),
			'genmanifest'                       => new GenManifestCommand($root),
			'host_update_template'              => new HostUpdateTemplateCommand($root),
			'import_package'                    => new ImportPackageCommand($root),
			'import_template'                   => new ImportTemplateCommand($root),
			'input_whitelist'                   => new InputWhitelistCommand($root),
			'install_cacti'                     => new InstallCactiCommand($root),
			'md5sum'                            => new Md5SumCommand($root),
			'migrate_poller'                    => new MigratePollerCommand($root),
			'plugin_manage'                     => new PluginManageCommand($root),
			'poller_data_sources_reapply_names' => new PollerDataSourcesReapplyNamesCommand($root),
			'poller_graphs_reapply_names'       => new PollerGraphsReapplyNamesCommand($root),
			'poller_output_empty'               => new PollerOutputEmptyCommand($root),
			'poller_reindex_hosts'              => new PollerReindexHostsCommand($root),
			'poller_replicate'                  => new PollerReplicateCommand($root),
			'push_out_hosts'                    => new PushOutHostsCommand($root),
			'rebuild_poller_cache'              => new RebuildPollerCacheCommand($root),
			'refresh_csrf'                      => new RefreshCsrfCommand($root),
			'remove_broken_graphs'              => new RemoveBrokenGraphsCommand($root),
			'remove_device'                     => new RemoveDeviceCommand($root),
			'remove_graphs'                     => new RemoveGraphsCommand($root),
			'removespikes'                      => new RemoveSpikesCommand($root),
			'reorder_data_query'                => new ReorderDataQueryCommand($root),
			'repair_database'                   => new RepairDatabaseCommand($root),
			'repair_graphs'                     => new RepairGraphsCommand($root),
			'repair_templates'                  => new RepairTemplatesCommand($root),
			'rrdresize'                         => new RrdresizeCommand($root),
			'show_perms'                        => new ShowPermsCommand($root),
			'splice_rrd'                        => new SpliceRrdCommand($root),
			'sqltable_to_php'                   => new SqlTableToPhpCommand($root),
			'structure_rra_paths'               => new StructureRraPathsCommand($root),
			'update_heartbeat'                  => new UpdateHeartbeatCommand($root),
			'update_traffic_legends_max_peak'   => new UpdateTrafficLegendsCommand($root),
			'upgrade_database'                  => new UpgradeDatabaseCommand($root),
			'version'                           => new VersionCommand($root),
		];
	}
}
