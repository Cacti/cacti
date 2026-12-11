#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
set -euo pipefail

: "${BASE_COMMIT:?Coverage needs the pull request base commit}"
: "${CACTI_PR_COVERAGE_OUTPUT:?Coverage needs an evidence directory}"
mkdir -p "$CACTI_PR_COVERAGE_OUTPUT"
command -v grep > /dev/null
merge_base="$(git merge-base "$BASE_COMMIT" HEAD)"
changed_paths="$(git diff --name-only "$merge_base" HEAD)"

run_probe() {
	local script="$1" pattern="$2" port="$3"
	if [[ -f "$script" ]] && grep -Eq "$pattern" <<< "$changed_paths"; then
		HOST_PORT="$port" bash "$script"
	fi
}

run_probe tests/e2e/aggregate-item-overrides.sh '^(aggregate_(graphs|templates)\.php|lib/api_aggregate\.php|install/upgrades/1_3_0\.php|tests/e2e/aggregate-item-overrides)' 18273
CACTI_AGGREGATE_TEST_BROWSER=1 run_probe tests/e2e/aggregate-automation.sh '^(automation_aggregates\.php|lib/(api_automation|automation|api_aggregate)\.php|install/upgrades/1_3_0\.php|tests/e2e/aggregate-automation)' 18274
run_probe tests/e2e/accessibility-coverage.sh '^((about|aggregate_graphs|auth_changepassword|auth_resetpassword|automation_templates|color|data_queries|data_templates|graph_realtime|graph_xport|graphs_new|host|host_templates|index|package|permission_denied|plugins|tree|user_admin|user_group_admin|utilities)\.php|include/top_(general_|graph_)?header\.php|install/install\.php|lib/html(_form|_graph)?\.php|tests/e2e/accessibility)' 18275
run_probe tests/e2e/queue/run.sh '^(lib/api_queue\.php|cli/queue_(admin|worker)\.php|include/global_settings\.php|install/upgrades/1_3_0\.php|tests/e2e/queue/)' 18276

run_php_probe() {
	local script="$1" pattern="$2"
	shift 2
	local php_args=(-d memory_limit=2G)
	if [[ -n "${CACTI_PR_XDEBUG_EXTENSION:-}" ]]; then
		php_args+=(-d "zend_extension=$CACTI_PR_XDEBUG_EXTENSION")
	fi
	if [[ -f "$script" ]] && grep -Eq "$pattern" <<< "$changed_paths"; then
		CACTI_PR_RAW_COVERAGE="$CACTI_PR_COVERAGE_OUTPUT" XDEBUG_MODE=coverage php "${php_args[@]}" "$script" "$@"
	fi
}

command_files='^((cmd|cmd_realtime|remote_agent)\.php|cli/(audit_database|push_out_hosts|rrdresize|splice_rrd)\.php|lib/(dsstats|poller|rrdcheck|functions)\.php|tests/fixtures/Core/ConfiguredCommands\.php)'
run_php_probe tests/fixtures/Core/ConfiguredCommands.php "$command_files"
run_php_probe tests/fixtures/Core/ConfiguredCommands.php "$command_files" deprecated
validation_files='^((data_input|data_sources|pollers|sites)\.php|lib/(clog_webapi|functions|html|import|plugins)\.php|tests/fixtures/Core/DisplayAndValidation\.php)'
run_php_probe tests/fixtures/Core/DisplayAndValidation.php "$validation_files"
run_php_probe tests/fixtures/Core/DisplayAndValidation.php "$validation_files" save
gate_files='^((pollers|poller_maintenance|rrdcleaner|user_admin|user_group_admin)\.php|lib/functions\.php|tests/fixtures/Core/(CollectorCleanupGates|RrdCleanerProxyQueue|RrdCleanerLocalSource)\.php)'
run_php_probe tests/fixtures/Core/RrdCleanerProxyQueue.php "$gate_files"
run_php_probe tests/fixtures/Core/RrdCleanerLocalSource.php "$gate_files"
for mode in escape collector post queue-rejection 'sync-denied 4' 'sync-denied 6' 'refused user_admin.php' 'refused user_group_admin.php' 'refused rrdcleaner.php' 'refused rrdcleaner.php POST'; do
	# shellcheck disable=SC2086 # each entry is a mode and its arguments
	run_php_probe tests/fixtures/Core/CollectorCleanupGates.php "$gate_files" $mode
done
for mode in requests denied reorder oauth; do
	run_php_probe tests/fixtures/Core/AuthorizedActions.php '^((auth_profile|automation_templates|data_debug|graph_templates|graphs|oauth2|tree|utilities)\.php|include/global_arrays\.php|lib/(auth|functions|reports)\.php|tests/fixtures/Core/AuthorizedActions\.php)' "$mode"
