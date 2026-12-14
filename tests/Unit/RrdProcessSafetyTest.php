<?php
declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

require_once dirname(__DIR__) . '/Helpers/UnitStubs.php';

foreach ([
	'RRDTOOL_OUTPUT_NULL'          => 0,
	'RRDTOOL_OUTPUT_STDOUT'        => 1,
	'RRDTOOL_OUTPUT_STDERR'        => 2,
	'RRDTOOL_OUTPUT_GRAPH_DATA'    => 3,
	'RRDTOOL_OUTPUT_BOOLEAN'       => 4,
	'RRDTOOL_OUTPUT_RETURN_STDERR' => 5
] as $constant => $value) {
	if (!defined($constant)) {
		define($constant, $value);
	}
}

require_once CACTI_PATH_LIBRARY . '/rrd.php';

test('stdin commands convert shell quoted arguments without losing apostrophes', function () {
	$path     = "/tmp/device's metrics.rrd";
	$prepared = rrdtool_prepare_stdin_command('info ' . escapeshellarg($path));

	expect($prepared)->toBe('info "/tmp/device\'s metrics.rrd"');
});

test('RRDtool control codes survive the conversion to a quoted token', function () {
	// Cacti escapes ':' in legend text because ':' separates RRDtool fields.
	// Escaping the backslash too left the legend ending in a dangling control
	// code and RRDtool refused every graph that carried one.
	$legend = '  IO Wait\\:';

	expect(rrdtool_prepare_stdin_command('graph - COMMENT:' . escapeshellarg($legend)))
		->toBe('graph - COMMENT:"  IO Wait\\:"')
		->and(rrdtool_prepare_stdin_command('graph - COMMENT:' . escapeshellarg('Average\\: %8.2lf\\n')))
		->toBe('graph - COMMENT:"Average\\: %8.2lf\\n"');
});

test('an embedded double quote is written the way RRDtool reads it', function () {
	// RRDtool has no backslash escape, so \" would end the token early.  It
	// joins adjacent quoted pieces, so the quote is closed, '"' added and the
	// quote reopened.
	expect(rrdtool_prepare_stdin_command('graph - COMMENT:' . escapeshellarg('say "hi"')))
		->toBe('graph - COMMENT:"say "\'"\'"hi"\'"\'""')
		->and(rrdtool_prepare_stdin_command('graph - COMMENT:' . escapeshellarg('x" -w 177 -t "')))
		->toBe('graph - COMMENT:"x"\'"\'" -w 177 -t "\'"\'""');
});

test('backslashes keep their literal form, including before a quote or at the end', function () {
	expect(rrdtool_prepare_stdin_command('graph - COMMENT:' . escapeshellarg('ends with\\')))
		->toBe('graph - COMMENT:"ends with\\"')
		->and(rrdtool_prepare_stdin_command('graph - COMMENT:' . escapeshellarg('path\\"x')))
		->toBe('graph - COMMENT:"path\\"\'"\'"x"');
});

test('array commands leave the operation unquoted and quote only arguments', function () {
	expect(rrdtool_build_command(['info', "/tmp/device's metrics.rrd"]))
		->toBe("info '/tmp/device'\\''s metrics.rrd'")
		->and(rrdtool_build_command(['pwd']))->toBe('pwd');
});

test('array commands reject an absent or non-string operation', function () {
	expect(rrdtool_build_command([]))->toBeFalse()
		->and(rrdtool_build_command([42, 'file']))->toBeFalse()
		->and(__rrd_execute([], false))->toBeFalse();
});

test('machine-readable numeric commands launch RRDtool with an English locale', function () {
	expect(rrdtool_command_language('fetch file AVERAGE'))->toBe('en')
		->and(rrdtool_command_language(' INFO file'))->toBe('en')
		->and(rrdtool_command_language('xport DEF:value=file:value:AVERAGE'))->toBe('en')
		->and(rrdtool_command_language('graph -'))->toBeFalse();
});

