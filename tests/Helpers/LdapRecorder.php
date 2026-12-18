<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/**
 * Load the unchanged lib/ldap.php into a test namespace whose ldap_*() calls
 * are answered and recorded here, so a test can run Ldap::Connect(),
 * Authenticate(), Search() and Getcn() without a directory server. The ldap
 * extension must be loaded for its constants; nothing reaches the network.
 * Only checked-in source is loaded; never request data or remote content.
 */
final class CactiLdapRecorder {
	/** @var array<int, array{0: string, 1: array}> */
	public static array $calls = [];

	/** @var array<string, mixed> Answers by function name; a callable gets the arguments. */
	public static array $answers = [];

	/** @var array<string, mixed> */
	public static array $config = [];

	public static array $log = [];

	private const DEFAULTS = [
		'ldap_connect'       => 'ldap-connection',
		'ldap_set_option'    => true,
		'ldap_start_tls'     => true,
		'ldap_bind'          => true,
		'ldap_search'        => 'ldap-result',
		'ldap_count_entries' => 1,
		'ldap_first_entry'   => 'ldap-entry',
		'ldap_get_dn'        => 'uid=user,dc=example,dc=test',
		'ldap_compare'       => true,
		'ldap_exop_whoami'   => false,
		'ldap_read'          => false,
		'ldap_get_entries'   => ['count' => 1, 0 => ['dn' => 'uid=user,dc=example,dc=test']],
		'ldap_errno'         => 0x31,
		'ldap_error'         => 'Invalid credentials',
		'ldap_close'         => true,
	];

	public static function reset(array $answers = [], array $config = []) : void {
		self::$calls   = [];
		self::$log     = [];
		self::$answers = $answers;
		self::$config  = $config;
	}

	public static function call(string $function, array $args) : mixed {
		self::$calls[] = [$function, $args];
		$answer        = array_key_exists($function, self::$answers) ? self::$answers[$function] : self::DEFAULTS[$function];

		return is_callable($answer) ? $answer(...$args) : $answer;
	}

	/** @return array<int, array> The arguments of each call to $function, in order. */
	public static function calls(string $function) : array {
		return array_values(array_map(
			static fn (array $call) : array => $call[1],
			array_filter(self::$calls, static fn (array $call) : bool => $call[0] === $function)
		));
	}

	/** @return array<int, string> The names of the ldap_*() functions called, in order. */
	public static function sequence() : array {
		return array_column(self::$calls, 0);
	}

	/**
	 * A loaded Ldap with the given properties. Only the PHP error handler and
	 * session swaps are skipped; every directory method runs unchanged.
	 */
	public static function ldap(array $properties) : object {
		self::load(self::TEST_NAMESPACE);

		$ldap = new class () extends \CactiLdapUnderTest\Ldap {
			public function SetLdapHandler() {
			}

			public function RestoreCactiHandler() {
			}
		};

		foreach ($properties as $name => $value) {
			$ldap->$name = $value;
		}

		return $ldap;
	}

	public const TEST_NAMESPACE = 'CactiLdapUnderTest';

	public static function load(string $namespace) : void {
		if (class_exists($namespace . '\\Ldap', false)) {
			return;
		}

		foreach (['POLLER_VERBOSITY_LOW' => 2, 'POLLER_VERBOSITY_MEDIUM' => 3, 'POLLER_VERBOSITY_HIGH' => 4, 'POLLER_VERBOSITY_DEBUG' => 5] as $name => $value) {
			if (!defined($name)) {
				define($name, $value);
			}
		}

		$file   = dirname(__DIR__, 2) . '/lib/ldap.php';
		$source = (string) file_get_contents($file);
		$body   = preg_replace('/^<\?php/', '', $source, 1);
		$stubs  = '';

		foreach (array_keys(self::DEFAULTS) as $function) {
			$stubs .= "function $function(...\$a) { return \\CactiLdapRecorder::call('$function', \$a); }";
		}

		$stubs .= 'function ldap_escape($v, $i = "", $f = 0) { return \\ldap_escape($v, $i, $f); }'
			. 'function function_exists($f) { return $f !== (\\CactiLdapRecorder::$config["missing"] ?? "") && \\function_exists($f); }'
			. 'function ldap_explode_dn($d, $w) { return \\ldap_explode_dn($d, $w); }'
			. 'function read_config_option($n, $f = false) { return \\CactiLdapRecorder::$config[$n] ?? ""; }'
			. 'function get_selective_log_level() { return 0; }'
			. 'function cacti_debug_backtrace($e = "", $h = false, $r = false, $u = 0) { return "backtrace"; }'
			. 'function cacti_log($m, $o = false, $e = "", $l = 0) { \\CactiLdapRecorder::$log[] = $m; return true; }'
			. 'function cacti_sizeof($v) { return is_array($v) ? count($v) : 0; }'
			. 'function __($t, ...$a) { return $a ? vsprintf($t, $a) : $t; }';

		// keep the stubs on line 1 so the loaded source keeps its line numbers
		$temporary = tempnam(sys_get_temp_dir(), 'cacti-ldap-recorder-');
		file_put_contents($temporary, '<?php namespace ' . $namespace . '; ' . $stubs . $body);
		$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($file);

		try {
			require $temporary;
		} finally {
			unlink($temporary);
		}
	}
}
