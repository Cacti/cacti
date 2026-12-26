/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

// Loads Cacti's real browser scripts into a happy-dom window for node:test.
// Each script runs under its own file name, so stack traces and coverage
// point at the file in include/, not at a copy.
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { Window } = require('happy-dom');

const root = path.resolve(__dirname, '../../..');

// The libraries a Cacti page loads before layout.js.
const libraries = ['include/js/jquery.js', 'include/js/jquery-ui.js', 'include/js/jquery.tablesorter.js'];

// happy-dom stringifies an element as its markup; a browser gives
// "[object HTMLParagraphElement]". jQuery(array) stringifies the array to sniff
// for HTML, so without this $([a, b]) parses "<a></a>,<b></b>" and returns a
// set with a stray text node. Every happy-dom window shares one Element class,
// so this is set once for the process.
const shared = new Window();

shared.Element.prototype.toString = function () {
	return `[object ${this.constructor.name}]`;
};
shared.happyDOM.close();

const compiled = new Map();

function compile(file) {
	if (!compiled.has(file)) {
		const filename = path.join(root, file);

		compiled.set(file, new vm.Script(fs.readFileSync(filename, 'utf8'), { filename }));
	}

	return compiled.get(file);
}

/**
 * A window that has run the libraries and the given Cacti scripts. The caller
 * must close it with window.happyDOM.close(), or the process stays open;
 * layoutWindow() does that for a node:test test.
 *
 * @param {object} [options]
 * @param {string} [options.url] the page address
 * @param {string} [options.html] the body markup, present before the scripts run
 * @param {object} [options.globals] the page globals PHP would define first
 * @param {string[]} [options.scripts] Cacti scripts to run, relative to the root
 */
function loadScripts({ url = 'http://cacti.example/cacti/index.php', html = '', globals = {}, scripts = ['include/layout.js'] } = {}) {
	const window = new Window({ url });

	window.document.write(`<!DOCTYPE html><html><head></head><body>${html}</body></html>`);
	Object.assign(window, { urlPath: '/cacti/', ...globals });

	const context = vm.isContext(window) ? window : vm.createContext(window);

	for (const file of [...libraries, ...scripts]) {
		compile(file).runInContext(context);
	}

	return window;
}

/** loadScripts() for one node:test test, closing the window when it ends. */
function layoutWindow(t, options) {
	const window = loadScripts(options);

	t.after(() => window.happyDOM.close());

	return window;
}

module.exports = { layoutWindow, loadScripts, root };
