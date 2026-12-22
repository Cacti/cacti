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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

define('CACTI_PHP_VERSION_MINIMUM', '8.3.0');

define('CACTI_DEV_VERSION','1.3.0.99.1593739325');

define('CACTI_ESCAPE_CHARACTER', '"');
define('COPYRIGHT_YEARS', 'Copyright (C) 2004-' . date('Y') . ' The Cacti Group');
define('COPYRIGHT_YEARS_SHORT', '(c) 2004-' . date('Y') . ' - The Cacti Group');

define('HOST_GROUPING_GRAPH_TEMPLATE', 1);
define('HOST_GROUPING_DATA_QUERY_INDEX', 2);

define('TREE_ORDERING_INHERIT', 0);
define('TREE_ORDERING_NONE', 1);
define('TREE_ORDERING_ALPHABETIC', 2);
define('TREE_ORDERING_NUMERIC', 3);
define('TREE_ORDERING_NATURAL', 4);

define('TREE_ITEM_TYPE_HEADER', 1);
define('TREE_ITEM_TYPE_GRAPH', 2);
define('TREE_ITEM_TYPE_HOST', 3);

define('RRDTOOL_OUTPUT_NULL', 0);
define('RRDTOOL_OUTPUT_STDOUT', 1);
define('RRDTOOL_OUTPUT_STDERR', 2);
define('RRDTOOL_OUTPUT_GRAPH_DATA', 3);
define('RRDTOOL_OUTPUT_BOOLEAN', 4);
define('RRDTOOL_OUTPUT_RETURN_STDERR', 5);
define('REMOTE_AGENT_MAX_RESPONSE_BYTES', 64 * 1024 * 1024);

define('RRD_FONT_RENDER_NORMAL',  'normal');
define('RRD_FONT_RENDER_LIGHT',   'light');
define('RRD_FONT_RENDER_MONO',    'mono');

define('RRD_GRAPH_RENDER_NORMAL', 'normal');
define('RRD_GRAPH_RENDER_MONO',   'mono');

define('RRD_LEGEND_POS_NORTH',    'north');
define('RRD_LEGEND_POS_SOUTH',    'south');
define('RRD_LEGEND_POS_WEST',     'west');
define('RRD_LEGEND_POS_EAST',     'east');

define('RRD_ALIGN_NONE',          '');
define('RRD_ALIGN_LEFT',          'left');
define('RRD_ALIGN_RIGHT',         'right');
define('RRD_ALIGN_JUSTIFIED',     'justified');
define('RRD_ALIGN_CENTER',        'center');

define('RRD_LEGEND_DIR_TOPDOWN',  'topdown');
define('RRD_LEGEND_DIR_BOTTOMUP', 'bottomup');

define('RRD_FILE_VERSION1',       '0001');
define('RRD_FILE_VERSION3',       '0003');

define('DATA_QUERY_AUTOINDEX_NONE', 0);
define('DATA_QUERY_AUTOINDEX_BACKWARDS_UPTIME', 1);
define('DATA_QUERY_AUTOINDEX_INDEX_NUM_CHANGE', 2);
define('DATA_QUERY_AUTOINDEX_FIELD_VERIFICATION', 3);

define('DATA_INPUT_TYPE_SCRIPT', 1);
define('DATA_INPUT_TYPE_SNMP', 2);
define('DATA_INPUT_TYPE_SNMP_QUERY', 3);
define('DATA_INPUT_TYPE_SCRIPT_QUERY', 4);
define('DATA_INPUT_TYPE_PHP_SCRIPT_SERVER', 5);
define('DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER', 6);
define('DATA_INPUT_TYPE_STREAM', 7);
define('DATA_INPUT_TYPE_STREAM_QUERY', 8);
define('DATA_INPUT_TYPE_HTTP', 9);

