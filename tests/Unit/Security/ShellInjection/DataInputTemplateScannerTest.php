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

test('redirect target placeholders fail closed through the production parser', function (string $template) {
	expect(substitute_script_path($template, array('field' => escapeshellarg('device value'))))->toBe('');
})->with([
	'script >& <field>',
	'script 2>&"<field>"',
	"script 2>&'prefix<field>'",
	'script <& <field>',
	'script >& prefix<field>',
]);

// The shell keeps a redirect-target word open across an escaped blank or
// separator, a carriage return, $'...' quoting and process substitution, so a
// field after any of them is still part of that word.
test('fields joined to a redirect target by shell word continuation fail closed', function (string $template) {
	expect(substitute_script_path($template, array('field' => escapeshellarg('device value'))))->toBe('');
})->with([
	'escaped blank'       => ['script >&prefix\\ <field>'],
	'escaped tab'         => ["script >&prefix\\\t<field>"],
	'escaped semicolon'   => ['script >&\\;<field>'],
	'escaped pipe'        => ['script >&prefix\\|<field>'],
	'escaped ampersand'   => ['script >&prefix\\&<field>'],
	'escaped parenthesis' => ['script >&prefix\\(<field>'],
	'numbered descriptor' => ['script 1>&2\\ <field>'],
	'carriage return'     => ["script >&prefix\r<field>"],
	'leading return'      => ["script >&\r<field>"],
	'ansi-c quoting'      => ["script >&\$'a\\' '<field>"],
	'process substitute'  => ['script >&prefix>(true)<field>'],
]);

// A placeholder that has no value is removed before the template is judged, so
// the shell receives the string the scanner accepted.
test('placeholders without a value cannot hide a redirect target from the scanner', function (string $template) {
	expect(substitute_script_path($template, array('field' => escapeshellarg('device value'))))->toBe('');
})->with([
	'escaped blank after removal'   => ['script >&prefix\\<unused> <field>'],
	'operator split by placeholder' => ['script ><unused>& <field>'],
	'input split by placeholder'    => ['script <<unused>& <field>'],
	'continuation after removal'    => ["script >&prefix\\<unused>\n<field>"],
	'nested placeholder'            => ['script ><<unused>unused>& <field>'],
]);

test('placeholders without a value are removed before quoting is decided', function (string $template, string $expected) {
	$value   = escapeshellarg('device value');
	$command = substitute_script_path($template, array('field' => $value));

	expect($command)->toBe(str_replace('VALUE', $value, $expected));
})->with([
	'backslash before a quote'   => ['script "a\\<unused>" <field> "', 'script "a\\" "VALUE" "'],
	'backslash before the field' => ['script \\<unused><field>', 'script VALUE'],
	'split command substitution' => ['script "$<unused>(echo <field>)"', 'script "$(echo VALUE)"'],
	'beside a quoted field'      => ['script "<unused><field>"', 'script VALUE'],
	'between ordinary arguments' => ['script <field> <unused> 2>&1', 'script VALUE  2>&1'],
]);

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

test('placeholders with an empty value are removed before quoting is decided', function (string $template, string $expected) {
	$value = escapeshellarg('device value');

	expect(substitute_script_path($template, array('field' => $value, 'empty' => '')))->toBe(str_replace('VALUE', $value, $expected));
})->with([
	'split command substitution' => ['script "$<empty>(echo <field>)"', 'script "$(echo VALUE)"'],
	'backslash before a quote'   => ['script "a\\<empty>" <field> "', 'script "a\\" "VALUE" "'],
	'between ordinary arguments' => ['script <field> <empty> 2>&1', 'script VALUE  2>&1'],
	'quoted on its own'          => ['script "<empty>" <field>', 'script "" VALUE'],
]);

// $[...] is evaluated like double-quoted text, so a field's own quotes do not
// protect it there. $((...)) is declined unless it holds numbers only.
test('bracket arithmetic is declined outside single quotes', function (string $template) {
	expect(substitute_script_path($template, array('field' => escapeshellarg('device value'))))->toBe('');
})->with(['script $[<field>]', 'script "$[<field>]"', 'script $[1+1] <field>']);

test('single-quoted bracket text stays literal', function () {
	$value = escapeshellarg('device value');

	expect(substitute_script_path('script \'$[1]\' <field>', array('field' => $value)))->toBe('script \'$[1]\' ' . $value);
});

// The shell reads quotes in these differently from the scanner, so a field that
// looks protected would not be.
test('top-level syntax with its own quoting rules is declined', function (string $template) {
	expect(substitute_script_path($template, array('field' => escapeshellarg('device value'))))->toBe('');
})->with([
	'arithmetic command'          => ['((<field>))'],
	'arithmetic after a command'  => ['script; ((1 + <field>))'],
	'arithmetic loop'             => ['for ((i = <field>; i < 1; i++)); do script; done'],
	'escaped quote in ansi-c'     => ["script \$'a\\' <field> '"],
	'quote in a comment'          => ["script # it's\nscript <field> 'x'"],
]);