test('stdin commands reject unapproved operations and malformed framing', function (string $command) {
	expect(rrdtool_prepare_stdin_command($command))->toBeFalse();
})->with([
	'empty'          => '',
	'unknown verb'   => 'execute something',
	'newline'        => "info /tmp/file\nquit",
	'carriage return'=> "info /tmp/file\rquit",
	'null byte'      => "info /tmp/file\0quit",
	'unclosed quote' => "info '/tmp/file",
	'oversize'       => 'info ' . str_repeat('a', RRDTOOL_MAX_COMMAND_BYTES)
]);

test('stdin command allowlist includes every local RRDtool operation used by Cacti', function (string $command) {
	expect(rrdtool_prepare_stdin_command($command))->toBe($command);
})->with([
	'create'      => 'create file',
	'update'      => 'update file N:1',
	'updatev'     => 'updatev file N:1',
	'graph'       => 'graph -',
	'graphv'      => 'graphv -',
	'dump'        => 'dump file',
	'restore'     => 'restore source target',
	'last'        => 'last file',
	'lastupdate'  => 'lastupdate file',
	'first'       => 'first file',
	'info'        => 'info file',
	'list'        => 'list .',
	'fetch'       => 'fetch file AVERAGE',
	'tune'        => 'tune file',
	'resize'      => 'resize file RRA GROW 1',
	'xport'       => 'xport DEF:value=file:value:AVERAGE',
	'flushcached' => 'flushcached file',
	'ls'          => 'ls',
	'cd'          => 'cd path',
	'mkdir'       => 'mkdir path',
	'pwd'         => 'pwd'
]);

test('process result formatting preserves success output and fails closed', function () {
	$success = ['success' => true, 'output' => 'payload', 'error' => ''];
	$failure = ['success' => false, 'output' => '', 'error' => 'rejected'];

	expect(rrdtool_format_result($success, RRDTOOL_OUTPUT_NULL))->toBeTrue()
		->and(rrdtool_format_result($success, RRDTOOL_OUTPUT_BOOLEAN))->toBeTrue()
		->and(rrdtool_format_result($success, RRDTOOL_OUTPUT_STDOUT))->toBe('payload')
		->and(rrdtool_format_result($success, RRDTOOL_OUTPUT_GRAPH_DATA))->toBe('payload')
		->and(rrdtool_format_result($success, RRDTOOL_OUTPUT_RETURN_STDERR))->toBe('payload')
		->and(rrdtool_format_result($success, 999))->toBeFalse()
		->and(rrdtool_format_result($failure, RRDTOOL_OUTPUT_NULL))->toBeFalse()
		->and(rrdtool_format_result($failure, RRDTOOL_OUTPUT_BOOLEAN))->toBeFalse()
		->and(rrdtool_format_result($failure, RRDTOOL_OUTPUT_STDOUT))->toBeFalse()
		->and(rrdtool_format_result($failure, RRDTOOL_OUTPUT_RETURN_STDERR))->toBe('rejected');
});

test('process stderr formatting identifies image output and prints diagnostics', function () {
	ob_start();
	$plain = rrdtool_format_result(
		['success' => true, 'output' => 'plain', 'error' => 'warning'],
		RRDTOOL_OUTPUT_STDERR
	);
	$printed = ob_get_clean();

	ob_start();
	$failed = rrdtool_format_result(
		['success' => false, 'output' => '', 'error' => 'rejected'],
		RRDTOOL_OUTPUT_STDERR
	);
	$failureOutput = ob_get_clean();

	expect(rrdtool_format_result(['success' => true, 'output' => "\x89PNGdata", 'error' => ''], RRDTOOL_OUTPUT_STDERR))->toBe('OK')
		->and(rrdtool_format_result(['success' => true, 'output' => '<?xml version="1.0"?>', 'error' => ''], RRDTOOL_OUTPUT_STDERR))->toBe('SVG/XML Output OK')
		->and($plain)->toBeTrue()
		->and($printed)->toBe('warning')
		->and($failed)->toBeFalse()
		->and($failureOutput)->toBe('rejected');
});