done
bulk_action_files='^((aggregate_graphs|aggregate_templates|automation_devices|automation_graph_rules|automation_networks|automation_snmp|automation_templates|automation_tree_rules|cdef|color|color_templates|data_input|data_queries|data_source_profiles|data_sources|data_templates|gprint_presets|graph_templates|graphs|host|host_templates|layouts|links|login_providers|managers|package_keys|package_repos|pollers|sites|user_admin|user_group_admin|vdef)\.php|lib/html_reports\.php|tests/fixtures/Core/BulkActionPostOnly)'
run_php_probe tests/fixtures/Core/BulkActionPostOnly.php "$bulk_action_files"
run_php_probe tests/fixtures/StreamAvailabilityProbe.php '^(cmd\.php|include/global_constants\.php|install/upgrades/1_3_0\.php|lib/functions\.php|tests/fixtures/StreamAvailabilityProbe\.php)'
run_php_probe tests/fixtures/Core/LibraryDataUpdates.php '^(lib/(functions|utility|data_query)\.php|tests/fixtures/Core/LibraryDataUpdates\.php)'
if [[ -f tests/tools/run_library_regressions.sh ]] && grep -Eq '^lib/(api_data_source|data_query|functions|html_form|ldap|plugins|poller|reports|utility)\.php$' <<< "$changed_paths"; then
	CACTI_PR_RAW_COVERAGE="$CACTI_PR_COVERAGE_OUTPUT" bash tests/tools/run_library_regressions.sh
fi

if grep -Eq '^lib/poller\.php$' <<< "$changed_paths"; then
	CACTI_PR_RAW_COVERAGE="$CACTI_PR_COVERAGE_OUTPUT" XDEBUG_MODE=coverage php -d memory_limit=2G \
		-d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php" \
		include/vendor/bin/pest --configuration=tests/phpunit.xml \
		tests/Unit/DataCollection/Poller/CollectorResourceContentsTest.php
	CACTI_PR_RAW_COVERAGE="$CACTI_PR_COVERAGE_OUTPUT" XDEBUG_MODE=coverage php -d memory_limit=2G \
		-d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php" \
		include/vendor/bin/pest --configuration=tests/phpunit.xml \
		tests/integration/ResourceCacheRetryMariaDbTest.php
fi

run_php_probe tests/fixtures/Core/Auth/BoundaryContracts.php '^(auth_changepassword\.php|include/global\.php|lib/(auth|functions)\.php|package_import\.php|tests/fixtures/Core/Auth/BoundaryContracts\.php)'
run_php_probe tests/fixtures/Core/DbSessionWrite.php '^(include/session\.php|tests/fixtures/Core/DbSessionWrite\.php)$'
run_php_probe tests/fixtures/Core/DataDebugView.php '^((data_debug|lib/dsdebug)\.php|tests/fixtures/Core/DataDebugView\.php)$'

run_php_probe tests/fixtures/Core/ScriptServerStreamFailures.php '^(lib/script_server\.php|tests/fixtures/Core/ScriptServerStreamFailures\.php)'
run_php_probe tests/fixtures/Core/SnmpStateStoreFailures.php '^(lib/SnmpStateStore\.php|tests/fixtures/Core/SnmpStateStoreFailures\.php)'
run_php_probe tests/fixtures/Core/RemoteScriptServerLifecycle.php '^(remote_agent\.php|tests/fixtures/Core/RemoteScriptServerLifecycle\.php)'
run_php_probe tests/fixtures/Core/ScriptServerLaunchFailures.php '^(lib/poller\.php|tests/fixtures/Core/ScriptServerLaunchFailures\.php)'
run_php_probe tests/fixtures/Core/CollectorEntrypointContracts.php '^(cmd(_realtime)?\.php|tests/fixtures/Core/CollectorEntrypointContracts\.php)'
run_php_probe tests/fixtures/Core/CollectorWorkerWiring.php '^(cmd(_realtime)?\.php|tests/fixtures/Core/CollectorWorkerWiring\.php)'
run_php_probe tests/fixtures/Core/ScriptQueryResultRows.php '^(scripts/query_(akcp_(airflow|fourtwenty|humidity|temperature)|baytech_circuits|host_(cpu|partitions))\.php|tests/fixtures/Core/ScriptQueryResultRows\.php)'
for query_mode in known aruba akcp lmsensors; do
	run_php_probe tests/fixtures/Core/ScriptQueryKnownResults.php '^(scripts/(ss_(apache_stats|fortigate_virus|nimble_alletra_volumes|fping|netsnmp_lmsensors)|aruba_instant_wlan_client|query_akcp_temperature)\.php|tests/fixtures/Core/ScriptQueryKnownResults\.php)' "$query_mode"
done
run_php_probe tests/fixtures/Core/DiskCollectorStateContracts.php '^(scripts/ss_net_snmp_disk_(bytes|io)\.php|tests/fixtures/Core/DiskCollectorStateContracts\.php)'
run_php_probe tests/fixtures/Core/SqlQueryStatus.php '^(scripts/sql\.php|tests/fixtures/Core/SqlQueryStatus\.php)'
run_php_probe tests/fixtures/Core/ScriptServerMainBoundaries.php '^(script_server\.php|tests/fixtures/Core/ScriptServerMainBoundaries\.php)'
run_php_probe tests/fixtures/Core/ScriptServerOutputGuardFailures.php '^(lib/script_server\.php|tests/fixtures/Core/ScriptServerOutputGuardFailures\.php)'
run_php_probe tests/fixtures/Core/ScriptServerProvenanceFailures.php '^(lib/script_server\.php|tests/fixtures/Core/ScriptServerProvenanceFailures\.php)'
for signal_mode in terminate notify; do
	run_php_probe tests/fixtures/Core/ScriptServerSignalLogging.php '^(script_server\.php|tests/fixtures/Core/ScriptServerSignalLogging\.php)' "$signal_mode"
