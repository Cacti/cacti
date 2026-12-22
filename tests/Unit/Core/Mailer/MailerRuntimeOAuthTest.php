<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The mailer runtime fixture replaces the Azure OAuth2 provider with a local
 * stub so the token refresh never leaves the process. The stub must stand in
 * for the class lib/CactiOAuth.php builds for 'azure'; otherwise send_mail()
 * refreshes the token through the real provider and the delivery fails.
 */
test('the mailer runtime fixture delivers through the local Azure provider stub', function (): void {
	$fixture = dirname(__DIR__, 3) . '/Fixtures/Core/MailerRuntime.php';
	$process = proc_open([PHP_BINARY, '-d', 'memory_limit=2G', '-d', 'display_errors=stderr', $fixture], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	expect($process)->toBeResource();

	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$status = proc_close($process);

	expect($stderr)->not->toContain('Local submission failed after token refresh')
		->and($stdout)->toContain('local OAuth2 delivery checks passed')
		->and($status)->toBe(0, $stdout . $stderr);
});
