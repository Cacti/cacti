"""Verify request coverage dispatch using only the runner's required tools.

Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


class RequestDispatchTest(unittest.TestCase):
    def test_package_change_runs_the_signed_archive_probe(self):
        self.dispatch('lib/package.php', ['MessageFormatting.php', 'PackageArchive.php', 'PackageRepositoryWorkspace.php', 'PackageImportFileStatus.php', 'library'])
        self.dispatch('tests/fixtures/Core/PackageArchive.php', 'PackageArchive.php')

    def test_queue_change_runs_the_queue_probe_without_ripgrep(self):
        self.dispatch('cli/queue_worker.php', 'queue')

    def test_html_change_runs_the_browser_and_card_markup_probes(self):
        self.dispatch('lib/html.php', ['accessibility', 'CardWidgetMarkup.php', 'library'])

    def test_card_markup_fixture_change_runs_its_probe(self):
        self.dispatch('tests/fixtures/Core/CardWidgetMarkup.php', 'CardWidgetMarkup.php')

    def test_form_helper_change_runs_the_browser_and_escaping_probes(self):
        self.dispatch('lib/html_form.php', ['accessibility', 'FormHelperEscaping.php', 'SelectedItemsCoverage.php', 'library'])
        self.dispatch('tests/fixtures/Core/FormHelperEscaping.php', 'FormHelperEscaping.php')

    def test_locale_change_runs_the_document_shell_probe(self):
        self.dispatch('include/global_languages.php', 'document_direction_probe.php')

    def test_page_request_id_change_runs_its_probe(self):
        for path in ['vdef.php', 'tests/fixtures/Core/PageRequestIdOutput.php']:
            with self.subTest(path=path):
                self.dispatch(path, ['library', 'PageRequestIdOutput.php'] if path == 'vdef.php' else 'PageRequestIdOutput.php')

    def test_documentation_change_runs_no_request_probe(self):
        self.dispatch('README.md', None)

    def test_installer_change_runs_the_installer_probe(self):
        self.dispatch('lib/installer.php', 'installer')

    def test_retired_theme_cleanup_runs_for_upgrade_and_pruning_changes(self):
        for path, expected in [
                ('install/functions.php', ['installer', 'RetiredThemeCleanup.php']),
                ('install/upgrades/1_3_0.php', ['queue', 'RetiredThemeCleanup.php']),
                ('tests/fixtures/Installer/RetiredThemeCleanup.php', ['RetiredThemeCleanup.php'])]:
            with self.subTest(path=path):
                self.dispatch(path, expected)

    def test_graph_change_runs_the_native_graph_probe(self):
        self.dispatch('lib/rrd.php', ['FallbackSourceIdentity.php', 'TickFraction.php', 'library'])

    def test_graph_item_change_runs_the_tick_fraction_probe(self):
        for path in ['lib/rrd_graph_item.php', 'tests/fixtures/Core/Rrd/TickFraction.php']:
            with self.subTest(path=path):
                self.dispatch(path, 'TickFraction.php')

    def test_device_change_runs_the_collector_notification_probe(self):
        self.dispatch('lib/api_device.php', ['DeviceCollectorMessages.php', 'MessageFormatting.php', 'library', 'data-query'])

    def test_ui_messages_run_their_rendering_probes(self):
        self.dispatch('link.php', 'ExternalLinkMessage.php')
        self.dispatch('lib/plugins.php', ['TrustedActionMessages.php', 'PluginSetupConfigScope.php', 'MessageFormatting.php', 'library'])

    def test_host_change_runs_the_reindex_command_probe(self):
        self.dispatch('host.php', ['accessibility', 'HostReindexCommand.php', 'MessageFormatting.php', 'library'])
        self.dispatch('tests/fixtures/Core/HostReindexCommand.php', 'HostReindexCommand.php')

    def test_plugin_page_change_runs_the_setup_scope_probe(self):
        self.dispatch('plugins.php', ['accessibility', 'PluginSetupConfigScope.php', 'MessageFormatting.php'])
        self.dispatch('tests/fixtures/Core/PluginSetupConfigScope.php', 'PluginSetupConfigScope.php')

    def test_account_change_runs_the_native_audit_probe(self):
        self.dispatch('lib/functions.php', [
            'ScriptSubstitutionMatrix.php',
            'ReportMessageDelivery.php',
            'MessageFormatting.php',
            'UserAdministrationAuditCoverage.php',
            'graph_group_probe.php',
            'library',
        ])

    def test_auth_change_runs_the_native_auth_probe(self):
        self.dispatch('lib/auth.php', ['BoundaryContracts.php', 'library', 'document_direction_probe.php'])

    def test_device_library_runs_the_database_contracts(self):
        self.dispatch('lib/api_device.php', ['DeviceCollectorMessages.php', 'MessageFormatting.php', 'library', 'data-query'])

    def test_library_fixture_changes_run_the_database_contracts(self):
        for name in ['LibraryBehavior', 'LibraryCollection', 'LibraryAuthentication',
                     'LibraryStorage', 'LibraryForms', 'LibraryDatabase', 'LibraryPlugins',
                     'LibraryReports', 'LibraryDevices', 'LibraryAccess', 'LibraryWeb', 'LibraryLogs', 'LibraryPluginCatalog', 'LibraryUtilities', 'LibraryLdap', 'LibraryRemote', 'LibraryGraphOptions', 'LibraryProfiles', 'LibraryPropagation', 'LibraryGraphCache', 'LibraryBoundaries', 'LibraryValidation', 'LibraryRrdStorage', 'LibraryLoginRouting', 'LibraryAdministration', 'LibraryResources', 'LibraryProbe', 'LibraryTransfer', 'LibraryRemoval', 'LibraryQueues', 'LibraryErrorHandling', 'LibraryReindex', 'LibraryRuntime', 'LibraryProvider', 'LibraryMib', 'LibraryLifecycle', 'LibraryReportDelivery', 'LibraryDiagnostics', 'LibraryNotifications', 'LibraryMaintenance', 'LibraryWorkers', 'LibraryWorker',
                     'QueryProducer', 'PluginProducer']:
            with self.subTest(producer=name):
                self.dispatch(f'tests/fixtures/Core/{name}.php', 'library')

    def test_library_runtime_changes_run_the_database_contracts(self):
        for path in ['tests/e2e/Dockerfile', 'tests/e2e/ldap/50-e2e.ldif',
                     'tests/Helpers/SourceSlice.php', 'tests/Helpers/PhpSource.php',
                     'lib/ldap.php', 'lib/mib_parser.php', 'lib/mib_cache.php',
                     'lib/dsdebug.php', 'lib/snmpagent.php', 'lib/cacti_dispatch.php',
                     'cli/fetch_plugins.php']:
            with self.subTest(path=path):
                self.dispatch(path, 'library')

    def test_library_schema_changes_run_the_database_contracts(self):
        self.dispatch('cacti.sql', 'library')

    def test_library_dependencies_run_the_database_contracts(self):
        for changed in ['lib/api_tree.php', 'lib/api_aggregate.php', 'lib/data_query.php',
                        'resource/snmp_queries/interface.xml', 'composer.lock',
                        'tests/fixtures/snmp-coverage/snmpd.conf', 'lib/boost.php',
                        'lib/spikekill.php', 'lib/database.php', 'lib/dbparallel.php',
                        'lib/clog_webapi.php', 'lib/dsstats.php', 'lib/remote_agent_transport.php',
                        'lib/html_validate.php', 'lib/html_utility.php', 'lib/html.php',
                        'host.php', 'clog.php', 'graph_templates.php', 'include/global_constants.php',
                        'include/global.php', 'user_admin.php', 'lib/plugins.php',
                        'lib/Auth/LocalAuthLoginProvider.php']:
            with self.subTest(changed=changed):
                # Other probes on develop dispatch for some of these paths too; list each in run order.
                expected = {'lib/html.php': ['accessibility', 'CardWidgetMarkup.php', 'library'],
                            'host.php': ['accessibility', 'HostReindexCommand.php', 'MessageFormatting.php', 'library'],
                            'lib/boost.php': ['BoostBulkDrainCoverage.php', 'library'],
                            'include/global.php': ['BoundaryContracts.php', 'library'],
                            'lib/data_query.php': ['MessageFormatting.php', 'library', 'data-query'],
                            'lib/clog_webapi.php': ['MessageFormatting.php', 'library'],
                            'lib/html_utility.php': ['MessageFormatting.php', 'library'],
                            'graph_templates.php': ['MessageFormatting.php', 'library', 'PageRequestIdOutput.php'],
                            'lib/plugins.php': ['TrustedActionMessages.php', 'PluginSetupConfigScope.php', 'MessageFormatting.php', 'library'],
                            'user_admin.php': ['accessibility', 'UserAdministrationAuditCoverage.php', 'library', 'PageRequestIdOutput.php']}
                self.dispatch(changed, expected.get(changed, ['library']))

    def test_script_server_change_runs_the_log_masking_probe(self):
        for path, expected in [
                ('script_server.php', ['ScriptServerLogMaskingCoverage.php', 'work', 'standalone']),
                ('lib/poller.php', ['ScriptServerLogMaskingCoverage.php', 'library', 'data-query']),
                ('tests/fixtures/ScriptServerLogMaskingCoverage.php', ['ScriptServerLogMaskingCoverage.php']),
                ('tests/fixtures/Core/ScriptServerRequestLoop.php', ['work', 'standalone'])]:
            with self.subTest(path=path):
                self.dispatch(path, expected)

    def test_data_query_change_runs_the_mariadb_coverage(self):
        for path, expected in [
                ('lib/data_query.php', ['MessageFormatting.php', 'library', 'data-query']),
                ('poller_commands.php', ['data-query']),
                ('tests/integration/DataQueryReindexTest.php', ['data-query']),
                ('lib/data_query_extra.php', [])]:
            with self.subTest(path=path):
                self.dispatch(path, expected)

    def test_advanced_ping_change_runs_the_lost_probe_fixture(self):
        for path in ['scripts/ss_fping.php', 'tests/fixtures/SsFpingLostProbeCoverage.php']:
            with self.subTest(path=path):
                self.dispatch(path, 'SsFpingLostProbeCoverage.php')

    def test_dsstats_change_runs_the_hourly_rollup_fixture(self):
        for path in ['poller_dsstats.php', 'tests/fixtures/DsstatsHourlyRollupCoverage.php']:
            with self.subTest(path=path):
                self.dispatch(path, 'DsstatsHourlyRollupCoverage.php')

    def test_export_page_change_runs_the_selected_items_probe(self):
        self.dispatch('automation_snmp.php', ['SelectedItemsCoverage.php', 'PageRequestIdOutput.php'])

    def test_two_factor_change_runs_the_guard_fixture(self):
        self.dispatch('auth_2fa.php', 'ConstantTimeGuardMatrix.php')

    def test_boost_drain_change_runs_the_drain_probe(self):
        for path in ['poller_boost.php', 'lib/boost.php', 'tests/fixtures/ProbeLoader.php', 'tests/fixtures/BoostOnDemandFailureProbe.php']:
            with self.subTest(path=path):
                self.dispatch(path, ['BoostBulkDrainCoverage.php', 'library'] if path == 'lib/boost.php' else 'BoostBulkDrainCoverage.php')

    def test_repository_change_runs_manifest_and_save_fixtures(self):
        self.dispatch('package_repos.php', ['MessageFormatting.php', 'PackageManifestMatrix.php', 'PackageSaveMatrix.php'])

    def test_import_change_runs_the_manifest_fixture(self):
        self.dispatch('lib/import.php', ['PackageManifestMatrix.php', 'PackageImportFileStatus.php', 'library'])

    def test_package_import_change_runs_the_diff_boundary_probe(self):
        self.dispatch('tests/fixtures/Core/PackageDiffBoundary.php', 'PackageDiffBoundary.php')

    def test_automation_rule_change_runs_every_field_check_scenario(self):
        # the stub records a probe's last argument, which is the scenario here
        scenarios = ['fields', 'graph-sensitive', 'graph-invalid', 'tree-sensitive', 'tree-invalid']
        self.dispatch('lib/api_automation.php', ['MessageFormatting.php'] + scenarios)
        self.dispatch('automation_tree_rules.php', ['SelectedItemsCoverage.php'] + scenarios)

    def dispatch(self, changed, expected):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            repository = root / 'repo'
            repository.mkdir()
            tools = root / 'tools'
            tools.mkdir()
            for command in ['git', 'bash', 'grep', 'mkdir']:
                (tools / command).symlink_to(shutil.which(command))
            php = tools / 'php'
            php.write_text('#!' + shutil.which('bash') + '\n'
                           'script="${!#}"\n'
                           'printf "%s\\n" "${script##*/}" >> "$CACTI_PR_RAW_COVERAGE/probes"\n')
            php.chmod(0o700)
            env = dict(os.environ, PATH=str(tools))

            def git(*arguments):
                return subprocess.check_output(
                    ['git', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null',
                     '-c', 'user.name=Coverage fixture', '-c', 'user.email=fixture@example.invalid',
                     *arguments], cwd=repository, env=env, text=True).strip()

            git('init', '--quiet')
            (repository / 'README.md').write_text('fixture\n')
            for name, script in [('queue', 'queue/run.sh'), ('accessibility', 'accessibility-coverage.sh'),
                                 ('installer', 'installer-coverage.sh'), ('library', 'library-behavior.sh')]:
                path = repository / 'tests/e2e' / script
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text('printf "%s\\n" ' + name + ' >> "$CACTI_PR_COVERAGE_OUTPUT/probes"\n')
            for script in ['Core/Auth/BoundaryContracts.php', 'Core/Rrd/FallbackSourceIdentity.php', 'Core/Rrd/TickFraction.php',
                           'UserAdministrationAuditCoverage.php', 'Core/ScriptSubstitutionMatrix.php', 'Core/ReportMessageDelivery.php', 'Core/DeviceCollectorMessages.php',
                           'Core/MessageFormatting.php', 'Core/ExternalLinkMessage.php', 'Core/HostReindexCommand.php', 'Core/TrustedActionMessages.php',
                           'Core/ConstantTimeGuardMatrix.php', 'Core/PackageManifestMatrix.php',
                           'Core/PackageSaveMatrix.php', 'Core/PackageArchive.php', 'Core/PackageDiffBoundary.php',
                           'Core/PackageRepositoryWorkspace.php', 'Core/PackageImportFileStatus.php',
                           'Installer/RetiredThemeCleanup.php', 'ScriptServerLogMaskingCoverage.php',
                           'SsFpingLostProbeCoverage.php', 'BoostBulkDrainCoverage.php',
                           'Core/AutomationRuleFieldMatrix.php', 'Core/CardWidgetMarkup.php', 'Core/FormHelperEscaping.php',
                           'Core/PluginSetupConfigScope.php', 'Core/ScriptServerRequestLoop.php',
                           'Core/SelectedItemsCoverage.php', 'DsstatsHourlyRollupCoverage.php', 'Core/PageRequestIdOutput.php']:
                path = repository / 'tests/fixtures' / script
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text('<?php // dispatch fixture\n')
            runner = repository / 'tests/tools/run_data_query_coverage.sh'
            runner.parent.mkdir(parents=True, exist_ok=True)
            runner.write_text('printf "%s\\n" data-query >> "$1/probes"\n')
            probe = repository / 'tests/Unit/fixtures/graph_group_probe.php'
            probe.parent.mkdir(parents=True, exist_ok=True)
            probe.write_text('<?php // dispatch fixture\n')
            probe = repository / 'tests/Unit/fixtures/document_direction_probe.php'
            probe.write_text('<?php // dispatch fixture\n')
            git('add', '.')
            git('commit', '--quiet', '-m', 'fixture base')
            base = git('rev-parse', 'HEAD')
            path = repository / changed
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text('changed fixture\n')
            git('add', '.')
            git('commit', '--quiet', '-m', 'fixture change')
            output = root / 'coverage'
            runner = Path(__file__).with_name('run_request_coverage.sh').resolve()
            subprocess.run(['bash', str(runner)], cwd=repository, env=dict(
                env, BASE_COMMIT=base, CACTI_PR_COVERAGE_OUTPUT=str(output)), check=True)
            probe = output / 'probes'
            self.assertEqual(probe.read_text().splitlines() if probe.exists() else [],
                             expected if isinstance(expected, list) else [expected] if expected else [])


if __name__ == '__main__':
    unittest.main()
