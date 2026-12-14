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
 * template. It declines a template whose syntax it cannot follow, and the text
 * it checks is the text the shell receives.
 */

test('redirect target placeholders fail closed through the production parser', function (string $template) {
	expect(substitute_script_path($template, array('field' => escapeshellarg('device value'))))->toBe('');
})->with([
	'command >& <field>',
	'command 2>&"<field>"',
	"command 2>&'prefix<field>'",
	'command <& <field>',
	'command >& prefix<field>',
]);

// The shell keeps a redirect-target word open across an escaped blank or
// separator, a carriage return, $'...' quoting and process substitution, so a
// field after any of them is still part of that word.
test('fields joined to a redirect target by shell word continuation fail closed', function (string $template) {
	expect(substitute_script_path($template, array('field' => escapeshellarg('device value'))))->toBe('');
})->with([
	'escaped blank'       => ['command >&prefix\\ <field>'],
	'escaped tab'         => ["command >&prefix\\\t<field>"],
	'escaped semicolon'   => ['command >&\\;<field>'],
	'escaped pipe'        => ['command >&prefix\\|<field>'],
	'escaped ampersand'   => ['command >&prefix\\&<field>'],
	'escaped parenthesis' => ['command >&prefix\\(<field>'],
	'numbered descriptor' => ['command 1>&2\\ <field>'],
	'carriage return'     => ["command >&prefix\r<field>"],
	'leading return'      => ["command >&\r<field>"],
	'ansi-c quoting'      => ["command >&\$'a\\' '<field>"],
	'process substitute'  => ['command >&prefix>(true)<field>'],
]);

test('an escaped backslash does not extend the redirect target', function () {
	$value = escapeshellarg('device value');

	expect(substitute_script_path('command >&2\\\\ <field>', array('field' => $value)))->toBe('command >&2\\\\ ' . $value);
});

// The callers strip placeholders that have no value after the template has been
// judged, so the shell would otherwise receive a different string from the one
// the scanner accepted. These run the same trailing cleanup the callers apply.
test('placeholders without a value cannot hide a redirect target from the scanner', function (string $template) {
	$command = substitute_script_path($template, array('field' => escapeshellarg('device value')));

	expect(preg_replace('/(<[A-Za-z0-9_]+>)+/', '', $command))->toBe('');
})->with([
	'escaped blank after removal'   => ['command >&prefix\\<unused> <field>'],
	'operator split by placeholder' => ['command ><unused>& <field>'],
	'input split by placeholder'    => ['command <<unused>& <field>'],
	'continuation after removal'    => ["command >&prefix\\<unused>\n<field>"],
	'nested placeholder'            => ['command ><<unused>unused>& <field>'],
]);

test('placeholders without a value are removed before quoting is decided', function (string $template, string $expected) {
	$value   = escapeshellarg('device value');
	$command = substitute_script_path($template, array('field' => $value));

	expect(preg_replace('/(<[A-Za-z0-9_]+>)+/', '', $command))->toBe(str_replace('VALUE', $value, $expected));
})->with([
	'backslash before a quote'   => ['command "a\\<unused>" <field> "', 'command "a\\" "VALUE" "'],
	'backslash before the field' => ['command \\<unused><field>', 'command VALUE'],
	'split command substitution' => ['command "$<unused>(echo <field>)"', 'command "$(echo VALUE)"'],
	'beside a quoted field'      => ['command "<unused><field>"', 'command VALUE'],
	'between ordinary arguments' => ['command <field> <unused> 2>&1', 'command VALUE  2>&1'],
]);

// A field or path setting that resolves to an empty string adds nothing to the
// command either, so it is handled like a placeholder without a value.
test('placeholders with an empty value cannot hide shell syntax from the scanner', function (string $template, $empty) {
	$command = substitute_script_path($template, array('field' => escapeshellarg('device value'), 'empty' => $empty));

	expect($command)->toBe('');
})->with([
	'operator split by placeholder' => ['command ><empty>& <field>'],
	'input split by placeholder'    => ['command <<empty>& <field>'],
	'escaped blank after removal'   => ['command >&prefix\\<empty> <field>'],
	'nested placeholder'            => ['command ><<empty>empty>& <field>'],
	'split arithmetic'              => ['command "$<empty>[<field>]"'],
])->with(['empty string' => [''], 'unset option' => [null]]);

test('placeholders with an empty value are removed before quoting is decided', function (string $template, string $expected) {
	$value = escapeshellarg('device value');

	expect(substitute_script_path($template, array('field' => $value, 'empty' => '')))->toBe(str_replace('VALUE', $value, $expected));
})->with([
	'split command substitution' => ['command "$<empty>(echo <field>)"', 'command "$(echo VALUE)"'],
	'backslash before a quote'   => ['command "a\\<empty>" <field> "', 'command "a\\" "VALUE" "'],
	'between ordinary arguments' => ['command <field> <empty> 2>&1', 'command VALUE  2>&1'],
	'quoted on its own'          => ['command "<empty>" <field>', 'command "" VALUE'],
]);

// $[...] is evaluated like double-quoted text, so a field's own quotes do not
// protect it there. $((...)) is already declined by the nested-grammar check.
test('bracket arithmetic is declined outside single quotes', function (string $template) {
	expect(substitute_script_path($template, array('field' => escapeshellarg('device value'))))->toBe('');
})->with(['command $[<field>]', 'command "$[<field>]"', 'command $[1+1] <field>']);

test('single-quoted bracket text stays literal', function () {
	$value = escapeshellarg('device value');

	expect(substitute_script_path('command \'$[1]\' <field>', array('field' => $value)))->toBe('command \'$[1]\' ' . $value);
});

// The shell reads quotes in these differently from the scanner, so a field that
// looks protected would not be.
test('top-level syntax with its own quoting rules is declined', function (string $template) {
	expect(substitute_script_path($template, array('field' => escapeshellarg('device value'))))->toBe('');
})->with([
	'arithmetic command'          => ['((<field>))'],
	'arithmetic after a command'  => ['command; ((1 + <field>))'],
	'arithmetic loop'             => ['for ((i = <field>; i < 1; i++)); do command; done'],
	'escaped quote in ansi-c'     => ["command \$'a\\' <field> '"],
	'quote in a comment'          => ["command # it's\ncommand <field> 'x'"],
]);

test('similar syntax that keeps ordinary quoting remains usable', function (string $template) {
	$value = escapeshellarg('device value');

	expect(substitute_script_path($template, array('field' => $value)))->toBe(str_replace('<field>', $value, $template));
})->with([
	'subshell'               => ['(command <field>)'],
	'quoted parentheses'     => ['command "((" \'((\' <field>'],
	'ansi-c without a quote' => ["command -F\$'\\t' <field>"],
	'hash inside a word'     => ['command a#b <field>'],
	'trailing comment'       => ['command <field> # note'],
]);

test('ordinary fields after a completed descriptor target remain usable', function (string $template) {
	$value = escapeshellarg('device value');
	expect(substitute_script_path($template, array('field' => $value)))->toBe(str_replace('<field>', $value, $template));
})->with(['command 2>&1 <field>', 'command 2>&1; next <field>', 'command "literal >& text" <field>']);
