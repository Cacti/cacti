<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// The runtime the pollers.php duplicate checks call, for CollectorDuplicateChecks.php.
namespace Cacti\Test\CollectorDuplicateChecks\Dup {
	const MESSAGE_LEVEL_ERROR = 3;

	function is_ipaddress(string $value) : bool {
		return $GLOBALS['dup']['is_ip'] ?? \Cacti\Test\CollectorDuplicateChecks\is_ipaddress($value);
	}

	function gethostbyaddr(string $value) : string|false {
		return $GLOBALS['dup']['reverse'] ?? false;
	}

	function gethostbyname(string $value) : string {
		return $GLOBALS['dup']['forward'][$value] ?? $value;
	}

	function dns_get_record(string $value) : array|false {
		return $GLOBALS['dup']['records'] ?? false;
	}

	function cacti_sizeof(mixed $value) : int {
		return is_countable($value) ? count($value) : 0;
	}

	function db_like_escape(mixed $value) : string {
		return \Cacti\Test\CollectorDuplicateChecks\db_like_escape($value);
	}

	// quotes the way the database layer does, for code that builds SQL text
	function db_qstr(mixed $value) : string {
		return "'" . addslashes((string) $value) . "'";
	}

	function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
		$GLOBALS['dup']['queries'][] = [$sql, $params];

		return $GLOBALS['dup']['answer'] ?? false;
	}

	function isrv(string $name) : bool {
		return isset($_REQUEST[$name]);
	}

	function gfrv(string $name) : mixed {
		return (int) ($_REQUEST[$name] ?? 0);
	}

	function gnrv(string $name) : mixed {
		return $_REQUEST[$name] ?? '';
	}

	function __(string $text, mixed ...$args) : string {
		return sprintf($text, ...$args);
	}

	function raise_message(mixed $id, mixed $message = '', mixed $level = 0) : void {
		$GLOBALS['dup']['messages'][$id] = $message;
	}

	function is_error_message() : bool {
		return false;
	}

	// form_save() runs only for a request that has already passed the POST and token check.
	function csrf_require_post() : void {
	}

	function is_realm_allowed(int $realm) : bool {
		return true;
	}

	function sql_save(array $save, string $table) : int {
		return 0;
	}

	function header(string $value) : void {
	}

	class CactiValidator {
		public static function validateInput(mixed $value, string $field, array $constraints) : mixed {
			return $value;
		}
	}
}

namespace Cacti\Test\CollectorDuplicateChecks\Dup\Assert {
	class NotBlank {
	}

	class Regex {
		public function __construct(string $pattern) {
		}
	}
}
