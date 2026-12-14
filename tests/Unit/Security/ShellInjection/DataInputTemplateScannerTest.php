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

// A placeholder that has no value is removed before the template is judged, so
// the shell receives the string the scanner accepted.
test('placeholders without a value cannot hide a redirect target from the scanner', function (string $template) {
	expect(substitute_script_path($template, array('field' => escapeshellarg('device value'))))->toBe('');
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

	expect($command)->toBe(str_replace('VALUE', $value, $expected));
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

// Each of these lets the shell read a field again after it has removed the
// field's quotes, or ends a quoted region where the scanner would not.
test('syntax that evaluates a field again is declined', function (string $template) {
	expect(substitute_script_path($template, array('field' => escapeshellarg('device value'), 'raw' => '$')))->toBe('');
})->with([
	'dollar before a field'            => ['command $<field>'],
	'dollar and backslash'             => ['command $\\<field>'],
	'dollar before a removed token'    => ['command $<unused><field>'],
	'dollar from a raw value'          => ['command <raw><field>'],
	'dollar and exact double quotes'   => ['command $"<field>"'],
	'dollar and exact single quotes'   => ["command $'<field>'"],
	'inside dollar quotes'             => ["command $'a\\<field>'"],
	'dollar in a command substitution' => ['command "$(printf %s $<field>)"'],
	'field nested in a target'         => ['command >&$(printf %s <field>)'],
	'variable target'                  => ['name=<field>; command >&$name'],
	'braced variable target'           => ['name=<field>; command 2>& "${name}"'],
	'positional target'                => ['set -- <field>; command <&$1'],
	'backtick target'                  => ['name=<field>; command >&`printf %s $name`'],
	'escape in a target'               => ['command >&2\\\\ <field>'],
	'array subscript'                  => ['name[<field>]=1'],
	'array subscript by name'          => ['key=<field>; name[key]+=1'],
	'compound array subscript'         => ['name=([<field>]=1)'],
	'redirect variable subscript'      => ['key=<field>; command {name[key]}>/dev/null'],
	'arithmetic comparison'            => ['[[ <field> -eq 1 ]] && command'],
	'arithmetic comparison by name'    => ['key=<field>; if [[ key -eq 1 ]]; then command; fi'],
	'process id before a parenthesis'  => ['command "$$(printf %s <field>)"'],
	'quoted backtick in backticks'     => ["command `printf '`x`' <field> '"],
]);

test('complete shell units beside a field remain usable', function (string $template, string $expected) {
	$value = escapeshellarg('device value');

	expect(substitute_script_path($template, array('field' => $value)))->toBe(str_replace('VALUE', $value, $expected));
})->with([
	'escaped close in a substitution' => ['command "$(printf %s \\) <field>)"', 'command "$(printf %s \\) VALUE)"'],
	'process id'                      => ['command "$$" /tmp/$$.<field>', 'command "$$" /tmp/$$.VALUE'],
	'escaped dollar'                  => ['command \\$<field>', 'command \\$VALUE'],
	'double-quoted dollar'            => ['command "$<field>"', 'command "$"VALUE""'],
	'single-quoted dollar'            => ["command '$'<field>", "command '$'VALUE"],
	'pipe'                            => ['command <field> | sort | tail -1', 'command VALUE | sort | tail -1'],
	'file redirects'                  => ['command <field> </dev/null >/tmp/out 2>>/tmp/err', 'command VALUE </dev/null >/tmp/out 2>>/tmp/err'],
	'joined descriptors'              => ['command <field> >/dev/null 2>&1', 'command VALUE >/dev/null 2>&1'],
	'closed descriptor'               => ['command <field> 2>&-', 'command VALUE 2>&-'],
	'assignment'                      => ['LC_ALL=C name=<field> command "$name"', 'LC_ALL=C name=VALUE command "$name"'],
	'awk program'                     => ["command <field> | awk '{a[$1]=$2} END {print a[\"x\"]}'", "command VALUE | awk '{a[$1]=$2} END {print a[\"x\"]}'"],
	'sed program'                     => ["command <field> | sed 's/[^0-9]//g'", "command VALUE | sed 's/[^0-9]//g'"],
	'subshell'                        => ['(cd /tmp && command <field>)', '(cd /tmp && command VALUE)'],
	'substitution without a field'    => ['command `uname -n` "$(date +%s)" <field>', 'command `uname -n` "$(date +%s)" VALUE'],
	'test command and glob'           => ['[ -n <field> ] && command /tmp/[a-z]*', '[ -n VALUE ] && command /tmp/[a-z]*'],
]);

test('a template without a field keeps syntax that only matters beside one', function (string $template) {
	expect(substitute_script_path($template, array('path' => '/opt/cacti')))->toBe(str_replace('<path>', '/opt/cacti', $template));
})->with(['[[ -d <path> ]] && command', 'command <path> >&$name', "# note\n<path>/command"]);

// A field can hold 64 KB of text. The checks on the text around a later field
// must give the same answer behind such a value, whatever PCRE can still match.
test('a long earlier value does not change how a template is judged', function (string $long) {
	$values = ['long' => escapeshellarg($long), 'field' => escapeshellarg('device value')];

	foreach (['command <long> $<field>', 'command <long> $"<field>"', 'command $<long>', '((<long>))', 'name[<long>]=1', 'command >&<long>'] as $template) {
		expect(substitute_script_path($template, $values) === '')->toBeTrue($template);
	}

	foreach (['command <long> <field>', 'command <long> \\$<field>', 'command "<long>$" "<field>"'] as $template) {
		expect(substitute_script_path($template, $values) === '')->toBeFalse($template);
	}
})->with([
	'backslashes'     => [str_repeat('\\', 62000)],
	'odd backslashes' => [str_repeat('\\', 62001)],
	'quotes'          => [str_repeat("'", 65000)],
	'dollars'         => [str_repeat('$', 65000)],
	'invalid UTF-8'   => [str_repeat("\xE3\\", 32000)],
]);

// The shell reads name[...]= as an array assignment only when the word starts
// with the name. In an option or a URL the same text is an ordinary argument.
test('brackets inside an ordinary word remain usable', function (string $template) {
	$value = escapeshellarg('device value');

	expect(substitute_script_path($template, ['field' => $value]))->toBe(str_replace('<field>', $value, $template));
})->with([
	'url query'            => ['command http://<field>/?a[]=1'],
	'url query with index' => ['command http://<field>/path?x=1.5&y=2 http://host/?a[key]=<field>'],
	'long option'          => ['command --x[0]=<field> --y[name]+=<field>'],
	'option and pipe'      => ['command --x[0]=<field>|next'],
	'field in brackets'    => ['command /path[<field>]=1'],
]);

test('brackets that can start an array assignment are declined', function (string $template) {
	expect(substitute_script_path($template, ['field' => escapeshellarg('device value'), 'raw' => 'name']))->toBe('');
})->with([
	'second command'               => ['command http://host/?x=1&name[<field>]=1'],
	'after a separator'            => ['command; name[<field>]=1'],
	'after a pipe'                 => ['command|name[<field>]+=1'],
	'quoted name'                  => ['declare "name"[<field>]=1'],
	'escaped bracket'              => ['declare name\\[<field>]=1'],
	'quoted bracket'               => ['declare name"["<field>]=1'],
	'name from a raw value'        => ['<raw>[<field>]=1'],
	'name after an expansion'      => ['declare $-name[<field>]=1'],
	'brace expansion'              => ['declare {"x"/,name[<field>]=1}'],
	'option text in a subscript'   => ['name[ -x[<field>]]=1'],
	'url text in a subscript'      => ['name[ http://<field>/?a[0]]=1'],
	'text after an escaped blank'  => ['declare name\\[\\ /x[<field>]]=1'],
	'text after a substitution'    => ['declare $(command)/x[<field>]=1'],
	'compound element'             => ['name=(--x [<field>]=1)'],
	'compound element with option' => ['name=([ --x[<field>]]=1)'],
	'redirect subscript'           => ['command {name[ /x[<field>]]}>/dev/null'],
	'non-ASCII name'               => ["n\xE9[<field>]=1"],
]);

// Commands that ran in earlier releases and that cannot evaluate a field keep
// running: the field is one argument in them, and no other text is read twice.
test('shell syntax that cannot evaluate a field remains usable', function (string $template, ?string $expected = null) {
	$value    = escapeshellarg('device value');
	$expected = str_replace('VALUE', $value, $expected ?? str_replace('<field>', 'VALUE', $template));

	expect(substitute_script_path($template, ['field' => $value]))->toBe($expected);
})->with([
	'error redirect in a substitution'  => ['echo $(command <field> 2>/dev/null)'],
	'quoted substitution with redirect' => ['echo "$(command <field> 2>&1 | tail -1)"', 'echo "$(command VALUE 2>&1 | tail -1)"'],
	'file redirects in a substitution'  => ['echo $(wc -l < /etc/hosts > /tmp/x) $(<"<field>")', 'echo $(wc -l < /etc/hosts > /tmp/x) $(<VALUE)'],
	'redirect in backticks'             => ['command `date 2>/dev/null` <field>'],
	'subshell in a substitution'        => ['echo "$( (cd /tmp; command <field>) | sort)"', 'echo "$( (cd /tmp; command VALUE) | sort)"'],
	'process substitution'              => ['echo $(diff <(one <field>) <(two <field>))'],
	'argument count'                    => ['echo $(echo $# http://host/#top <field>)'],
	'arithmetic on numbers'             => ['command $((24 * (60 + 1))) "$((1 + 2))" <field>'],
	'default value'                     => ['command ${NAME:-/usr/bin:x} "${1:-a b}" ${A:-$HOME/b} <field>'],
	'trimmed value'                     => ['command ${NAME##*/} ${NAME%.*} ${#NAME} ${NAME/a/b} ${NAME:+yes} ${NAME:0:8} ${NAME: -3} <field>'],
	'line continuation'                 => ["command \\\n -x \\\n\t<field>", "command  -x \tVALUE"],
	'quoted line continuation'          => ["command \"a \\\nb\" <field>", 'command "a b" VALUE'],
	'comment before a command'          => ["# note, for (all) hosts\ncommand <field>"],
	'comment after a command'           => ["command <field> # <field> first\nnext <field>"],
	'input from a named file'           => ['wc -l <<field>', 'wc -l <VALUE'],
	'here-string'                       => ['command <<< "<field> * 8"', 'command <<< ""VALUE" * 8"'],
	'here-document'                     => ["cat <<END | next -x\nit's \$HOME\nEND\ncommand <field>"],
	'quoted here-document'              => ["cat << 'END'\n`it` \$(s \\\nEND\ncommand <field>"],
	'process id before a field'         => ['command /tmp/x$$<field> $$"<field>"', 'command /tmp/x$$VALUE $$VALUE'],
	'numbered element'                  => ['command -d name[0]=<field> -d name[]=<field>; list[12]=<field>; list=([0]=<field> [1]+=<field> b); [ -n <field> ]'],
	'file test'                         => ['[[ -f /tmp/x && "$A" == <field> ]] && command <field>'],
]);

test('shell syntax that can evaluate a field stays declined', function (string $template) {
	expect(substitute_script_path($template, ['field' => escapeshellarg('device value')]))->toBe('');
})->with([
	'field in arithmetic'              => ['command $((<field> + 1))'],
	'name in arithmetic'               => ['name=<field>; command $((name + 1))'],
	'variable in arithmetic'           => ['name=<field>; command $(($name + 1))'],
	'substitution in arithmetic'       => ['command $(($(cat <field>) * 8))'],
	'field in a default'               => ['command ${NAME:-<field>}'],
	'substitution in a default'        => ['command ${NAME:-$(command <field>)}'],
	'quote in a default'               => ['command ${NAME:-\'} <field> \'}'],
	'offset by name'                   => ['name=<field>; command ${HOME:name}'],
	'offset after a blank'             => ['name=<field>; command ${HOME: name}'],
	'indirect name'                    => ['name=<field>; command ${!name}'],
	'prompt expansion'                 => ['name=<field>; command ${name@P}'],
	'subscript in an expansion'        => ['name=<field>; command ${HOME[name]}'],
	'field in backticks in a group'    => ['command `(next <field>)`'],
	'continuation inside a word'       => ["command \$\\\n(<field>)"],
	'continuation after an operator'   => ["command >\\\n& <field>"],
	'continuation with a return'       => ["command \\\r\n <field>"],
	'comment in a substitution'        => ["command \$(next # )\n <field>)"],
	'comment after a continuation'     => ["command \$(next \\\n# )\n <field>)"],
	'case in a substitution'           => ['command "$(case x in x) next <field>;; esac)"'],
	'case in a group'                  => ['command "$( (case x in x) next <field>;; esac) )"'],
	'arithmetic command in a group'    => ['command $( ((<field>)) )'],
	'here-string before a parenthesis' => ["command <<<(next)\ncommand <field>"],
	'field as a here-document mark'    => ["cat <<<field>\ntext\n"],
	'field in a here-document'         => ["cat <<END\n<field>\nEND"],
	'substitution in a here-document'  => ["cat <<END\n\$(next '\nEND\n) <field> '"],
	'expression in a here-document'    => ["cat <<END\n\${A:-'}\nEND\ncommand <field> '"],
	'field after a here-document mark' => ["cat <<END <field>\ntext\nEND"],
	'here-document without an end'     => ["cat <<END\ntext\ncommand <field>"],
	'here-document in a substitution'  => ["command \$(cat <<END\n)\nEND\n<field>)"],
	'here-document in a comment'       => ["# <<END\nit's\nEND\ncommand <field> '"],
	'indented here-document'           => ["cat <<-END\n\tEND\ncommand <field>"],
	'numeric test'                     => ['name=<field>; [[ 1 == 1 && name -eq 1 ]]'],
	'numeric test after quoted text'   => ['name=<field>; [[ "]] " == x || name -eq 1 ]]'],
	'test for a set element'           => ['name=<field>; [[ -v name ]]'],
	'pattern test'                     => ['[[ <field> =~ a ]]'],
	'three process signs'              => ['command $$$<field>'],
	'process id in a substitution'     => ['command "$(next $$<field>)"'],
	'process id in a substitute file'  => ['command <(next $$"<field>")'],
	'element with two brackets'        => ['list=(a [1][=<field>)'],
	'first element with two brackets'  => ['list=([b][c=<field>)'],
	'nested number'                    => ['name[list[0]]=<field>; key=<field>; name[key]=1'],
]);