test('process handle and complete write helpers reject invalid streams', function () {
	$result = rrdtool_process_command((object) [], 'info file');

	expect(rrdtool_is_process(null))->toBeFalse()
		->and(rrdtool_is_process((object) []))->toBeFalse()
		->and(rrdtool_write_all(null, 'data'))->toBeFalse()
		->and($result['success'])->toBeFalse()
		->and($result['error'])->toContain('unavailable');
});

test('a died process is relaunched so the rest of the run still writes', function () {
	$binary = trim((string) shell_exec('command -v rrdtool'));

	if ($binary === '') {
		test()->markTestSkipped('rrdtool is not installed');
	}

	set_config_option('path_rrdtool', $binary);

	$process = __rrd_init(false);

	expect(rrdtool_is_process($process))->toBeTrue();

	// Kill it the way a crash would, then confirm a command still succeeds.
	proc_terminate($process->process);
	$process->alive = false;

	$result = rrdtool_process_command($process, 'pwd');

	expect($process->alive)->toBeTrue()
		->and($process->restarts)->toBe(1)
		->and($result['success'])->toBeTrue();

	rrd_close($process);
});

test('process relaunches are bounded so a persistently failing binary cannot spin', function () {
	$process = (object) [
		'process'        => null,
		'stdin'          => null,
		'stdout'         => null,
		'stderr'         => null,
		'alive'          => false,
		'restarts'       => RRDTOOL_MAX_RESTARTS,
		'output_to_term' => false
	];

	expect(rrdtool_process_restart($process))->toBeFalse();
});

test('a handle that is not an RRDtool process is never relaunched', function () {
	expect(rrdtool_process_restart((object) ['alive' => false]))->toBeFalse();
});

test('a reply ends only at a newline-terminated status line on every platform', function (string $stdout, ?array $expected) {
	expect(rrdtool_reply_status($stdout))->toBe($expected);
})->with([
	'getrusage status after text'          => ["1700000060\nOK u:0.00 s:0.00 r:0.00\n", ['OK u:0.00 s:0.00 r:0.00', 11]],
	'bare Windows status after text'       => ["1700000060\nOK\n", ['OK', 11]],
	'bare status with no output'           => ["OK\n", ['OK', 0]],
	'CRLF terminated status'               => ["1700000060\r\nOK\r\n", ['OK', 12]],
	'getrusage status after a PNG'         => ["\x89PNG\nIEND\xaeB`\x82OK u:0.01 s:0.00 r:0.02\n", ['OK u:0.01 s:0.00 r:0.02', 13]],
	'bare Windows status after a PNG'      => ["\x89PNG\nIEND\xaeB`\x82OK\n", ['OK', 13]],
	'error in place of output'             => ["ERROR: opening 'x.rrd': No such file\n", ["ERROR: opening 'x.rrd': No such file", 0]],
	'error after earlier lines'            => ["line\nERROR: bad\r\n", ['ERROR: bad', 5]],
	'PRINT text ending in OK'              => ["PRINT:BOOK\n", null],
	'PRINT text paused before its newline' => ['PRINT:BOOK', null],
	'image bytes spelling OK'              => ["\x89PNG\x01OK", null],
	'status line not yet terminated'       => ["1700000060\nOK u:0.00 s:0.00", null],
	'ERROR inside a line'                  => ["PRINT:no ERROR: here\n", null],
	'nothing read yet'                     => ['', null],
]);

// Native Windows RRDtool sets stdout to binary mode, so LF is expected, but a
// build or wrapper that leaves stdout in text mode writes CRLF instead.
test('Windows-shaped replies end only at their complete status line', function (string $stdout, ?array $expected) {
	expect(rrdtool_reply_status($stdout))->toBe($expected);
})->with([
	'CRLF getrusage status after CRLF text' => ["1700000060\r\nOK u:0.00 s:0.00 r:0.00\r\n", ['OK u:0.00 s:0.00 r:0.00', 12]],
	'bare status with CRLF and no output'   => ["OK\r\n", ['OK', 0]],
	'CRLF status after a PNG'               => ["\x89PNG\r\n\x1a\nIEND\xaeB`\x82OK\r\n", ['OK', 16]],
	'error with a drive path and CRLF'      => ["ERROR: opening 'C:/rra/x.rrd': No such file or directory\r\n", ["ERROR: opening 'C:/rra/x.rrd': No such file or directory", 0]],
	'error after CRLF text'                 => ["1700000060\r\nERROR: bad\r\n", ['ERROR: bad', 12]],
	'status read up to its CR'              => ["1700000060\r\nOK\r", null],
	'getrusage status read up to its CR'    => ["OK u:0.00 s:0.00 r:0.00\r", null],
	'error read up to its CR'               => ["ERROR: bad\r", null],
	'status with no newline yet'            => ['OK', null],
	'text then status with no newline yet'  => ["1700000060\r\nOK", null],
	'PRINT text ending in OK with CRLF'     => ["PRINT:BOOK\r\n", null],
]);

