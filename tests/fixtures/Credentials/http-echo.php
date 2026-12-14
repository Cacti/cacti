<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// The router of the loopback server in ProviderRequestPathsTest: it echoes
// the request method, body and probe header as JSON with a 201 status.
if (PHP_SAPI !== 'cli-server') {
	http_response_code(404);

	exit;
}

http_response_code(201);
header('Content-Type: application/json');

print json_encode(['method' => $_SERVER['REQUEST_METHOD'], 'body' => file_get_contents('php://input'), 'probe' => $_SERVER['HTTP_X_PROBE'] ?? '']);
