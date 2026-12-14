<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * substitute_script_path() puts quoted field values into a Data Input command
 * template. A template with a field in it has to fit a small grammar of plain
 * words, quoted strings, pipes, separators and redirects; every other template is
 * declined. The text that is checked is the text the shell receives.
 */

/**
 * Reads the command templates and the tests they belong to from the data file, which describes its format.
 *
 * @param string $file The data file
 *
 * @return array For each title: whether the templates are declined, more values, and the cases
 */
function data_input_template_tests(string $file) : array {
	$lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
	$tests = [];
	$title = '';

	if ($lines === false) {
		throw new RuntimeException($file . ' cannot be read.');
	}

	foreach ($lines as $number => $line) {
		if ($line[0] === '#') {
			continue;
		}

		if (preg_match('/^\[(declined|accepted)\] (.+)$/', $line, $match) === 1) {
			$title         = $match[2];
			$tests[$title] = ['declined' => $match[1] === 'declined', 'values' => [], 'cases' => []];
		} elseif ($title !== '' && preg_match('/^with (\w+)=(.*)$/', $line, $match) === 1) {
			$tests[$title]['values'][$match[1]] = $match[2];
		} elseif ($title !== '' && preg_match('/^(?:([^=]*[^= ]) *)?=> (.*?)(?: ==> (.*))?$/', $line, $match, PREG_UNMATCHED_AS_NULL) === 1) {
			$case = array_map(static function (string $text) : string {
				return preg_replace_callback('/«([0-9A-F]{2})»/', static function (array $byte) : string {
					return chr((int) hexdec($byte[1]));
				}, strtr($text, ['␊' => "\n", '␉' => "\t", '␍' => "\r"]));
			}, array_filter([$match[2], $match[3]], 'is_string'));

			if ($match[1] === null) {
				$tests[$title]['cases'][] = $case;
			} elseif (!isset($tests[$title]['cases'][$match[1]])) {
				$tests[$title]['cases'][$match[1]] = $case;
			} else {
				throw new RuntimeException('The case in line ' . ($number + 1) . ' of ' . $file . ' is there twice.');
			}
		} else {
			throw new RuntimeException('Line ' . ($number + 1) . ' of ' . $file . ' cannot be read.');
		}
	}

	return $tests;
}

foreach (data_input_template_tests(dirname(__DIR__, 4) . '/tests/fixtures/DataInput/command_templates.txt') as $title => $group) {
	test($title, function (string $template, ?string $expected = null) use ($group) {
		$value = escapeshellarg('device value');

		if ($group['declined']) {
			$command = '';
		} elseif ($expected !== null) {
			$command = str_replace('VALUE', $value, $expected);
		} else {
			$command = str_replace('<field>', $value, $template);
		}

		expect(substitute_script_path($template, ['field' => $value] + $group['values']))->toBe($command);
	})->with($group['cases']);
}

// A field or path setting that resolves to an empty string adds nothing to the
// command either, so it is handled like a placeholder without a value.
test('placeholders with an empty value cannot hide shell syntax from the scanner', function (string $template, $empty) {
	$command = substitute_script_path($template, array('field' => escapeshellarg('device value'), 'empty' => $empty));

	expect($command)->toBe('');
})->with([
	'operator split by placeholder' => ['script ><empty>& <field>'],
	'input split by placeholder'    => ['script <<empty>& <field>'],
	'escaped blank after removal'   => ['script >&prefix\\<empty> <field>'],
	'nested placeholder'            => ['script ><<empty>empty>& <field>'],
	'split arithmetic'              => ['script "$<empty>[<field>]"'],
])->with(['empty string' => [''], 'unset option' => [null]]);

test('single-quoted bracket text stays literal', function () {
	$value = escapeshellarg('device value');

	expect(substitute_script_path('script \'$[1]\' <field>', array('field' => $value)))->toBe('script \'$[1]\' ' . $value);
});

test('a template without a field keeps syntax that only matters beside one', function (string $template) {
	expect(substitute_script_path($template, array('path' => '/opt/cacti')))->toBe(str_replace('<path>', '/opt/cacti', $template));
})->with(['[[ -d <path> ]] && script', 'script <path> >&$name', "# note\n<path>/script"]);

// A field can hold 64 KB of text. The checks on the text around a later field
// must give the same answer behind such a value, whatever PCRE can still match.
test('a long earlier value does not change how a template is judged', function (string $long) {
	$values = ['long' => escapeshellarg($long), 'field' => escapeshellarg('device value')];

	foreach (['script <long> $<field>', 'script <long> $"<field>"', 'script $<long>', '((<long>))', 'name[<long>]=1', 'script >&<long>'] as $template) {
		expect(substitute_script_path($template, $values) === '')->toBeTrue($template);
	}

	foreach (['script <long> <field>', 'script <long> \\$<field>', 'script "<long>$" "<field>"'] as $template) {
		expect(substitute_script_path($template, $values) === '')->toBeFalse($template);
	}
})->with([
	'backslashes'     => [str_repeat('\\', 62000)],
	'odd backslashes' => [str_repeat('\\', 62001)],
	'quotes'          => [str_repeat("'", 65000)],
	'dollars'         => [str_repeat('$', 65000)],
	'invalid UTF-8'   => [str_repeat("\xE3\\", 32000)],
]);

test('a path setting cannot complete the name of a variable', function () {
	$values = ['field' => escapeshellarg('device value'), 'path' => 'php', 'full' => '/usr/bin/php'];

	expect(substitute_script_path('$NAME<path> <field>', $values))->toBe('');
	expect(substitute_script_path('"$NAME<path>" <field>', $values))->toBe('');
	expect(substitute_script_path('script ${NAME}<path> <field>', $values))->toBe('script ${NAME}php ' . $values['field']);
	expect(substitute_script_path('script $NAME<full> <field>', $values))->toBe('script $NAME/usr/bin/php ' . $values['field']);
});

// Each pattern describes accepted text, so a failed match can only decline.
test('a pattern that cannot be matched does not accept a template', function (string $limit) {
	$saved  = ['pcre.jit' => ini_get('pcre.jit'), 'pcre.backtrack_limit' => ini_get('pcre.backtrack_limit')];
	$values = ['field' => escapeshellarg('device value')];

	try {
		ini_set('pcre.jit', '0');
		ini_set('pcre.backtrack_limit', $limit);

		foreach (['script $<field>', 'script "$(next $; next <field>)"', 'for i in <field>; do script; done', 'script # it\'s <field>', 'script $$(<field>)', '[[ <field> -eq 1 ]]', 'script &>x <field>', 'script >&<field>', '<field>'] as $template) {
			expect(substitute_script_path($template, $values))->toBe('', $template);
		}

		expect(substitute_script_path('script -x "a <field>" | next', $values))->toBeIn(['', 'script -x "a "' . $values['field'] . '"" | next']);
	} finally {
		foreach ($saved as $name => $value) {
			ini_set($name, $value);
		}
	}
})->with(['1', '5', '20', '100']);