// Status line shapes that sit one byte inside or outside the accepted character
// classes: only printable ASCII ends a line of PRINT text, so only a byte
// outside 0x20-0x7E may sit directly before the OK of an image reply.
test('the status line character classes stop at their exact boundaries', function (string $stdout, ?array $expected) {
	expect(rrdtool_reply_status($stdout))->toBe($expected);
})->with([
	'control byte before OK'          => ["\x1FOK\n", ['OK', 1]],
	'DEL before OK'                   => ["\x7FOK\n", ['OK', 1]],
	'space before OK'                 => ["A OK\n", null],
	'tilde before OK'                 => ["~OK\n", null],
	'closing brace before OK'         => ["}OK\n", null],
	'hyphen before OK'                => ["-OK\n", null],
	'lowercase ok'                    => ["ok\n", null],
	'usage tail without its colon'    => ["OK u0.00\n", null],
	'usage tail with a control byte'  => ["OK u:\x1F\n", null],
	'usage tail with DEL'             => ["OK u:\x7F\n", null],
	'usage tail with a high byte'     => ["OK u:\x89\n", null],
	'usage tail ending in a tilde'    => ["OK u:~\n", ['OK u:~', 0]],
	'usage tail that is empty'        => ["OK u:\n", ['OK u:', 0]],
	'ERROR without its colon'         => ["ERROR bad\n", null],
	'ERROR with an empty message'     => ["ERROR:\n", ['ERROR:', 0]],
	'ERROR with no space after colon' => ["ERROR:x\n", ['ERROR:x', 0]],
	'ERROR with a UTF-8 message'      => ["ERROR: caf\xC3\xA9.rrd\n", ["ERROR: caf\xC3\xA9.rrd", 0]],
	'two carriage returns'            => ["OK\r\r\n", null],
	'a blank line after the status'   => ["OK\n\n", null],
	'a blank CRLF line after status'  => ["1700000060\nOK\r\n\r\n", null],
]);

// PRINT text may also hold tabs and UTF-8 characters, so neither may sit directly
// before an OK. A PNG ends in its fixed IEND checksum, whose last byte 0x82 is a
// UTF-8 continuation byte that does not complete a character.
test('a tab or a complete UTF-8 character before OK is PRINT text, not a status', function (string $stdout, ?array $expected) {
	expect(rrdtool_reply_status($stdout))->toBe($expected);
})->with([
	'tab before OK'                    => ["1.000000\tOK\n", null],
	'tab before a getrusage status'    => ["1.000000\tOK u:0.00 s:0.00 r:0.00\n", null],
	'two-byte UTF-8 letter before OK'  => ["caf\xC3\xA9OK\n", null],
	'three-byte UTF-8 sign before OK'  => ["1.00 \xE2\x82\xACOK\n", null],
	'four-byte UTF-8 symbol before OK' => ["\xF0\x9F\x98\x80OK\n", null],
	'PNG checksum before OK'           => ["IEND\xaeB`\x82OK\n", ['OK', 8]],
	'continuation byte after a letter' => ["\xC3\xA9\x82OK\n", ['OK', 3]],
	'lead byte with no continuation'   => ["\xC3OK\n", ['OK', 1]],
	'status after a UTF-8 PRINT line'  => ["caf\xC3\xA9\nOK u:0.00 s:0.00 r:0.00\n", ['OK u:0.00 s:0.00 r:0.00', 6]],
]);