test('similar syntax that keeps ordinary quoting remains usable', function (string $template) {
	$value = escapeshellarg('device value');

	expect(substitute_script_path($template, array('field' => $value)))->toBe(str_replace('<field>', $value, $template));
})->with([
	'subshell'               => ['(script <field>)'],
	'quoted parentheses'     => ['script "((" \'((\' <field>'],
	'ansi-c without a quote' => ["script -F\$'\\t' <field>"],
	'hash inside a word'     => ['script a#b <field>'],
	'trailing comment'       => ['script <field> # note'],
]);

test('ordinary fields after a completed descriptor target remain usable', function (string $template) {
	$value = escapeshellarg('device value');
	expect(substitute_script_path($template, array('field' => $value)))->toBe(str_replace('<field>', $value, $template));
})->with(['script 2>&1 <field>', 'script 2>&1; next <field>', 'script "literal >& text" <field>']);

// Each of these lets the shell read a field again after it has removed the
// field's quotes, or ends a quoted region where the scanner would not.
test('syntax that evaluates a field again is declined', function (string $template) {
	expect(substitute_script_path($template, array('field' => escapeshellarg('device value'), 'raw' => '$')))->toBe('');
})->with([
	'dollar before a field'            => ['script $<field>'],
	'dollar and backslash'             => ['script $\\<field>'],
	'dollar before a removed token'    => ['script $<unused><field>'],
	'dollar from a raw value'          => ['script <raw><field>'],
	'dollar and exact double quotes'   => ['script $"<field>"'],
	'dollar and exact single quotes'   => ["script $'<field>'"],
	'inside dollar quotes'             => ["script $'a\\<field>'"],
	'dollar in a command substitution' => ['script "$(printf %s $<field>)"'],
	'field nested in a target'         => ['script >&$(printf %s <field>)'],
	'variable target'                  => ['name=<field>; script >&$name'],
	'braced variable target'           => ['name=<field>; script 2>& "${name}"'],
	'positional target'                => ['set -- <field>; script <&$1'],
	'backtick target'                  => ['name=<field>; script >&`printf %s $name`'],
	'escape in a target'               => ['script >&2\\\\ <field>'],
	'array subscript'                  => ['name[<field>]=1'],
	'array subscript by name'          => ['key=<field>; name[key]+=1'],
	'compound array subscript'         => ['name=([<field>]=1)'],
	'redirect variable subscript'      => ['key=<field>; script {name[key]}>/dev/null'],
	'arithmetic comparison'            => ['[[ <field> -eq 1 ]] && script'],
	'arithmetic comparison by name'    => ['key=<field>; if [[ key -eq 1 ]]; then script; fi'],
	'process id before a parenthesis'  => ['script "$$(printf %s <field>)"'],
	'quoted backtick in backticks'     => ["script `printf '`x`' <field> '"],
]);

test('complete shell units beside a field remain usable', function (string $template, string $expected) {
	$value = escapeshellarg('device value');

	expect(substitute_script_path($template, array('field' => $value)))->toBe(str_replace('VALUE', $value, $expected));
})->with([
	'escaped close in a substitution' => ['script "$(printf %s \\) <field>)"', 'script "$(printf %s \\) VALUE)"'],
	'process id'                      => ['script "$$" /tmp/$$.<field>', 'script "$$" /tmp/$$.VALUE'],
	'escaped dollar'                  => ['script \\$<field>', 'script \\$VALUE'],
	'single-quoted dollar'            => ["script '$'<field>", "script '$'VALUE"],
	'pipe'                            => ['script <field> | sort | tail -1', 'script VALUE | sort | tail -1'],
	'file redirects'                  => ['script <field> </dev/null >/tmp/out 2>>/tmp/err', 'script VALUE </dev/null >/tmp/out 2>>/tmp/err'],
	'joined descriptors'              => ['script <field> >/dev/null 2>&1', 'script VALUE >/dev/null 2>&1'],
	'closed descriptor'               => ['script <field> 2>&-', 'script VALUE 2>&-'],
	'awk program'                     => ["script <field> | awk '{a[$1]=$2} END {print a[\"x\"]}'", "script VALUE | awk '{a[$1]=$2} END {print a[\"x\"]}'"],
	'sed program'                     => ["script <field> | sed 's/[^0-9]//g'", "script VALUE | sed 's/[^0-9]//g'"],
	'subshell'                        => ['(cd /tmp && script <field>)', '(cd /tmp && script VALUE)'],
	'substitution without a field'    => ['script $(uname -n) "$(date +%s)" <field>', 'script $(uname -n) "$(date +%s)" VALUE'],
	'test command and glob'           => ['[ -n <field> ] && script /tmp/[a-z]*', '[ -n VALUE ] && script /tmp/[a-z]*'],
]);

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

