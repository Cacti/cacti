<?php
/*
 * Runs the real csrf_require_post() and its refused-GET redirect from
 * include/csrf.php in its own process, because both end the request with
 * exit.  The functions are loaded into a namespace so header() can be
 * recorded; the CLI SAPI does not keep sent headers for headers_list().
 *
 * argv[1] repository root, argv[2] JSON {"server": {...}, "get": {...}}.
 * Prints {"status", "reached", "headers"} on shutdown.
 */

namespace RefusedGetProbe;

$root     = $argv[1];
$scenario = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);

require $root . '/include/vendor/autoload.php';

$names   = ['csrf_refused_get_redirect_target', 'csrf_redirect_refused_get', 'csrf_require_post'];
$parser  = (new \PhpParser\ParserFactory())->createForNewestSupportedVersion();
$finder  = new \PhpParser\NodeFinder();
$printer = new \PhpParser\PrettyPrinter\Standard();
$helpers = $finder->find($parser->parse(file_get_contents($root . '/include/csrf.php')),
	static fn ($node) => $node instanceof \PhpParser\Node\Stmt\Function_ && in_array($node->name->toString(), $names, true));

if (count($helpers) !== count($names)) {
	throw new \RuntimeException('Missing refused-GET helpers in include/csrf.php');
}

$GLOBALS['probe_headers'] = [];
$GLOBALS['probe_reached'] = false;

function header(string $header, bool $replace = true, int $code = 0): void {
	$GLOBALS['probe_headers'][] = $header;

	if ($code > 0) {
		\http_response_code($code);
	}
}

// csrf_startup() has already accepted the POST token before page dispatch.
function csrf_check(bool $fatal = true): bool {
	return true;
}

eval('namespace RefusedGetProbe; ' . $printer->prettyPrint($helpers));

// csrf_require_post() looks the helper up by its global name.
eval('function csrf_redirect_refused_get(): void { \RefusedGetProbe\csrf_redirect_refused_get(); }');

$_SERVER = $scenario['server'];
$_GET    = $scenario['get'] ?? [];

\http_response_code(200);

register_shutdown_function(static function () {
	print json_encode([
		'status'  => \http_response_code(),
		'reached' => $GLOBALS['probe_reached'],
		'headers' => $GLOBALS['probe_headers'],
	]);
});

csrf_require_post();

$GLOBALS['probe_reached'] = true;
