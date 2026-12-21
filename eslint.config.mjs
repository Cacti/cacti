/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
// ESLint for Cacti's own browser scripts. Run with `npm run lint:js`.
//
// The scripts share one global scope with the inline scripts PHP writes into
// each page, so every global they rely on is listed here. A new top-level
// function or variable in a script needs an /* exported name */ comment.
// Violations that existed when the rules were added are recorded in
// eslint-suppressions.json (issue #10146); fix them and run
// `npm run lint:js -- --prune-suppressions`.
import globals from 'globals';

// Libraries under include/js that the page loads before Cacti's scripts.
const libraries = Object.fromEntries([
	'CsrfMagic', 'DOMPurify', 'Pace', 'Storages', 'lzjs', 'screenfull',
	'PopupError', 'PopupNotice', 'PopupUnknown', 'PopupWarning',
].map(name => [name, 'readonly']));

// Variables and functions that PHP pages and themes define with var or function.
const pageGlobals = Object.fromEntries([
	'allSelectedText', 'allText', 'applyFilter', 'clearFilterTitle', 'clipboard',
	'clipboardCopyFailed', 'clipboardID', 'clipboardNotAvailable', 'clipboardNotUpdated',
	'clipboardUpdated', 'created_graphs', 'csrfMagicToken', 'currentTab', 'date1Open',
	'date2Open', 'defaultSNMPAuthProtocol', 'defaultSNMPPrivProtocol',
	'defaultSNMPSecurityLevel', 'errorNumberPrefix', 'errorOnPage', 'errorReasonPrefix',
	'errorReasonTitle', 'errorReasonUnexpected', 'filterSettingsSaved', 'graph_end',
	'graph_start', 'gt_created_graphs', 'hScroll', 'keyup_delay', 'mixedOnPage',
	'mixedReasonTitle', 'multiSelectAllText', 'multiSelectCountText', 'noneText',
	'passwordMatch', 'passwordMatchTooShort', 'passwordMinChars', 'passwordNotMatch',
	'passwordNotMatchTooShort', 'passwordPass', 'passwordTooShort', 'passwordValid',
	'preparePopOver', 'previousPage', 'realtimeLabel', 'realtimeStopLabel',
	'refreshFunction', 'refreshIsLogout', 'refreshMSeconds', 'refreshPage',
	'searchEnterKeyword', 'searchPlaceholder', 'select2SearchRows', 'sessionMessageOk',
	'sessionMessagePause', 'sessionMessageSave', 'sessionMessageTitle', 'sessionNotices',
	'showHideFilter', 'spikeKillAnchor', 'spikeKillClose', 'spikeKillResults',
	'tableConstraints', 'templatesSelected', 'themeReady', 'timeOffset', 'urlPath',
	'userSettings', 'warningMessage',
].map(name => [name, 'writable']));

// Top-level names that include/layout.js and include/realtime.js use from each other.
const scriptGlobals = Object.fromEntries([
	'getPresentHTTPError', 'keepRealtime', 'labelVisibleGraphActions', 'myRefresh',
	'realtimeArray', 'realtimeGrapher', 'setFilters', 'setRealtimeLabel',
	'setupPageTimeout', 'stopRealtime', 'tuneFilter',
].map(name => [name, 'writable']));

const languageOptions = {
	ecmaVersion: 'latest',
	globals: { ...globals.browser, ...globals.jquery, ...libraries, ...pageGlobals, ...scriptGlobals },
};

const rules = {
	'no-implicit-globals': 'error',
	'no-undef': 'error',
	'no-unused-vars': ['error', { vars: 'local' }],
};

export default [
	{
		// Vendored libraries are not Cacti's code.
		ignores: ['include/js/**/*', '!include/js/cacti/', '!include/js/cacti/**/*'],
	},
	{
		files: ['include/*.js'],
		languageOptions: { ...languageOptions, sourceType: 'script' },
		rules,
	},
	{
		files: ['include/js/cacti/**/*.js'],
		languageOptions: { ...languageOptions, sourceType: 'module' },
		rules,
	},
];