define('GRAPH_ITEM_TYPE_COMMENT',            1);
define('GRAPH_ITEM_TYPE_HRULE',              2);
define('GRAPH_ITEM_TYPE_VRULE',              3);
define('GRAPH_ITEM_TYPE_LINE1',              4);
define('GRAPH_ITEM_TYPE_LINE2',              5);
define('GRAPH_ITEM_TYPE_LINE3',              6);
define('GRAPH_ITEM_TYPE_AREA',               7);
define('GRAPH_ITEM_TYPE_STACK',              8);
define('GRAPH_ITEM_TYPE_GPRINT',             9);
define('GRAPH_ITEM_TYPE_LEGEND',            10);
define('GRAPH_ITEM_TYPE_GPRINT_LAST',       11);
define('GRAPH_ITEM_TYPE_GPRINT_MAX',        12);
define('GRAPH_ITEM_TYPE_GPRINT_MIN',        13);
define('GRAPH_ITEM_TYPE_GPRINT_AVERAGE',    14);
define('GRAPH_ITEM_TYPE_LEGEND_CAMM',       15);
define('GRAPH_ITEM_TYPE_LINESTACK',         20);
define('GRAPH_ITEM_TYPE_TIC',               30);
define('GRAPH_ITEM_TYPE_TEXTALIGN',         40);

define('POLLER_DELETE', 1);
define('POLLER_DISABLE', 2);
define('POLLER_ENABLE', 3);
define('POLLER_RESYNC', 4);
define('POLLER_CLEAR_STATS', 5);
define('POLLER_AUTHSYNC', 6);

// common user interface actions
define('ACTION_ADD', 1);
define('ACTION_DELETE', 2);
define('ACTION_ENABLE', 3);
define('ACTION_DISABLE', 4);
define('ACTION_DUPLICATE', 5);
define('ACTION_EXPORT', 6);
define('ACTION_IMPORT', 7);
define('ACTION_CANCEL', 8);
define('ACTION_REAPPLY', 9);
define('ACTION_PUBLISH', 10);
define('ACTION_UNPUBLISH', 11);
define('ACTION_LOCK', 12);
define('ACTION_UNLOCK', 13);
define('ACTION_ASSOCIATE', 14);
define('ACTION_DISASSOCIATE', 15);
define('ACTION_RUNNOW', 16);
define('ACTION_CLEAR_STATS', 17);
define('ACTION_SYNC', 18);
define('ACTION_FULLSYNC', 19);
define('ACTION_QUICKSYNC', 20);
define('ACTION_CHANGE', 21);

// used both for polling and reindexing
define('POLLER_ACTION_SNMP', 0);
define('POLLER_ACTION_SCRIPT', 1);
define('POLLER_ACTION_SCRIPT_PHP', 2);
define('POLLER_ACTION_HTTP', 3);
define('POLLER_ACTION_NONE', 99);

/* the first spine release to include Cacti/spine#687, which leaves
 * POLLER_ACTION_HTTP items to cmd.php --http-only instead of writing U for them */
define('SPINE_HTTP_HANDOFF_MIN_VERSION', '1.3.0');

/* used for reindexing only:
 * in case we do not have OID_NUM_INDEXES|ARG_NUM_INDEXES
 * we simply use the OID_INDEX|ARG_INDEX and count number of indexes found
 * so this is more of a REINDEX_ACTION_... thingy
 */
define('POLLER_ACTION_SNMP_COUNT', 10);
define('POLLER_ACTION_SCRIPT_COUNT', 11);
define('POLLER_ACTION_SCRIPT_PHP_COUNT', 12);

/* Longest Script Server request, excluding the CR LF terminator. Spine pads
 * each request into a 1024 byte buffer, so a longer request reaches the
 * server truncated and unterminated. Writer and reader share this limit. */
define('SCRIPT_SERVER_MAX_REQUEST_LENGTH', 1021);
/* The PHP poller reads responses into an 8192 byte buffer. Leave room for LF
 * so every successful response is consumed by one bounded read. */
define('SCRIPT_SERVER_MAX_RESPONSE_LENGTH', 8190);

define('POLLER_COMMAND_REINDEX', 1);
define('POLLER_COMMAND_RRDPURGE', 2);
define('POLLER_COMMAND_PURGE', 3);

define('POLLER_VERBOSITY_NONE', 1);
define('POLLER_VERBOSITY_LOW', 2);
define('POLLER_VERBOSITY_MEDIUM', 3);
define('POLLER_VERBOSITY_HIGH', 4);
define('POLLER_VERBOSITY_DEBUG', 5);
define('POLLER_VERBOSITY_DEVDBG', 6);

