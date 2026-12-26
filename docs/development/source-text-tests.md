# Source-text tests and global state in the test suite

This inventory covers two kinds of test that are harder to trust than a test
that runs the code: tests that read production source as text, and tests that
leave globals behind for the next file in the same process.

## Tests that read lib/ or include/ source text

These tests read a production file with `file_get_contents()` and assert on
the code text instead of running it. A text match passes as long as the
string is there, even when the code around it no longer does what the test
means, and it fails on a harmless reformat. Each file is sorted into one of
three groups:

- **Behaviour:** the property can be checked by calling the function or reading
  the loaded data, with what the suite already has.
- **arch():** the property is structural and fits Pest's `arch()` API, which
  needs namespaced code.
- **Keep:** neither fits. The reason is given.

A file with tests in more than one group is listed in each. 224 files are listed.

### Behaviour (30)

| Test file | Notes |
| --- | --- |
| `Unit/Core/ConfigApiTest.php` | Converted: compares the spikekill fallbacks with the loaded $settings defaults. |
| `Unit/Core/Mailer/SymfonyMailerBugfixTest.php` | Converted: calls the mailer helpers, add_email_details() and ping_mail_server(). Kept as text: the finally/stop() in ping_mail_server() and the absence of the old opportunistic TLS mapping anywhere in the file. |
| `Unit/Core/Rrd/RrdXportEnglishLocaleTest.php` | Converted: calls rrdtool_command_language(). Kept as text: the launcher still takes its locale from it, which needs a real RRDtool process to see. |
| `Unit/Core/VersionCodesTest.php` | Converted: reads the loaded $cacti_version_codes instead of eval() of the array text. |
| `Unit/DataCollection/Snmp/SnmpSessionFromHostTest.php` | Converted: loads the real cacti_snmp_session_from_host() beside a cacti_snmp_session() that returns its arguments. |
| `Unit/Database/DatabaseTransactionPortabilityTest.php` | Converted: calls db_commit_transaction() on a file-backed SQLite PDO. |
| `Unit/Database/SqlSaveColumnTypeTest.php` | Converted: calls sql_save() on FakeMySQLPDO with a column whose type only mentions a numeric word. |
| `Unit/Database/SqlSaveNullableNumericTest.php` | Converted: calls sql_save() on FakeMySQLPDO and reads the stored NULL or 0 back. |
| `Unit/Installer/InstallerComposerPathTest.php` | Converted: reads $settings['path']['path_composer']. |
| `Unit/Plugin/PluginArchiveContainmentTest.php` | Converted: calls validate_relative_path_within() and cacti_path_is_within() on a temporary tree with a symlink and a sibling prefix. |
| `Unit/Security/Auth/AuthRehashScopeTest.php` | Converted: signs in through LocalAuthLoginProvider on FakeMySQLPDO and checks only the realm 0 row is rehashed. |
| `Unit/Security/Auth/CactiDispatchTest.php` | Converted: calls cacti_dispatch() with closure tables. Kept as text: the Allow header and log messages, which the CLI cannot read back. |
| `Unit/Security/Auth/CheckResetNoAuthFailClosedTest.php` | Converted: runs check_reset_no_authentication() in a child process, since it ends in exit. |
| `Unit/Security/Auth/HardeningForwardportTest.php` | Converted: calls get_guest_account() with disabled and enabled guest rows. |
| `Unit/Security/Auth/TreeNodeIdorTest.php` | Converted: calls the three tree writers for another user's tree and for out-of-range ids, and checks the node and the permission cache. |
| `Unit/Security/Csrf/CsrfFacadeTest.php` | Converted: loads include/csrf.php in a child process (other tests define csrf_* stand-ins) and calls the helpers that need no session. |
| `Unit/Security/InputValidation/ImportDataSourceItemValidationTest.php` | Converted: reads the loaded $struct_data_source_item. |
| `Unit/Security/InputValidation/SnmpPortIntCastTest.php` | Converted: calls cacti_snmp_options_sanitize() with hostile ports. |
| `Unit/Security/PathTraversal/DataQueryXmlPathHardeningTest.php` | Converted: calls get_data_query_array() with outside, missing, directory and traversal XML paths. |
| `Unit/Security/PathTraversal/PackagePathHardeningTest.php` | Converted: calls find_paths() on real files. Kept as text: the base-prefix guard (the scripts/resource check behind it hides it), the separator in both prefixes, the exact binary-name rejection and the log message. |
| `Unit/Security/PathTraversal/ReportsFormatFileTraversalTest.php` | Converted: calls reports_load_format_file() with traversal payloads. Kept as text: the save site, which needs a request and a database. |
| `Unit/Security/PathTraversal/ScriptServerContainmentHardeningTest.php` | Converted: calls the script server root and request checks. Kept as text: the wiring inside script_server.php, an entry point that loops on stdin. |
| `Unit/Security/Session/AuthSessionTransitionTest.php` | Converted: calls cacti_auth_transition() with locked, disabled, absent and enabled users. |
| `Unit/Security/ShellInjection/RrdCreateControlCharStripTest.php` | Converted: calls __rrd_execute() against a stand-in rrdtool process and rrd_strip_control_chars(). |
| `Unit/Security/SqlInjection/AutomationSqlIdentifierTest.php` | Converted: calls the automation SQL builders and checks the SQL they return. |
| `Unit/Security/Ssrf/SsrfRemoteCollectorTest.php` | Converted: calls call_remote_data_collector() for reserved addresses with no network. |
| `Unit/Security/Xss/RrdInfoHtmlEscapeTest.php` | Converted: captures the RRD info and tune output for hostile names. |
| `Unit/Ui/Html/FilterLayoutsTest.php` | Converted: reads the loaded page_filter_format setting. |
| `Unit/Ui/Html/FormSecretFieldTest.php` | Converted: reads the loaded community fields and renders them with draw_edit_control(). |
| `Unit/Ui/Spikekill/SpikekillVarianceCalculationTest.php` | Converted: calls spikekill::outputStatistics(). |

### arch() (1)

| Test file | Notes |
| --- | --- |
| `Unit/Security/Csrf/CsrfNoSymfonyTest.php` | Not converted. The "lib/Csrf does not mention Symfony" test is a dependency rule that `arch()` could state, but `Cacti\Csrf` is loaded with `require_once` and is not in the Composer autoload map, so `arch()` would find no classes until it is. Changing the autoload map is new infrastructure, so the text check stays for now. |

### Keep (207)

