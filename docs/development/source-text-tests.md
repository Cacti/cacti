# Source-text tests and global state in the test suite

This inventory covers two kinds of test that are harder to trust than a test
that runs the code: tests that read production source as text, and tests that
leave globals behind for the next file in the same process.

## Globals that tests write and restore

Every Unit and Integration test runs on `CactiTestCase`, which saves and
restores `$config`, the request superglobals, `$hash_type_codes`,
`$cacti_version_codes` and the database connection globals around each test.
Any other global a test writes stays set for every later test in the process.

The files below write other globals, either directly through `$GLOBALS` or
after a `global` statement. Each now saves those keys at the start of its own
`beforeEach()` with `$this->saveGlobals(...)` and puts them back in an
`afterEach()` declared last in the file with `$this->restoreGlobals()`. Pest
runs a file's hooks in the order they are declared, so the keys are saved
before any setup writes them and restored after every other cleanup. A key
that did not exist before the test is removed again.

A file that writes a new global should add it to its `saveGlobals()` list.

| Test file | Globals saved and restored |
| --- | --- |
| `Integration/CidrDiscoveryIgnoreE2eTest.php` | `debug` |
| `Integration/CmdPhpPollerItemColumnCollisionIntegrationTest.php` | `database_total_queries` |
| `Integration/DataQueryReindexTest.php` | `benchmark_walks`, `clock_samples`, `dq_automation_callback`, `dq_begin_failure`, `dq_binary_session`, `dq_capture`, `dq_commit_failure`, `dq_failure`, `dq_failure_at`, `dq_get_values`, `dq_remote_db`, `dq_remote_response`, `dq_rollback_failure`, `dq_session_failure_size`, `dq_walk_result`, `dq_walk_status`, `dq_walk_warning`, `fail_second_walk`, `reverse`, `script`, `script_exit`, `xml` |
| `Integration/DbDumpIntegrationTest.php` | `database_password`, `database_username` |
| `Integration/PluginOrphanCleanupIntegrationTest.php` | `database_total_queries` |
| `Integration/PollerCacheLoopStateIntegrationTest.php` | `data_query_xml_arrays`, `database_total_queries` |
| `Integration/ProcessPidReuseGuardIntegrationTest.php` | `database_total_queries` |
| `Integration/ProcessTableUpgradeIntegrationTest.php` | `type` |
| `Integration/PushOutHostIntegrationTest.php` | `database_total_queries`, `settings` |
| `Integration/QueueDatabaseTransportIntegrationTest.php` | `affected_rows`, `database_details`, `database_log`, `database_total_queries`, `error_logged` |
| `Integration/SchedulerMonthlyNextStartIntegrationTest.php` | `database_total_queries` |
| `Integration/SupportLockoutCsrfIntegrationTest.php` | `database_password`, `database_username`, `no_http_headers` |
| `Integration/UpdateDataQueryCacheBatchingIntegrationTest.php` | `database_total_queries` |
| `Integration/UpdateHostStatusByIdIntegrationTest.php` | `database_total_queries` |
| `Integration/UpdatePollerCacheInputTypesIntegrationTest.php` | `data_query_xml_arrays`, `database_total_queries` |
| `Unit/Core/Automation/AutomationAndReportsHardeningTest.php` | `allowed`, `messages`, `mock_fields`, `mock_params`, `queries`, `updates`, `visible_templates` |
| `Unit/Core/Automation/SchedulerUnsetStartTest.php` | `updates` |
| `Unit/Core/Boost/BoostFailedDataSourceIsolationTest.php` | `boost_isolation_verdict` |
| `Unit/Core/Boost/BoostNativeHandoffTest.php` | `archive_table`, `get_memory` |
| `Unit/Core/Boost/BoostRecoveryReadErrorTest.php` | `recovery_logs`, `recovery_notifications_fail`, `recovery_reads`, `recovery_writes` |
| `Unit/Core/CactiErrorHandlerSuppressionTest.php` | `ceh_backtrace_calls`, `ceh_log_calls`, `phperrors` |
| `Unit/Core/DeviceTemplateCollectorWarningTest.php` | `device_template_test_connections`, `device_template_test_raised` |
| `Unit/Core/Dsstats/DsstatsCommandCachePurgeTest.php` | `dsstats_purge_settings`, `dsstats_purge_writes` |
| `Unit/Core/Dsstats/DsstatsPartitionNameTest.php` | `dsstats_partitions` |
| `Unit/Core/Dsstats/DsstatsPollerOutputBatchingTest.php` | `dsstats_logs`, `dsstats_prepared_queries`, `dsstats_writes` |
| `Unit/Core/Dsstats/DsstatsStatisticsQueryTest.php` | `dsstats_statistics_queries`, `dsstats_statistics_row` |
| `Unit/Core/I18n/BcmsLocalesTest.php` | `lang2locale` |
| `Unit/Core/I18n/GlobalLanguagesLocalesTest.php` | `lang2locale` |
| `Unit/Core/ImportExport/ImportHashCodesTest.php` | `import_messages`, `legacy_template` |
| `Unit/Core/ImportExport/ImportInvalidHashNoWarningTest.php` | `import_messages`, `preview_only` |
| `Unit/Core/ImportExport/ImportPresetObjectsTest.php` | `ignorable_hashes`, `import_debug_info`, `import_messages`, `preview_only` |
| `Unit/Core/ImportExport/TemplateImportFailureTest.php` | `fields_data_input_edit`, `fields_data_input_field_edit`, `fields_data_input_field_edit_1`, `fields_data_query_edit`, `fields_data_query_item_edit`, `fields_host_template_edit`, `import_messages`, `preview_only` |
| `Unit/Core/PollerNewFormNoWarningTest.php` | `fields_poller_edit`, `fixture_buttons`, `fixture_poller_id` |
| `Unit/Core/Queue/QueueApiTest.php` | `cacti_queue_clock`, `cacti_queue_config_reader`, `cacti_queue_hook_provider`, `cacti_queue_log_writer`, `cacti_queue_sleeper`, `cacti_queue_test_hooks`, `cacti_queue_test_log`, `cacti_queue_test_now`, `cacti_queue_test_settings`, `cacti_queue_transport_instances`, `cacti_queue_transport_routes` |
| `Unit/Core/Queue/QueueBusTest.php` | `cacti_queue_config_reader`, `cacti_queue_hook_provider`, `cacti_queue_log_writer` |
| `Unit/Core/Realtime/RealtimeCreateCommandTest.php` | `realtime_create_verdict` |
| `Unit/Core/RemoteAgent/RemoteAgentDirectMatchTest.php` | `poller_db_cnn_id`, `remote_agent_test_log`, `remote_agent_test_pollers`, `remote_agent_whitelist` |
| `Unit/Core/Rrd/BandwidthEffectiveStepTest.php` | `bandwidth_fetch_result` |
| `Unit/Core/Rrd/GraphVariableValuesTest.php` | `graph_item_types`, `graph_variable_reads`, `graph_variable_resolution` |
| `Unit/Core/Rrd/PercentileResolutionBehaviorTest.php` | `graph_item_types`, `percentile_fetch_requests` |
| `Unit/Core/Rrd/RrdAxisOptionsTest.php` | `axis_fixture_version`, `image_types` |
| `Unit/Core/Rrd/RrdErrorImageSizeTest.php` | `dejavu_paths` |
| `Unit/Core/Rrd/RrdcheckReadTest.php` | `rrdcheck_read_log`, `rrdcheck_read_messages`, `rrdcheck_read_rows` |
| `Unit/Core/Rrd/SpliceRrdPipelineTest.php` | `debug`, `use_db` |
| `Unit/Core/ShelllessBackgroundProcessTest.php` | `shellless_force_proc_failure`, `shellless_process_calls`, `shellless_process_logs` |
| `Unit/Core/Templates/TemplateExportXmlTest.php` | `export_errors` |
| `Unit/Core/Templates/TemplateImportXmlTest.php` | `import_debug_info`, `import_messages`, `preview_only` |
| `Unit/Core/TimespanPresetValidationTest.php` | `timespan_request` |
| `Unit/DataCollection/Cmd/CmdLogCredentialMaskingTest.php` | `cactiphp`, `cmd_device_reindex`, `cmd_device_reply`, `cmd_mask_log`, `pipes`, `poller_id`, `print_data_to_stdout`, `set_spike_kill`, `using_proc_function` |
| `Unit/DataCollection/Cmd/CmdUptimeBackwardsDeviceUptimeTest.php` | `cmd_uptime_reindex`, `cmd_uptime_reply`, `cmd_uptime_writes`, `poller_id`, `print_data_to_stdout`, `remote_db_cnn_id`, `set_spike_kill` |
| `Unit/DataCollection/DataQuery/UpdateDataQueryCacheBatchingStructureTest.php` | `__changed_check_calls`, `__changed_ids`, `__flush_calls`, `__update_poller_cache_calls` |
| `Unit/DataCollection/DataSourceDuplicateFieldListTest.php` | `committed`, `saves` |
| `Unit/DataCollection/Poller/ExecPollLogMaskingTest.php` | `exec_mask_log` |
| `Unit/DataCollection/Poller/PollerConnectToRemoteNullTlsTest.php` | `row` |
| `Unit/DataCollection/Poller/RemoteRrdNextStepReplicationTest.php` | `rrd_next_step_fixture` |
| `Unit/DataCollection/Poller/ReplicatePacketSizeTest.php` | `packet_statements` |
| `Unit/DataCollection/Poller/ReplicateTableExcludedColumnsTest.php` | `remote_rows`, `sql` |
| `Unit/DataCollection/Poller/ScriptServerResponseTest.php` | `ss_response_log` |
| `Unit/DataCollection/Poller/UpdatePollerCachePollerIdDerivationTest.php` | `__update_poller_cache_derive_calls`, `__update_poller_cache_derive_last_params` |
| `Unit/DataCollection/Snmp/SnmpAgentNotificationReceiverTest.php` | `snmpagent_event_severity`, `snmpagent_notification_logs` |
| `Unit/DataCollection/Snmp/SnmpCoverageTest.php` | `banned_snmp_strings`, `snmp_auth_cache_loaded`, `snmp_auth_cache_map`, `snmp_auth_protocols`, `snmp_coverage_config`, `snmp_coverage_debug`, `snmp_coverage_host_by_id`, `snmp_coverage_host_queries`, `snmp_coverage_host_rows`, `snmp_coverage_item_rows`, `snmp_coverage_logs`, `snmp_coverage_reject_ip`, `snmp_error`, `snmp_priv_protocols` |
| `Unit/DataCollection/Snmp/SnmpSessionErrorLoggingTest.php` | `snmp_session_error_logs` |
| `Unit/Database/BindSqlValuesStatementTest.php` | `bind_sql_unit` |
| `Unit/Database/CactiObjectHashConnectionTrackingTest.php` | `database_details`, `database_persist` |
| `Unit/Database/DbCloseForgetsConnectionTest.php` | `database_details`, `database_persist`, `error_logged` |
| `Unit/Database/DbIndexMatchesTest.php` | `database_log` |
| `Unit/Database/DbInsertBatchTest.php` | `database_last_error` |
| `Unit/Installer/InstallerColorImportBatchTest.php` | `installer_color_writes` |
| `Unit/Installer/InstallerDefaultSettingsBatchTest.php` | `installer_default_writes`, `settings` |
| `Unit/Installer/InstallerDiagnosticPrivacyTest.php` | `cacti_upgrade_version`, `database_last_error`, `database_upgrade_status`, `installer_diagnostic_logs`, `installer_query_log_enabled`, `installer_query_redacted`, `installer_query_success` |
| `Unit/Installer/InstallerMalformedTemplateTest.php` | `import_messages` |
| `Unit/Installer/InstallerWriteRecoveryTest.php` | `installer_default_attempts`, `installer_default_fail_at`, `installer_saved_defaults`, `installer_write_fault`, `settings` |
| `Unit/Plugin/DisabledPluginAccessTest.php` | `database_total_queries`, `plugins_integrated` |
| `Unit/Plugin/PluginConfigurationLifecycleTest.php` | `database_total_queries` |
| `Unit/Plugin/PluginDependencyVersionTest.php` | `database_total_queries` |
| `Unit/Plugin/PluginInstallResultTest.php` | `database_total_queries` |
| `Unit/Plugin/PluginRealmFilenameTest.php` | `database_total_queries` |
| `Unit/Plugin/PluginUpgradeTest.php` | `upgrade_calls`, `upgrade_schema` |
| `Unit/Plugin/SupportProcessTablesHookTest.php` | `__test_process_hook`, `body`, `definitions` |
| `Unit/Scripts/LmSensorsVoltageTest.php` | `lmsensors_voltage_calls`, `lmsensors_voltage_raw` |
| `Unit/Scripts/MikrotikScriptsTest.php` | `called_by_script_server` |
| `Unit/Scripts/MulticpuAvgMissingDataTest.php` | `multicpu_host`, `multicpu_walk` |
| `Unit/Scripts/NetSnmpDiskStateFileTest.php` | `called_by_script_server` |
| `Unit/Scripts/ScriptServerScriptsUnknownTest.php` | `called_by_script_server` |
| `Unit/Scripts/SsHstatsTest.php` | `called_by_script_server` |
| `Unit/Scripts/SsUpsdTest.php` | `called_by_script_server` |
| `Unit/Security/Auth/AllowedTreeAndSiteFailClosedTest.php` | `fc_auth_method`, `fc_device_calls`, `fc_devices`, `fc_queries`, `fc_simple_perms`, `fc_trees` |
| `Unit/Security/Auth/AllowedTreeLevelAndGraphItemsTest.php` | `tlgi_device_checks`, `tlgi_devices`, `tlgi_graphs`, `tlgi_prepared`, `tlgi_rows`, `tlgi_sql`, `tlgi_valid` |
| `Unit/Security/Auth/AuthCachePermissionInvalidationTest.php` | `auth_cache_group_users`, `auth_cache_queries`, `auth_cache_session_kills` |
| `Unit/Security/Auth/AuthUserAccessQueryTest.php` | `auth_access_groups`, `auth_access_queries`, `auth_access_results`, `auth_guest_user` |
| `Unit/Security/Auth/BasicAuthMapFileTest.php` | `basic_map_log` |
| `Unit/Security/Auth/ChangePasswordFieldTypeTest.php` | `change_password_fields` |
| `Unit/Security/Auth/CopiedUserPasswordTest.php` | `copied_user_logs` |
| `Unit/Security/Auth/InactiveAccountExpiryTest.php` | `actions`, `auth_realms`, `error`, `expiry_cells`, `expiry_disable_before_stamp`, `expiry_filters`, `expiry_list_rows`, `expiry_list_sql`, `expiry_request`, `expiry_sign_in`, `expiry_upgrade_columns`, `item_rows` |
| `Unit/Security/Auth/LoginFieldTypeTest.php` | `login_field_username` |
| `Unit/Security/Auth/LoginProvidersLoginRealmValidationTest.php` | `after_copy_row`, `auth_success`, `claims`, `copied`, `copy_calls`, `domains`, `lockout`, `lockout_calls`, `provider_calls`, `provider_found`, `req`, `template_row`, `template_user`, `user_row` |
| `Unit/Security/Auth/OpenIdLoginProviderTest.php` | `__oidc_test_http_requests`, `__oidc_test_http_responses`, `__oidc_test_log`, `__oidc_test_real_http` |
| `Unit/Security/Auth/SecondFactorEnrolmentTest.php` | `enrolment_secret`, `enrolment_writes` |
| `Unit/Security/Auth/SettingsTwoFactorGateTest.php` | `stg_auth_method`, `stg_fresh`, `stg_messages`, `stg_provider`, `stg_realm`, `stg_tfa`, `stg_validated`, `stg_validated_result` |
| `Unit/Security/Auth/SsoProvidersAndSecondFactorStatusTest.php` | `ssf_providers`, `ssf_row_params`, `ssf_settings`, `ssf_sql`, `ssf_users` |
| `Unit/Security/Auth/UserCopyAccountStateTest.php` | `user_copy_state` |
| `Unit/Security/Auth/UserCopyPermissionResetTest.php` | `user_copy_resets`, `user_copy_users` |
| `Unit/Security/Auth/UserCopySaveFailureTest.php` | `user_copy_failure_result`, `user_copy_failure_users`, `user_copy_failure_writes` |
| `Unit/Security/Auth/UserLogRealmTest.php` | `user_log_realm` |
| `Unit/Security/Auth/UserRealmDropdownTest.php` | `realm_dropdown` |
| `Unit/Security/Auth/UserRemoveProtectedAccountTest.php` | `user_remove_messages`, `user_remove_request`, `user_remove_writes` |
| `Unit/Security/Auth/UserSaveRevocationTest.php` | `revocation` |
| `Unit/Security/Csrf/AuthTransitionRotatesCsrfTest.php` | `csrf_transition_account`, `csrf_transition_guard` |
| `Unit/Security/Csrf/ExternalLinkEnabledGuardTest.php` | `messages` |
| `Unit/Security/Csrf/SupportLockoutCsrfTest.php` | `no_http_headers` |
| `Unit/Security/InputValidation/CactiSettingsRequestTest.php` | `GLOBALS`, `poller_intervals` |
| `Unit/Security/InputValidation/ImportDataSourceItemValidationTest.php` | `import_debug_info`, `import_messages`, `legacy_template`, `preview_only`, `struct_data_source`, `struct_data_source_item` |
| `Unit/Security/InputValidation/InputValidationSecurityLogTest.php` | `validation_client_addr`, `validation_security_logs` |
| `Unit/Security/InputValidation/ReportsReportitActionsTest.php` | `reportit_admin`, `reportit_calls`, `reportit_enabled`, `reportit_owners`, `reportit_realms`, `reportit_request`, `reportit_running`, `reports_actions`, `reports_list_access`, `reports_list_admin`, `reports_list_mail`, `reports_list_request`, `reports_list_sql` |
| `Unit/Security/Ldap/LdapNameResolutionTest.php` | `lnr_compare_results`, `lnr_compares`, `lnr_errno`, `lnr_is_name`, `lnr_log`, `lnr_name_checks`, `lnr_read_counts`, `lnr_reads`, `lnr_resolved`, `lnr_search_counts`, `lnr_searches` |
| `Unit/Security/Ldap/LdapSearchAccountAlertTest.php` | `debounce_calls`, `debounce_last`, `emails`, `logs`, `notification_enabled`, `settings` |
| `Unit/Security/Ldap/LdapServerFailoverStateTest.php` | `ldap_failover_attempts`, `ldap_failover_up` |
| `Unit/Security/Ldap/LdapUsernameEscapingTest.php` | `lue_binds`, `lue_entries`, `lue_errno`, `lue_read_results`, `lue_reads`, `lue_search_result`, `lue_searches` |
| `Unit/Security/Misc/CactiLogSyslogLineBreakTest.php` | `cacti_syslog_records` |
| `Unit/Security/PathTraversal/DataSourcePathShellCharsTest.php` | `dsp_test_rra` |
| `Unit/Security/Shell/HostReindexShellArgTest.php` | `host_reindex_commands`, `host_reindex_id` |
| `Unit/Security/ShellInjection/ScriptPathRejectionTest.php` | `script_path_rejection` |
| `Unit/Security/SqlInjection/AutomationRuleFieldValidationTest.php` | `__automation_cached`, `__automation_columns`, `__automation_queries`, `__automation_rule_queries` |
| `Unit/Security/SqlInjection/RrdInterfaceSpeedQueryTest.php` | `default_interface_speed`, `interface_speed_queries`, `interface_speed_rows` |
| `Unit/Security/SqlInjection/RrdResolutionStepQueryTest.php` | `resolution_step_queries`, `resolution_step_rows` |
| `Unit/Security/Xss/AutomationRuleSqlPreviewEscapeTest.php` | `automation_preview_error`, `automation_preview_sql` |
| `Unit/Security/Xss/RaiseMessageNameEscapeTest.php` | `messages`, `no_http_headers` |
| `Unit/Ui/Aggregate/AggregateItemLegendOverrideTest.php` | `aggregate_upgrade_columns`, `aggregate_upgrade_sql` |
| `Unit/Ui/Graph/NthPercentilePeakFallbackTest.php` | `nth_percentile_stub_json` |
| `Unit/Ui/Html/FormColorDropdownEscapeTest.php` | `stored_hex` |
| `Unit/Ui/Html/FormTargetTest.php` | `form_id`, `form_open` |
| `Unit/Ui/Reports/ReportsAddItemTimespanTest.php` | `inserts` |
| `Unit/Ui/Spikekill/SpikekillPurgeTest.php` | `spike_purge_folder`, `spike_purge_paths`, `spike_purge_queries` |
| `Unit/Ui/Utility/SupportSafeTriageTest.php` | `poller_options` |
