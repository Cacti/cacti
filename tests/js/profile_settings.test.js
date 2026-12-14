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

'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const profileSource = fs.readFileSync(path.join(__dirname, '..', '..', 'auth_profile.php'), 'utf8');

/* returns the source of the named JavaScript function from auth_profile.php, unchanged */
function extractProfileFunction(name) {
	const start = profileSource.indexOf(`function ${name}(`);

	assert.notEqual(start, -1, `${name}() must exist`);

	let depth = 0;

	for (let offset = profileSource.indexOf('{', start); offset < profileSource.length; offset++) {
		if (profileSource[offset] === '{') {
			depth++;
		} else if (profileSource[offset] === '}' && --depth === 0) {
			return profileSource.slice(start, offset + 1);
		}
	}

	throw new Error(`Unable to extract ${name}()`);
}

test('Clear User Settings names the tab the server clears', () => {
	const posts = [];
	const $ = (selector) => ({ blur() {} });

	$.post = (url, data, done) => {
		posts.push({ url, data });
	};

	const clearUserSettings = new Function('$', 'csrfMagicToken', 'currentTab', 'document',
		`${extractProfileFunction('clearUserSettings')}; return clearUserSettings;`)($, 'token', 'general', {});

	clearUserSettings();

	assert.equal(posts.length, 1);
	assert.equal(posts[0].url, 'auth_profile.php?action=clear_user_settings');
	assert.deepEqual(posts[0].data, { __csrf_magic: 'token', tab: 'general' });
});

/* a jQuery stand-in for one text field, whose posts succeed unless refused */
function profileField(value, refused) {
	const field = { id: 'min_tree_width', value, data: {}, classes: new Set() };
	const posts = [];

	const $ = (element) => ({
		attr: (name) => (name === 'id' ? field.id : 'text'),
		val: () => field.value,
		is: () => false,
		data: (key, set) => {
			if (set === undefined) {
				return field.data[key];
			}

			field.data[key] = set;
		},
		addClass: (name) => field.classes.add(name),
		removeClass: (name) => field.classes.delete(name),
	});

	$.post = (url, data) => {
		posts.push(data);

		const reply = {
			done: (callback) => {
				if (!refused) {
					callback();
				}

				return reply;
			},
			fail: (callback) => {
				if (refused) {
					callback();
				}

				return reply;
			},
		};

		return reply;
	};

	const save = new Function('$', 'csrfMagicToken', 'currentTab',
		`${extractProfileFunction('profileSettingValue')}; ${extractProfileFunction('saveProfileSetting')}; return saveProfileSetting;`)($, 'token', 'general');

	return { field, posts, save };
}

test('a field that has not changed is not stored again', () => {
	const form = profileField('170', false);

	form.field.data.savedValue = '170';
	form.save(form.field);

	assert.equal(form.posts.length, 0);

	form.field.value = '200';
	form.save(form.field);
	form.save(form.field);

	assert.deepEqual(form.posts.map((post) => post.value), ['200']);
});

test('a refused value marks the field until a value is stored', () => {
	const form = profileField('25x', true);

	form.save(form.field);

	assert.ok(form.field.classes.has('txtErrorTextBox'));

	const fixed = profileField('25', false);

	fixed.field.classes.add('txtErrorTextBox');
	fixed.save(fixed.field);

	assert.ok(!fixed.field.classes.has('txtErrorTextBox'));
});

test('a value whose save failed is sent again on the next change', () => {
	const form = profileField('200', true);

	form.save(form.field);
	form.save(form.field);

	assert.deepEqual(form.posts.map((post) => post.value), ['200', '200']);
});
