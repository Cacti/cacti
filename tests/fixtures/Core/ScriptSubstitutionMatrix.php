<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$coverage = getenv('CACTI_COVERAGE_FILE');

if ($coverage !== false && $coverage !== '') {
	if (!function_exists('xdebug_start_code_coverage')) {
		throw new RuntimeException('Xdebug coverage is required when CACTI_COVERAGE_FILE is set');
	}
	xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE | XDEBUG_CC_BRANCH_CHECK);
}

define('CACTI_SERVER_OS', 'unix');
$config = ['cacti_server_os' => 'unix'];
require_once dirname(__DIR__, 3) . '/lib/functions.php';

$check = static function ($actual, $expected, string $case) : void {
	if ($actual !== $expected) {
		throw new RuntimeException('Substitution failed: ' . $case);
	}
};

// Cover parser boundaries independently of the shell: malformed placeholders
// remain literal, unknown ones are removed, raw paths retain quoting, values are
// single-pass.
$cases = [
	['', [], ''],
	['plain', [], 'plain'],
	['<unknown>', [], ''],
	['"<unknown>"', [], '""'],
	['<bad-name>', [], '<bad-name>'],
	['<unterminated', [], '<unterminated'],
	['<0_>', ['0_' => 'ok'], 'ok'],
	['<a><b>', ['a' => '<b>', 'b' => 'safe'], '<b>safe'],
	['"<path>"', ['path' => '/space path/php'], '"/space path/php"'],
	['<path>/script.php', ['path' => '/space path'], '/space path/script.php'],
	['<a>', ['a' => ''], ''],
	['<a>', ['a' => "'"], "'"],
	['<a>', ['a' => "'raw"], "'raw"],
	['<a>', ['a' => '"raw'], '"raw'],
	['<a>', ['a' => 'raw"'], 'raw"'],
	['\\', [], '\\'],
	['"\\', [], '"\\'],
	['"\\x"', [], '"\\x"'],
	['\\x', [], '\\x'],
	['\\"', [], '\\"'],
	["\\'", [], "\\'"],
	['"\\\'"', [], '"\\\'"'],
	["'a'", [], "'a'"],
	['"a"', [], '"a"'],
	['x <a>', ['a' => '"safe"'], 'x "safe"'],
	['<a>', ['a' => '"safe"'], ''],
	// command-substitution, backtick and escaped-dollar/backtick template shapes:
	// the scanner parses $(...) and backticks as nested contexts with their own
	// quoting and treats \$ / \` as escaped, so a self-quoting value stays literal
	['x "$(printf %s <field>)"', ['field' => "'p'"], 'x "$(printf %s \'p\')"'],
	['x $(printf %s <field>)', ['field' => "'p'"], 'x $(printf %s \'p\')'],
	['"`printf %s <field>`"', ['field' => "'p'"], ''],
	['`printf %s <field>`', ['field' => "'p'"], ''],
	['`printf %s <field>`', ['field' => 'configured-path'], '`printf %s configured-path`'],
	['cat <<EOF' . "\n<field>\nEOF", ['field' => "'p'"], ''],
	['cat <' . "\\\n" . '<EOF' . "\n<field>\nEOF", ['field' => "'p'"], ''],
	['"${name:-<field>}"', ['field' => "'p'"], ''],
	['${name#<field>}', ['field' => "'p'"], ''],
	['$' . "\\\n" . '{name:-<field>}', ['field' => "'p'"], ''],
	['"prefix' . "\\\r\n" . '<field>"', ['field' => "'p'"], ''],
	['"${HOME}" <field>', ['field' => "'p'"], '"${HOME}" \'p\''],
	['"<<" <field>', ['field' => "'p'"], '"<<" \'p\''],
	['x "\\$(<field>)"', ['field' => "'p'"], 'x "\\$("\'p\'")"'],
	['x "\\`<field>"', ['field' => "'p'"], 'x "\\`"\'p\'""'],
	['x \\$<field>', ['field' => "'p'"], 'x \\$\'p\''],
	['x \\`<field>', ['field' => "'p'"], 'x \\`\'p\''],
	// A substitution of plain commands keeps the field in its own quotes or rejects the template.
	['"$( (true); printf %s <field>)"', ['field' => "'p'"], ''],
	['"$( ((true)); printf %s <field>)"', ['field' => "'p'"], ''],
	['"$(case x in x) printf %s <field>;; esac)"', ['field' => "'p'"], ''],
	['x "$(printf %s <field>; true)"', ['field' => "'p'"], 'x "$(printf %s \'p\'; true)"'],
	['"$(printf %s <field> # )\n)"', ['field' => "'p'"], ''],
	['"$(cat <<EOF\n<field>\nEOF\n)"', ['field' => "'p'"], ''],
	['"`(true); printf %s <field>`"', ['field' => "'p'"], ''],
	['"$((1 + <field>))"', ['field' => "'p'"], ''],
	// A field right after a nested substitution is not an exact wrap of the
	// outer quote; its closing ) or backtick and that quote must survive.
	['x "$(printf x)<field>"', ['field' => "'p'"], 'x "$(printf x)"\'p\'""'],
	['x "`printf x`<field>"', ['field' => "'p'"], 'x "`printf x`"\'p\'""'],
	['"$(printf x)<path>"', ['path' => '/space path'], '"$(printf x)/space path"'],
	// Grouping, redirection and plain ${...} operators cannot evaluate a field.
	['x $(cmd 2>/dev/null) <field>', ['field' => "'p'"], 'x $(cmd 2>/dev/null) \'p\''],
	['cmd ${FOO:-x} <field>', ['field' => "'p'"], 'cmd ${FOO:-x} \'p\''],
	['cmd $((1+2)) <field>', ['field' => "'p'"], 'cmd $((1+2)) \'p\''],
	// Placeholders without a value are removed before the template is judged.
	['x a\\<gone> "<field>"', ['field' => "'p'"], 'x a\\ \'p\''],
	['a ><gone>& <field>', ['field' => "'p'"], ''],
	['a "$<empty>[<field>]"', ['field' => "'p'", 'empty' => ''], ''],
	// The word after >& or <& takes no field, whatever form that word has.
	['a >& <field>', ['field' => "'p'"], ''],
	['a >&"<field>"', ['field' => "'p'"], ''],
	['a >&${x}<field>', ['field' => "'p'"], ''],
	['a >&$(b)<field>', ['field' => "'p'"], ''],
	['a >&`b`<field>', ['field' => "'p'"], ''],
	['a >&2\\ <field>', ['field' => "'p'"], ''],
	['a >&2>(b)<field>', ['field' => "'p'"], ''],
	['a 2>&1 <field>', ['field' => "'p'"], 'a 2>&1 \'p\''],
	['a 2>&1;b <field>', ['field' => "'p'"], 'a 2>&1;b \'p\''],
	// Dollar quoting may hold no field and no escaped quote.
	['a $<field>', ['field' => "'p'"], ''],
	['a $"<field>"', ['field' => "'p'"], ''],
	['a $\'<field>\'', ['field' => "'p'"], ''],
	['a $\'\\t\' <field>', ['field' => "'p'"], 'a $\'\\t\' \'p\''],
	['((<field>))', ['field' => "'p'"], ''],
	// Other text the shell would read again or bound differently.
	['a[<field>]=1', ['field' => "'p'"], ''],
	['[[ <field> -eq 1 ]]', ['field' => "'p'"], ''],
	['a {b[<field>]}>c', ['field' => "'p'"], ''],
	['a "$$(b <field>)"', ['field' => "'p'"], ''],
	['a "$$" <field>', ['field' => "'p'"], 'a "$$" \'p\''],
	['a `b \'`c`\' <field>', ['field' => "'p'"], ''],
	['x "$(a \\) <field>)"', ['field' => "'p'"], 'x "$(a \\) \'p\')"'],
];