done

run_php_probe tests/fixtures/Core/ScriptSubstitutionMatrix.php '^(lib/functions\.php|tests/fixtures/Core/ScriptSubstitutionMatrix\.php)'
run_php_probe tests/fixtures/Core/DeviceCollectorMessages.php '^(lib/api_device\.php|tests/fixtures/Core/DeviceCollectorMessages\.php)'
run_php_probe tests/fixtures/Core/ReportMessageDelivery.php '^(lib/(functions|reports)\.php|tests/fixtures/Core/ReportMessageDelivery\.php)'
run_php_probe tests/fixtures/Core/ExternalLinkMessage.php '^(link\.php|tests/fixtures/Core/ExternalLinkMessage\.php)$'
hardening_core_files='^((auth_login|help|link)\.php|cli/(float_rrdfiles|genkey)\.php|lib/(Auth/RememberMePolicy|float_rrd_temp|help_error_guard|package_key_writer)\.php|tests/fixtures/Core/Hardening(CoreBulkMatrix|HelpStubs)\.php)$'
run_php_probe tests/fixtures/Core/HardeningCoreBulkMatrix.php "$hardening_core_files"
for mode in float-sig genkey-dir-fail genkey-tighten-fail genkey-write-fail; do
	run_php_probe tests/fixtures/Core/HardeningCoreBulkMatrix.php "$hardening_core_files" "$mode"
done
run_php_probe tests/fixtures/Core/ColorMarkup.php '^((color|color_templates)\.php|lib/(api_aggregate|html|html_form)\.php|tests/fixtures/Core/ColorMarkup\.php)$'
run_php_probe tests/fixtures/Core/ColorPage.php '^(color\.php|lib/functions\.php|tests/fixtures/Core/ColorPage\.php)$'
run_php_probe tests/fixtures/Core/ColorTemplatePage.php '^(color_templates\.php|tests/fixtures/Core/ColorTemplatePage\.php)$'
run_php_probe tests/fixtures/Core/ColorQueries.php '^(graphs\.php|lib/utility\.php|tests/fixtures/Core/ColorQueries\.php)$'
run_php_probe tests/fixtures/Core/StatusPillMarkup.php '^((automation_devices|automation_networks|pollers)\.php|tests/fixtures/Core/StatusPillMarkup\.php)$'
run_php_probe tests/fixtures/Core/HostReindexCommand.php '^(host\.php|tests/fixtures/Core/HostReindexCommand\.php)$'
null_coalesce_files='^((aggregate_graphs|aggregate_templates|automation_graph_rules|automation_snmp|automation_tree_rules|cdef|color|color_templates|data_queries|data_sources|gprint_presets|graph_templates|graph_xport|graphs|graphs_new|links|managers|poller_realtime|snmpagent_persist|tree|user_admin|user_group_admin|vdef)\.php|lib/(auth|html|mib_parser|rrd|rrdcheck|snmp)\.php|tests/fixtures/Core/NullCoalesceFallbacks\.php)$'
for mode in pages aggregate-item aggregate-legend tree-save tree-refused graph-aggregate snmpagent; do
	run_php_probe tests/fixtures/Core/NullCoalesceFallbacks.php "$null_coalesce_files" "$mode"