define('POLLER_STATUS_NEW', 0);
define('POLLER_STATUS_RUNNING', 1);
define('POLLER_STATUS_IDLE', 2);
define('POLLER_STATUS_DOWN', 3);
define('POLLER_STATUS_DISABLED', 4);
define('POLLER_STATUS_RECOVERING', 5);
define('POLLER_STATUS_HEARTBEAT', 6);

define('AVAIL_NONE', 0);
define('AVAIL_SNMP_AND_PING', 1);
define('AVAIL_SNMP', 2);
define('AVAIL_PING', 3);
define('AVAIL_SNMP_OR_PING', 4);
define('AVAIL_SNMP_GET_SYSDESC', 5);
define('AVAIL_SNMP_GET_NEXT', 6);
define('AVAIL_STREAM', 7);

// host.stream_availability: how a Device's Stream data combines with its own availability check
define('STREAM_AVAIL_NONE', 0);
define('STREAM_AVAIL_AND', 1);
define('STREAM_AVAIL_OR', 2);

// host.stream_state: whether Stream data arrives, which the Stream plugin records each polling cycle
define('STREAM_STATE_UNKNOWN', 0);
define('STREAM_STATE_RECEIVING', 1);
define('STREAM_STATE_SILENT', 2);

define('PING_ICMP', 1);
define('PING_UDP', 2);
define('PING_TCP', 3);
define('PING_TCP_CLOSED', 5);
define('PING_SNMP', 4);

define('HOST_UNKNOWN', 0);
define('HOST_DOWN', 1);
define('HOST_RECOVERING', 2);
define('HOST_UP', 3);
define('HOST_ERROR', 4);

define('GT_CUSTOM', 0);
define('GT_LAST_HALF_HOUR', 1);
define('GT_LAST_HOUR', 2);
define('GT_LAST_2_HOURS', 3);
define('GT_LAST_4_HOURS', 4);
define('GT_LAST_6_HOURS', 5);
define('GT_LAST_12_HOURS', 6);
define('GT_LAST_DAY', 7);
define('GT_LAST_2_DAYS', 8);
define('GT_LAST_3_DAYS', 9);
define('GT_LAST_4_DAYS', 10);
define('GT_LAST_WEEK', 11);
define('GT_LAST_2_WEEKS', 12);
define('GT_LAST_MONTH', 13);
define('GT_LAST_2_MONTHS', 14);
define('GT_LAST_3_MONTHS', 15);
define('GT_LAST_4_MONTHS', 16);
define('GT_LAST_6_MONTHS', 17);
define('GT_LAST_YEAR', 18);
define('GT_LAST_2_YEARS', 19);
define('GT_DAY_SHIFT', 20);
define('GT_THIS_DAY', 21);
define('GT_THIS_WEEK', 22);
define('GT_THIS_MONTH', 23);
define('GT_THIS_YEAR', 24);
define('GT_PREV_DAY', 25);
define('GT_PREV_WEEK', 26);
define('GT_PREV_MONTH', 27);
define('GT_PREV_YEAR', 28);

define('DEFAULT_TIMESPAN', 86400);

// graph timeshifts
define('GTS_CUSTOM', 0);
define('GTS_HALF_HOUR', 1);
define('GTS_1_HOUR', 2);
define('GTS_2_HOURS', 3);
define('GTS_4_HOURS', 4);
define('GTS_6_HOURS', 5);
define('GTS_12_HOURS', 6);
define('GTS_1_DAY', 7);
define('GTS_2_DAYS', 8);
define('GTS_3_DAYS', 9);
define('GTS_4_DAYS', 10);
define('GTS_1_WEEK', 11);
define('GTS_2_WEEKS', 12);
define('GTS_1_MONTH', 13);
define('GTS_2_MONTHS', 14);
define('GTS_3_MONTHS', 15);
define('GTS_4_MONTHS', 16);
define('GTS_6_MONTHS', 17);
define('GTS_1_YEAR', 18);
define('GTS_2_YEARS', 19);