| Test file | Notes |
| --- | --- |
| `Integration/AggregateTotallingGuardContractTest.php` | Pins regex/call-order shapes across lib/rrd.php, lib/aggregate.php, lib/api_aggregate.php and graphs.php (empty-cdef guard, transaction rollback ordering) in functions that need a live database and a full graph build. |
| `Integration/AuthSystemRegressionIntegrationTest.php` | Only the first test is source-text, pinning strings across top-level pages (include/auth.php, auth_2fa.php, auth_resetpassword.php, auth_profile.php) that exit or need session/HTTP; the other tests already run check_auth_cookie through AuthCookieProbe. |
| `Integration/CidrDiscoveryIgnoreE2eTest.php` | Live php -S HTTP plus subprocess E2E test, not a source-text test; file_get_contents only reads version/log/HTTP bodies. |
| `Integration/CollectorCleanupGatesE2eTest.php` | Live php -S HTTP plus CLI subprocess E2E against top-level pages (pollers.php, rrdcleaner.php, user_admin.php); the toContain calls assert on HTTP responses, not production source. |
| `Integration/DsstatsOrderIntegrationTest.php` | The one source-text test pins that lib/auth.php calls get_dsstats_order_string() inside a DB-bound allowed-graphs query, while the other three tests already call get_dsstats_order_string() and db_qstr() directly. |
| `Integration/GraphVariablesDivisorContractTest.php` | Counts regex matches of the exponent-scale arithmetic inside lib/graph_variables.php's rrdtool-dependent variable expansion, which cannot be called without RRD data and a database. |
| `Integration/InstallerComposerContractTest.php` | Pins the gating shape of the private Installer::setPaths() composer probe (needs a real composer binary and a configured path) and cross-file setting-name agreement in global_settings.php and install/functions.php. |
| `Integration/InstallerVendorRefreshContractTest.php` | Pins call ordering of install_validate_vendor_dependencies() before convertDatabase() inside the private Installer::install(), which runs database conversion. |
| `Integration/PluginOrphanCleanupIntegrationTest.php` | Two source-text tests pin MySQL multi-table DELETE syntax (sqlite cannot run it, the other tests rewrite it) and that plugins.php update_show_current() calls the cleanup, and that page needs auth/HTTP. |
| `Integration/PollerCacheLoopStateIntegrationTest.php` | The one source-text test pins variable resets inside test_data_source()'s foreach loop, which depends on web/CLI globals and a live host; the other tests already exercise update_poller_cache with FakeMySQLPDO. |
| `Integration/ProcessPidReuseGuardIntegrationTest.php` | The one source-text test pins the MySQL UNIX_TIMESTAMP comparison text in lib/poller.php that the sqlite rewrite hides, while the other tests already run the registry against FakeMySQLPDO. |
| `Integration/RrdBoostRraIdContractTest.php` | Regex pins on the boost_graph_set_file signature, a call-site argument in lib/reports.php and validation ordering inside rrdtool_function_graph(), which needs the database and rrdtool. |
| `Integration/ScriptPathSubstitutionContractTest.php` | Pins that the warning precedes the token strip in get_full_script_path()/get_full_test_script_path(), which query the database and log through cacti_log to a file. |
| `Integration/UserSettingsTypedValidationE2eTest.php` | Live php -S HTTP E2E test against top-level user settings and auth_profile pages; file_get_contents only reads version/HTTP responses, not production source. |
| `Unit/Core/Automation/AggregateAutomationRulesTest.php` | The three source-text tests (DELETE ownership in aggregate_templates.php, lib/aggregate.php, lib/api_device.php and reindex call pairing in lib/data_query.php) pin SQL text in DB-bound functions; the other tests already call automation_aggregate_* directly. |
| `Unit/Core/Automation/AutomationAndReportsHardeningTest.php` | Most tests pin SQL, call shapes and removed patterns inside DB-bound functions of lib/api_automation.php, lib/reports.php, lib/html_reports.php and poller_automation.php; the DNS parser and scheduler tests already run the code. |
| `Unit/Core/Automation/AutomationImportFieldsTest.php` | The source-text test requires every import alias to appear as a 'table AS alias' fragment in the SQL text of lib/api_automation.php, which is a query string and cannot be observed without a database. |
| `Unit/Core/Boost/BoostDuplicateSampleLogTest.php` | The one source-text test pins that boost flush calls boost_log_ignored_sample_keys() and drops the old message, inside a DB-writing function; the other tests already call boost_parse_output_tuple() and boost_describe_ignored_sample_keys(). |
| `Unit/Core/Boost/BoostFlushOutputBatchConsolidationTest.php` | Pins INSERT IGNORE text, absence of removed ON DUPLICATE KEY UPDATE, and call-site counts in lib/boost.php and the top-level cmd.php script, which need MySQL syntax and a live poller. |
| `Unit/Core/Boost/BoostProcessBugsTest.php` | Pins SQL text, argument strings and removed patterns in lib/boost.php and the top-level poller_boost.php script (process control, information_schema queries) that need a database and child processes. |
| `Unit/Core/CactiErrorHandlerSuppressionTest.php` | Already runs the production code; only its loader slices the function out of the source. The test already runs the real CactiErrorHandler() by regex-extracting and eval()ing it from lib/functions.php, so it is a behaviour test using a source-text loader. |
| `Unit/Core/CactiNotificationApiTest.php` | The one source-text test pins require_once ordering behind api_notification_dependencies_available() in lib/api_notification.php, a load-time branch that cannot be observed once the bootstrap has loaded the classes; all other tests already call the API. |
| `Unit/Core/CardWidgetsTest.php` | The only source-text tests read include/css/card-widgets.css and theme CSS colour tokens, which are stylesheet data not code; the widget functions are already called through cacti_fixture_source_function(). |
| `Unit/Core/Cli/CactiCliConstantTest.php` | Pins define('CACTI_CLI') and define('CACTI_WEB') text in include/global.php and the absence of php_sapi_name() comparisons in include/session.php, both top-level side-effect files already loaded by the bootstrap. |
| `Unit/Core/Cli/CactiEntrypointSecurityTest.php` | Checks bin/cacti, include/cli_only.php (exit(1)/403), .htaccess files and fixture require lines, all non-callable scripts or config; the LegacyScriptCommand stream_isatty(STDERR) pin could be arch but is one test of six. |
| `Unit/Core/Dsstats/DsstatsBoostBottomTest.php` | Walks the PhpParser AST of procedural lib/dsstats.php to pin the call set of dsstats_boost_bottom() (launches children, never collects inline); the function spawns processes and is not namespaced so arch() does not apply. |
| `Unit/Core/Dsstats/DsstatsPollerOutputBatchingTest.php` | Already runs the production code; only its loader slices the function out of the source. The test already runs the real dsstats poller-output function extracted from lib/dsstats.php with namespaced db_* doubles and asserts on recorded queries and writes, so it is a behaviour test using a source-text loader. |
| `Unit/Core/Dsstats/DsstatsQueryEfficiencyTest.php` | Asserts SQL text and loop idioms inside the large dsstats poller-output function that needs a live database to run. |
| `Unit/Core/Dsstats/DsstatsStatisticsQueryTest.php` | Already runs the production code; only its loader slices the function out of the source. Already executes the real function (regex-extracted and eval'd) with a faked db_fetch_row_prepared; no source-text assertion on code. |
| `Unit/Core/DurationAndDateFormatTest.php` | Already runs the production code; only its loader slices the function out of the source. Not a source-text test: calls the real functions and only reads global_arrays.php to fetch a fixture table. |
| `Unit/Core/I18n/I18nFallbackTranslateTest.php` | The one source-text test pins declaration order of __() versus the fallback return in include/global_languages.php; the runtime behaviour is already covered by the isolated-probe tests in the same file. |
| `Unit/Core/Mailer/SymfonyMailerBugfixTest.php` | The 'fails closed when attachment path is unreadable' test greps lib/CactiMailer.php for is_readable and an error string; driving it needs the full CactiMailer send path. |
| `Unit/Core/Mailer/SymfonyMailerMigrationTest.php` | Pins the absence of the removed PHPMailer references and presence of dependency pins in composer.json and lib/functions.php across whole files. |
| `Unit/Core/Php84EStrictTest.php` | Pins absence of the removed E_STRICT constant and polyfills across whole procedural files, which are not namespaced so arch() does not apply. |
| `Unit/Core/Php85DeprecationsTest.php` | Pins absence of deprecated curl_close/imagedestroy calls and PDO::MYSQL_ATTR_ constants across whole files, including a CLI script and a test file. |
| `Unit/Core/Php8ZeroDivisorGuardTest.php` | Checks guard-before-use ordering and bound SQL text inside lib/api_aggregate.php and lib/utility.php functions that need a live database (colour template count, max_connections). |
| `Unit/Core/PhpBinaryPathNullCoercionTest.php` | Pins (string) casts at call sites that read config options from the database and scans every tracked PHP file for the unguarded pattern; the settings-default check reads include/global_settings.php whose array is not reliably a global under the unit bootstrap. |
| `Unit/Core/PhpstanLevel6BaselineFixesTest.php` | Checks ordering of null-sentinel assignments inside top-level web pages (graphs.php, graph_templates.php and others) and a render block in lib/html.php, none callable without auth, session and exit. |
| `Unit/Core/PhpstanLevel6BaselineMutationTest.php` | Same sentinel-ordering and isset-removal checks on top-level web pages and lib/html.php; pages cannot be called from a unit test. |
| `Unit/Core/Queue/QueueApiTest.php` | The source-text minority (settings.php save ordering, CLI web-guard strings, no eval/unserialize in lib/api_queue.php, no Symfony or global.php load) pin structure of pages and a procedural file; the other tests already call the API. |
| `Unit/Core/RemoteAgent/RemoteAgentTransportTest.php` | The two source-text tests grep the remote handoff code in lib/functions.php (needs HTTP) and the top-level graph_json.php page; the parser, context and envelope tests already call real functions. |
| `Unit/Core/Rrd/ApiDeviceCloneRrdRemapGuardTest.php` | Already runs the production code; only its loader slices the function out of the source. Not an assertion on source text: it brace-extracts and evals the real remap loop and runs it against SQLite, which is already a behaviour check. |
| `Unit/Core/Rrd/BandwidthEffectiveStepTest.php` | Already runs the production code; only its loader slices the function out of the source. Already runs bandwidth_summation() from lib/graph_variables.php with a stubbed rrdtool_function_fetch; no source-text assertion. |
| `Unit/Core/Rrd/CsvWindowResolutionContractTest.php` | Greps rrd.php and graph_variables.php for resolution arguments and the export start flag; running the export path needs rrdtool. |
| `Unit/Core/Rrd/GraphTextVariableTest.php` | The source-text tests pin call sites in lib/data_query.php, lib/functions.php and lib/rrd.php whose enclosing functions need database and session state; the other tests already use FakeMySQLPDO. |
| `Unit/Core/Rrd/PercentileResolutionBehaviorTest.php` | Already runs the production code; only its loader slices the function out of the source. Already runs variable_nth_percentile() with stubbed nth_percentile; the source is only sliced out and evaluated. |
| `Unit/Core/Rrd/RrdAtomicWriteTest.php` | The only source-text test greps rrd.php for cacti_escapeshellarg on output filenames inside rrdtool_function_graph, which needs rrdtool; the atomic-write tests already call rrdtool_atomic_write(). |
| `Unit/Core/Rrd/RrdCfFallbackTest.php` | Tests a mirrored copy of the fallback logic; the single source-text test checks the chain inside rrdtool_function_graph, which needs database and rrdtool. |
| `Unit/Core/Rrd/RrdControlCharTest.php` | The source-text test counts rrd_strip_control_chars calls in the local and proxy execute paths, which need an rrdtool process or proxy; rrd_strip_control_chars() itself is already called directly. |
| `Unit/Core/Rrd/RrdFallbackSourceIdentityTest.php` | Slices and includes a region of rrdtool_function_graph by comment markers; the same property is covered by the compiled fixture subprocess test in the same file. |
| `Unit/Core/Rrd/RrdFileExistsCheckTest.php` | Regex-matches the early-return condition inside rrdtool_function_graph, which needs database and rrdtool to run. |
| `Unit/Core/Rrd/RrdGraphDebugTextErrorTest.php` | Regex-matches a guard and its position inside rrdtool_function_graph, which needs database and rrdtool to run. |
| `Unit/Core/Rrd/RrdGraphItemFieldContractTest.php` | Pins absence of raw graph-item concatenation and routing through validators across whole rrd.php; the validators in lib/rrd_graph_item.php have their own phpunit config. |
| `Unit/Core/Rrd/RrdGraphQueryEfficiencyTest.php` | Asserts SQL join text inside rrd.php graph rendering, which needs a live database. |
| `Unit/Core/Rrd/RrdGraphSubstitutionSafetyTest.php` | The one source-text test checks resolve-before-escape ordering inside rrd_function_process_graph_options, which needs database-backed substitution; rrdtool_resolve_graph_text() and rrdtool_command_log_context() are already called directly. |
| `Unit/Core/Rrd/RrdRraIdNormalizationTest.php` | The source-text test orders integer validation before boost_graph_cache_check() inside rrdtool_function_graph(), which needs DB, boost and rrdtool; the other two tests run a local copy and are not source-text. |
| `Unit/Core/Rrd/RrdUpdateQueryEfficiencyTest.php` | Pins the absence of db_*() calls and removed variables across the whole rrdtool_function_update() body, which needs rrdtool and RRD files to run. |
| `Unit/Core/Rrd/RrdVdefEmissionRegressionTest.php` | All four tests slice rrdtool_function_graph() markers and regexes in a huge function that needs DB, graph templates and rrdtool. |
| `Unit/Core/Rrd/RrdtoolVersionDetectionTest.php` | The only source-text test checks installer.php and top-level poller_boost.php for detection-failure handling (script entry point, installer state); the other tests already call get_supported_rrdtool_version(). |
| `Unit/Core/ShelllessBackgroundProcessTest.php` | One source-text test greps top-level cactid.php for exec_background_process call shape (entry script that cannot be included); the other tests already run extracted functions. |
| `Unit/DataCollection/DataInput/DataInputDataColumnMutationTest.php` | Asserts SQL placeholder counts and bound variable names inside REPLACE/INSERT INTO data_input_data in change_data_template() and api_data_source_duplicate(), which need a live database and many table lookups. |
| `Unit/DataCollection/DataQuery/SnmpGetDebugMessageTest.php` | Scans every __()/__esc() msgid in lib/data_query.php for placeholder shape, which is a translation-string check across a whole file. |
| `Unit/DataCollection/DataQuery/UpdateDataQueryCacheBatchingStructureTest.php` | Not really source-text: it extracts an inline block with no function boundary and already executes it with stubs; the only text test checks the block exists. |
| `Unit/DataCollection/Poller/PollerMultiHexOverwriteTest.php` | The one source-text test checks for a missing overwrite line inside the large DB-driven poller.php output-parsing code; the other tests exercise local copies, not production code. |
| `Unit/DataCollection/Poller/PollerZeroDivisorGuardTest.php` | The source-text tests pin the guarded average inside DB-bound update_host_status code and the fwrite/parse ordering in the socket-based DNS lookup in lib/functions.php, neither callable offline. |
| `Unit/DataCollection/Poller/ProcessKillGuardTest.php` | The source-text tests are ratchets that pin the absence of raw posix_kill() across ten files including top-level poller scripts and check cacti_process_kill body text; the behavioural tests already call the functions. |
| `Unit/DataCollection/Poller/ProcessPidReuseGuardTest.php` | The source-text tests pin absence of raw posix_kill($r['pid'], 0) across poller.php, dsstats.php and cli/batchgapfix.php and a CLI-only branch in poller.php; the rest already call cacti_process_still_running(). |
| `Unit/DataCollection/Poller/RemoteRrdNextStepReplicationTest.php` | Not a source-text test: it slices real functions with cacti_fixture_source_function and asserts on the SQL they emit, so it is already behavioural. |
| `Unit/DataCollection/Poller/ReplicationTestsDirectoryExclusionTest.php` | The behavioural tests already call should_ignore_from_replication(); the source-text tests pin call sites inside update_resource_cache(), cache_in_path() and a cache-out SQL block that need the DB and filesystem. |
| `Unit/DataCollection/Poller/UpdatePollerCachePollerIdDerivationTest.php` | Not a source-text test: it evals an inline block of update_poller_cache() with stubs and already asserts behaviour; the block has no function boundary to call. |
| `Unit/DataCollection/Snmp/DataQueryWalkSizeTest.php` | Parses the declared parameters of cacti_snmp_walk() and the call arguments and ordering inside query_snmp_host(), which needs an SNMP host and the DB. |
| `Unit/DataCollection/Snmp/SnmpAgentNotificationReceiverTest.php` | Not a source-text test: it evals snmpagent_notification() with stubs and asserts on logged output, so it is already behavioural. |
| `Unit/DataCollection/Snmp/SnmpSessionErrorLoggingTest.php` | Not a source-text test: it evals the session error functions with a fake SNMP session and asserts on logs, so it is already behavioural. |
| `Unit/DataCollection/Snmp/SnmpUptimeSelectionTest.php` | The source-text tests count cacti_snmp_select_uptime( call sites in cmd.php and lib files and check an exact call string in top-level cmd.php; the selector itself is already tested behaviourally. |
| `Unit/DataCollection/Snmp/SnmpWalkFailureDetectionTest.php` | Checks that cacti_snmp_walk() uses the exit code and credential guard, but the function shells out to snmpwalk and depends on config options, so a call needs more stubbing than the suite provides. |
| `Unit/Database/DataInputDataTemplateCopyTest.php` | Asserts SQL placeholder counts and bound variable names in the data_input_data REPLACE/INSERT inside change_data_template() and api_data_source_duplicate(), which need a live database. |
| `Unit/Database/DbCloseForgetsConnectionTest.php` | Not a source-text test: it evals db_close() with stubs and asserts the connection is forgotten, so it is already behavioural. |
| `Unit/Database/DbColumnTypeCacheTest.php` | The one source-text test checks db_add_column/db_change_column/db_remove_column bodies call db_column_type_cache_reset(), and those helpers run DDL against the global connection; the other tests are already behavioural. |
| `Unit/Database/RrdcheckUserLogKeysTest.php` | Reads cacti.sql, audit_schema.sql, install/upgrades/1_3_0.php, global_settings.php and top-level poller scripts as text to check schema, upgrade statements and absence of a DELETE, which needs a live MySQL to run. |
| `Unit/Database/TestDbSentinelGuardTest.php` | The source-scan tests pin include/global.php top-level bootstrap statements and the db_connect_real branch in lib/database.php, which need a real connect attempt or the full global.php run; the runtime tests in the same file already cover the predicate and sentinel. |
| `Unit/Database/UpdateHostStatusByIdTest.php` | Pins the WHERE clause of one UPDATE in update_host_status(); the behaviour is already covered by UpdateHostStatusByIdIntegrationTest (FakeMySQLPDO sibling-hostname row survives). |
| `Unit/Database/UpgradeColumnNullKeyTest.php` | Scans every install/upgrades/*.php for a removed lower-case 'null' key and a literal in lib/database.php, so it pins absence of a pattern across a whole directory. |
| `Unit/Installer/InstallerComponentsTest.php` | Not a source-text test of production code: it already runs CommandRunner, CompletionWarnings, SchemaRequirements and DependencyPreflight, and only reads cacti.sql as fixture data. |
| `Unit/Installer/InstallerComposerPathTest.php` | The install_file_paths() seeding test (tests 'installer seeds path_composer as optional') would call config_value_exists and read_config_option, which need a live database handle, so only the text can be checked. |
| `Unit/Installer/InstallerConfigValueExistsTest.php` | config_value_exists() queries settings through db_fetch_cell_prepared on the global connection, and the existing suite has no helper that swaps in FakeMySQLPDO for that global, so the static-cache property is only pinned as text. |
| `Unit/Installer/InstallerFailedRunStateTest.php` | The only source-scan test pins the Installer constructor's Cli/step reset and install_version read, which needs a database; the other two tests already call isFailedInstallBeingPolled via reflection. |
| `Unit/Installer/InstallerKeepsShippedScriptsTest.php` | Its source scans pin an import_package() argument list in Installer::install(), argument counts in package_import.php and cli/import_package.php (pages/scripts), and absence of interpolation across all shipped ss_mikrotik_*.php scripts. |
| `Unit/Installer/InstallerMicrotimeDateTest.php` | The one source-scan test counts DateTime::createFromFormat('U.u' occurrences in lib/installer.php to pin absence of a pattern; Installer::dateFromMicrotime is already tested by the other tests in the file. |
| `Unit/Installer/InstallerPreflightContractTest.php` | Asserts ordering of preflight.php versus bootstrap includes in CLI/web entry scripts and inside the private Installer::install(), which run exit() or need a database. |
| `Unit/Installer/InstallerReachableStepTest.php` | The one source-scan test pins the Installer constructor's unset of an unreachable Step, which needs the database-backed constructor; isReachableStep is already behaviour-tested above it. |
| `Unit/Installer/InstallerResilienceTest.php` | The source scans pin SQL shape and structure inside private database-backed Installer methods, install/functions.php, and CLI/background scripts that exit(), plus absence of removed patterns; the remote-version and CLI-handoff tests are already behavioural. |
| `Unit/Installer/InstallerResolvedErrorTest.php` | The source scans pin setPaths() calling clearError() and the constructor's setStep condition; setPaths() writes config options and shells out to the PHP binary, so it is not callable from a plain unit test, while clearError() is already tested via reflection. |
| `Unit/Installer/InstallerRuntimeTablesTest.php` | Compares CREATE TABLE text embedded in lib/installer.php and poller_boost.php with cacti.sql and pins createRuntimeTables() order inside install(), which needs a live database. |
| `Unit/Installer/InstallerSafetyTest.php` | Pins try/catch, failed-state and admin-email UPDATE structure inside the private database-backed Installer::install(), so it cannot be run without a database. |
| `Unit/Installer/InstallerSqlBatchingTest.php` | Pins the shape of SQL (IN placeholders, no per-row query) inside private Installer methods that need a database, and a query-count property FakeMySQLPDO cannot assert. |
| `Unit/Installer/InstallerUpgradeStampTest.php` | The one source-scan test pins that the private database-backed upgradeDatabase() body does not contain CACTI_VERSION_FULL; shouldStampUpgradeVersion is already behaviour-tested. |
| `Unit/Installer/VendorBootGuardTest.php` | Pins ordering of the vendor autoload guard, require and db_connect_real inside include/global.php, a bootstrap script that exits and cannot be re-run in a unit test. |
| `Unit/Plugin/PluginArchiveContainmentTest.php` | The repo-URL assignment in lib/plugins.php needs the config/DB path, and the guard-before-write order in PluginInstaller is already covered by PluginInstallerTest 'a rejected archive leaves the current plugin untouched'. |
| `Unit/Plugin/PluginFetcherTest.php` | One source-scan test pins absence of curl_init/curl_exec/sys_get_temp_dir inside plugin_make_github_request; the rest of the file already exercises it with PluginFetcher doubles. |
| `Unit/Plugin/PluginInstallerTest.php` | Not a source-text test: it reads only fixture files and drives PluginInstaller through PluginServiceHarness, so there is nothing to convert. |
| `Unit/Plugin/RequireOncePluginLoaderTest.php` | Pins require_once versus include_once and file_exists guards in include/global.php, lib/plugins.php install paths needing a database, and cli/audit_database.php, a CLI script. |
| `Unit/Security/Auth/AllowedTreeAndSiteFailClosedTest.php` | Not a toContain/toMatch source scan: it extracts the functions from lib/auth.php and executes them with stubs, which is already the behavioural form. |
| `Unit/Security/Auth/AuthBruteForceHardeningTest.php` | The source-scan test pins the atomic failed_attempts SQL inside auth_process_lockout(), which needs a database; the other test already uses IsolatedProbe. |
| `Unit/Security/Auth/AuthCachePermissionInvalidationTest.php` | Not a source-text assertion: it extracts reset_user_perms/reset_group_perms from lib/auth.php, evals them with stubbed DB functions and asserts queries, which is already behavioural. |
| `Unit/Security/Auth/AuthFailureLogFormatTest.php` | Source scans pin the log grammar in lib/auth.php, call sites in auth_login.php and auth_2fa.php (top-level pages), absence of a call in auth_process_lockout, and doc comments in README and the fail2ban filter; the fail2ban regex tests are already behavioural. |
| `Unit/Security/Auth/AuthLoginRedirectValidationTest.php` | Its only source-text test orders validate_redirect_url() before header() inside auth_login_redirect(), which reads the DB and session and sends a redirect; the second test already calls validate_redirect_url() directly. |
| `Unit/Security/Auth/AuthSystemCorrectnessTest.php` | Every test greps top-level pages (auth_2fa.php, auth_resetpassword.php, auth_profile.php, remote_agent.php) or include/auth.php, which need session, auth and HTTP, plus JS and SQL text; only the lib/functions.php cookie-name check is borderline and logout needs session and headers. |
| `Unit/Security/Auth/AuthUserAccessQueryTest.php` | Already behavioural: it evals the real auth_user_has_access() with query stubs and has no source-text assertions to convert. |
| `Unit/Security/Auth/BasicAuthGuestRealmFallthroughTest.php` | Pins the absence of a removed return true pattern in include/auth.php, a top-level include that needs a session and DB, plus a GHSA comment count. |
| `Unit/Security/Auth/CactiOAuthTest.php` | The 16 CactiOAuth::getProvider tests are already behavioural; the two source-text tests grep top-level oauth2.php (session state check) and require_once lines in lib/functions.php. |
| `Unit/Security/Auth/GraphTreeAndPermissionGatesTest.php` | Ten checks over top-level pages (graph_image.php, graph_realtime.php, link.php, settings.php, user_group_admin.php, cli/add_perms.php, include/auth.php) and ordering inside functions that send 403 headers or need session and DB. |
| `Unit/Security/Auth/HardeningForwardportTest.php` | The (int) cast checks grep SQL-builder branches deep in lib/auth.php (lines around 2291 and 3547) that need DB-backed permission state, and the dsstats shell redirect check counts escapeshellarg calls in lib/dsstats.php. |
| `Unit/Security/Auth/InactiveAccountExpiryTest.php` | Already behavioural against FakeMySQLPDO; its three source-text assertions grep top-level user_admin.php and the remember-me login line in lib/auth.php, which need session and cookie state. |
| `Unit/Security/Auth/LoginProvidersLoginRealmValidationTest.php` | Already behavioural: it extracts and runs the real login_providers_login_process() and auth_login.php block; there are no source-text assertions. |
| `Unit/Security/Auth/RememberMeSessionHardeningTest.php` | Greps a SQL fragment in lib/auth.php and a clear_auth_cookie() call in the top-level auth_changepassword.php; both need a live DB and session. |
| `Unit/Security/Auth/ResetLinkConsumptionTest.php` | Tests 1-4 exercise a hand-written mirror stub and tests 5-7 grep SQL (FOR UPDATE, DELETE) in top-level auth_resetpassword.php and auth_reset_token_replace(); a real check needs a live DB for row locking. |
| `Unit/Security/Auth/TreeOwnershipAuthorizationTest.php` | Four tests already call cacti_authorize_resource() against FakeMySQLPDO; the source-text tests grep top-level tree.php and oauth2.php and the realm map in include/global_arrays.php, and reports_remove_history() needs session. |
| `Unit/Security/Auth/TwoFactorAccountLabelTest.php` | Already executes the link expression it regex-extracts from lib/auth.php; the enclosing function needs a session and DB user, so the extraction is the only workable route. |
| `Unit/Security/Auth/UserRemoveProtectedAccountTest.php` | Already behavioural: it runs the real user_remove() slices with stubbed DB functions; no source-text assertions. |
| `Unit/Security/Csp/DevelopFrameAncestorsTest.php` | Greps include/global.php for the CSP frame-ancestors construction; that file bootstraps the whole app and sends headers, and only lib/headers_secure.php builders are callable. |
| `Unit/Security/Csp/HeadersSecureTest.php` | Twenty tests already call CactiSecureHeaders; the source-text ones pin the absence of uniqid/mt_rand fallbacks in the whole file and grep include files (top_header.php, global_session.php, lib/auth.php) for nonce attributes and no inline handlers. |
| `Unit/Security/Csrf/CactiCsrfGuardLegacyTest.php` | Twenty-odd tests already run CactiCsrfGuard; the one source-text test pins absence of trim() around the secret reads in include/csrf.php and the rotated-secret test already covers the behaviour. |
| `Unit/Security/Csrf/CsrfBootstrapOrderTest.php` | Both tests pin statement order in include/global.php and csrf_startup() (token mint before ob_start, shutdown ordering), which the test says Pest cannot reproduce without a real shutdown pass. |
| `Unit/Security/Csrf/CsrfFacadeTest.php` | The remaining source-text tests grep include/csrf.php, include/global.php and lib/installer.php for fork removal, installer branches, the script URL and the default secret path; the runtime tests already use subprocess probes. |
| `Unit/Security/Csrf/CsrfGetDeleteTest.php` | Greps include/global.php, tree.php and host.php page source (JS $.post calls, GET block) and globs every top-level page for linked actions; these pages need auth and HTTP. |
| `Unit/Security/Csrf/CsrfNoSymfonyTest.php` | The whole-repo scan of every .php file for Symfony security namespaces and the check that lib/csrf.php requires each lib/Csrf file are text and filesystem scans across procedural and vendor-adjacent code. |
| `Unit/Security/Csrf/CsrfScriptAssetTest.php` | Checks that a static JS asset exists, defines CsrfMagic and carries a copyright header; this is a file-content and comment check, not PHP behaviour. |
| `Unit/Security/Csrf/CsrfSecretNotTrackedTest.php` | Two tests run git ls-files, one greps .gitignore and one greps csrf_get_secret() in include/csrf.php; they inspect repository state rather than executable behaviour. |
| `Unit/Security/Csrf/GetActionArrayBypassGuardTest.php` | Pins statement order and a 405 plus exit inside the GET guard of include/global.php, a bootstrap include that cannot be required in isolation and exits. |
| `Unit/Security/Csrf/InstallerCsrfRecoveryTest.php` | All four tests grep include/csrf.php branch order, install/step_json.php, install/install.js and the include/global.php bootstrap; csrf_error_callback() exits and the JS and installer pages need HTTP. |
| `Unit/Security/Csrf/ItemActionPostOnlyTest.php` | Greps the $bad_actions list in include/global.php and scans every PHP file in the repo for anchors that link guarded actions by GET; both are whole-codebase text scans of pages that cannot be run. |
| `Unit/Security/Csrf/MutationEndpointPostGuardTest.php` | The guard tests already use subprocess probes; the remaining source-text tests check include/layout.js and statement order in include/global.php. |
| `Unit/Security/Csrf/PostOnlyGetSafetyTest.php` | Statically scans every top-level page and lib/*.php for csrf_require_post() placement and include/layout.js link handling; the csrf_timeout_redirect_url tests are already behavioural. |
| `Unit/Security/Csrf/RefusedGetRedirectTest.php` | Almost all tests already run csrf_refused_get_redirect_target() and subprocess probes; the two source-text tests check include/csrf.php require_once and call order in csrf_require_post(), which exits. |
| `Unit/Security/Csrf/ReorderPostAuthorizationTest.php` | Uses PhpParser and subprocess probes over top-level reorder pages and a JS source check; the pages need session, auth and HTTP. |
| `Unit/Security/Csrf/SpikekillMutationPostTest.php` | Two tests grep top-level spikekill.php and lib/html.php for csrf_require_post() placement, and the third already runs a subprocess probe; csrf_require_post() sends 405 and exits. |
| `Unit/Security/InputValidation/GraphViewHostIdValidationTest.php` | Greps lib/html_graph.php for gfrv()/(int) casts at the SQL sinks inside create_*_filter, html_graph_preview_view and html_graph_list_view, which read session and request state and print HTML. |
| `Unit/Security/InputValidation/ImportDataSourceItemValidationTest.php` | The 'data template import calls the validator before it saves' test pins statement order inside the large import function in lib/import.php that needs DB writes; every other test already calls import_validate_data_source_item() or drives the item loop. |
| `Unit/Security/InputValidation/InputValidationSecurityLogTest.php` | Two tests already run security_log_input_validation_failure(); the source test counts message fragments in lib/html_validate.php functions that call die_html_input_error() and exit. |
| `Unit/Security/InputValidation/ReportsNotificationPayloadGuardTest.php` | Pins decode/guard/loop order inside reports_log_and_notify() in lib/reports.php, which reads and writes the DB and sends mail before it reaches the notification loop. |
| `Unit/Security/InputValidation/UserSettingsAndRealtimeHardeningTest.php` | Nine tests already run the validators; the one source-text test greps top-level auth_profile.php and graph_realtime.php plus lib/html_tree.php and lib/functions.php for guard calls inside functions that need session and DB. |
| `Unit/Security/Ldap/CactiLdapFilterTest.php` | Already behavioural: it loads cacti_ldap_filter() through CactiLdapFilterLoader and calls it; the only source-text test is a trivial 'function is defined' grep. |
| `Unit/Security/Ldap/LdapAuthHardeningTest.php` | Greps methods of the LDAP class (Authenticate, Getcn, ResolveGroupMemberDn, isUserInLDAPGroup) that need ext-ldap and a server, plus top-level login_providers.php defaults; the login_providers_login_process() checks are already covered by LoginProvidersLoginRealmValidationTest. |
| `Unit/Security/Ldap/LdapSearchAccountAlertTest.php` | Already behavioural: it extracts auth_ldap_search_account_failed() and runs it in a subprocess harness; no source-text assertions. |
| `Unit/Security/Misc/ShellAndRedirectRegressionTest.php` | Each test pins the absence of a removed pattern (bare shell_exec, RLIKE concat, password in argv) in a whole file, or greps redirects in top-level aggregate_graphs.php and auth_changepassword.php. |
| `Unit/Security/Misc/SubstitutionAndOutputHardeningTest.php` | The two source tests on substitute_script_path single pass are already covered by the behavioural GHSA-fq9x tests in the same file; the rest grep top-level graph_xport.php, user_admin.php, user_group_admin.php and lib/html.php output code. |
| `Unit/Security/Misc/ThemeNameHardeningTest.php` | Mostly behavioural already; the source-text tests grep include/global.php, auth_profile.php, lib/html.php, lib/boost.php and a CLI theme script, and check that every theme dir has an index guard file. |
| `Unit/Security/Misc/ValidationRequestSummaryTest.php` | Five tests already run the real slices; the source test checks a backtrace-logging line in lib/html_validate.php inside functions that exit on validation failure. |
| `Unit/Security/PathTraversal/DataSourcePathShellCharsTest.php` | The first test already calls data_source_path_is_clean(); the second evals a constant-swapped copy of it (CACTI_PATH_RRA cannot be redefined in-process) and the third greps top-level data_sources.php and get_data_source_path(). |
| `Unit/Security/PathTraversal/ImportPackagePathTraversalTest.php` | Six source-text regexes pin the guard inside the large import_package() in lib/import.php that writes files; the behaviour is already covered by the ZIP-entry tests in ImportPackagePathBoundaryTest, and the rest of this file tests a replica. |
| `Unit/Security/PathTraversal/PackageImportExportHardeningTest.php` | Source tests check package_private_tmpdir() and package_diff_file() in top-level package_import.php and the symlink guard call inside import_package(); find_paths and import_write_blocked_by_symlink are already called directly. |
| `Unit/Security/PathTraversal/PathAndRrdHardeningTest.php` | Four substring greps over lib/import.php, lib/rrd.php (rrdtool_create_error_image needs RRDtool and session), lib/dsstats.php shell redirect and the top-level data_templates.php validator. |
| `Unit/Security/PathTraversal/PluginHookPathGuardTest.php` | Greps the inline dotdot guard in api_plugin_hook() and api_plugin_hook_function() in lib/plugins.php, which read plugin_hooks and plugin_config rows, keep a static hook cache and require a plugin file; the runtime tests only test a copied predicate. |
| `Unit/Security/PathTraversal/ReportsFormatFileTraversalTest.php` | The save-path test greps a single assignment in lib/html_reports.php inside a form handler that reads $_POST; the fourth test only asserts PHP basename() on a literal. |
| `Unit/Security/PathTraversal/ScriptServerContainmentHardeningTest.php` | The ordering test greps top-level script_server.php (a long-running stdin server) and the get_script_query_path() source tests are already covered by the runtime ScriptQueryPath probe cases in this file. |
| `Unit/Security/Redirect/ForceHttpsRedirectTest.php` | Four tests already run the redirect builders; the one source-text test checks that the include/global.php bootstrap never reads the Host header, which cannot be required in isolation. |
| `Unit/Security/Reports/ReportsMutationPostTest.php` | Uses PhpParser and a subprocess probe on the top-level reports.php gate and csrf_require_post() in include/csrf.php, which send 405 and exit. |
| `Unit/Security/Session/AuthSessionTransitionTest.php` | The call-site tests grep include/auth.php and top-level auth_login.php for transition order and scan every SESS_USER_ID assignment; those files are request-bound. |
| `Unit/Security/Session/CacheControlNoStoreTest.php` | Greps header() calls in include/global.php, a bootstrap that emits headers on load and cannot be re-required. |
| `Unit/Security/Session/GlobalSessionRequestUriTest.php` | Greps include/global_session.php, a session bootstrap include with side effects. |
| `Unit/Security/Shell/BoostLogShellEscapeTest.php` | Greps the shell redirect construction in lib/boost.php and pins absence of the raw log path; the escaping itself is already asserted by a direct cacti_escapeshellarg() call. |
| `Unit/Security/Shell/CmdMetacharHelperTest.php` | The source tests depend on CACTI_SERVER_OS, a constant fixed to unix here, plus call-site greps in lib/snmp.php, lib/ping.php and lib/snmpagent.php; the win32 probe already runs the helper. |
| `Unit/Security/Shell/RrdDebugAndTitleHardeningTest.php` | Greps debug-view pages, lib/boost.php, lib/rrd.php and a CLI script for escaping and RRDtool-output handling; the device-field title test already runs the real code. |
| `Unit/Security/Shell/RrdQuerySubstitutionEscapeTest.php` | Pins escaping and the absence of a whole-command substitution inside large RRDtool command builders in lib/rrd.php that need RRDtool and a DB. |
| `Unit/Security/Shell/RrdcheckLogShellEscapeTest.php` | Greps the shell redirect built in lib/rrdcheck.php and pins absence of the raw log path; the escaping itself is already asserted by a direct call. |
| `Unit/Security/Shell/RrdcheckShellEscapeTest.php` | Seven source tests pin escaping and argument-array form at RRDtool call sites in lib/rrdcheck.php that need RRDtool or a proxy; rrdcheck_rrdtool_execute() is already tested with in-memory streams. |
| `Unit/Security/Shell/RrdtoolArgEscapeTest.php` | Pins quoting at RRDtool command sites across lib/rrd.php, lib/boost.php, lib/dsstats.php and lib/functions.php, including an absence check over four whole files, and the proc_open call in rrd_init() needs RRDtool. |
| `Unit/Security/Shell/SnmpControlCharacterValidationTest.php` | One grep for form_input_validate() casts inside the device save path of lib/api_device.php, which reads form input and writes the DB. |
| `Unit/Security/Shell/TestDataSourcePhpBinaryTest.php` | Two regexes check that cacti_escapeshellcmd() wraps path_php_binary inside test-data-source functions of lib/functions.php that execute scripts; the third test only exercises PHP escapeshellcmd behaviour. |
| `Unit/Security/Shell/Win32EscapeShellArgTest.php` | Three tests already run the Windows escaper in a child process; the one source-text test pins the absence of a backslash-escape pattern in cacti_escapeshellarg(), which the probe already covers. |
| `Unit/Security/ShellInjection/DataInputQuotedPlaceholderTest.php` | The one source-text test pins implementation strings of substitute_script_path(), and the seven following tests in the same file already call that function (including a /bin/sh round trip), so it duplicates them. |
| `Unit/Security/ShellInjection/InputStringSafetyTest.php` | The source-text test pins that top-level data_input.php form_save() and xml_to_data_input_method() in lib/import.php call the guard before sql_save(); cacti_input_string_is_safe() itself is already called directly. |
| `Unit/Security/ShellInjection/ResourceCacheOutPhpBinaryEscapeTest.php` | Greps system(cacti_escapeshellcmd(...)) inside resource_cache_out() in lib/poller.php, which runs the PHP binary through system() and needs a poller environment. |
| `Unit/Security/ShellInjection/RrdCreateControlCharStripTest.php` | The first test pins that __rrd_execute() calls the stripper before executing, which needs an RRDtool process to observe. |
| `Unit/Security/ShellInjection/ScriptPathRejectionTest.php` | Already behavioural through sliced get_full_script_path(); the one source-text test pins caller guards in lib/utility.php and lib/functions.php (poller cache and test-data-source flows that need DB). |
| `Unit/Security/SqlInjection/AutomationRuleFieldValidationTest.php` | Mostly behavioural already; the source-text tests grep the save branches of top-level automation_graph_rules.php and automation_tree_rules.php and the SQL joins inside create_all_header_nodes() and get_matching_graphs(), which need DB. |
| `Unit/Security/SqlInjection/AutomationSqlIdentifierTest.php` | The HAVING test needs get_field_names() from the DB inside build_graph_object_sql_having(), and the device-filter cast test greps SQL built from request variables in a larger function. |
| `Unit/Security/SqlInjection/HtmlGraphViewQueryHardeningTest.php` | Seven tests already call html_graph_sql_limit() and html_graph_build_dsstats_order(); the one source-text test greps html_graph_preview_view() and html_graph_list_view(), which read request state, query the DB and print HTML. |
| `Unit/Security/SqlInjection/MibCacheSqlBindingTest.php` | Pins placeholder building and alias handling in methods of the MIB cache class that need an snmpagent_cache table and object state; sanitize_sql_column() is already called directly. |
| `Unit/Security/SqlInjection/PollerCacheOutputTypeCastTest.php` | One grep for an (int) cast in a SQL string built inside update_poller_cache() in lib/utility.php, a large DB-driven function. |
| `Unit/Security/SqlInjection/RrdInterfaceSpeedQueryTest.php` | Already behavioural against the real lib/rrd.php; the file only reads the source to slice functions. |
| `Unit/Security/SqlInjection/RrdResolutionStepQueryTest.php` | Already behavioural against the real lib/rrd.php; the file only reads the source to slice functions. |
| `Unit/Security/SqlInjection/SqlInjectionHardeningRegressionTest.php` | Seven substring greps across lib/database.php, lib/api_automation.php, lib/plugins.php, aggregate_graphs.php, cli/add_graphs.php and user_admin.php for quoting and bound-parameter patterns inside DB-backed code and pages. |
| `Unit/Security/SqlInjection/TemplateColumnSqliTest.php` | Behavioural tests already call the column and value validators; the source-text tests grep six files for the allowlist call, order in push_out_graph_input() and xml_to_graph_template(), top-level graphs.php and graph_templates.php, and a CLI audit script. |
| `Unit/Security/SqlInjection/TranslatedSqlLiteralQuotingTest.php` | A file-wide scan of PHP sources for translated labels concatenated into SQL literals plus a PhpParser walk over lib/html_reports.php; both are whole-file text or AST scans. |
| `Unit/Security/Ssrf/SsrfRemoteCollectorTest.php` | The IP-pinning test greps the connect URL and Host header construction in the same function, which can only be observed by performing the HTTP fetch. |
| `Unit/Security/Xss/AuthPackageTextRenderingTest.php` | The tests slice and execute a print expression extracted from top-level auth_changepassword.php and lib/auth.php, and grep package_import.php for form_selectable_ecell; the pages need session and HTTP. |
| `Unit/Security/Xss/ColorDropdownDomXssTest.php` | Greps JavaScript (include/layout.js) for DOM construction; this is front-end code that PHP tests cannot execute. |
| `Unit/Security/Xss/DevelopOutputEscapingTest.php` | Behavioural tests already cover html_create_list and the readme renderer; the source tests grep clog_purge_logfile() message strings in lib/clog_webapi.php and the LIKE-escaping line in top-level sites.php and pollers.php. |
| `Unit/Security/Xss/HtmlGraphDeviceHardeningTest.php` | The validators are already tested behaviourally; the source tests grep html_graph_new_graphs(), top-level-style api_device.php functions that need DB, mkdir and filesystem, and a no-</input> absence across lib/html_graph.php. |
| `Unit/Security/Xss/InlineScriptDataEncodingTest.php` | Greps lib/functions.php and top-level graphs_new.php, user_admin.php, user_group_admin.php, data_queries.php and pollers.php for script-context encoding; cacti_js_encode() is already tested directly. |
| `Unit/Security/Xss/JsContextHardeningTest.php` | Eight greps over top-level pages (auth_profile.php, plugins.php, data_debug.php, auth_resetpassword.php, auth_changepassword.php) and inline JS in lib/html_graph.php; the data-debug escaping is covered by the named DataDebugValueFormatTest. |
| `Unit/Security/Xss/NavigationOutputEncodingTest.php` | The first test already runs the real navigation renderer; the second greps one htmle(get_formatted_data_query_index(...)) line inside html_tree.php rendering that needs a populated tree and DB. |
| `Unit/Security/Xss/NewGraphsDataQueryNameEscapeTest.php` | Counts message strings and raise_message calls in top-level graphs_new.php and checks a regex over raise_message() in lib/functions.php. |
| `Unit/Security/Xss/OutputEncodingPathChecksTest.php` | Seven tests already run a subprocess fixture; the source tests grep import.php orphan-text building, top-level templates_import.php and package_import.php, and csrf_require_post counts in lib/clog_webapi.php. |
| `Unit/Security/Xss/RaiseMessageNameEscapeTest.php` | Six behavioural tests already call raise_message(); the source tests tokenize every PHP file in the repo for raise_message call arguments and grep lib/reports.php, lib/plugins.php, lib/api_device.php and package.php. |
| `Unit/Security/Xss/RrdMissingFilePathEscapeTest.php` | One grep for html_escape in the error message of rrdtool_function_graph() in lib/rrd.php, a very large function that needs RRDtool, a DB and graph state. |
| `Unit/Security/Xss/XssHardeningRegressionTest.php` | Six substring greps across lib/api_automation.php, lib/reports.php, graph_xport.php, lib/html_validate.php (die_html_input_error exits) and aggregate_graphs.php (a page). |
| `Unit/Ui/Graph/Base1024PercentileDivisorTest.php` | Three tests check a hand-copied divisor function (the real code needs DB state) and the one source-text test pins the absence of a 10.24 assignment across lib/graph_variables.php. |
| `Unit/Ui/Graph/GraphCreateWiringTest.php` | Behavioural tests already run the evaluated graph_template_connect_task_items() against FakeMySQLPDO; the source test pins the call site in the create path and the bulk SQL form in lib/template.php. |
| `Unit/Ui/Graph/NthPercentilePeakFallbackTest.php` | Already behavioural: it evals a renamed copy of nth_percentile() with a stubbed stats function; the file reads the source only to build that copy. |
| `Unit/Ui/Graph/PercentileContractTest.php` | The first test already executes a renamed copy of cacti_percentile_index() (it could call the loaded function directly, a trivial cleanup), and the second greps top-level graph_xport.php for CSV coverage labels. |
| `Unit/Ui/Html/FilterLayoutsTest.php` | Seven tests grep the html_filter class in lib/html_filter.php (render toggles, realm 15 check, POST-only handler, bar and dialog layout markup and JavaScript); they pin markup and JS strings, and the class is not namespaced. |
| `Unit/Ui/Html/HtmxLoaderContractTest.php` | Five tests already run htmx_script_tag(); the one source-text test pins require_once order inside include/global.php, which cannot be re-required. |
| `Unit/Ui/Html/HtmxTest.php` | Already behavioural: its file reads are of the vendored htmx version file, not production source text. |
| `Unit/Ui/Html/PinnedTooltipTest.php` | Twelve substring checks against JavaScript in include/layout.js, which PHP tests cannot execute. |
| `Unit/Ui/Spikekill/SpikekillMutationRegressionTest.php` | The mutation checks already run in a subprocess fixture; the single source read only tests whether selectedDataSources exists in lib/spikekill.php to choose which expectations apply. |

## Globals that tests write and restore

Unit, Integration and Fuzz tests run on `CactiTestCase`. It restores
`$config`, request superglobals, `$hash_type_codes`, `$cacti_version_codes`
and the database connection globals after each test.

List any other globals a file writes before its setup runs. For example,
`beforeEach()->saveGlobals('import_messages');` saves the value before the
test changes it. If a setup hook also writes the global, call
`$this->saveGlobals('import_messages');` at the start of that hook.

Pest runs file cleanup before the base test case restores these values.
Keys that were absent are removed. Keys that held null remain present.
No matching cleanup hook is needed.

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
| `Unit/Core/ImportExport/TemplateExportEncodingTest.php` | `fields_data_query_edit`, `fields_data_query_item_edit` |
| `Unit/Core/ImportExport/TemplateImportFailureTest.php` | `fields_data_input_edit`, `fields_data_input_field_edit`, `fields_data_input_field_edit_1`, `fields_data_query_edit`, `fields_data_query_item_edit`, `fields_host_template_edit`, `import_messages`, `preview_only` |
| `Unit/Core/Package/PackageContentsDataQueryTest.php` | `fields_data_query_edit`, `fields_data_query_item_edit` |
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
| `Unit/Plugin/PluginConfigurationLifecycleTest.php` | `database_total_queries`, `database_log`, `database_last_error`, `affected_rows`, `error_logged` |
| `Unit/Plugin/PluginDependencyVersionTest.php` | `database_total_queries`, `database_log`, `database_last_error`, `affected_rows`, `error_logged` |
| `Unit/Plugin/PluginInstallResultTest.php` | `database_total_queries`, `database_log`, `database_last_error`, `affected_rows`, `error_logged` |
| `Unit/Plugin/PluginRealmFilenameTest.php` | `database_total_queries`, `database_log`, `database_last_error`, `affected_rows`, `error_logged` |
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
| `Unit/Security/Auth/AllowedTreeLevelAndGraphItemsTest.php` | `tlgi_device_checks`, `tlgi_devices`, `tlgi_graphs`, `tlgi_prepared`, `tlgi_rows`, `tlgi_sql`, `tlgi_valid`, `tlgi_hide_disabled` |
| `Unit/Security/Auth/AuthCachePermissionInvalidationTest.php` | `auth_cache_group_users`, `auth_cache_queries`, `auth_cache_session_kills` |
| `Unit/Security/Auth/AuthRehashScopeTest.php` | `error`, `error_msg` |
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
| `Unit/Security/InputValidation/CactiSettingsRequestTest.php` | `poller_intervals` |
| `Unit/Security/InputValidation/ImportDataSourceItemValidationTest.php` | `import_debug_info`, `import_messages`, `legacy_template`, `preview_only`, `struct_data_source`, `struct_data_source_item` |
| `Unit/Security/InputValidation/InputValidationSecurityLogTest.php` | `validation_client_addr`, `validation_security_logs` |
| `Unit/Security/InputValidation/ReportsReportitActionsTest.php` | `reportit_admin`, `reportit_calls`, `reportit_enabled`, `reportit_owners`, `reportit_realms`, `reportit_request`, `reportit_running`, `reports_actions`, `reports_list_access`, `reports_list_admin`, `reports_list_mail`, `reports_list_request`, `reports_list_sql` |
| `Unit/Security/Ldap/LdapNameResolutionTest.php` | `lnr_compare_results`, `lnr_compares`, `lnr_errno`, `lnr_is_name`, `lnr_log`, `lnr_name_checks`, `lnr_read_counts`, `lnr_reads`, `lnr_resolved`, `lnr_search_counts`, `lnr_searches` |
| `Unit/Security/Ldap/LdapSearchAccountAlertTest.php` | `debounce_calls`, `debounce_last`, `emails`, `logs`, `notification_enabled`, `settings` |
| `Unit/Security/Ldap/LdapServerFailoverStateTest.php` | `ldap_failover_attempts`, `ldap_failover_up` |
| `Unit/Security/Ldap/LdapUsernameEscapingTest.php` | `lue_binds`, `lue_entries`, `lue_errno`, `lue_read_results`, `lue_reads`, `lue_search_result`, `lue_searches` |
| `Unit/Security/Misc/CactiLogSyslogLineBreakTest.php` | `cacti_syslog_records` |
| `Unit/Security/PathTraversal/DataQueryXmlPathHardeningTest.php` | `data_query_xml_arrays`, `query_debug_timer`, `query_debug_start` |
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
| `Unit/Ui/Html/FormSecretFieldTest.php` | `menu`, `menu_glyphs`, `graph_sources` |
| `Unit/Ui/Html/FormTargetTest.php` | `form_id`, `form_open` |
| `Unit/Ui/Reports/ReportsAddItemTimespanTest.php` | `inserts` |
| `Unit/Ui/Spikekill/SpikekillPurgeTest.php` | `spike_purge_folder`, `spike_purge_paths`, `spike_purge_queries` |
| `Unit/Ui/Utility/SupportSafeTriageTest.php` | `poller_options` |