foreach ($cases as $index => [$template, $values, $expected]) {
	$check(substitute_script_path($template, $values), $expected, 'parser ' . $index);
}

$directory = sys_get_temp_dir() . '/cacti-shell-matrix-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
$marker   = $directory . '/executed';
$payloads = ['', '0', 'hello world', "single'quote", '"double"', 'line' . "\n" . 'break', 'a\\b', '<other>',
	'$(touch ' . escapeshellarg($marker) . ')', '`touch ' . escapeshellarg($marker) . '`',
	'; touch ' . escapeshellarg($marker) . '; #', '${HOME}', '* ? [abc]', 'é 日本語'];
$count = count($cases);

$run_shell = function ($command, $expected, $label) use ($check, $marker) {
	$pipes   = [];
	$process = proc_open(['sh', '-c', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	if (!is_resource($process)) {
		throw new RuntimeException('Cannot start POSIX shell');
	}
	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$status = proc_close($process);
	$check([$status, $stdout, $stderr], [0, $expected, ''], $label);
	$check(file_exists($marker), false, 'execution sentinel');
};

try {
	foreach ($payloads as $value) {
		foreach (['', "'", '"'] as $quote) {
			foreach (['exact', 'prefix', 'suffix', 'embedded', 'adjacent'] as $shape) {
				for ($slashes = 0; $slashes <= 5; $slashes++) {
					$prefix   = in_array($shape, ['prefix', 'embedded'], true) ? 'prefix' : '';
					$suffix   = in_array($shape, ['suffix', 'embedded'], true) ? 'suffix' : '';
					$template = $quote . $prefix . str_repeat('\\', $slashes) . '<field>' . ($shape === 'adjacent' ? '<other>' : '') . $suffix . $quote;
					$escaped  = $value === '' ? escapeshellarg($value) : cacti_escapeshellarg($value);
					$command  = substitute_script_path('printf %s ' . $template, ['field' => $escaped, 'other' => cacti_escapeshellarg('other')]);
					$expected = $prefix . str_repeat('\\', $quote === "'" ? $slashes : intdiv($slashes, 2)) . str_replace(["\r", "\n"], '', $value) . ($shape === 'adjacent' ? 'other' : '') . $suffix;
					$run_shell($command, $expected, 'shell ' . $count);
					$count++;
				}
			}
		}
	}

	foreach ($payloads as $value) {
		foreach (['"$(printf x)<field>"', '"`printf x`<field>"'] as $template) {
			$escaped  = $value === '' ? escapeshellarg($value) : cacti_escapeshellarg($value);
			$command  = substitute_script_path('printf %s ' . $template, ['field' => $escaped]);
			$expected = 'x' . str_replace(["\r", "\n"], '', $value);
			$run_shell($command, $expected, 'nested ' . $count);
			$count++;
		}
	}
} finally {
	if (file_exists($marker)) {
		unlink($marker);
	}
	rmdir($directory);

	if ($coverage !== false && $coverage !== '') {
		file_put_contents($coverage, json_encode(xdebug_get_code_coverage(), JSON_THROW_ON_ERROR));
		xdebug_stop_code_coverage();
	}
}

print json_encode(['passed' => $count], JSON_THROW_ON_ERROR) . "\n";