test('a Windows-shaped reply split at any byte is complete only at its last byte', function (string $reply, array $expected) {
	// A Windows pipe read returns only what PeekNamedPipe reports as available,
	// so a reply can arrive cut at any byte.
	for ($length = 0; $length < strlen($reply); $length++) {
		expect(rrdtool_reply_status(substr($reply, 0, $length)))->toBeNull();
	}

	expect(rrdtool_reply_status($reply))->toBe($expected);
})->with([
	'text and bare status'     => ["1700000060\nOK\n", ['OK', 11]],
	'CRLF text and status'     => ["1700000060\r\nOK\r\n", ['OK', 12]],
	'PNG and bare status'      => ["\x89PNG\r\n\x1a\nIEND\xaeB`\x82OK\n", ['OK', 16]],
	'CRLF error'               => ["ERROR: opening 'C:/rra/x.rrd': No such file or directory\r\n", ["ERROR: opening 'C:/rra/x.rrd': No such file or directory", 0]],
	'PRINT text then status'   => ["PRINT:BOOK\nOK u:0.01 s:0.00 r:0.02\n", ['OK u:0.01 s:0.00 r:0.02', 11]],
]);

/**
 * Launch a PHP RRDtool double the way __rrd_init() launches RRDtool.
 *
 * The double is a PHP script rather than a shell script so the same test runs
 * on Windows, where proc_open() pipes behave differently from POSIX pipes.
 *
 * @param string $script PHP source of the double
 *
 * @return array{0: object, 1: string} The process handle and the script path
 */
function rrd_php_reply_double(string $script) : array {
	$path  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cacti-rrd-double-' . bin2hex(random_bytes(6)) . '.php';
	$pipes = [];

	file_put_contents($path, $script);

	$handle = proc_open([PHP_BINARY, '-n', $path], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);

	stream_set_blocking($pipes[1], false);
	stream_set_blocking($pipes[2], false);

	return [(object) [
		'process'        => $handle,
		'stdin'          => $pipes[0],
		'stdout'         => $pipes[1],
		'stderr'         => $pipes[2],
		'alive'          => true,
		'restarts'       => 0,
		'output_to_term' => false
	], $path];
}

test('Windows-shaped replies split across pipe writes stay in step', function () {
	// Like native Windows RRDtool: a bare OK status, nothing on stderr, and
	// replies flushed in pieces that cut the status line before its newline.
	[$process, $script] = rrd_php_reply_double(<<<'PHP'
<?php
function send(string $bytes, bool $pause = false) : void {
	fwrite(STDOUT, $bytes);
	fflush(STDOUT);

	if ($pause) {
		usleep(300000);
	}
}

while (($line = fgets(STDIN)) !== false) {
	switch (strtok(trim($line), ' ')) {
		case 'last':
			send("1700000060\r\nOK\r", true);
			send("\n");

			break;
		case 'graph':
			send("\x89PNG\r\n\x1a\nIEND\xaeB`\x82O", true);
			send("K\n");

			break;
		case 'info':
			send("filename = \"C:/rra/x.rrd\"\nOK", true);
			send("\n");

			break;
		default:
			send('ERR', true);
			send("OR: opening 'C:/rra/x.rrd': No such file or directory\r\n");
	}
}
PHP);

	try {
		$started = microtime(true);
		$last    = rrdtool_process_command($process, 'last x.rrd', 10.0);
		$graph   = rrdtool_process_command($process, 'graph -', 10.0);
		$fail    = rrdtool_process_command($process, 'fetch x.rrd AVERAGE', 10.0);
		$info    = rrdtool_process_command($process, 'info x.rrd', 10.0);
		$elapsed = microtime(true) - $started;

		expect($last['success'])->toBeTrue()
			->and($last['output'])->toBe("1700000060\r\n")
			->and($graph['success'])->toBeTrue()
			->and($graph['output'])->toBe("\x89PNG\r\n\x1a\nIEND\xaeB`\x82")
			->and($fail['success'])->toBeFalse()
			->and($fail['error'])->toBe("ERROR: opening 'C:/rra/x.rrd': No such file or directory")
			->and($info['success'])->toBeTrue()
			->and($info['output'])->toBe("filename = \"C:/rra/x.rrd\"\n")
			->and($process->alive)->toBeTrue()
			// Four pauses of 0.3 s; an idle stderr must not hold up a reply.
			->and($elapsed)->toBeLessThan(5.0);
	} finally {
		rrd_close($process);
		unlink($script);
	}
});