define('DEFAULT_TIMESHIFT', 86400);

// weekdays according to date('w') builtin function
define('WD_SUNDAY', 	date('w',strtotime('sunday')));
define('WD_MONDAY', 	date('w',strtotime('monday')));
define('WD_TUESDAY', 	date('w',strtotime('tuesday')));
define('WD_WEDNESDAY', 	date('w',strtotime('wednesday')));
define('WD_THURSDAY', 	date('w',strtotime('thursday')));
define('WD_FRIDAY', 	date('w',strtotime('friday')));
define('WD_SATURDAY', 	date('w',strtotime('saturday')));

define('GD_MO_D_Y', 0);
define('GD_MN_D_Y', 1);
define('GD_D_MO_Y', 2);
define('GD_D_MN_Y', 3);
define('GD_Y_MO_D', 4);
define('GD_Y_MN_D', 5);

define('GDC_HYPHEN', 0);
define('GDC_SLASH', 1);
define('GDC_DOT', 2);

define('CVDEF_ITEM_TYPE_FUNCTION', 1);
define('CVDEF_ITEM_TYPE_OPERATOR', 2);
define('CVDEF_ITEM_TYPE_SPEC_DS', 4);
define('CVDEF_ITEM_TYPE_CDEF', 5);
define('CVDEF_ITEM_TYPE_STRING', 6);

define('SNMP_POLLER', 'POLLER');
define('SNMP_CMDPHP', 'CMDPHP');
define('SNMP_WEBUI', 'WEBUI');

define('OPER_MODE_NATIVE', 0);
define('OPER_MODE_RESKIN', 1);
define('OPER_MODE_IFRAME_NONAV', 2);
define('OPER_MODE_NOTABS', 3);

define('BOOST_TIMER_START', 1);
define('BOOST_TIMER_END', 0);
define('BOOST_TIMER_STOP', BOOST_TIMER_END);
define('BOOST_TIMER_TOTAL', 2);
define('BOOST_TIMER_CYCLES', 3);
define('BOOST_TIMER_OVERHEAD_MULTIPLIER', 20000);

define('SNMPAGENT_EVENT_SEVERITY_LOW', 1);
define('SNMPAGENT_EVENT_SEVERITY_MEDIUM', 2);
define('SNMPAGENT_EVENT_SEVERITY_HIGH', 3);
define('SNMPAGENT_EVENT_SEVERITY_CRITICAL', 4);

define('INPUT_VALIDATION_NONE', '');
define('INPUT_VALIDATION_LOG', 'on');
define('INPUT_VALIDATION_FULL', 'full');

define('LOG_EXPAND_FULL', 0);
define('LOG_EXPAND_NONE', 1);
define('LOG_EXPAND_DISPLAY', 2);

define('LOG_ACTION_PURGE', 1);
define('LOG_ACTION_ROTATE', 2);
define('LOG_ACTION_PURGE_ROTATE', 3);

define('CLOG_PERM_ADMIN', 0);
define('CLOG_PERM_USER',  1);
define('CLOG_PERM_NONE',  2);

define('CHARS_PER_TIER', 3);
define('MAX_TREE_DEPTH', 30);
define('SORT_TYPE_TREE', 1);
define('SORT_TYPE_TREE_ITEM', 2);

define('REPORTS_SEND_NOW', 1);
define('REPORTS_DUPLICATE', 2);
define('REPORTS_ENABLE', 3);
define('REPORTS_DISABLE', 4);
define('REPORTS_DELETE', 99);
define('REPORTS_OWN', 100);

define('REPORTS_TYPE_INLINE_PNG', 1);
define('REPORTS_TYPE_INLINE_JPG', 2);
define('REPORTS_TYPE_INLINE_GIF', 3);
define('REPORTS_TYPE_ATTACH_PNG', 11);
define('REPORTS_TYPE_ATTACH_JPG', 12);
define('REPORTS_TYPE_ATTACH_GIF', 13);

define('REPORTS_ITEM_GRAPH', 1);
define('REPORTS_ITEM_TEXT',  2);
define('REPORTS_ITEM_TREE',  3);
define('REPORTS_ITEM_HR',    4);
define('REPORTS_ITEM_HOST',  5);

