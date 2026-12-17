<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// CactiMailer calls these functions in the global namespace. Only load
// the mailer slice here, keeping the other fixture doubles isolated.
use function Cacti\Test\LibraryUpdates\check;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

foreach (['Mailer' => \Symfony\Component\Mailer\Mailer::class, 'Email' => \Symfony\Component\Mime\Email::class,
	'Address'         => \Symfony\Component\Mime\Address::class, 'Transport' => \Symfony\Component\Mailer\Transport::class] as $short => $class) {
	class_alias($class, $short);
}

cacti_fixture_source_function(CACTI_PATH_LIBRARY . '/functions.php', 'mailer', '');

function read_config_option(string $name) : mixed {
	return ['settings_how' => 0, 'settings_smtp_timeout' => 5][$name] ?? null;
}

function parse_email_details(mixed $addresses, int $one = 0) : array {
	return ['name' => '', 'email' => 'monitor@example.test'];
}

class SenderChecked extends \RuntimeException {
}

function add_email_details(array $from, bool &$result, callable $add) : string {
	check($from === [['name' => '', 'email' => 'monitor@example.test']], 'Missing sender name did not become an empty string');
	check($add($from[0]['email'], $from[0]['name']), 'Symfony rejected a sender without a display name');

	throw new SenderChecked();
}

try {
	mailer('monitor@example.test', []);

	throw new \RuntimeException('Sender was not checked');
} catch (SenderChecked) {
}