/**
 * Write a scripted RRDtool double that answers each command with a canned reply.
 *
 * @param string $body Shell case arms keyed on the command line read from stdin
 *
 * @return string Path of the executable script
 */
function rrd_reply_framing_binary(string $body) : string {
	$path = sys_get_temp_dir() . '/cacti-rrd-framing-' . bin2hex(random_bytes(6)) . '.sh';

	file_put_contents($path, "#!/bin/sh\nwhile IFS= read -r command; do\n\tcase \"\$command\" in\n" . $body . "\tesac\ndone\n");
	chmod($path, 0700);

	return $path;
}

test('a reply is not complete until its status line is newline terminated', function () {
	if (PHP_OS_FAMILY === 'Windows') {
		test()->markTestSkipped('The RRDtool double is a POSIX shell script.');
	}

	// The first reply pauses after PRINT text ending in "OK"; the second one
	// fails. Taking the pause as the end of the first reply would hand its
	// real OK line to the second command and acknowledge a rejected update.
	$binary = rrd_reply_framing_binary(
		"\t\tinfo*) printf 'PRINT:BOOK'; sleep 1; printf '\\nOK u:0.00 s:0.00 r:0.00\\n' ;;\n" .
		"\t\t*) printf 'ERROR: second\\n' ;;\n"
	);

	set_config_option('path_rrdtool', $binary);

	$process = __rrd_init(false);

	try {
		$first  = rrdtool_process_command($process, 'info first.rrd', 5.0);
		$second = rrdtool_process_command($process, 'last second.rrd', 5.0);

		expect($first['success'])->toBeTrue()
			->and($first['output'])->toBe("PRINT:BOOK\n")
			->and($second['success'])->toBeFalse()
			->and($second['error'])->toBe('ERROR: second');
	} finally {
		rrd_close($process);
		unlink($binary);
	}
});

test('an OK that ends a partial image is not taken as the reply status', function () {
	if (PHP_OS_FAMILY === 'Windows') {
		test()->markTestSkipped('The RRDtool double is a POSIX shell script.');
	}

	// Image bytes can spell "OK" at a read boundary; the real status follows
	// the image's last byte with no newline in between.
	$binary = rrd_reply_framing_binary(
		"\t\tgraph*) printf '\\211PNG\\001OK'; sleep 1; printf '\\nIEND\\256B`\\202OK u:0.01 s:0.00 r:0.02\\n' ;;\n" .
		"\t\t*) printf '1700000060\\nOK\\n' ;;\n"
	);

	set_config_option('path_rrdtool', $binary);

	$process = __rrd_init(false);

	try {
		$graph = rrdtool_process_command($process, 'graph -', 5.0);
		$last  = rrdtool_process_command($process, 'last file.rrd', 5.0);

		expect($graph['success'])->toBeTrue()
			->and($graph['output'])->toBe("\x89PNG\x01OK\nIEND\xaeB`\x82")
			->and($last['success'])->toBeTrue()
			->and($last['output'])->toBe("1700000060\n");
	} finally {
		rrd_close($process);
		unlink($binary);
	}
});