define('REPORTS_ALIGN_LEFT', 1);
define('REPORTS_ALIGN_CENTER', 2);
define('REPORTS_ALIGN_RIGHT', 3);
define('REPORTS_SCHED_INTVL_MINUTE', 10);
define('REPORTS_SCHED_INTVL_HOUR', 11);

define('REPORTS_SCHED_INTVL_DAY', 1);
define('REPORTS_SCHED_INTVL_WEEK', 2);
define('REPORTS_SCHED_INTVL_MONTH_DAY', 3);
define('REPORTS_SCHED_INTVL_MONTH_WEEKDAY', 4);
define('REPORTS_SCHED_INTVL_YEAR', 5);

define('REPORTS_SCHED_COUNT', 1);
define('REPORTS_SCHED_OFFSET', 0);

define('REPORTS_GRAPH_LINK', 0);

define('REPORTS_FONT_SIZE', 10);
define('REPORTS_HOST_NONE', 0);
define('REPORTS_TREE_NONE', 0);
define('REPORTS_TIMESPAN_DEFAULT', GT_LAST_DAY);

define('REPORTS_EXTENSION_GD', 'gd');

define('REPORTS_OUTPUT_STDOUT', 1);
define('REPORTS_OUTPUT_EMAIL',  2);

define('REPORTS_DEFAULT_MAX_SIZE', 10485760);

define('SCHEDULE_MANUAL',         1);
define('SCHEDULE_DAILY',          2);
define('SCHEDULE_WEEKLY',         3);
define('SCHEDULE_MONTHLY',        4);
define('SCHEDULE_MONTHLY_ON_DAY', 5);
define('SCHEDULE_HOURLY',         6);

// unless a hook for 'global_constants' is available, all DEFINEs go here
define('AGGREGATE_GRAPH_TYPE_KEEP',          0);
define('AGGREGATE_GRAPH_TYPE_KEEP_STACKED', 50);
define('AGGREGATE_GRAPH_TYPE_LINE1_STACK',  51);
define('AGGREGATE_GRAPH_TYPE_LINE2_STACK',  52);
define('AGGREGATE_GRAPH_TYPE_LINE3_STACK',  53);

define('AGGREGATE_TOTAL_NONE', 1);
define('AGGREGATE_TOTAL_ALL', 2);
define('AGGREGATE_TOTAL_ONLY', 3);

define('AGGREGATE_TOTAL_TYPE_SIMILAR', 1);
define('AGGREGATE_TOTAL_TYPE_ALL', 2);

define('AGGREGATE_ORDER_NONE', 1);
define('AGGREGATE_ORDER_DS_GRAPH', 2);
define('AGGREGATE_ORDER_GRAPH_DS', 3);
define('AGGREGATE_ORDER_BASE_GRAPH', 4);

define('AUTOMATION_OP_NONE', 0);
define('AUTOMATION_OP_CONTAINS', 1);
define('AUTOMATION_OP_CONTAINS_NOT', 2);
define('AUTOMATION_OP_BEGINS', 3);
define('AUTOMATION_OP_BEGINS_NOT', 4);
define('AUTOMATION_OP_ENDS', 5);
define('AUTOMATION_OP_ENDS_NOT', 6);
define('AUTOMATION_OP_MATCHES', 7);
define('AUTOMATION_OP_MATCHES_NOT', 8);
define('AUTOMATION_OP_LT', 9);
define('AUTOMATION_OP_LE', 10);
define('AUTOMATION_OP_GT', 11);
define('AUTOMATION_OP_GE', 12);
define('AUTOMATION_OP_UNKNOWN', 13);
define('AUTOMATION_OP_NOT_UNKNOWN', 14);
define('AUTOMATION_OP_EMPTY', 15);
define('AUTOMATION_OP_NOT_EMPTY', 16);
define('AUTOMATION_OP_REGEXP', 17);
define('AUTOMATION_OP_NOT_REGEXP', 18);

define('AUTOMATION_OPER_NULL', 0);
define('AUTOMATION_OPER_AND', 1);
define('AUTOMATION_OPER_OR', 2);
define('AUTOMATION_OPER_LEFT_BRACKET', 3);
define('AUTOMATION_OPER_RIGHT_BRACKET', 4);

