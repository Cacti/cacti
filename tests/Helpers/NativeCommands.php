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

use Cacti\Console\Signal\PcntlSignalTrap;
use Cacti\Console\Testing\ConsoleTester;

/**
 * The cli/ scripts that run a native command, by script basename.
 *
 * Each of these scripts hands its arguments to the command through
 * CommandRunner; the other scripts in LegacyCommandMap parse their own.
 *
 * @return array<string, class-string<Cacti\Console\Command\Command>>
 */
function native_command_classes(): array {
	return [
		'add_data_query'                    => Cacti\Console\Command\AddDataQueryCommand::class,
		'add_datasource'                    => Cacti\Console\Command\AddDatasourceCommand::class,
		'add_graph_template'                => Cacti\Console\Command\AddGraphTemplateCommand::class,
		'add_group'                         => Cacti\Console\Command\AddGroupCommand::class,
		'add_group_perms'                   => Cacti\Console\Command\AddGroupPermsCommand::class,
		'add_perms'                         => Cacti\Console\Command\AddPermsCommand::class,
		'add_site'                          => Cacti\Console\Command\AddSiteCommand::class,
		'add_tree'                          => Cacti\Console\Command\AddTreeCommand::class,
		'analyze_database'                  => Cacti\Console\Command\AnalyzeDatabaseCommand::class,
		'apply_automation_rules'            => Cacti\Console\Command\ApplyAutomationRulesCommand::class,
		'audit_graph_template_inputs'       => Cacti\Console\Command\AuditGraphTemplateInputsCommand::class,
		'batchgapfix'                       => Cacti\Console\Command\BatchGapFixCommand::class,
		'change_device'                     => Cacti\Console\Command\ChangeDeviceCommand::class,
		'convert_tables'                    => Cacti\Console\Command\ConvertTablesCommand::class,
		'copy_user'                         => Cacti\Console\Command\CopyUserCommand::class,
		'fetch_plugins'                     => Cacti\Console\Command\FetchPluginsCommand::class,
		'fix_mediumint'                     => Cacti\Console\Command\FixMediumintCommand::class,
		'host_update_template'              => Cacti\Console\Command\HostUpdateTemplateCommand::class,
		'import_package'                    => Cacti\Console\Command\ImportPackageCommand::class,
		'import_template'                   => Cacti\Console\Command\ImportTemplateCommand::class,
		'input_whitelist'                   => Cacti\Console\Command\InputWhitelistCommand::class,
		'install_cacti'                     => Cacti\Console\Command\InstallCactiCommand::class,
		'md5sum'                            => Cacti\Console\Command\Md5SumCommand::class,
		'migrate_poller'                    => Cacti\Console\Command\MigratePollerCommand::class,
		'plugin_manage'                     => Cacti\Console\Command\PluginManageCommand::class,
		'poller_data_sources_reapply_names' => Cacti\Console\Command\PollerDataSourcesReapplyNamesCommand::class,
		'poller_graphs_reapply_names'       => Cacti\Console\Command\PollerGraphsReapplyNamesCommand::class,
		'poller_output_empty'               => Cacti\Console\Command\PollerOutputEmptyCommand::class,
		'poller_reindex_hosts'              => Cacti\Console\Command\PollerReindexHostsCommand::class,
		'poller_replicate'                  => Cacti\Console\Command\PollerReplicateCommand::class,
		'push_out_hosts'                    => Cacti\Console\Command\PushOutHostsCommand::class,
		'refresh_csrf'                      => Cacti\Console\Command\RefreshCsrfCommand::class,
		'remove_broken_graphs'              => Cacti\Console\Command\RemoveBrokenGraphsCommand::class,
		'remove_device'                     => Cacti\Console\Command\RemoveDeviceCommand::class,
		'removespikes'                      => Cacti\Console\Command\RemoveSpikesCommand::class,
		'repair_templates'                  => Cacti\Console\Command\RepairTemplatesCommand::class,
		'show_perms'                        => Cacti\Console\Command\ShowPermsCommand::class,
		'sqltable_to_php'                   => Cacti\Console\Command\SqlTableToPhpCommand::class,
		'upgrade_database'                  => Cacti\Console\Command\UpgradeDatabaseCommand::class,
		'version'                           => Cacti\Console\Command\VersionCommand::class,
	];
}

/**
 * A tester holding every native command, found by name or script basename,
 * with the signal trap CommandRunner::launch() gives a script.
 */
function native_console_tester(string $root): ConsoleTester {
	$tester = new ConsoleTester(PcntlSignalTrap::whenAvailable());

	foreach (native_command_classes() as $class) {
		$tester->add(new $class($root));
	}

	return $tester;
}