done
run_php_probe tests/fixtures/Core/TrustedActionMessages.php '^(aggregate_graphs\.php|lib/plugins\.php|tests/fixtures/Core/TrustedActionMessages\.php)$'
run_php_probe tests/fixtures/Core/PluginSetupConfigScope.php '^((lib/)?plugins\.php|tests/fixtures/Core/PluginSetupConfigScope\.php)$'
message_pages='automation_devices|automation_networks|color_templates|data_source_profiles|data_templates|graph_templates|graphs|graphs_new|host|host_templates|package|package_import|package_repos|plugins|pollers|settings|support'
message_libraries='api_automation|api_data_source|api_device|api_scheduler|clog_webapi|data_query|functions|html_reports|html_utility|package|plugins|reports|template|timespan_settings|utility'
run_php_probe tests/fixtures/Core/MessageFormatting.php "^((${message_pages}|lib/(${message_libraries}))\.php|tests/fixtures/Core/(MessageFormatting\.php|message-formatting-expected\.json))$"
run_php_probe tests/fixtures/Core/ConstantTimeGuardMatrix.php '^(auth_2fa\.php|auth_resetpassword\.php|tests/fixtures/Core/ConstantTimeGuardMatrix\.php)'
run_php_probe tests/fixtures/Core/PackageManifestMatrix.php '^(package_import\.php|package_repos\.php|lib/import\.php|tests/fixtures/Core/PackageManifestMatrix\.php)'
run_php_probe tests/fixtures/Core/PackageSaveMatrix.php '^(package_repos\.php|tests/fixtures/Core/PackageSaveMatrix\.php)'
run_php_probe tests/fixtures/Core/SecretFieldSaveMatrix.php '^(lib/html_form\.php|settings\.php|pollers\.php|tests/fixtures/Core/SecretFieldSaveMatrix\.php)'
run_php_probe tests/fixtures/Core/GraphDrilldownMarkup.php '^(lib/html\.php|tests/fixtures/Core/GraphDrilldownMarkup\.php)'
run_php_probe tests/fixtures/Core/RrdInfoHtmlEscape.php '^(lib/rrd\.php|tests/fixtures/Core/RrdInfoHtmlEscape\.php)'
run_php_probe tests/fixtures/Core/GraphItemsListMarkup.php '^(lib/html\.php|tests/fixtures/Core/GraphItemsListMarkup\.php)'
run_php_probe tests/Unit/fixtures/aggregate_label_render_probe.php '^(lib/(api_aggregate|html)\.php|tests/Unit/fixtures/aggregate_label_render_probe\.php)'
run_php_probe tests/Unit/fixtures/aggregate_label_render_probe.php '^(lib/(api_aggregate|html)\.php|tests/Unit/fixtures/aggregate_label_render_probe\.php)' graph '<em>Literal label</em>'
run_php_probe tests/fixtures/Core/FollowupSinkMarkup.php '^(login_providers\.php|lib/(html|html_form)\.php|tests/fixtures/Core/FollowupSinkMarkup\.php)'
run_php_probe tests/fixtures/Core/CactiLogOutputProbe.php '^(lib/functions\.php|tests/fixtures/Core/CactiLogOutputProbe\.php)'
run_php_probe tests/fixtures/Core/CardWidgetMarkup.php '^(lib/html\.php|tests/fixtures/Core/CardWidgetMarkup\.php)'
run_php_probe tests/fixtures/Core/FormHelperEscaping.php '^(lib/html_form\.php|tests/fixtures/Core/FormHelperEscaping\.php)'
run_php_probe tests/fixtures/Core/AutomationNetworkRangeLimit.php '^(lib/api_automation\.php|tests/fixtures/Core/AutomationNetworkRangeLimit\.php)'
run_php_probe tests/fixtures/Core/SpikekillMutationMatrix.php '^(lib/spikekill\.php|tests/fixtures/Core/SpikekillMutationMatrix\.php)'
run_php_probe tests/fixtures/Core/RemoveSpikesHelp.php '^(cli/removespikes\.php|tests/fixtures/Core/RemoveSpikesHelp\.php)$'
run_php_probe tests/fixtures/Core/AddDataQueryHelp.php '^(cli/add_data_query\.php|tests/fixtures/Core/AddDataQueryHelp\.php)$'
run_php_probe tests/fixtures/Core/SpikekillRequestGate.php '^(spikekill\.php|tests/fixtures/Core/SpikekillRequestGate\.php)'

output_encoding_files='^((graphs_new|package_import|poller_automation|settings|templates_import)\.php|lib/(clog_webapi|dsdebug|html_filter)\.php|tests/fixtures/Core/OutputEncodingPaths\.php)$'
run_php_probe tests/fixtures/Core/OutputEncodingPaths.php "$output_encoding_files"
for mode in filter purge-get purge-token purge-post rotate-get rotate-post; do
	run_php_probe tests/fixtures/Core/OutputEncodingPaths.php "$output_encoding_files" "$mode"
done

run_php_probe tests/fixtures/Core/Boost/FailedDataSourceIsolation.php '^(poller_boost\.php|tests/fixtures/Core/Boost/FailedDataSourceIsolation\.php)'
run_php_probe tests/fixtures/Core/RealtimeCreateCommand.php '^(poller_realtime\.php|tests/fixtures/Core/RealtimeCreateCommand\.php)$'

run_php_probe tests/fixtures/Core/Rrd/FallbackSourceIdentity.php '^(lib/rrd\.php|tests/fixtures/Core/Rrd/FallbackSourceIdentity\.php)'
run_php_probe tests/fixtures/Core/Rrd/TickFraction.php '^(lib/(rrd|rrd_graph_item)\.php|tests/fixtures/Core/Rrd/TickFraction\.php)'

run_php_probe tests/fixtures/Core/Rrd/AggregateCdefDefs.php '^(lib/rrd\.php|tests/fixtures/Core/Rrd/AggregateCdefDefs\.php)'

run_php_probe tests/fixtures/SnmpAgentGlobalSettingsCoverage.php '^(lib/snmpagent\.php|tests/fixtures/SnmpAgentGlobalSettingsCoverage\.php)'

run_php_probe tests/fixtures/CmdBoostFlushRedirectCoverage.php '^(cmd\.php|tests/fixtures/CmdBoostFlushRedirectCoverage\.php)'

run_php_probe tests/fixtures/ScriptServerLogMaskingCoverage.php '^(cmd\.php|script_server\.php|lib/poller\.php|tests/fixtures/ScriptServerLogMaskingCoverage\.php)'

