<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';

/*
 * Runs lib/csp_report_endpoint.php unchanged as a POST and prints the response:
 *
 *   php CspReportEndpointRead.php [bytes]   size of the report, default 16385
 *
 * The command line SAPI has no request body, so the php:// wrapper is replaced
 * with one that serves the report as php://input.
 */
class CspReportRequestBody {
	public static string $body = '';

	/** @var resource|null */
	public $context;

	private int $offset = 0;

	public function stream_open(string $path, string $mode, int $options, ?string &$openedPath) : bool {
		return $path === 'php://input';
	}

	public function stream_read(int $count) : string {
		$chunk = substr(self::$body, $this->offset, $count);
		$this->offset += strlen($chunk);

		return $chunk;
	}

	public function stream_eof() : bool {
		return $this->offset >= strlen(self::$body);
	}

	public function stream_close() : void {
	}
}

// Trailing spaces keep the JSON valid, so only the size can reject it.
CspReportRequestBody::$body = str_pad('{"csp-report":{"violated-directive":"script-src"}}', (int) ($argv[1] ?? 16385));

stream_wrapper_unregister('php');
stream_wrapper_register('php', CspReportRequestBody::class);

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['CONTENT_TYPE']   = 'application/csp-report';

ob_start();
require dirname(__DIR__, 3) . '/lib/csp_report_endpoint.php';
$response = ob_get_clean();

print json_encode(['status' => http_response_code(), 'body' => $response]);