test('real RRDtool image and text replies stay in step on one pipe', function () {
	$configured = getenv('RRDTOOL_BINARY');
	$binary     = $configured !== false ? $configured : trim((string) shell_exec('command -v rrdtool'));

	if ($configured === false && $binary === '') {
		test()->markTestSkipped('rrdtool is not installed');
	}

	expect(is_file($binary) && is_executable($binary))->toBeTrue();

	$directory = sys_get_temp_dir() . '/cacti rrd framing ' . bin2hex(random_bytes(6));
	mkdir($directory, 0700);
	$rrd = $directory . '/framing.rrd';

	set_config_option('path_rrdtool', $binary);

	$process = __rrd_init(false);

	try {
		// Relative filenames avoid treating a Windows drive colon as a DEF separator.
		$cd = rrdtool_process_command($process, 'cd "' . str_replace('\\', '/', $directory) . '"');
		expect($cd['success'])->toBeTrue();

		$create = rrdtool_process_command($process, 'create framing.rrd --start 1700000000 --step 60 DS:BOOK:GAUGE:120:U:U RRA:AVERAGE:0.5:1:10');
		$update = rrdtool_process_command($process, 'update framing.rrd 1700000060:1');
		$graph  = rrdtool_process_command($process, 'graph - --start 1700000000 --end 1700000300 DEF:a=framing.rrd:BOOK:AVERAGE LINE1:a#FF0000 PRINT:a:LAST:BOOK%lf');
		$last   = rrdtool_process_command($process, 'last framing.rrd');
		$reject = rrdtool_process_command($process, 'update framing.rrd 1700000060:1');

		expect($create['success'])->toBeTrue()
			->and($update['success'])->toBeTrue()
			->and($graph['success'])->toBeTrue()
			->and($graph['output'])->toContain("\x89PNG")
			->and($last['output'])->toBe("1700000060\n")
			->and($reject['success'])->toBeFalse()
			->and($reject['error'])->toStartWith('ERROR:');
	} finally {
		rrd_close($process);

		if (is_file($rrd)) {
			unlink($rrd);
		}

		rmdir($directory);
	}
});

test('RRDtool reads every converted value back as one unchanged argument', function () {
	$rrdtool = trim((string) shell_exec('command -v rrdtool 2>/dev/null'));

	if ($rrdtool === '') {
		$this->markTestSkipped('rrdtool is not installed');
	}

	$dir = sys_get_temp_dir() . '/cacti-rps-' . bin2hex(random_bytes(6));
	mkdir($dir, 0700);
	shell_exec('cd ' . escapeshellarg($dir) . ' && ' . escapeshellarg($rrdtool) . ' create a.rrd --step 300 DS:v:GAUGE:600:U:U RRA:AVERAGE:0.5:1:10');

	try {
		foreach (['plain', "it's", 'say "hi"', 'x" -w 177 -t "', "x' -w 177 -t '", "both ' and \"", 'ends with\\', 'path\\"x'] as $value) {
			// The value ends the line, so RRDtool names the argument it parsed in its error
			$command = rrdtool_prepare_stdin_command('graph ' . $dir . '/o.png DEF:x=' . $dir . '/a.rrd:v:AVERAGE LINE1:' . escapeshellarg($value));
			$output  = (string) shell_exec('printf "%s\n" ' . escapeshellarg((string) $command) . ' | ' . escapeshellarg($rrdtool) . ' - 2>&1');

			expect($output)->toContain('ERROR: ' . $value . ' is not a vname nor a number');
		}
	} finally {
		foreach (glob($dir . '/*') as $file) {
			unlink($file);
		}

		rmdir($dir);
	}
});

test('returned RRDtool output reports a rendered graph instead of its image bytes', function () {
	$ok = ['success' => true, 'error' => ''];

	expect(rrdtool_format_result($ok + ['output' => "\x89PNG\r\n..."], RRDTOOL_OUTPUT_RETURN_STDERR))->toBe('OK')
		->and(rrdtool_format_result($ok + ['output' => '<?xml version="1.0"?><svg/>'], RRDTOOL_OUTPUT_RETURN_STDERR))->toBe('SVG/XML Output OK')
		->and(rrdtool_format_result(['success' => true, 'error' => 'ERROR: bad', 'output' => ''], RRDTOOL_OUTPUT_RETURN_STDERR))->toBe('ERROR: bad')
		->and(rrdtool_format_result($ok + ['output' => 'tune text'], RRDTOOL_OUTPUT_RETURN_STDERR))->toBe('tune text');
});