run_php_probe tests/fixtures/BoostBulkDrainCoverage.php '^(poller_boost\.php|lib/boost\.php|tests/fixtures/(Boost(BulkDrain(Coverage|FailureProbe)|OnDemandFailureProbe|SourceExistenceProbe)|ProbeLoader)\.php)'

run_php_probe tests/fixtures/SsFpingLostProbeCoverage.php '^(scripts/ss_fping\.php|tests/fixtures/SsFpingLostProbeCoverage\.php)'

run_php_probe tests/fixtures/DbSessionCleanCoverage.php '^(include/session\.php|tests/fixtures/DbSessionCleanCoverage\.php)'

run_php_probe tests/fixtures/DsstatsHourlyRollupCoverage.php '^(poller_dsstats\.php|tests/fixtures/DsstatsHourlyRollupCoverage\.php)'

run_php_probe tests/fixtures/UserAdministrationAuditCoverage.php '^(user_admin\.php|lib/functions\.php|tests/fixtures/UserAdministrationAudit)'

# The account save scenarios use the disposable cacti_dq_test MariaDB database.
run_php_probe tests/fixtures/UsersGroupsHardeningCoverage.php '^((auth_changepassword|auth_profile|user_admin|user_group_admin)\.php|tests/fixtures/(UsersGroupsHardeningCoverage|UsersGroupsPageProbe|UserPasswordSessionProbe)\.php)$'

run_php_probe tests/fixtures/Core/GraphViewCrossFilterCoverage.php '^(lib/html\.php|lib/html_graph\.php|tests/fixtures/Core/GraphViewCrossFilterCoverage\.php)'

run_php_probe tests/fixtures/Core/HtmlGraphMarkup.php '^(lib/html_graph\.php|tests/fixtures/Core/HtmlGraphMarkup\.php)'

sort_lookup_files='^((graph_realtime|user_group_admin)\.php|lib/(html|html_tree|html_utility)\.php|tests/fixtures/Core/SortLookupChecks\.php)$'
for scenario in first-view unregistered-page listed-column unsortable-column unlisted-column listed-credential-column no-default other-action-unlisted other-action-listed other-script single-column single-column-refused default-outside-header wrapped-column stale-stored-sort orphan-stored-sort stored-sort remove-column remove-column-unlisted remove-last-column; do
	run_php_probe tests/fixtures/Core/SortLookupChecks.php "$sort_lookup_files" sort "$scenario" > /dev/null
done
run_php_probe tests/fixtures/Core/SortLookupChecks.php "$sort_lookup_files" helpers > /dev/null
for case in allowed denied; do
	run_php_probe tests/fixtures/Core/SortLookupChecks.php "$sort_lookup_files" realtime "$case" > /dev/null
done
for case in root-allowed root-denied branch-allowed branch-denied lookup-denied default-denied tree-list; do
	run_php_probe tests/fixtures/Core/SortLookupChecks.php "$sort_lookup_files" tree "$case" > /dev/null
done

run_php_probe tests/fixtures/Core/RenderOutputContext.php '^(lib/(html|html_graph|html_reports|html_tree)\.php|tests/fixtures/Core/RenderOutputContext\.php)'

run_php_probe tests/fixtures/Core/FilterRequestVarInt.php '^(lib/html_utility\.php|tests/fixtures/Core/FilterRequestVarInt\.php)'

for mode in array scalar; do
	run_php_probe tests/fixtures/Core/ValidationErrorPage.php '^(lib/html_validate\.php|tests/fixtures/Core/ValidationErrorPage\.php)' "$mode"
done

run_php_probe tests/fixtures/Core/TreeFilterDeviceTemplateCoverage.php '^(lib/html_tree\.php|tests/fixtures/Core/TreeFilterDeviceTemplateCoverage\.php)'

run_php_probe tests/fixtures/Core/StoredTextAndPasswordHint.php '^((package|support|user_admin)\.php|lib/html\.php|tests/fixtures/Core/StoredTextAndPasswordHint\.php)'

run_php_probe tests/fixtures/Core/DataSourceRrdRepairCoverage.php '^(data_sources\.php|tests/fixtures/Core/DataSourceRrdRepairCoverage\.php)'

run_php_probe tests/fixtures/DataSourceDataTypeCoverage.php '^(data_sources\.php|tests/fixtures/DataSourceDataTypeCoverage\.php)'

run_php_probe tests/fixtures/Core/PackageArchive.php '^(lib/package\.php|tests/fixtures/Core/PackageArchive\.php)'

run_php_probe tests/fixtures/Core/PackageRepositoryWorkspace.php '^((package_import|lib/package)\.php|tests/fixtures/Core/PackageRepositoryWorkspace\.php)'
run_php_probe tests/fixtures/Core/PackageImportFileStatus.php '^(lib/(import|package)\.php|tests/fixtures/Core/PackageImportFileStatus\.php)'
run_php_probe tests/fixtures/Core/PackageDiffBoundary.php '^(package_import\.php|tests/fixtures/Core/PackageDiffBoundary\.php)'
import_export_files='^((data_source_profiles|templates_import|templates_export|package_import|automation_snmp|automation_tree_rules)\.php|cli/import_(template|package)\.php|tests/fixtures/Core/ImportExportPages\.php)'
for mode in profile-messages public-key-details template-import-result template-dependencies package-preview-failure package-details-failure repository-import-selection export-type snmp-option-results template-temp-directory package-temp-directory package-diff-link tree-rule-import-form import-flags; do
	run_php_probe tests/fixtures/Core/ImportExportPages.php "$import_export_files" "$mode"