test('commands that can evaluate an earlier field are declined', function (string $template) {
	expect(substitute_script_path($template, ['field' => escapeshellarg('device value')]))->toBe('');
})->with([
	'text behind a brace'         => ["{ script; }# ; alias run=eval\nrun <field>"],
	'calculation behind a brace'  => ["{ script; }# ; ((\nx = <field>\n}# ))"],
	'here-string to source'       => ['. /dev/stdin <<< <field>'],
	'here-string to read'         => ['read NAME <<< <field>'],
	'here-string before the name' => ['<<< <field> read NAME'],
	'here-string to a group'      => ['{ read NAME; script; } <<< "<field>"'],
	'here-string to a subshell'   => ['(read NAME; script) <<< <field>'],
	'here-string to a loop'       => ['while read NAME; do script; done <<< <field>'],
	'here-string to a variable'   => ['$NAME <<< <field>'],
	'calculation'                 => ['script <field>; let _'],
	'number variable'             => ['script <field>; declare -i x=_'],
	'typeset'                     => ['script <field>; typeset -i x=_'],
	'behind an option'            => ['script <field>; command -p let _'],
	'behind builtin'              => ['script <field>; builtin let _'],
	'behind a variable'           => ['script <field>; $NAME let _'],
	'printf that sets a variable' => ['printf "%s%n" <field>'],
	'printf with a modifier'      => ['printf %5ln <field>'],
	'tenth argument as a name'    => ['$10 <field>'],
	'wildcard as a name'          => ['ev?l <field>'],
	'wildcard and a new file'     => ['* > <field>'],
	'wildcard in a test'          => ['[ -? <field> ]'],
]);

test('braces, here-strings and formats that stay text remain usable', function (string $template) {
	$value = escapeshellarg('device value');
	expect(substitute_script_path($template, ['field' => $value]))->toBe(str_replace('<field>', $value, $template));
})->with([
	'curl format'         => ['curl -s -w %{http_code} <field>'],
	'xargs marker'        => ['script <field> | xargs -I{} next {}'],
	'here-string'         => ['bc -l <<< <field>'],
	'group with redirect' => ['{ script <field>; } 2>/dev/null; (script <field>)>/tmp/x'],
	'group in a line'     => ['if script; then { next <field>; }; fi'],
	'command lookup'      => ['command -v next >/dev/null && next <field>'],
	'printf percent'      => ['printf "%s%%\n" <field>'],
	'printf line'         => ['printf "%5.1f\n" <field>'],
]);

test('the output of a command that got a field is declined where the field is', function (string $template) {
	expect(substitute_script_path($template, ['field' => escapeshellarg('device value')]))->toBe('');
})->with([
	'bracket expression as an option' => ['[ -[v] <field> ]'],
	'bracket expression as a format'  => ['printf [-]v <field> x'],
	'eval without a field'            => ["script <field>; eval 'let _'"],
	'trap without a field'            => ["script <field>; trap 'let _' 0"],
	'command text of mapfile'         => ["script <field>; mapfile -C 'let _ #' NAME"],
	'source behind a pipe'            => ['script <field> | . /dev/stdin'],
	'source of a written file'        => ['script <field> > /tmp/x; source /tmp/x'],
	'source of any file'              => ['. /etc/profile; script <field>'],
	'file without a command'          => ['script $(<"<field>")'],
	'file to source'                  => ['. /dev/stdin < <field>'],
	'file to a group'                 => ['{ read NAME; script; } < <field>'],
	'output to source'                => ['. /dev/stdin <<< "$(script <field>)"'],
	'output to read'                  => ['read NAME <<< $(script <field>)'],
	'output to a loop'                => ['while read NAME; do script; done <<< "$(script <field>)"'],
	'output to eval'                  => ['eval "$(script <field>)"'],
	'output to unset'                 => ['unset "$(script <field>)"'],
	'output to set'                   => ['set -- $(script <field>)'],
	'output as a format'              => ['printf "$(script <field>)" x'],
	'output as a variable name'       => ['printf -v "$(script <field>)" x'],
	'output to a test of a variable'  => ['[ -v "$(script <field>)" ]'],
	'unquoted output in a test'       => ['[ $(script <field>) -gt 5 ]'],
	'output as a name'                => ['$(script <field>) x'],
	'output before an equals sign'    => ['$(script <field>)=1'],
	'output behind a reserved word'   => ['if$(script <field>) x'],
	'stored output as a name'         => ['NAME=$(script <field>); $NAME'],
	'stored output as a name, early'  => ['while script; do "$NAME"; NAME=$(script <field>); done'],
	'stored output unquoted in test'  => ['NAME=$(script <field>); [ $NAME -gt 5 ]'],
	'stored output in test -v'        => ['NAME=$(script <field>); test -v "$NAME"'],
	'stored output as a format'       => ['NAME=$(script <field>); printf "$NAME" x'],
	'stored output to unset'          => ['NAME=$(script <field>); unset "$NAME"'],
	'output of a pipe as a name'      => ['script <field> | while read NAME; do $NAME; done'],
	'output of a pipe in a test'      => ['script <field> | while read NAME; do [ $NAME -gt 5 ]; done'],
	'loop value as a name'            => ['for NAME in $(script <field>); do $NAME; done'],
	'last argument as a subscript'    => ['script <field>; [ -v a[_] ]'],
	'quoted subscript'                => ["script <field>; test -v 'a[_]'"],
	'reserved word and a variable'    => ['time$NAME <field>'],
]);

