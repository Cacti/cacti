'use strict';

const { test, expect } = require('../fixtures/layout');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');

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
	await page.load({ url: 'http://cacti-fixture/package.php', html: '<!doctype html><title>Fixture</title>' });
	// The notices call the raiseMessage() that include/layout.js defines.
	expect(await page.evaluate(() => raiseMessage.toString().match(/^function raiseMessage\(([^)]*)\)/)[1])).toBe('title, header, detail, level');
	await page.evaluate(() => {
		window.raised = [];
		window.$ = ready => ready();
		window.raiseMessage = (title, header, detail, level) => window.raised.push({ title, header, detail, level });
	});
}

test('the missing packaging key notice raises a message that layout.js defines', async ({ cactiPage: page }) => {
	await setup(page);
	await page.evaluate(() => {
		window.mixedReasonTitle = 'Title';
		window.mixedOnPage = 'Header';
		window.mixedMessage = 'Detail';
	});
	const source = fs.readFileSync(path.join(root, 'lib/package.php'), 'utf8');
	await page.addScriptTag({ content: slice('lib/package.php', source.slice(source.indexOf('function check_get_author_info()')).match(/\t\t\$\(function\(\) \{\n/)[0], '\t\t</script>') });
	expect(await page.evaluate(() => window.raised)).toEqual([{ title: 'Title', header: 'Header', detail: 'Detail', level: await page.evaluate(() => MESSAGE_LEVEL_MIXED) }]);
});

test('a package import file error raises its title, header and message', async ({ cactiPage: page }) => {
	await setup(page);
	await page.evaluate(() => {
		window.data = { status: 'fileerror', title: 'Title', header: 'Header', message: 'Detail' };
	});
	await page.addScriptTag({ content: slice('package_import.php', '\t\t\t\t\traiseMessage(data.title', '\n\t\t\t\t} else if ($(\'#package_location\')') });
	expect(await page.evaluate(() => window.raised)).toEqual([{ title: 'Title', header: 'Header', detail: 'Detail', level: await page.evaluate(() => MESSAGE_LEVEL_MIXED) }]);
});

test('an unwritable temporary directory raises its own notice on the import page', async ({ cactiPage: page }) => {
	await setup(page);
	await page.evaluate(() => {
		window.packageTmpTitle = 'Title';
		window.packageTmpHeader = 'Header';
		window.packageTmpMessage = 'Detail';
	});
	const source = fs.readFileSync(path.join(root, 'package_import.php'), 'utf8');
	await page.addScriptTag({ content: slice('package_import.php', source.slice(source.indexOf('function check_tmp_dir()')).match(/\t\$\(function\(\) \{\n/)[0], '\t</script>') });
	expect(await page.evaluate(() => window.raised)).toEqual([{ title: 'Title', header: 'Header', detail: 'Detail', level: await page.evaluate(() => MESSAGE_LEVEL_MIXED) }]);
});