define('AUTOMATION_TREE_ITEM_TYPE_STRING', '0');

define('AUTOMATION_RULE_TYPE_GRAPH_MATCH', 1);
define('AUTOMATION_RULE_TYPE_GRAPH_ACTION', 2);
define('AUTOMATION_RULE_TYPE_TREE_MATCH', 3);
define('AUTOMATION_RULE_TYPE_TREE_ACTION', 4);

// pseudo table name required as long as Data Query XML resides in files
define('AUTOMATION_RULE_TABLE_XML', 'XML');

define('AUTOMATION_ACTION_GRAPH_DUPLICATE', 1);
define('AUTOMATION_ACTION_GRAPH_ENABLE', 2);
define('AUTOMATION_ACTION_GRAPH_DISABLE', 3);
define('AUTOMATION_ACTION_GRAPH_EXPORT', 4);
define('AUTOMATION_ACTION_GRAPH_DELETE', 99);

define('AUTOMATION_ACTION_TREE_DUPLICATE', 1);
define('AUTOMATION_ACTION_TREE_ENABLE', 2);
define('AUTOMATION_ACTION_TREE_DISABLE', 3);
define('AUTOMATION_ACTION_TREE_EXPORT', 4);
define('AUTOMATION_ACTION_TREE_DELETE', 99);

define('AUTOMATION_LOG_LOW', 1);
define('AUTOMATION_LOG_MEDIUM', 2);
define('AUTOMATION_LOG_HIGH', 3);

if (isset($database_type) && $database_type == 'mysql') {
	define('SQL_NO_CACHE', 'SQL_NO_CACHE');
} else {
	define('SQL_NO_CACHE', '');
}

define('MAX_DISPLAY_PAGES', 5);
define('CHECKED', 'on');

define('FILTER_VALIDATE_MAX_DATE_AS_INT', 2088385563);
define('FILTER_VALIDATE_IS_REGEX',             99999);
define('FILTER_VALIDATE_IS_NUMERIC_ARRAY',    100000);
define('FILTER_VALIDATE_IS_NUMERIC_LIST',     100001);

// socket errors
define('ENOTSOCK',        88);
define('EDESTADDRREQ',    89);
define('EMSGSIZE',        90);
define('EPROTOTYPE',      91);
define('ENOPROTOOPT',     92);
define('EPROTONOSUPPORT', 93);
define('ESOCKTNOSUPPORT', 94);
define('EOPNOTSUPP',      95);
define('EPFNOSUPPORT',    96);
define('EAFNOSUPPORT',    97);
define('EADDRINUSE',      98);
define('EADDRNOTAVAIL',   99);
define('ENETDOWN',        100);
define('ENETUNREACH',     101);
define('ENETRESET',       102);
define('ECONNABORTED',    103);
define('ECONNRESET',      104);
define('ENOBUFS',         105);
define('EISCONN',         106);
define('ENOTCONN',        107);
define('ESHUTDOWN',       108);
define('ETOOMANYREFS',    109);
define('ETIMEDOUT',       110);
define('ECONNREFUSED',    111);
define('EHOSTDOWN',       112);
define('EHOSTUNREACH',    113);
define('EALREADY',        114);
define('EINPROGRESS',     115);
define('EREMOTEIO',       121);
define('ECANCELED',       125);

define('DB_STATUS_ERROR'  , 0);
define('DB_STATUS_WARNING', 1);
define('DB_STATUS_RESTART', 2);
define('DB_STATUS_SUCCESS', 3);
define('DB_STATUS_SKIPPED', 4);

define('MESSAGE_LEVEL_NONE',  0);
define('MESSAGE_LEVEL_INFO',  1);
define('MESSAGE_LEVEL_WARN',  2);
define('MESSAGE_LEVEL_ERROR', 3);
define('MESSAGE_LEVEL_CSRF',  4);
define('MESSAGE_LEVEL_MIXED', 5);

if (!defined('PASSWORD_DEFAULT')) {
	define('PASSWORD_DEFAULT', 1);
}