test('the output of a command that got a field remains usable as text', function (string $template) {
	$value = escapeshellarg('device value');
	expect(substitute_script_path($template, ['field' => $value]))->toBe(str_replace('<field>', $value, $template));
})->with([
	'argument'              => ['script -x $(next <field>) "$(next <field>)"'],
	'here-string'           => ['bc -l <<< "$(next <field>) * 8"'],
	'stored and printed'    => ['NAME=$(script <field>); echo $NAME "${NAME%.*}"'],
	'quoted in a test'      => ['[ "$(script <field>)" = "up" ] && echo 1'],
	'stored and compared'   => ['NAME=$(script <field>); if [ "$NAME" -gt 5 ]; then echo 1; fi'],
	'printf argument'       => ['printf "%s\n" "$(script <field>)"'],
	'format with brackets'  => ['printf "[%s] *?" <field>'],
	'loop over output'      => ['for NAME in $(script <field>); do echo $NAME; done'],
	'lines of output'       => ['script <field> | while read NAME REST; do echo "$NAME"; done'],
	'variable without a -v' => ['[ "$NAME" -gt 5 ] && script <field>'],
	'export'                => ['export LANG=C PATH=$PATH:/opt/bin; script <field>'],
]);

test('an expansion is declined where its value would be evaluated', function (string $template) {
	expect(substitute_script_path($template, ['field' => escapeshellarg('device value')]))->toBe('');
})->with([
	'backticks'                    => ['script `next` <field>'],
	'backticks, double-quoted'     => ['script "`next`" <field>'],
	'backticks behind a field'     => ['script <field>; `let _`'],
	'variable as a name'           => ['"$NAME" <field>'],
	'variable in a name'           => ['script <field> | $NAME/bin/next'],
	'output as a name'             => ['script <field> > /tmp/x; "$(cat /tmp/x)"'],
	'output behind a pipe'         => ['script <field> | $(cat)'],
	'variable as a format'         => ['script <field>; printf "$NAME" x'],
	'output as a format'           => ['script <field> > /tmp/x; printf "$(cat /tmp/x)" x'],
	'variable for printf -v'       => ['script <field>; printf -v "$NAME" x'],
	'unquoted variable in a test'  => ['script <field>; [ $NAME -gt 5 ]'],
	'unquoted output in a test'    => ['script <field> > /tmp/x; test $(cat /tmp/x) -gt 5'],
	'unquoted variable in [['      => ['script <field>; [[ -f $NAME ]] && next'],
	'variable for test -v'         => ['script <field>; [ -v "$NAME" ]'],
	'variable for read'            => ['script <field> | read "$NAME"'],
	'variable for set'             => ['script <field>; set -- $NAME'],
	'variable behind an option'    => ['script <field>; command -p $NAME'],
]);

test('an expansion remains usable as text and as a number', function (string $template) {
	$value = escapeshellarg('device value');
	expect(substitute_script_path($template, ['field' => $value]))->toBe(str_replace('<field>', $value, $template));
})->with([
	'exit status'       => ['script <field>; if [ $? -eq 0 ]; then echo $?; fi'],
	'status of output'  => ['NAME=$(script <field>; echo $?); echo $NAME'],
	'quoted in a test'  => ['script <field>; [ "$NAME" -gt "$OTHER" ] && echo 1'],
	'quoted in [['      => ['[[ -f "$NAME" ]] && script <field>'],
	'printf argument'   => ['printf "%s %s" "$NAME" $(script <field>)'],
	'stored and tested' => ['NAME=$(script <field>); [ "$NAME" -gt 5 ] && echo 1'],
	'stored by read'    => ['script <field> | while read NAME REST; do echo "$NAME"; done'],
	'file name'         => ['script <field> > "$NAME"'],
	'export'            => ['export NAME=$NAME:/opt/bin; script <field>'],
]);

