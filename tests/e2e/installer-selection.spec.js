const fs = require('fs');
const path = require('path');
const { test, expect } = require('@playwright/test');

function extractFunction(source, name) {
	const start = source.indexOf(`function ${name}(`);
	if (start < 0) throw new Error(`Missing ${name}()`);
	const body = source.indexOf('{', start);
	let depth = 0;
	for (let i = body; i < source.length; i++) {
		if (source[i] === '{') depth++;
		if (source[i] === '}' && --depth === 0) return source.slice(start, i + 1);
	}
	throw new Error(`Unterminated ${name}()`);
}

const root = path.join(__dirname, '..', '..');
const installer = fs.readFileSync(path.join(root, 'install/install.js'), 'utf8');
const layout = fs.readFileSync(path.join(root, 'include/layout.js'), 'utf8');
const functions = [
	...['setFieldData', 'getFieldData', 'processStepTemplateInstall', 'processStepCheckTables',
		'prepareStepTemplateInstall', 'prepareStepCheckTables', 'performStep'].map(name => extractFunction(installer, name)),
	...['applySelectorVisibilityAndActions', 'selectUpdateRow', 'disableSelection', 'enableSelection',
		'selectAll', 'handleTableNav'].map(name => extractFunction(layout, name)),
].join('\n');

async function setup(page, step, selection) {
	await page.goto('/tests/e2e/README.md');
	await page.setContent('<div id="installContent"></div><div id="installLoader"></div><div id="installData"></div>');
	await page.addScriptTag({ url: '/include/js/jquery.js' });
	await page.addScriptTag({ content: `
		var STEP_WELCOME = 1, STEP_CHECK_DEPENDENCIES = 2, STEP_INSTALL_TYPE = 3,
			STEP_PERMISSION_CHECK = 4, STEP_BINARY_LOCATIONS = 5, STEP_INPUT_VALIDATION = 6,
			STEP_PROFILE_AND_AUTOMATION = 7, STEP_TEMPLATE_INSTALL = 8, STEP_CHECK_TABLES = 9,
			STEP_INSTALL_CONFIRM = 10, STEP_INSTALL = 97, STEP_COMPLETE = 98;
		var FIELDS_TEMPLATES = {templates: {type: 'checkbox'}};
		var FIELDS_CHECK_TABLES = {tables: {type: 'checkbox'}};
		var csrfMagicToken = '', gt_created_graphs = [];
		function prepareInstallData() { return '{}'; }
		function setAddressBar() {}
		function setButtonData() {}
		function checkForLogout() {}
		$.ajaxQ = {abortAll: function() {}};
		$.post = function() { return {done: function(callback) {
			callback(window.stepResponse);
			return {fail: function() {}};
		}}; };
		${functions}
	` });
	await page.evaluate(({ step, selection }) => {
		const prefix = step === 8 ? 'template' : 'table';
		window.stepResponse = {
			Step: step,
			Theme: 'classic',
			StepData: step === 8 ? {Templates: selection} : {Tables: selection},
			Errors: {},
			Html: `<table><tr><th class="tableSubHeaderCheckbox"><input id="selectall" type="checkbox" data-prefix="chk"></th></tr>
				<tr id="line0" class="selectable"><td><input type="checkbox" id="chk_${prefix}_one" name="chk_${prefix}_one"></td></tr>
				<tr id="line1" class="selectable"><td><input type="checkbox" id="chk_${prefix}_two" name="chk_${prefix}_two"></td></tr>
				<tr id="line2" class="disabled_row"><td><input type="checkbox" id="chk_${prefix}_disabled" name="chk_${prefix}_disabled" disabled></td></tr></table>`,
		};
		performStep(step);
	}, { step, selection });
}

test('default template selection and select-all toggles update submitted values', async ({ page }) => {
	await setup(page, 8, {all: true});
	const all = page.locator('#selectall');
	const one = page.locator('#chk_template_one');
	const two = page.locator('#chk_template_two');
	await expect(all).toBeChecked();
	await expect(one).toBeChecked();
	await expect(two).toBeChecked();
	await expect(page.locator('#chk_template_disabled')).not.toBeChecked();
	await expect(page.locator('#line0')).toHaveClass(/selected/);

	await all.click();
	await expect(one).not.toBeChecked();
	await expect(two).not.toBeChecked();
	await all.click();
	await expect(one).toBeChecked();
	await expect(two).toBeChecked();
	const values = await page.evaluate(() => {
		const data = {};
		prepareStepTemplateInstall(data);
		return data.Templates;
	});
	expect(values.chk_template_one).toBe(true);
	expect(values.chk_template_two).toBe(true);
});

test('partial template selections are restored and select-all still works', async ({ page }) => {
	await setup(page, 8, {all: false, chk_template_one: true, chk_template_two: false});
	await expect(page.locator('#selectall')).not.toBeChecked();
	await expect(page.locator('#chk_template_one')).toBeChecked();
	await expect(page.locator('#chk_template_two')).not.toBeChecked();
	await page.locator('#selectall').click();
	await expect(page.locator('#chk_template_one')).toBeChecked();
	await expect(page.locator('#chk_template_two')).toBeChecked();
});

test('table conversion select-all initializes and toggles enabled rows', async ({ page }) => {
	await setup(page, 9, {all: true});
	await expect(page.locator('#chk_table_one')).toBeChecked();
	await expect(page.locator('#chk_table_two')).toBeChecked();
	await expect(page.locator('#chk_table_disabled')).not.toBeChecked();
	await page.locator('#selectall').click();
	await expect(page.locator('#chk_table_one')).not.toBeChecked();
	await expect(page.locator('#chk_table_two')).not.toBeChecked();
});
