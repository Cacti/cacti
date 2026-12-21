/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
// ESLint for Cacti's own browser scripts. Run with `npm run lint:js`, after
// `npm ci --ignore-scripts`: outside CI the install script removes node_modules.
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

// Strings, settings and functions that PHP pages and themes define with var or
// function. Cacti's scripts only read them.
const pageConstants = Object.fromEntries([
	'allSelectedText', 'allText', 'applyFilter', 'clearFilterTitle', 'clipboard',
	'clipboardCopyFailed', 'clipboardID', 'clipboardNotAvailable', 'clipboardNotUpdated',
	'clipboardUpdated', 'created_graphs', 'csrfMagicToken', 'currentTab',
	'defaultSNMPAuthProtocol', 'defaultSNMPPrivProtocol', 'defaultSNMPSecurityLevel',
	'errorNumberPrefix', 'errorReasonPrefix', 'errorReasonUnexpected', 'filterSettingsSaved',
	'gt_created_graphs', 'keyup_delay', 'multiSelectAllText', 'multiSelectCountText',
	'noneText', 'passwordMatch', 'passwordMatchTooShort', 'passwordMinChars',
	'passwordNotMatch', 'passwordNotMatchTooShort', 'passwordPass', 'passwordTooShort',
	'passwordValid', 'preparePopOver', 'previousPage', 'realtimeLabel', 'realtimeStopLabel',
	'refreshFunction', 'refreshIsLogout', 'searchEnterKeyword', 'searchPlaceholder',
	'select2SearchRows', 'sessionMessageOk', 'sessionMessagePause', 'showHideFilter',
	'spikeKillAnchor', 'spikeKillClose', 'spikeKillResults', 'tableConstraints',
	'templatesSelected', 'themeReady', 'userSettings', 'warningMessage',
].map(name => [name, 'readonly']));

// Page state that PHP pages define and Cacti's scripts update or declare again.
const pageState = Object.fromEntries([
	'date1Open', 'date2Open', 'errorOnPage', 'errorReasonTitle', 'graph_end', 'graph_start',
	'hScroll', 'mixedOnPage', 'mixedReasonTitle', 'refreshMSeconds', 'refreshPage',
	'sessionMessageSave', 'sessionMessageTitle', 'sessionNotices', 'timeOffset', 'urlPath',
].map(name => [name, 'writable']));

// Top-level names that include/layout.js and include/realtime.js use from each other.
const scriptGlobals = Object.fromEntries([
	'getPresentHTTPError', 'keepRealtime', 'labelVisibleGraphActions', 'myRefresh',
	'realtimeArray', 'realtimeGrapher', 'setFilters', 'setRealtimeLabel',
	'setupPageTimeout', 'stopRealtime', 'tuneFilter',
].map(name => [name, 'writable']));

const languageOptions = {
	ecmaVersion: 'latest',
	globals: { ...globals.browser, ...globals.jquery, ...libraries, ...pageConstants, ...pageState, ...scriptGlobals },
};

const rules = {
	'no-global-assign': 'error',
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