done
run_php_probe tests/fixtures/Core/PackageTemplateResults.php '^(lib/import\.php|tests/fixtures/Core/PackageTemplateResults\.php)'
run_php_probe tests/fixtures/Core/PackageMissingFile.php '^(lib/package\.php|tests/fixtures/Core/PackageMissingFile\.php)'
for mode in template-profile package-info template-import-result template-import-failure; do
	run_php_probe tests/fixtures/Core/CliImportArguments.php '^(cli/import_(template|package)\.php|tests/fixtures/Core/CliImportArguments\.php)' "$mode"
done
run_php_probe tests/fixtures/Core/ImportExportLibraries.php '^(lib/(api_automation|export|import|package)\.php|tests/fixtures/Core/ImportExportLibraries\.php)'

row_guard_files='^(aggregate_graphs|auth_changepassword|auth_profile|color|data_input|data_source_profiles|graph_templates)\.php|^cli/add_device\.php|^lib/(api_tree|auth|dsstats|html_reports|plugins|poller|reports|template)\.php|^tests/fixtures/Core/RowGuardMatrix\.php'
run_php_probe tests/fixtures/Core/RowGuardMatrix.php "$row_guard_files"
for row_guard_mode in auth-changepassword add-device reports-edit; do
	run_php_probe tests/fixtures/Core/RowGuardMatrix.php "$row_guard_files" "$row_guard_mode"
done

run_php_probe tests/fixtures/ScriptServerSecurityCoverage.php '^(cmd(_realtime)?\.php|remote_agent\.php|script_server\.php|include/global_constants\.php|lib/(poller|script_server|SnmpStateStore)\.php|scripts/ss_net_snmp_disk_(bytes|io)\.php|tests/(fixtures/(script_server_bootstrap|script_server_invariant_probe|ScriptServerSecurityCoverage)\.php|Unit/DataCollection/Poller/ScriptServer|Unit/Scripts/NetSnmpDiskStateFile))'

run_php_probe tests/fixtures/Core/SelectedItemsCoverage.php '^((automation_(graph_rules|networks|snmp|templates|tree_rules)|data_source_profiles|host_templates)\.php|lib/html_form\.php|tests/fixtures/Core/SelectedItems)'

run_probe tests/e2e/installer-coverage.sh '^(lib/installer\.php|cli/(install_cacti|upgrade_database)\.php|install/(functions|preflight|report|background|install)\.php|tests/e2e/installer)' 18277

for mode in cli web; do
	run_php_probe tests/fixtures/Core/MidwinterUpdateHash.php '^(include/themes/midwinter/update_hash\.php|tests/fixtures/Core/MidwinterUpdateHash\.php)$' "$mode"
done
run_php_probe tests/fixtures/Installer/RetiredThemeCleanup.php '^(install/(functions\.php|upgrades/1_3_0\.php)|tests/fixtures/Installer/RetiredThemeCleanup\.php)'
run_php_probe tests/fixtures/Installer/RrdcheckUserLogKeys.php '^(install/(functions\.php|upgrades/1_3_0\.php)|tests/fixtures/Installer/RrdcheckUserLogKeys\.php)'

run_php_probe tests/Unit/fixtures/graph_group_probe.php '^(lib/functions\.php|tests/Unit/fixtures/graph_group_probe\.php)'

run_probe tests/e2e/basic_auth_identity_docker.sh '^(include/(auth|global)\.php|lib/auth\.php|tests/e2e/basic_auth_identity_docker\.sh)' 18392

run_php_probe tests/fixtures/Core/DataInputCommand.php '^(data_input\.php|lib/(functions|import)\.php|tests/fixtures/Core/DataInputCommand\.php)'
run_php_probe tests/fixtures/Core/ScriptQueryCommand.php '^(lib/data_query\.php|tests/fixtures/Core/ScriptQueryCommand\.php)'

run_php_probe tests/fixtures/Core/ScriptQueryCommandWin32.php '^(lib/data_query\.php|tests/fixtures/Core/ScriptQueryCommandWin32\.php)'

run_php_probe tests/fixtures/Core/ScriptQueryRejectedPath.php '^(lib/functions\.php|tests/fixtures/Core/ScriptQueryRejectedPath\.php)'

run_php_probe tests/fixtures/Core/ScriptQueryRejectedCallers.php '^(lib/(data_query|poller|utility)\.php|tests/fixtures/Core/ScriptQueryRejectedCallers\.php)'

