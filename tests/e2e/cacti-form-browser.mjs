// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.
import assert from 'node:assert/strict';
import {chromium, expect} from '@playwright/test';

const origin = process.env.CACTI_BASE_URL;
if (!origin || !process.env.ADMIN_PASS || process.env.CACTI_FORM_TEST_DISPOSABLE !== '1') {
	throw new Error('Use a disposable Cacti database and supply CACTI_BASE_URL and ADMIN_PASS.');
}

const themes = [
	'cacti', 'canvas', 'dark', 'daybreak', 'deepness', 'emerald',
	'midwinter', 'modern', 'paper-plane', 'paw', 'raspberry', 'sunrise',
];

async function submit(page, target) {
	const [response] = await Promise.all([
		page.waitForResponse(response => response.request().method() === 'POST' &&
			new URL(response.url()).pathname.endsWith('/' + target + '.php')),
		page.locator('button#submit').click(),
	]);

	assert.ok([200, 302, 303].includes(response.status()), response.statusText());
}

async function exercise(page, theme, js) {
	const key = themes.indexOf(theme) * 2 + Number(js) + 1;
	const title = 'Form ' + key;
	const field = id => page.locator('#' + id);
	const value = (id, expected) => expect(field(id)).toHaveValue(expected);
	const goto = path => page.goto(origin + '/' + path);
	const edit = async (target, id = 0) => {
		await goto(target + '.php?action=edit&id=' + id + '&newtheme=' + theme);
		await expect(page.locator('link[href*="/themes/' + theme + '/main.css"]')).toHaveCount(1);
		await expect(field('submit')).toBeVisible();
	};
	const storedId = async () => {
		const id = page.locator('form.cactiFormStart input[name=id]');
		await expect(id).not.toHaveValue('0');
		return Number(await id.inputValue());
	};

	await goto('index.php');
	await field('login_username').fill('admin');
	await field('login_password').fill(process.env.ADMIN_PASS);
	await field('login_password').press('Enter');
	await field('login_password').waitFor({state: 'detached'});

	await edit('sites');
	await page.getByLabel('Name', {exact: true}).fill(title);
	await field('latitude').fill('0');
	await field('zoom').fill('24');
	await field('notes').fill('Preserve & display');
	await field('disabled').locator('..').click();
	await submit(page, 'sites');
	await expect(field('zoom')).toHaveAttribute('aria-invalid', 'true');
	await expect(field('zoom')).toHaveAttribute('aria-describedby', 'zoom_help zoom_error');
	await value('name', title);
	await value('latitude', '0');
	await value('notes', 'Preserve & display');
	await expect(field('disabled')).toBeChecked();
	await field('zoom_error').focus();
	await page.keyboard.press('Enter');
	await expect(field('zoom')).toBeFocused();
	await field('zoom').fill('0');
	await submit(page, 'sites');
	const site = await storedId();
	await edit('sites', site);
	await value('zoom', '0');
	await expect(field('disabled')).toBeChecked();
	await field('disabled').locator('..').click();
	await field('name').fill('');
	await field('notes').fill('');
	await submit(page, 'sites');
	await expect(field('name_error')).toBeVisible();
	await value('name', '');
	await value('notes', '');
	await expect(field('disabled')).not.toBeChecked();
	await field('name').fill(title + ' saved');
	await submit(page, 'sites');
	await expect(field('name_error')).toHaveCount(0);
	await edit('sites', site);
	await value('name', title + ' saved');
	await value('notes', '');
	await expect(field('disabled')).not.toBeChecked();

	await edit('host');
	await field('description').fill(title);
	await field('hostname').fill('127.0.1.' + key);
	await field('disabled').locator('..').click();
	if (js) {
		await expect(field('snmp_username')).toBeHidden();
	}
	await field('snmp_version').selectOption('3');
	await expect(field('snmp_username')).toBeVisible();
	await field('snmp_context').fill('context');
	await field('snmp_port').fill('1161');
	await field('snmp_timeout').fill('425');
	await field('notes').fill('Device notes');
	await field('snmp_username').fill('');
	await submit(page, 'host');
	await expect(field('snmp_username_error')).toBeVisible();
	await value('description', title);
	await value('notes', 'Device notes');
	await value('snmp_port', '1161');
	await value('snmp_timeout', '425');
	await value('snmp_context', 'context');
	await value('snmp_version', '3');
	await field('snmp_username').fill('reader');
	await field('snmp_security_level').selectOption('noAuthNoPriv');
	if (!js) {
		await field('snmp_auth_protocol').selectOption('[None]');
		await field('snmp_priv_protocol').selectOption('[None]');
	}
	await submit(page, 'host');
	const host = await storedId();
	await edit('host', host);
	await value('snmp_username', 'reader');
	await value('snmp_context', 'context');
	await field('snmp_port').fill('');
	await field('snmp_timeout').fill('');
	await field('snmp_version').selectOption('0');
	if (js) {
		await expect(field('snmp_username')).toBeHidden();
		await expect(field('snmp_username')).toBeDisabled();
		await expect(field('snmp_port')).toBeDisabled();
	} else {
		await field('snmp_username').fill('ignored');
	}
	await submit(page, 'host');
	await value('snmp_username', '');
	await edit('host', host);
	await value('snmp_version', '0');
	await value('snmp_port', '1161');
	await value('snmp_timeout', '425');
	await value('snmp_username', '');

	// Legacy CDEFs still use draw_edit_form and form_input_validate.
	await edit('cdef');
	await field('name').fill('');
	await submit(page, 'cdef');
	await expect(field('name')).toHaveClass(/txtErrorTextBox/);
	await field('name').fill(title);
	await submit(page, 'cdef');
	const cdef = await storedId();
	await edit('cdef', cdef);
	await value('name', title);
	await field('name').fill(title + ' edited');
	await submit(page, 'cdef');
	await expect(field('name')).toHaveAttribute('value', title + ' edited');
	await edit('cdef', cdef);
	await value('name', title + ' edited');

}

const browser = await chromium.launch({headless: true});
try {
	for (const theme of process.argv.slice(2).length ? process.argv.slice(2) : themes) {
		assert.ok(themes.includes(theme));
		for (const javaScriptEnabled of [false, true]) {
			const page = await browser.newPage({javaScriptEnabled});
			const errors = [];
			page.on('pageerror', error => errors.push(error.message));
			page.setDefaultTimeout(10000);
			try {
				await exercise(page, theme, javaScriptEnabled);
				assert.deepEqual(errors, []);
				console.log('PASS', theme, {javaScriptEnabled});
			} catch (error) {
				console.error('FAIL', theme, {javaScriptEnabled}, page.url(), errors);
				throw error;
			} finally {
				await page.close();
			}
		}
	}
} finally {
	await browser.close();
}