define('CACTI_MAIL_PHP', 0);
define('CACTI_MAIL_SENDMAIL', 1);
define('CACTI_MAIL_SMTP', 2);
define('CACTI_MAIL_OAUTH2', 3);

define('DAYS_FORMAT_SHORT', 0);
define('DAYS_FORMAT_MEDIUM', 1);
define('DAYS_FORMAT_MEDIUM_LOG', 2);
define('DAYS_FORMAT_LONG', 3);
define('DAYS_FORMAT_LONG_LOG', 4);

define('GRAPH_SOURCE_PLAIN', 0);
define('GRAPH_SOURCE_DATA_QUERY', 1);
define('GRAPH_SOURCE_TEMPLATE', 2);
define('GRAPH_SOURCE_AGGREGATE', 3);

define('CACTI_LANGUAGE_HANDLER_DEFAULT', 0);
define('CACTI_LANGUAGE_HANDLER_PHPGETTEXT', 1);
define('CACTI_LANGUAGE_HANDLER_MOTRANSLATOR', 3);

if (!defined('LDAP_OPT_X_TLS_NEVER')) {
	define('LDAP_OPT_X_TLS_NEVER', 0);
	define('LDAP_OPT_X_TLS_HARD', 1);
	define('LDAP_OPT_X_TLS_DEMAND', 2);
	define('LDAP_OPT_X_TLS_ALLOW', 3);
	define('LDAP_OPT_X_TLS_TRY', 4);
}

define('CACTI_VERSION_FORMAT_SHORT', 0);
define('CACTI_VERSION_FORMAT_FULL', 1);

define('AUTH_METHOD_NONE', 0);
define('AUTH_METHOD_CACTI', 1);
define('AUTH_METHOD_BASIC', 2);
define('AUTH_METHOD_LDAP', 3);
define('AUTH_METHOD_PROVIDERS', 4);

define('PROVIDER_TYPE_LDAP', 1);
define('PROVIDER_TYPE_AD', 2);
define('PROVIDER_TYPE_SAML2', 3);
define('PROVIDER_TYPE_OPENID', 4);

define('OPTIONS_WEB', 'sess_config_array');
define('OPTIONS_CLI', 'config_options_array');
define('OPTIONS_USER', 'sess_user_config_array');

define('CACTI_SESSION_NAME', 'cacti_session_name');
define('CACTI_CWD', 'cacti_cwd');

define('SESS_USER_2FA', 'sess_user_2fa');
define('SESS_USER_ID', 'sess_user_id');
define('SESS_USER_AGENT', 'sess_user_agent');
define('SESS_USER_LANGUAGE', 'sess_user_language');
define('SESS_USER_REALMS', 'sess_user_realms');
define('SESS_AUTH_NAMES', 'sess_auth_names');
define('SESS_CLIENT_ADDR', 'sess_client_addr');
define('SESS_CHANGE_PASSWORD', 'sess_change_password');
define('SESS_BASIC_AUTH_USER', 'sess_basic_auth_user');

/** Session Permission Constants */
define('SESS_USER_PERMS_KEY', 'sess_user_perms_key');
define('SESS_SIMPLE_PERMS', 'sess_simple_perms');
define('SESS_SIMPLE_TEMPLATE_PERMS', 'sess_simple_template_perms');
define('SESS_TREE_PERMS', 'sess_tree_perms');

define('SESS_ERROR_FIELDS', 'sess_error_fields');
define('SESS_FIELD_VALUES', 'sess_field_values');
define('SESS_MESSAGES', 'sess_messages');

define('SESS_BROWSER_PHP_TZ', 'sess_browser_php_tz');
define('SESS_PHP_TZ', 'sess_php_tz');
define('SESS_BROWSER_SYSTEM_TZ', 'sess_browser_system_tz');
define('SESS_SYSTEM_TZ', 'sess_system_tz');

// Cookie options
define('COOKIE_OPTIONS', 'cookie_options');
define('COOKIE_OPTIONS_DOMAIN', 'cookie_domain');
define('COOKIE_OPTIONS_SAMESITE', 'cookie_samesite');
define('COOKIE_OPTIONS_SECURE', 'cookie_secure');
define('COOKIE_OPTIONS_HTTPONLY', 'cookie_httponly');
define('COOKIE_OPTIONS_PATH', 'cookie_path');
define('COOKIE_OPTIONS_STRICT', 'use_strict_mode');