// The shell calculates with the value of some variables, and others decide what it runs.
test('a variable with a meaning for the shell takes no unknown value', function (string $template) {
	expect(substitute_script_path($template, ['field' => escapeshellarg('device value')]))->toBe('');
})->with([
	'PATH'                        => ['PATH=$(script <field>) next'],
	'PATH and another variable'   => ['NAME=$(script <field>); PATH=$PATH:$NAME next'],
	'PATH and a similar name'     => ['PATH=/opt:$PATHS script <field>'],
	'PATH in export'              => ['export "PATH=$NAME"; script <field>'],
	'PATH in env'                 => ['env PATH=$(script <field>) next'],
	'appended PATH'               => ['PATH+=:$NAME script <field>'],
	'IFS'                         => ['IFS=$(script <field>); next'],
	'ENV'                         => ['ENV="$NAME" script <field>'],
	'BASH_ENV'                    => ['BASH_ENV="$NAME" script <field>'],
	'BASH_FUNC'                   => ['export BASH_FUNC_next=$NAME; script <field>'],
	'BASH_FUNC in env'            => ['env "BASH_FUNC_next%%=$NAME" script <field>'],
	'BASH_ENV in single quotes'   => ['BASH_ENV=\'$NAME\' script <field>'],
	'loop over BASH_ENV'          => ['for BASH_ENV in $(script <field>); do next; done'],
	'printf into a variable'      => ['script <field>; printf -v RANDOM %s _'],
	'printf with the name joined' => ['script <field>; printf -vRANDOM %s _'],
	'printf with a quoted option' => ['script <field>; printf "-vNAME[_]" x'],
	'printf with quotes inside'   => ['script <field>; printf "-"v"NAME[_]" x'],
	'printf behind a redirect'    => ['script <field>; printf >/dev/null -vOPTIND _'],
	'printf behind command'       => ['script <field>; command printf "-vNAME[_]" x'],
	'printf behind command -p'    => ['script <field>; command -p printf -vHISTCMD _'],
	'printf behind time -p'       => ['script <field>; time -p printf "-vNAME[_]" x'],
	'printf behind builtin'       => ['script <field>; builtin printf -vRANDOM _'],
	'printf with a second -v'     => ['script <field>; printf -v NAME "-vNAME[_]" x'],
	'read into a quoted array'    => ['script <field>; read "-aSECONDS" <<< _'],
	'read behind a joined option' => ['script <field>; read -p_ "NAME[_]" <<< x'],
	'read behind a delimiter'     => ['script <field>; read -d_ "NAME[_]" <<< x'],
	'readonly array'              => ['script <field>; readonly -a SECONDS=_'],
	'wait with the name joined'   => ['script <field>; next & wait -n "-pNAME[_]"'],
	'test of a variable'          => ['script <field>; [ ! -v "NAME[_]" ]'],
	'BASHOPTS'                    => ['BASHOPTS=$NAME script <field>'],
	'SHELLOPTS'                   => ['SHELLOPTS=$NAME script <field>'],
	'PROMPT_COMMAND'              => ['PROMPT_COMMAND=$NAME script <field>'],
	'LD_PRELOAD'                  => ['LD_PRELOAD=$NAME script <field>'],
	'DYLD_INSERT_LIBRARIES'       => ['DYLD_INSERT_LIBRARIES=$NAME script <field>'],
	'PS4'                         => ['script <field>; PS4=x; set -x; next'],
	'RANDOM'                      => ['script <field>; RANDOM=_'],
	'SRANDOM in readonly'         => ['script <field>; readonly SRANDOM=_'],
	'SECONDS in export'           => ['script <field>; export SECONDS=_'],
	'OPTIND'                      => ['OPTIND=$(script <field>)'],
	'HISTCMD behind an option'    => ['script <field>; command -p export HISTCMD=_'],
	'default that is assigned'    => ['script <field> ${OPTIND:=1}'],
	'loop'                        => ['for RANDOM in 1 2; do script <field>; done'],
	'loop over PATH'              => ['for PATH in $(script <field>); do next; done'],
	'read'                        => ['script <field> | while read SECONDS; do next; done'],
	'read of several'             => ['script <field> | { read -r NAME LD_PRELOAD; next; }'],
	'read of a quoted name'       => ['script <field> | { read "PA"TH; next; }'],
	'read into an array'          => ['script <field> | { read -raRANDOM; next; }'],
	'read behind an option'       => ['script <field> | { command -p read PATH; next; }'],
	'getopts'                     => ['getopts ab PATH; script <field>'],
]);