run_php_probe tests/fixtures/Core/AutomationImportFields.php '^(lib/api_automation\.php|tests/fixtures/Core/AutomationImportFields\.php)'
run_php_probe tests/fixtures/Core/AuthHardeningMatrix.php '^(auth_2fa\.php|lib/auth\.php|lib/Auth/(LocalAuthLoginProvider|SamlLoginProvider)\.php|tests/fixtures/(Core/AuthHardeningMatrix|AuthProviderHardeningProbe|AuthSecondFactorBootstrap|AuthSecondFactorProbe)\.php)'
run_php_probe tests/fixtures/Core/FilterActionCoverage.php '^(lib/html_filter\.php|tests/fixtures/Core/FilterActionCoverage\.php)'
run_php_probe tests/fixtures/Core/PollerHardening.php '^(poller(_commands)?\.php|tests/fixtures/Core/PollerHardening\.php)'
run_php_probe tests/Unit/fixtures/document_direction_probe.php '^(include/global_languages\.php|include/top_general_header\.php|lib/auth\.php|tests/Unit/fixtures/(document_direction_probe|i18n_probe_bootstrap)\.php)'

mfa_files='^(lib/Auth/(FreshAuthentication|OpenIdLoginProvider|SamlLoginProvider)\.php|tests/(e2e/mfa-settings\.sh|fixtures/Mfa(ProviderRequest|SsoCallback)\.php))$'
mfa_http_files='^((auth_login|auth_profile|login_sso|lib/auth|lib/Auth/(LoginResult|FreshAuthentication|OpenIdLoginProvider|SamlLoginProvider))\.php|tests/(e2e/mfa-settings\.sh|integration/MfaSettingsChallengeTest\.php))$'
run_probe tests/e2e/mfa-settings.sh "$mfa_http_files" 18419
for provider in oidc saml; do
	for request in login challenge; do
		run_php_probe tests/fixtures/MfaProviderRequest.php "$mfa_files" "$provider" "$request"
	done
done
for mode in success wrong-account stale cancelled failed; do
	run_php_probe tests/fixtures/MfaSsoCallback.php "$mfa_files" "$mode"
done
run_php_probe tests/fixtures/SamlCallbackProbe.php "$mfa_files" success

user_settings_realtime_files='^(auth_profile\.php|graph_realtime\.php|lib/(functions|html_tree|user_setting_validation)\.php|tests/fixtures/Core/UserSettingsAndRealtimeHardening\.php)$'
for mode in core auth-guest-exit auth-disable-2fa auth-enable-2fa auth-verify-2fa realtime-denied realtime-view-denied tree-unpublished; do
	run_php_probe tests/fixtures/Core/UserSettingsAndRealtimeHardening.php "$user_settings_realtime_files" "$mode"
done

disabled_plugin_auth_files='^(include/auth\.php|lib/plugins\.php|tests/fixtures/Core/DisabledPluginAuthProbe\.php)$'
for mode in html json text ajax allowed denied plugins; do
	run_php_probe tests/fixtures/Core/DisabledPluginAuthProbe.php "$disabled_plugin_auth_files" "$mode"
done

tree_device_template_files='^(lib/(aggregate|api_aggregate|api_device|api_graph|api_tree|html_tree|template)\.php|tests/fixtures/tree_(device_template_aggregate_probe|right_pane_probe_stubs)\.php)$'
for scenario in tree_get_main tree_move_inherit tree_move_node tree_delete_and_sort host_graph_list host_branch_expand tree_level_graphing enable_devices delete_graphs resequence_graphs push_out_custom_data aggregate_member_ties aggregate_helpers update_host_template grow_right_pane_tree; do
	run_php_probe tests/fixtures/tree_device_template_aggregate_probe.php "$tree_device_template_files" "$scenario" > /dev/null
done

automation_aggregate_report_files='^(automation_graph_rules\.php|aggregate_templates\.php|cli/(remove_graphs|add_graphs|apply_automation_rules)\.php|lib/clog_webapi\.php|tests/fixtures/Core/AutomationAggregateReportDefects\.php)$'
for mode in pages regex-valid regex-invalid add-graphs-value-regex add-graphs-exclude-regex apply-rules-regex clog-exclude-regex; do
	run_php_probe tests/fixtures/Core/AutomationAggregateReportDefects.php "$automation_aggregate_report_files" "$mode"
done

automation_rule_field_files='^((automation_graph_rules|automation_tree_rules)\.php|lib/api_automation\.php|tests/fixtures/Core/AutomationRuleFieldMatrix\.php)$'
for mode in fields graph-sensitive graph-invalid tree-sensitive tree-invalid; do
	run_php_probe tests/fixtures/Core/AutomationRuleFieldMatrix.php "$automation_rule_field_files" "$mode"
done

run_php_probe include/vendor/bin/pest '^(lib/auth\.php|tests/Unit/Security/Auth/CopiedUserPasswordTest\.php)$' \
	--configuration=tests/phpunit.xml tests/Unit/Security/Auth/CopiedUserPasswordTest.php
run_php_probe include/vendor/bin/pest '^(lib/(api_device|poller|utility)\.php|tests/Unit/DataCollection/Poller/RemoteRrdNextStepReplicationTest\.php)$' \
	--configuration=tests/phpunit.xml tests/Unit/DataCollection/Poller/RemoteRrdNextStepReplicationTest.php
