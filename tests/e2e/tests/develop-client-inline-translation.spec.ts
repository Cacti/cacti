/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const root = resolve(__dirname, '../../..');

// Catalogue text with an apostrophe, as shipped for several languages.
const catalogue = "Note d'archive";

/**
 * Renders the PHP print expression found on the inline script line that
 * contains `marker`, with the translation helpers returning `catalogue`, and
 * returns the resulting JavaScript statement.
 */
function renderLine(file: string, marker: string): string {
	const source = readFileSync(resolve(root, file), 'utf8');
	const line = source.split('\n').find(text => text.includes(marker) && text.includes('<?php'));
	expect(line, `${marker} in ${file}`).toBeTruthy();
	const match = /<\?php\s+print\s+(.*?);?\s*\?>/.exec(line as string);
	expect(match, `printed value on ${marker}`).toBeTruthy();

	const php = [
		'require $argv[1] . "/lib/functions.php";',
		'function __($text) { return $GLOBALS["catalogue"]; }',
		'function __esc($text) { return htmlspecialchars($GLOBALS["catalogue"], ENT_QUOTES, "UTF-8"); }',
		'$catalogue = $argv[2];',
		'$current_user = ["tfa_enabled" => ""];',
		'$archive_form = "<label for=\'archive_note\'>" . __("Archive Note") . "</label>";',
		`print ${(match as RegExpExecArray)[1]};`,
	].join('\n');
	const rendered = execFileSync('php', ['-r', php, root, catalogue], { encoding: 'utf8' });

	return (line as string).replace((match as RegExpExecArray)[0], rendered).trim();
}

const sites = [
	// expected: the decoded value, which keeps the form each consumer used before.
	{ file: 'lib/html.php', marker: 'var allSelectedText =', name: 'allSelectedText', expected: catalogue },
	{ file: 'lib/html.php', marker: 'var allText =', name: 'allText', expected: 'Note d&#039;archive' },
	{ file: 'auth_profile.php', marker: 'var tfa_text =', name: 'tfa_text', expected: catalogue },
	{ file: 'auth_profile.php', marker: 'var tfa_enabling =', name: 'tfa_enabling', expected: catalogue },
	{ file: 'plugins.php', marker: '$archive_form', name: 'dialogForm', expected: `<label for='archive_note'>${catalogue}</label>` },
];

for (const site of sites) {
	test(`${site.file} ${site.name} survives a translation with an apostrophe`, async ({ page }) => {
		const statement = renderLine(site.file, site.marker);
		const errors: string[] = [];
		page.on('pageerror', error => errors.push(error.message));

		await page.setContent('<!DOCTYPE html><title>Inline translation</title>');
		await page.addScriptTag({ content: `${statement}\nwindow.parsedAfter = true;` });

		expect(errors).toEqual([]);
		expect(await page.evaluate(() => (window as unknown as { parsedAfter?: boolean }).parsedAfter)).toBe(true);

		const value = await page.evaluate(name => String((window as unknown as Record<string, unknown>)[name]), site.name);
		expect(value).toBe(site.expected);
	});
}
