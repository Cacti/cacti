'use strict';

const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

// The packaging notices call a message function by name from script printed by
// PHP, so nothing fails until the page runs. #9167: the name they used had been
// removed from layout.js.
function slice(file, from, to) {
	const source = fs.readFileSync(path.join(root, file), 'utf8');
	const start = source.indexOf(from);
	const end = source.indexOf(to, start);
	expect(start).toBeGreaterThan(-1);
	expect(end).toBeGreaterThan(start);
	return '\n'.repeat(source.slice(0, start).split('\n').length - 1) + source.slice(start, end) + '\n//# sourceURL=http://cacti-fixture/' + file;
}

async function setup(page) {
	await page.route('http://cacti-fixture/**', route => route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>Fixture</title>' }));
	await page.goto('http://cacti-fixture/package.php');
	const layout = fs.readFileSync(path.join(root, 'include/layout.js'), 'utf8');
	const declared = /^function raiseMessage\(([^)]*)\)/m.exec(layout);
	expect(declared && declared[1]).toBe('title, header, detail, level');
	await page.evaluate(() => {
		window.raised = [];
		window.MESSAGE_LEVEL_MIXED = 4;
		window.$ = ready => ready();
		window.raiseMessage = (title, header, detail, level) => window.raised.push({ title, header, detail, level });
	});
}

test('the missing packaging key notice raises a message that layout.js defines', async ({ page }) => {
	await setup(page);
	await page.evaluate(() => {
		window.mixedReasonTitle = 'Title';
		window.mixedOnPage = 'Header';
		window.mixedMessage = 'Detail';
	});
	const source = fs.readFileSync(path.join(root, 'lib/package.php'), 'utf8');
	await page.addScriptTag({ content: slice('lib/package.php', source.slice(source.indexOf('function check_get_author_info()')).match(/\t\t\$\(function\(\) \{\n/)[0], '\t\t</script>') });
	expect(await page.evaluate(() => window.raised)).toEqual([{ title: 'Title', header: 'Header', detail: 'Detail', level: 4 }]);
});

test('a package import file error raises its title, header and message', async ({ page }) => {
	await setup(page);
	await page.evaluate(() => {
		window.data = { status: 'fileerror', title: 'Title', header: 'Header', message: 'Detail' };
	});
	await page.addScriptTag({ content: slice('package_import.php', '\t\t\t\t\traiseMessage(data.title', '\n\t\t\t\t} else if ($(\'#package_location\')') });
	expect(await page.evaluate(() => window.raised)).toEqual([{ title: 'Title', header: 'Header', detail: 'Detail', level: 4 }]);
});

test('an unwritable temporary directory raises its own notice on the import page', async ({ page }) => {
	await setup(page);
	await page.evaluate(() => {
		window.packageTmpTitle = 'Title';
		window.packageTmpHeader = 'Header';
		window.packageTmpMessage = 'Detail';
	});
	const source = fs.readFileSync(path.join(root, 'package_import.php'), 'utf8');
	await page.addScriptTag({ content: slice('package_import.php', source.slice(source.indexOf('function check_tmp_dir()')).match(/\t\$\(function\(\) \{\n/)[0], '\t</script>') });
	expect(await page.evaluate(() => window.raised)).toEqual([{ title: 'Title', header: 'Header', detail: 'Detail', level: 4 }]);
});