run_php_probe include/vendor/bin/pest '^(cli/copy_user\.php|tests/Unit/Security/Auth/CopyUserCliPasswordTest\.php)$' \
	--configuration=tests/phpunit.xml tests/Unit/Security/Auth/CopyUserCliPasswordTest.php
run_php_probe tests/fixtures/Core/AuthPermissionScopeMatrix.php '^(lib/auth\.php|lib/Auth/LdapLoginProvider\.php|tests/fixtures/Core/AuthPermissionScopeMatrix\.php)$'

basic_auth_logout_files='^(logout\.php|lib/(auth|functions)\.php|tests/fixtures/Core/BasicAuthLogoutProbe\.php)$'
for scenario in validate menu-basic menu-basic-off menu-builtin menu-guest logout-link logout-post logout-confirm logout-bare slo timeout; do
	run_php_probe tests/fixtures/Core/BasicAuthLogoutProbe.php "$basic_auth_logout_files" "$scenario" > /dev/null
done

graph_permission_gate_files='^((graph_image|graph_json|graph_realtime|graph_xport)\.php|lib/html_(graph|tree)\.php|tests/fixtures/Core/GraphPermissionGates\.php)$'
for mode in gates reports-denied properties-denied tree-denied; do
	run_php_probe tests/fixtures/Core/GraphPermissionGates.php "$graph_permission_gate_files" "$mode"
done

direct_page_load_files='^((graph_image|graph_json|graph_xport|package|package_import)\.php|lib/package\.php|tests/fixtures/Core/DirectPageLoad\.php)$'
for mode in pages pageless import import-pageless import-verify; do
	run_php_probe tests/fixtures/Core/DirectPageLoad.php "$direct_page_load_files" "$mode"
done

run_php_probe tests/fixtures/Core/RealtimeDocumentShell.php '^(graph_realtime\.php|tests/fixtures/Core/RealtimeDocumentShell\.php)$' disabled

run_php_probe tests/fixtures/Core/AdministrationHardening.php '^((settings|user_group_admin)\.php|cli/add_perms\.php|include/auth\.php|tests/fixtures/Core/AdministrationHardening\.php)$'

management_save_files='^((sites)\.php|lib/(api_device|variables)\.php|tests/fixtures/Core/ManagementSave\.php)$'
for scenario in device-invalid device-save-failure device-disable device-migrate device-unchanged device-stream limited-titles site-rename site-notes site-save-failure site-delete site-delete-failure site-rename-lookup-failure site-delete-lookup-failure; do
	run_php_probe tests/fixtures/Core/ManagementSave.php "$management_save_files" "$scenario" > /dev/null
done
run_php_probe tests/fixtures/Core/SnmpWalkOidGuard.php '^(lib/(snmp|poller)\.php|tests/fixtures/Core/SnmpWalkOidGuard\.php)$' > /dev/null
run_php_probe tests/fixtures/Core/Rrd/XportLegends.php '^(lib/rrd\.php|tests/fixtures/Core/Rrd/XportLegends\.php)$' > /dev/null
query_host_partitions_files='^(scripts/query_host_partitions\.php|tests/fixtures/Core/QueryHostPartitions\.php)$'
run_php_probe tests/fixtures/Core/QueryHostPartitions.php "$query_host_partitions_files" total 4096 100 > /dev/null
run_php_probe tests/fixtures/Core/QueryHostPartitions.php "$query_host_partitions_files" used 4096 U > /dev/null
run_php_probe tests/fixtures/Core/QueryHostPartitions.php "$query_host_partitions_files" total '' 100 > /dev/null
run_php_probe tests/fixtures/Core/QueryHostPartitions.php "$query_host_partitions_files" description '' /var > /dev/null

script_server_loop_files='^(script_server\.php|lib/script_server\.php|tests/fixtures/Core/ScriptServerRequestLoop\.php)$'
run_php_probe tests/fixtures/Core/ScriptServerRequestLoop.php "$script_server_loop_files" work
run_php_probe tests/fixtures/Core/ScriptServerRequestLoop.php "$script_server_loop_files" standalone

# The data query tests load their production functions as source slices and
# need the disposable cacti_dq_test MariaDB database that the workflow provides.
data_query_files='^(lib/(api_device|data_query|poller)\.php|poller_commands\.php|tests/(Helpers/DataQueryHarness\.php|fixtures/Core/DataQuery[A-Za-z]*\.php|integration/DataQueryReindexTest\.php|phpunit-data-query-integration\.xml|tools/run_data_query_coverage\.sh))$'
if [[ -f tests/tools/run_data_query_coverage.sh ]] && grep -Eq "$data_query_files" <<< "$changed_paths"; then
	bash tests/tools/run_data_query_coverage.sh "$CACTI_PR_COVERAGE_OUTPUT"
fi

page_request_id_files='^((automation_snmp|automation_templates|cdef|color_templates|data_input|data_queries|data_source_profiles|data_templates|graph_templates|host_templates|managers|tree|user_admin|user_group_admin|vdef)\.php|tests/fixtures/Core/PageRequestIdOutput\.php)$'
run_php_probe tests/fixtures/Core/PageRequestIdOutput.php "$page_request_id_files" > /dev/null