// constants primarily of use in the CLI.
if (defined('CACTI_CLI_ONLY')) {
	define('CLI_BEL',                       "\x7");  // bell: beep and/or flash
	define('CLI_TAB',                       "\x9");  // tab (also available as \t)
	define('CLI_CR',                        "\xD");  // carriage return (also available as \r)
	define('CLI_ESC',                      "\x1B");  // yes, your escape button sends this

	// control characters primarily of use for TUI's. Search the net for a
	// comprehensive reference on these, in here we need to be brief. basically
	// you'll begin with a CSI, followed by parameters, and end with a particular
	// "command" (which essientially dictates what the preceding parameters do).
	define('CLI_CSI',            CLI_ESC . "\x9B");  // begin a control sequence

	// these are shorthands and conclude a sequence directly
	define('CLI_EL_WHOLE',                   '2K');  // clear whole line

	// SGR sequences can be combined by delimiting them with semicolons.
	define('CLI_SGR_END',                     'm');  // concludes an SGR sequence
	define('CLI_SGR_RESET',                     0);  // reset all SGR attrs
	define('CLI_SGR_BOLD',                      1);  // bold
	define('CLI_SGR_DIM',                       2);  // dim
	define('CLI_SGR_BLINK',                     5);  // slow blink
	define('CLI_SGR_BLINK_FAST',	            6);  // rapid blink

	// color. these are SGR sequences, so as noted above, those need to
	// be concluded with CLI_SGR_END. omitted 'SGR' from constant name to keep at
	// least some semblance of brevity.
	// basic 8 foreground colors
	define('CLI_FG_BLACK',                     30);
	define('CLI_FG_RED',                       31);
	define('CLI_FG_GREEN',                     32);
	define('CLI_FG_YELLOW',                    33);
	define('CLI_FG_BLUE',                      34);
	define('CLI_FG_MAGENTA',                   35);
	define('CLI_FG_CYAN',                      36);
	define('CLI_FG_WHITE',                     37);

	// basic 8 foreground colors, bright
	define('CLI_FG_BRIGHT_BLACK',              90);
	define('CLI_FG_BRIGHT_RED',                91);
	define('CLI_FG_BRIGHT_GREEN',              92);
	define('CLI_FG_BRIGHT_YELLOW',             93);
	define('CLI_FG_BRIGHT_BLUE',               94);
	define('CLI_FG_BRIGHT_MAGENTA',            95);
	define('CLI_FG_BRIGHT_CYAN',               96);
	define('CLI_FG_BRIGHT_WHITE',              97);

	// basic 8 background colors
	define('CLI_BG_BLACK',                     40);
	define('CLI_BG_RED',                       41);
	define('CLI_BG_GREEN',                     42);
	define('CLI_BG_YELLOW',                    43);
	define('CLI_BG_BLUE',                      44);
	define('CLI_BG_MAGENTA',                   45);
	define('CLI_BG_CYAN',                      46);
	define('CLI_BG_WHITE',                     47);

	// basic 8 background colors, bright
	define('CLI_BG_BRIGHT_BLACK',             100);
	define('CLI_BG_BRIGHT_RED',               101);
	define('CLI_BG_BRIGHT_GREEN',             102);
	define('CLI_BG_BRIGHT_YELLOW',            103);
	define('CLI_BG_BRIGHT_BLUE',              104);
	define('CLI_BG_BRIGHT_MAGENTA',           105);
	define('CLI_BG_BRIGHT_CYAN',              105);
	define('CLI_BG_BRIGHT_WHITE',             107);

	// 256 color sequence. these need to be followed by a colour number,
	// and finished just like above with CLI_SGR_END.
	// available colors are documented widely in the web.
	define('CLI_CSI_FG_256COL', CLI_CSI . '38;5;'); // foreground
	define('CLI_CSI_BG_256COL', CLI_CSI . '48;5;'); // background
}