test('a variable with a meaning for the shell takes plain text and its own value', function (string $template) {
	$value = escapeshellarg('device value');
	expect(substitute_script_path($template, ['field' => $value]))->toBe(str_replace('<field>', $value, $template));
})->with([
	'PATH in front'     => ['PATH=/opt/x:$PATH script <field>'],
	'PATH at the end'   => ['PATH="${PATH}:/opt/x"; script <field>'],
	'PATH in export'    => ['export PATH=$PATH:/opt/x LC_ALL=C; script <field>'],
	'library path'      => ['LD_LIBRARY_PATH=/opt/lib:$LD_LIBRARY_PATH script <field>'],
	'plain PATH'        => ['PATH=/bin:/usr/bin script <field>'],
	'locale'            => ['LC_ALL=C LANG=C script <field>'],
	'empty IFS'         => ['script <field> | while IFS= read -r NAME; do echo "$NAME"; done'],
	'IFS and a list'    => ['script <field> | while IFS=: read NAME PATHS; do echo "$NAME"; done'],
	'other variables'   => ['MYPATH=$(script <field>); RANDOM_ID=$MYPATH next "$MYPATH"'],
	'printf'            => ['script <field>; printf -v NAME %s text; printf "%s" -vNAME'],
	'value of a number' => ['script <field> $RANDOM "$SECONDS"'],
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

// The shell reads name[...]= as an array assignment only when the word starts
// with the name. In an option or a URL the same text is an ordinary argument.
test('brackets inside an ordinary word remain usable', function (string $template) {
	$value = escapeshellarg('device value');

	expect(substitute_script_path($template, ['field' => $value]))->toBe(str_replace('<field>', $value, $template));
})->with([
	'url query'            => ['script http://<field>/?a[]=1'],
	'url query with index' => ['script http://<field>/path?x=1.5 http://host/?a[key]=<field>'],
	'long option'          => ['script --x[0]=<field> --y[name]+=<field>'],
	'option and pipe'      => ['script --x[0]=<field>|next'],
	'field in brackets'    => ['script /path[<field>]=1'],
]);

test('brackets that can start an array assignment are declined', function (string $template) {
	expect(substitute_script_path($template, ['field' => escapeshellarg('device value'), 'raw' => 'name']))->toBe('');
})->with([
	'second command'               => ['script http://host/?x=1&name[<field>]=1'],
	'after a separator'            => ['script; name[<field>]=1'],
	'after a pipe'                 => ['script|name[<field>]+=1'],
	'quoted name'                  => ['declare "name"[<field>]=1'],
	'escaped bracket'              => ['declare name\\[<field>]=1'],
	'quoted bracket'               => ['declare name"["<field>]=1'],
	'name from a raw value'        => ['<raw>[<field>]=1'],
	'name after an expansion'      => ['declare $-name[<field>]=1'],
	'brace expansion'              => ['declare {"x"/,name[<field>]=1}'],
	'option text in a subscript'   => ['name[ -x[<field>]]=1'],
	'url text in a subscript'      => ['name[ http://<field>/?a[0]]=1'],
	'text after an escaped blank'  => ['declare name\\[\\ /x[<field>]]=1'],
	'text after a substitution'    => ['declare $(script)/x[<field>]=1'],
	'compound element'             => ['name=(--x [<field>]=1)'],
	'compound element with option' => ['name=([ --x[<field>]]=1)'],
	'redirect subscript'           => ['script {name[ /x[<field>]]}>/dev/null'],
	'non-ASCII name'               => ["n\xE9[<field>]=1"],
]);

// A field is an argument. The shell would run a field in place of a command name,
// and an expansion that is empty leaves that place to the next word.
test('a field in place of a command name is declined', function (string $template) {
	expect(substitute_script_path($template, ['field' => escapeshellarg('device value'), 'raw' => '/opt/cacti']))->toBe('');
})->with([
	'whole template'               => ['<field>'],
	'quoted'                       => ['"<field>" -x'],
	'part of the name'             => ['/opt/<field>/script'],
	'after a separator'            => ['script; <field>'],
	'after a line'                 => ["script\n<field>"],
	'after a pipe'                 => ['script | <field>'],
	'after a condition'            => ['script && <field>'],
	'after an alternative'         => ['script || <field>'],
	'in the background'            => ['script & <field>'],
	'in a subshell'                => ['(<field>)'],
	'after a subshell'             => ['(script) <field>'],
	'in a group'                   => ['{ <field>; }'],
	'in a substitution'            => ['script "$(<field>)"'],
	'after a redirect'             => ['2>/dev/null <field>'],
	'after a redirect file'        => ['>/dev/null <field>'],
	'after an assignment'          => ['LC_ALL=C <field>'],
	'after an appended assignment' => ['A+=b <field>'],
	'in an assignment'             => ['HOST=<field> script'],
	'after a path setting'         => ['<raw>; <field>'],
	'after if'                     => ['if <field>; then script; fi'],
	'after then'                   => ['if script; then <field>; fi'],
	'after do'                     => ['for i in a; do <field>; done'],
	'after !'                      => ['! <field>'],
	'after time'                   => ['time <field>'],
	'after exec'                   => ['exec <field>'],
	'after command'                => ['command <field>'],
	'after an option of command'   => ['command -p <field>'],
	'after a quoted word'          => ['"exec" <field>'],
	'after an escaped word'        => ['ex\\ec <field>'],
	'after a variable'             => ['$NAME <field>'],
	'after a substitution'         => ['$(script) <field>'],
	'after backticks'              => ['`script` <field>'],
	'after both redirected'        => ['script x &>/dev/null <field>'],
	'in a substituted name'        => ['$(next <field>)/bin/script'],
	'after a test'                 => ['[[ -n "" || <field> ]]'],
]);

test('a command of the shell that evaluates its arguments takes no field', function (string $template) {
	expect(substitute_script_path($template, ['field' => escapeshellarg('device value')]))->toBe('');
})->with([
	'eval'                   => ['eval script <field>'],
	'quoted eval'            => ['"eval" <field>'],
	'eval beside a variable' => ['eval$NAME <field>'],
	'source'                 => ['. <field>'],
	'trap'                   => ['trap <field> 0'],
	'let'                    => ['let <field>'],
	'export'                 => ['export NAME=<field>; script'],
	'declare'                => ['declare name[<field>]=1'],
	'read'                   => ['read <field>'],
	'unset'                  => ['unset <field>'],
	'set'                    => ['set -- <field>; $1'],
	'loop list'              => ['for i in <field>; do script $i; done'],
	'test of a variable'     => ['[ -v <field> ] && script'],
	'test with two fields'   => ['[ <field> <field> ] && script'],
	'test after a variable'  => ['test $NAME <field>'],
	'printf format'          => ['printf <field> x'],
	'printf to a variable'   => ['printf -v <field> x'],
	'last argument'          => ['script <field>; $_'],
	'alias'                  => ["alias run=eval\nrun <field>"],
]);

test('the same commands without a field remain usable beside one', function (string $template) {
	$value = escapeshellarg('device value');

	expect(substitute_script_path($template, ['field' => $value]))->toBe(str_replace('<field>', $value, $template));
})->with([
	'export'         => ['export A=/opt/lib:$A B=${B:-/opt}; script <field>'],
	'assignment'     => ['A=$(next <field>) B="x$(next <field>)"; script $A "$B"'],
	'loop'           => ['for i in a b; do script $i <field>; done'],
	'condition'      => ['if [ -r <field> ]; then cat <field>; else echo U; fi'],
	'group'          => ['{ script <field>; next <field>; } | sort'],
	'test'           => ['[ <field> = x ] || printf "%s %s\\n" <field> <field>'],
]);

// Inside $(...) the shells do not agree on what a $, a bracket, a parenthesis or
// a comment does to the text after it.
test('syntax that shells read differently is declined', function (string $template) {
	expect(substitute_script_path($template, ['field' => escapeshellarg('device value'), 'quote' => '/opt/a"b']))->toBe('');
})->with([
	'single $ in a substitution'        => ['script "$(grep foo$ <field>)"'],
	'single $ before a separator'       => ['script "$(next $; next <field>)"'],
	'process id in a substitution'      => ['script $(next /tmp/x.$$ <field>)'],
	'process id before a parenthesis'   => ['script "$$(next <field>)"'],
	'dollar quotes in a substitution'   => ["script \$(next \$'\\t' <field>)"],
	'array in a substitution'           => ['script "$(a=([ ) ]); next <field>)"'],
	'subscript in a substitution'       => ['script "$(a[ ) ]; next <field>)"'],
	'function in a substitution'        => ['script "$(f()case a in a) next <field>;; esac; f)"'],
	'subshell in a substitution'        => ['script "$( (cd /tmp; next <field>) | sort)"'],
	'nested substitution'               => ['script $(next $(other <field>))'],
	'backticks in a substitution'       => ['script $(next `other` <field>)'],
	'line in a substitution'            => ["script \$(next\nother <field>)"],
	'process substitution'              => ['diff <(one <field>) <(two <field>)'],
	'double-quoted $ before a field'    => ['script "$<field>"'],
	'double-quoted $ inside text'       => ['script "a $<field> b"'],
	'double-quoted $ before quoted text' => ['script "x$"<field>'],
	'positional list'                   => ['script "$@" <field>'],
	'argument count'                    => ['script $# <field>'],
	'nested calculation'                => ['script $((24 * (60 + 1))) <field>'],
	'substring'                         => ['script ${NAME:0:8} <field>'],
	'replacement'                       => ['script ${NAME/a/b} <field>'],
	'length'                            => ['script ${#NAME} <field>'],
	'quoted default'                    => ['script "${NAME:-a b}" <field>'],
	'default from a variable'           => ['script ${NAME:-$HOME/b} <field>'],
	'here-document'                     => ["cat <<END\ntext\nEND\nscript <field>"],
	'quoted here-document'              => ["cat <<'END'\ntext\nEND\nscript <field>"],
	'case'                              => ['case <field> in x) script;; esac'],
	'function'                          => ['f() { script <field>; }; f'],
	'function word'                     => ['function f { script <field>; }; f'],
	'comparison in a test'              => ['[[ "$A" == <field> ]] && script'],
	'array element'                     => ['list[12]=x; script <field>'],
	'array list'                        => ['list=(a b); script <field>'],
	'field in a comment'                => ["script <field> # <field>\nnext"],
	'quote in the last comment'         => ["script <field> # it's"],
	'both descriptors to a named file'  => ['script >&/tmp/x <field>'],
	'control character'                 => ["script \x01 <field>"],
	'return inside a line'              => ["script\r <field>"],
	'invalid UTF-8'                     => ["script \xE3<field>"],
	'open quote'                        => ['script <field> "x'],
	'open substitution'                 => ['script $(next <field>'],
	'open subshell'                     => ['(script <field>'],
	'path setting with a quote'         => ['script "<quote>" <field>'],
]);

// Commands that ran in earlier releases and that cannot evaluate a field keep
// running: the field is one argument in them, and no other text is read twice.
test('shell syntax that cannot evaluate a field remains usable', function (string $template, ?string $expected = null) {
	$value    = escapeshellarg('device value');
	$expected = str_replace('VALUE', $value, $expected ?? str_replace('<field>', 'VALUE', $template));

	expect(substitute_script_path($template, ['field' => $value, 'path' => '/opt/my app (x86)']))->toBe($expected);
})->with([
	'error redirect in a substitution'  => ['echo $(script <field> 2>/dev/null)'],
	'quoted substitution with redirect' => ['echo "$(script <field> 2>&1 | tail -1)"', 'echo "$(script VALUE 2>&1 | tail -1)"'],
	'file redirects in a substitution'  => ['echo $(wc -l < /etc/hosts > /tmp/x) $(cat < "<field>")', 'echo $(wc -l < /etc/hosts > /tmp/x) $(cat < VALUE)'],
	'arithmetic on numbers'             => ['script $((24 * 60 + 1)) "$((1 + 2))" <field>'],
	'default value'                     => ['script ${NAME:-/usr/bin:x} ${NAME-x} ${NAME:+yes} <field>'],
	'trimmed value'                     => ['script ${NAME##*/} "${NAME%/}/x" ${NAME%.*} <field>'],
	'text with a $'                     => ["script //<field>/C\$ -x \"^<field>\$\" \"^a\$|b\" <field>\$", "script //VALUE/C\$ -x \"^\"VALUE\"\$\" \"^a\$|b\" VALUE\$"],
	'word list'                         => ['script {a,b} {} *.log ~/x <field>'],
	'element in an argument'            => ['script -d name[0]=<field> -d name[]=<field>'],
	'file test'                         => ['[[ -f /tmp/x ]] && script <field>'],
	'redirect of both to a file'        => ['script <field> &>/dev/null; next <field> &>>/tmp/x'],
	'descriptors'                       => ['exec 3<>/tmp/x; script <field> >&3; next <&3'],
	'comment after a command'           => ["script <field> # note\nnext <field>"],
	'last line end'                     => ["script <field>\r\n"],
	'path setting'                      => ['"<path>/bin/script" <field>', '"/opt/my app (x86)/bin/script" VALUE'],
	'line continuation'                 => ["script \\\n -x \\\n\t<field>", "script  -x \tVALUE"],
	'quoted line continuation'          => ["script \"a \\\nb\" <field>", 'script "a b" VALUE'],
	'comment before a command'          => ["# note, for (all) hosts\nscript <field>"],
	'input from a named file'           => ['wc -l <<field>', 'wc -l <VALUE'],
	'here-string'                       => ['script <<< "<field> * 8"', 'script <<< ""VALUE" * 8"'],
	'process id before a field'         => ['script /tmp/x$$<field> $$"<field>"', 'script /tmp/x$$VALUE $$VALUE'],
]);

test('shell syntax that can evaluate a field stays declined', function (string $template) {
	expect(substitute_script_path($template, ['field' => escapeshellarg('device value')]))->toBe('');
})->with([
	'field in arithmetic'              => ['script $((<field> + 1))'],
	'name in arithmetic'               => ['name=<field>; script $((name + 1))'],
	'variable in arithmetic'           => ['name=<field>; script $(($name + 1))'],
	'substitution in arithmetic'       => ['script $(($(cat <field>) * 8))'],
	'field in a default'               => ['script ${NAME:-<field>}'],
	'substitution in a default'        => ['script ${NAME:-$(script <field>)}'],
	'quote in a default'               => ['script ${NAME:-\'} <field> \'}'],
	'offset by name'                   => ['name=<field>; script ${HOME:name}'],
	'offset after a blank'             => ['name=<field>; script ${HOME: name}'],
	'indirect name'                    => ['name=<field>; script ${!name}'],
	'prompt expansion'                 => ['name=<field>; script ${name@P}'],
	'subscript in an expansion'        => ['name=<field>; script ${HOME[name]}'],
	'field in backticks in a group'    => ['script `(next <field>)`'],
	'continuation inside a word'       => ["script \$\\\n(<field>)"],
	'continuation after an operator'   => ["script >\\\n& <field>"],
	'continuation with a return'       => ["script \\\r\n <field>"],
	'comment in a substitution'        => ["script \$(next # )\n <field>)"],
	'comment after a continuation'     => ["script \$(next \\\n# )\n <field>)"],
	'case in a substitution'           => ['script "$(case x in x) next <field>;; esac)"'],
	'case in a group'                  => ['script "$( (case x in x) next <field>;; esac) )"'],
	'arithmetic command in a group'    => ['script $( ((<field>)) )'],
	'here-string before a parenthesis' => ["script <<<(next)\nscript <field>"],
	'field as a here-document mark'    => ["cat <<<field>\ntext\n"],
	'field in a here-document'         => ["cat <<END\n<field>\nEND"],
	'substitution in a here-document'  => ["cat <<END\n\$(next '\nEND\n) <field> '"],
	'expression in a here-document'    => ["cat <<END\n\${A:-'}\nEND\nscript <field> '"],
	'field after a here-document mark' => ["cat <<END <field>\ntext\nEND"],
	'here-document without an end'     => ["cat <<END\ntext\nscript <field>"],
	'here-document in a substitution'  => ["script \$(cat <<END\n)\nEND\n<field>)"],
	'here-document in a comment'       => ["# <<END\nit's\nEND\nscript <field> '"],
	'indented here-document'           => ["cat <<-END\n\tEND\nscript <field>"],
	'numeric test'                     => ['name=<field>; [[ 1 == 1 && name -eq 1 ]]'],
	'numeric test after quoted text'   => ['name=<field>; [[ "]] " == x || name -eq 1 ]]'],
	'test for a set element'           => ['name=<field>; [[ -v name ]]'],
	'pattern test'                     => ['[[ <field> =~ a ]]'],
	'three process signs'              => ['script $$$<field>'],
	'process id in a substitution'     => ['script "$(next $$<field>)"'],
	'process id in a substitute file'  => ['script <(next $$"<field>")'],
	'element with two brackets'        => ['list=(a [1][=<field>)'],
	'first element with two brackets'  => ['list=([b][c=<field>)'],
	'nested number'                    => ['name[list[0]]=<field>; key=<field>; name[key]=1'],
]);
