"""Verify request coverage dispatch using only the runner's required tools.

Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

GROUPS = Path(__file__).with_name('request_coverage.d')

# The probes that existed when the list moved into request_coverage.d, which
# the expectations in RequestDispatchTest name in full. A group added later
# declares its own changed paths in "# dispatch:" lines instead, so it adds a
# file to that directory and leaves these lists and expectations alone.
SHELL_PROBES = {'tests/e2e/queue/run.sh': 'queue', 'tests/e2e/accessibility-coverage.sh': 'accessibility',
                'tests/e2e/installer-coverage.sh': 'installer'}
PHP_PROBES = ['tests/fixtures/' + script for script in [
    'Core/Auth/BoundaryContracts.php', 'Core/Rrd/FallbackSourceIdentity.php',
    'UserAdministrationAuditCoverage.php', 'Core/ScriptSubstitutionMatrix.php', 'Core/ReportMessageDelivery.php', 'Core/DeviceCollectorMessages.php',
    'Core/MessageFormatting.php', 'Core/ExternalLinkMessage.php', 'Core/TrustedActionMessages.php',
    'Core/ConstantTimeGuardMatrix.php', 'Core/PackageManifestMatrix.php',
    'Core/PackageSaveMatrix.php', 'Core/PackageArchive.php', 'Core/PackageDiffBoundary.php',
    'Core/PackageRepositoryWorkspace.php', 'Core/PackageImportFileStatus.php',
    'Installer/RetiredThemeCleanup.php', 'ScriptServerLogMaskingCoverage.php', 'BoostBulkDrainCoverage.php']
] + ['tests/Unit/fixtures/graph_group_probe.php']


def probes_run(changed, shell_probes, php_probes):
    """Return what the runner starts for one changed path, in order.

    A shell probe reports its marker and a PHP probe its file name.
    """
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
                       'for script in "$@"; do [[ -f "$script" ]] && break; done\n'
                       'if [[ "$*" == *include/vendor/bin/pest* ]]; then script="${!#}"; fi\n'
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
        for script, name in shell_probes.items():
            path = repository / script
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text('printf "%s\\n" ' + name + ' >> "$CACTI_PR_COVERAGE_OUTPUT/probes"\n')
        for script in php_probes:
            path = repository / script
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text('<?php // dispatch fixture\n')
        git('add', '.')
        git('commit', '--quiet', '-m', 'fixture base')
        base = git('rev-parse', 'HEAD')
        path = repository / changed
        path.parent.mkdir(parents=True, exist_ok=True)
        # Appending keeps a changed shell probe runnable.
        with path.open('a') as file:
            file.write('# changed fixture\n')
        git('add', '.')
        git('commit', '--quiet', '-m', 'fixture change')
        output = root / 'coverage'
        runner = Path(__file__).with_name('run_request_coverage.sh').resolve()
        subprocess.run(['bash', str(runner)], cwd=repository, env=dict(
            env, BASE_COMMIT=base, CACTI_PR_COVERAGE_OUTPUT=str(output)), check=True)
        probe = output / 'probes'
        return probe.read_text().splitlines() if probe.exists() else []


def group_probes(group):
    """Return the scripts one probe group names, as the runner would see them.

    The runner's probe functions are replaced by recorders. A recorder appends
    to a file, so a probe whose output a group discards is still seen.
    """
    listing = ('run_probe() { printf "%s\\n" "$1" >> "$PROBE_LOG"; }; run_php_probe() { run_probe "$1"; }; '
               'run_command_probe() { run_probe "$1"; }; run_pest_probe() { run_probe "$1"; }; source "$1"')
    with tempfile.TemporaryDirectory() as temporary:
        log = Path(temporary) / 'probes'
        log.touch()
        subprocess.check_call(
            ['bash', '-c', 'set -euo pipefail; ' + listing, 'groups', str(group)],
            env=dict(os.environ, PROBE_LOG=str(log), CACTI_PR_COVERAGE_OUTPUT=str(Path(temporary) / 'coverage')))
        return sorted(set(log.read_text().split()))


class RequestDispatchTest(unittest.TestCase):
    def test_package_change_runs_the_signed_archive_probe(self):
        self.dispatch('lib/package.php', ['MessageFormatting.php', 'PackageArchive.php', 'PackageRepositoryWorkspace.php', 'PackageImportFileStatus.php'])
        self.dispatch('tests/fixtures/Core/PackageArchive.php', 'PackageArchive.php')

    def test_queue_change_runs_the_queue_probe_without_ripgrep(self):
        self.dispatch('cli/queue_worker.php', 'queue')

    def test_html_change_runs_the_browser_and_card_markup_probes(self):
        self.dispatch('lib/html.php', ['accessibility', 'CardWidgetMarkup.php'])

    def test_card_markup_fixture_change_runs_its_probe(self):
        self.dispatch('tests/fixtures/Core/CardWidgetMarkup.php', 'CardWidgetMarkup.php')

    def test_form_helper_change_runs_the_browser_and_escaping_probes(self):
        self.dispatch('lib/html_form.php', ['accessibility', 'SecretFieldSaveMatrix.php', 'FormHelperEscaping.php', 'SelectedItemsCoverage.php'])
        self.dispatch('tests/fixtures/Core/FormHelperEscaping.php', 'FormHelperEscaping.php')

    def test_poller_entrypoint_change_runs_the_argument_and_query_probe(self):
        for path in ['poller.php', 'poller_commands.php', 'tests/fixtures/Core/PollerHardening.php']:
            with self.subTest(path=path):
                expected = ['PollerHardening.php']
                if path == 'poller_commands.php':
                    # groups run in name order: data-query-coverage.sh first
                    expected.insert(0, 'data-query')
                self.dispatch(path, expected)
    def test_locale_change_runs_the_document_shell_probe(self):
        self.dispatch('include/global_languages.php', 'document_direction_probe.php')

    def test_page_request_id_change_runs_its_probe(self):
        for path in ['vdef.php', 'tests/fixtures/Core/PageRequestIdOutput.php']:
            with self.subTest(path=path):
                self.dispatch(path, 'PageRequestIdOutput.php')

    def test_sites_change_runs_the_sites_browser_probe(self):
        for path in ['sites.php', 'lib/sites.php', 'lib/Sites/SiteService.php',
                     'tests/e2e/sites_verify.php', 'tests/e2e/tests/sites-management.spec.ts',
                     'tests/e2e/definition_resolution.py']:
            with self.subTest(path=path):
                self.dispatch(path, ['sites', 'gprint'] if path == 'tests/e2e/definition_resolution.py' else 'sites')

    def test_gprint_change_runs_the_preset_browser_probe(self):
        for path in ['gprint_presets.php', 'lib/gprint.php', 'lib/Gprint/GprintPresetService.php',
                     'tests/e2e/gprint_verify.php', 'tests/e2e/tests/gprint-presets.spec.ts']:
            with self.subTest(path=path):
                self.dispatch(path, 'gprint')

    def test_documentation_change_runs_no_request_probe(self):
        self.dispatch('README.md', None)

    def test_installer_change_runs_the_installer_probe(self):
        self.dispatch('lib/installer.php', ['installer', 'RrdcheckUserLogKeys.php'])

    def test_log_retention_change_runs_the_upgrade_and_retention_probe(self):
        for path in ['lib/log_retention.php', 'install/log_retention_copy.php', 'tests/fixtures/Installer/LogRetentionInstallerStubs.php']:
            with self.subTest(path=path):
                self.dispatch(path, 'RrdcheckUserLogKeys.php')

        # poller_maintenance.php is also a login-throttle path, so both probes run, in group order.
        self.dispatch('poller_maintenance.php', ['LoginThrottleMatrix.php', 'RrdcheckUserLogKeys.php'])

    def test_retired_theme_cleanup_runs_for_upgrade_and_pruning_changes(self):
        for path, expected in [
                ('install/functions.php', ['installer', 'RetiredThemeCleanup.php', 'RrdcheckUserLogKeys.php']),
                ('install/upgrades/1_3_0.php', ['queue', 'RetiredThemeCleanup.php', 'LoginThrottleMatrix.php', 'RrdcheckUserLogKeys.php']),
                ('tests/fixtures/Installer/RetiredThemeCleanup.php', ['RetiredThemeCleanup.php']),
                ('tests/fixtures/Installer/RrdcheckUserLogKeys.php', ['RrdcheckUserLogKeys.php'])]:
            with self.subTest(path=path):
                self.dispatch(path, expected)

    def test_graph_change_runs_the_native_graph_probe(self):
        self.dispatch('lib/rrd.php', ['FallbackSourceIdentity.php', 'GraphDebugOutput.php', 'TickFraction.php'])
        self.dispatch('graphs.php', ['MessageFormatting.php', 'GraphDebugOutput.php'])

    def test_rra_path_change_runs_the_containment_probe(self):
        self.dispatch('cli/structure_rra_paths.php', 'RraContainmentSkip.php')


    def test_graph_item_change_runs_the_tick_fraction_probe(self):
        for path in ['lib/rrd_graph_item.php', 'tests/fixtures/Core/Rrd/TickFraction.php']:
            with self.subTest(path=path):
                self.dispatch(path, 'TickFraction.php')

    def test_device_change_runs_the_collector_notification_probe(self):
        self.dispatch('lib/api_device.php', ['DeviceCollectorMessages.php', 'MessageFormatting.php', 'RemoteRrdNextStepReplicationTest.php', 'data-query'])

    def test_ui_messages_run_their_rendering_probes(self):
        hardening = ['HardeningCoreBulkMatrix.php', 'float-sig', 'genkey-dir-fail', 'genkey-info-fail', 'genkey-tighten-fail', 'genkey-write-fail']
        self.dispatch('link.php', ['ExternalLinkMessage.php'] + hardening)
        self.dispatch('lib/plugins.php', ['TrustedActionMessages.php', 'PluginSetupConfigScope.php', 'MessageFormatting.php', 'PluginInstallerTest.php', 'PluginOperationLockConnectionMariaDbTest.php'])

    def test_core_hardening_change_runs_every_fixture_mode(self):
        # the stub records a probe's last argument, which is the mode after the first run
        expected = ['HardeningCoreBulkMatrix.php', 'float-sig', 'genkey-dir-fail', 'genkey-info-fail', 'genkey-tighten-fail', 'genkey-write-fail']
        for path in ['auth_login.php', 'help.php', 'cli/float_rrdfiles.php', 'cli/genkey.php', 'lib/Auth/RememberMePolicy.php',
                     'lib/float_rrd_temp.php', 'lib/help_error_guard.php', 'lib/package_key_writer.php',
                     'tests/fixtures/Core/HardeningCoreBulkMatrix.php']:
            with self.subTest(path=path):
                # the sign-in page also runs the login throttle probe, whose group sorts after the hardening group
                self.dispatch(path, expected + ['LoginThrottleMatrix.php'] if path == 'auth_login.php' else expected)

    def test_host_change_runs_the_reindex_command_probe(self):
        self.dispatch('host.php', ['accessibility', 'HostReindexCommand.php', 'MessageFormatting.php'])
        self.dispatch('tests/fixtures/Core/HostReindexCommand.php', 'HostReindexCommand.php')

    def test_plugin_page_change_runs_the_setup_scope_probe(self):
        self.dispatch('plugins.php', ['accessibility', 'PluginSetupConfigScope.php', 'MessageFormatting.php'])
        self.dispatch('tests/fixtures/Core/PluginSetupConfigScope.php', 'PluginSetupConfigScope.php')

    def test_account_change_runs_the_native_audit_probe(self):
        self.dispatch('lib/functions.php', ['BoundaryContracts.php', 'ScriptSubstitutionMatrix.php', 'ReportMessageDelivery.php', 'MessageFormatting.php', 'RrdVersionFallback.php', 'UserAdministrationAuditCoverage.php', 'graph_group_probe.php'])

    def test_user_and_group_page_change_runs_the_hardening_probe(self):
        for path in ['auth_profile.php', 'tests/fixtures/UsersGroupsPageProbe.php', 'tests/fixtures/UserPasswordSessionProbe.php']:
            with self.subTest(path=path):
                self.dispatch(path, 'UsersGroupsHardeningCoverage.php')

    def test_auth_change_runs_the_native_auth_probe(self):
        self.dispatch('lib/auth.php', ['BoundaryContracts.php', 'document_direction_probe.php', 'LoginThrottleMatrix.php', 'UserAdministrationAuditCoverage.php', 'CopiedUserPasswordTest.php'])

    def test_sign_in_page_change_runs_the_throttling_probe(self):
        for path, expected in [
                ('auth_login.php', ['HardeningCoreBulkMatrix.php', 'float-sig',
                                    'genkey-dir-fail', 'genkey-info-fail', 'genkey-tighten-fail', 'genkey-write-fail', 'LoginThrottleMatrix.php']),
                ('auth_resetpassword.php', ['accessibility', 'ConstantTimeGuardMatrix.php', 'LoginThrottleMatrix.php']),
                ('poller_maintenance.php', ['LoginThrottleMatrix.php', 'RrdcheckUserLogKeys.php']),
                ('tests/fixtures/LoginThrottleProbe.php', ['LoginThrottleMatrix.php'])]:
            with self.subTest(path=path):
                self.dispatch(path, expected)

    def test_rate_limiter_change_runs_its_suites(self):
        for path in ['lib/RateLimiter/WindowLimiter.php', 'tests/Unit/RateLimiter/LimitersTest.php', 'tests/phpunit-rate-limiter.xml']:
            with self.subTest(path=path):
                self.dispatch(path, 'rate-limiter')

    def test_copy_user_change_runs_the_copied_password_tests(self):
        for path, expected in [
                ('tests/Unit/Security/Auth/CopiedUserPasswordTest.php', 'CopiedUserPasswordTest.php'),
                ('cli/copy_user.php', 'CopyUserCliPasswordTest.php'),
                ('tests/Unit/Security/Auth/CopyUserCliPasswordTest.php', 'CopyUserCliPasswordTest.php')]:
            with self.subTest(path=path):
                self.dispatch(path, expected)

    def test_audit_database_change_runs_the_column_compare_tests(self):
        for path in ['cli/audit_database.php', 'tests/Unit/Database/AuditColumnDefaultCompareTest.php']:
            with self.subTest(path=path):
                self.dispatch(path, 'AuditColumnDefaultCompareTest.php')

    def test_script_server_change_runs_the_log_masking_probe(self):
        for path, expected in [
                ('script_server.php', ['ScriptServerLogMaskingCoverage.php', 'work', 'standalone']),
                ('lib/poller.php', ['CollectorResourceContentsTest.php', 'ResourceCacheRetryMariaDbTest.php', 'ScriptServerLogMaskingCoverage.php', 'RemoteRrdNextStepReplicationTest.php', 'data-query']),
                ('tests/fixtures/ScriptServerLogMaskingCoverage.php', ['ScriptServerLogMaskingCoverage.php']),
                ('tests/fixtures/Core/ScriptServerRequestLoop.php', ['work', 'standalone'])]:
            with self.subTest(path=path):
                self.dispatch(path, expected)

    def test_data_query_change_runs_the_mariadb_coverage(self):
        for path, expected in [
                ('lib/data_query.php', ['MessageFormatting.php', 'data-query']),
                ('poller_commands.php', ['data-query', 'PollerHardening.php']),
                ('tests/integration/DataQueryReindexTest.php', ['data-query']),
                ('lib/data_query_extra.php', [])]:
            with self.subTest(path=path):
                self.dispatch(path, expected)

    def test_advanced_ping_change_runs_the_lost_probe_fixture(self):
        for path in ['scripts/ss_fping.php', 'tests/fixtures/SsFpingLostProbeCoverage.php']:
            with self.subTest(path=path):
                self.dispatch(path, 'SsFpingLostProbeCoverage.php')

    def test_cdef_change_runs_the_isolated_suite(self):
        for path in ['lib/cdef.php', 'lib/Cdef/CdefResolver.php',
                     'tests/phpunit-cdef.xml', 'tests/Coverage/CdefCoverageTest.php',
                     'tests/Helpers/CdefCoverageBootstrap.php',
                     'tests/Unit/Core/Rrd/CdefResolverTest.php']:
            with self.subTest(path=path):
                # the stub runner records the suite's configuration
                self.dispatch(path, 'phpunit-cdef.xml')

    def test_session_change_runs_the_session_cleanup_fixture(self):
        for path in ['include/session.php', 'tests/fixtures/DbSessionCleanCoverage.php']:
            with self.subTest(path=path):
                self.dispatch(path, 'DbSessionCleanCoverage.php')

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
                self.dispatch(path, ['BoostSkipPastUpdates.php', 'BoostBulkDrainCoverage.php', 'GraphDebugOutput.php'] if path == 'lib/boost.php'
                              else ['BoostSkipPastUpdates.php', 'BoostBulkDrainCoverage.php'] if path == 'poller_boost.php'
                              else 'BoostBulkDrainCoverage.php')

    def test_repository_change_runs_manifest_and_save_fixtures(self):
        self.dispatch('package_repos.php', ['MessageFormatting.php', 'PackageManifestMatrix.php', 'PackageSaveMatrix.php'])

    def test_import_change_runs_the_manifest_fixture(self):
        self.dispatch('lib/import.php', ['PackageManifestMatrix.php', 'PackageImportFileStatus.php'])

    def test_package_import_change_runs_the_diff_boundary_probe(self):
        self.dispatch('tests/fixtures/Core/PackageDiffBoundary.php', 'PackageDiffBoundary.php')

    def test_boost_flush_change_runs_the_skip_past_updates_probe(self):
        for path in ['lib/boost.php', 'poller_boost.php', 'tests/fixtures/Core/BoostSkipPastUpdates.php']:
            with self.subTest(path=path):
                self.dispatch(path, ['BoostSkipPastUpdates.php', 'BoostBulkDrainCoverage.php', 'GraphDebugOutput.php'] if path == 'lib/boost.php'
                              else ['BoostSkipPastUpdates.php', 'BoostBulkDrainCoverage.php'] if path == 'poller_boost.php'
                              else 'BoostSkipPastUpdates.php')

    def test_rrd_version_fallback_probe_change_runs_itself(self):
        self.dispatch('tests/fixtures/Core/RrdVersionFallback.php', 'RrdVersionFallback.php')

    def test_automation_rule_change_runs_every_field_check_scenario(self):
        # the stub records a probe's last argument, which is the scenario here
        scenarios = ['fields', 'graph-sensitive', 'graph-invalid', 'tree-sensitive', 'tree-invalid']
        self.dispatch('lib/api_automation.php', ['MessageFormatting.php'] + scenarios)
        self.dispatch('automation_tree_rules.php', ['SelectedItemsCoverage.php'] + scenarios)

    def test_secret_field_change_runs_the_save_fixture(self):
        for path, expected in [
                ('settings.php', ['MessageFormatting.php', 'SecretFieldSaveMatrix.php']),
                ('pollers.php', ['MessageFormatting.php', 'SecretFieldSaveMatrix.php']),
                ('tests/fixtures/Core/SecretFieldSaveMatrix.php', ['SecretFieldSaveMatrix.php'])]:
            with self.subTest(path=path):
                self.dispatch(path, expected)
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
                           'if [[ "$*" == *include/vendor/bin/pest* ]]; then script="${!#}"; fi\n'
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
                                 ('installer', 'installer-coverage.sh'), ('sites', 'sites-coverage.sh'),
                                 ('gprint', 'gprint-coverage.sh')]:
                path = repository / 'tests/e2e' / script
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text('printf "%s\\n" ' + name + ' >> "$CACTI_PR_COVERAGE_OUTPUT/probes"\n')
            for script in ['Core/Auth/BoundaryContracts.php', 'Core/Rrd/GraphDebugOutput.php', 'Core/Rrd/FallbackSourceIdentity.php', 'Core/Rrd/TickFraction.php', 'Core/Rrd/RraContainmentSkip.php',
                           'UserAdministrationAuditCoverage.php', 'UsersGroupsHardeningCoverage.php', 'Core/ScriptSubstitutionMatrix.php', 'Core/ReportMessageDelivery.php', 'Core/DeviceCollectorMessages.php',
                           'Core/MessageFormatting.php', 'Core/ExternalLinkMessage.php', 'Core/HardeningCoreBulkMatrix.php', 'Core/HostReindexCommand.php', 'Core/TrustedActionMessages.php',
                           'Core/ConstantTimeGuardMatrix.php', 'Core/PackageManifestMatrix.php',
                           'Core/PackageSaveMatrix.php', 'Core/PackageArchive.php', 'Core/PackageDiffBoundary.php',
                           'Core/PackageRepositoryWorkspace.php', 'Core/PackageImportFileStatus.php', 'Core/PollerHardening.php',
                           'Core/SecretFieldSaveMatrix.php',
                           'Installer/RetiredThemeCleanup.php', 'ScriptServerLogMaskingCoverage.php',
                           'SsFpingLostProbeCoverage.php', 'Core/BoostSkipPastUpdates.php', 'Core/RrdVersionFallback.php', 'BoostBulkDrainCoverage.php',
                           'Core/AutomationRuleFieldMatrix.php', 'Core/CardWidgetMarkup.php', 'Core/FormHelperEscaping.php',
                           'Core/PluginSetupConfigScope.php', 'Core/ScriptServerRequestLoop.php',
                           'Core/LoginThrottleMatrix.php', 'Installer/RrdcheckUserLogKeys.php', 'Core/SelectedItemsCoverage.php', 'DbSessionCleanCoverage.php', 'DsstatsHourlyRollupCoverage.php', 'Core/PageRequestIdOutput.php']:
                path = repository / 'tests/fixtures' / script
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text('<?php // dispatch fixture\n')
            cdef_runner = repository / 'tests/tools/run_cdef_coverage.sh'
            cdef_runner.parent.mkdir(parents=True, exist_ok=True)
            cdef_runner.write_text('printf "%s\\n" phpunit-cdef.xml >> "$CACTI_PR_COVERAGE_OUTPUT/probes"\n')
            runner = repository / 'tests/tools/run_data_query_coverage.sh'
            runner.parent.mkdir(parents=True, exist_ok=True)
            runner.write_text('printf "%s\\n" data-query >> "$1/probes"\n')
            runner = repository / 'tests/tools/run_rate_limiter_coverage.sh'
            runner.write_text('printf "%s\\n" rate-limiter >> "$CACTI_PR_RAW_COVERAGE/probes"\n')
            probe = repository / 'tests/Unit/fixtures/graph_group_probe.php'
            probe.parent.mkdir(parents=True, exist_ok=True)
            probe.write_text('<?php // dispatch fixture\n')
            probe = repository / 'tests/Unit/fixtures/document_direction_probe.php'
            probe.write_text('<?php // dispatch fixture\n')
            helper = repository / 'tests/Helpers/RequestCoverage.php'
            helper.parent.mkdir(parents=True, exist_ok=True)
            helper.write_text('<?php // request coverage fixture\n')
            pest = repository / 'include/vendor/bin/pest'
            pest.parent.mkdir(parents=True, exist_ok=True)
            pest.write_text('''<?php
if (in_array('tests/Unit/DataCollection/Poller/CollectorResourceContentsTest.php', $argv, true)) {
    file_put_contents(getenv('CACTI_PR_COVERAGE_OUTPUT') . '/probes', "CollectorResourceContentsTest.php\\n", FILE_APPEND);
}
''')
            for test in ['tests/Unit/Security/Auth/CopiedUserPasswordTest.php',
                         'tests/Unit/Security/Auth/CopyUserCliPasswordTest.php',
                         'tests/Unit/Database/AuditColumnDefaultCompareTest.php',
                         'tests/Unit/DataCollection/Poller/RemoteRrdNextStepReplicationTest.php',
                         'tests/Unit/DataCollection/Poller/CollectorResourceContentsTest.php',
                         'tests/integration/ResourceCacheRetryMariaDbTest.php',
                         'tests/Unit/Plugin/PluginInstallerTest.php',
                         'tests/integration/PluginOperationLockConnectionMariaDbTest.php']:
                fixture = repository / test
                fixture.parent.mkdir(parents=True, exist_ok=True)
                fixture.write_text('<?php // dispatch fixture\n')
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


class ProbeGroupTest(unittest.TestCase):
    def test_each_group_declares_changed_paths_that_reach_every_probe(self):
        for group in sorted(GROUPS.glob('*.sh')):
            with self.subTest(group=group.name):
                paths = [path for line in group.read_text().splitlines() if line.startswith('# dispatch:')
                         for path in line.split()[2:]]
                scripts = group_probes(group)
                self.assertTrue(paths, 'the group needs a "# dispatch:" line naming changed paths')
                self.assertTrue(scripts, 'the group starts no probe')
                shell = {script: script for script in scripts if script.endswith('.sh')}
                php = [script for script in scripts if script not in shell]
                reached = set()
                for path in paths:
                    ran = set(probes_run(path, shell, php))
                    self.assertTrue(ran, path + ' reaches no probe of this group')
                    reached |= ran
                self.assertEqual(reached, set(shell) | {script.rsplit('/', 1)[-1] for script in php})

    def test_documentation_change_reaches_no_group(self):
        scripts = [script for group in GROUPS.glob('*.sh') for script in group_probes(group)]
        shell = {script: script for script in scripts if script.endswith('.sh')}
        self.assertEqual(probes_run('README.md', shell, [script for script in scripts if script not in shell]), [])


if __name__ == '__main__':
    unittest.main()
