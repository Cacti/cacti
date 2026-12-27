<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Loaded only by the isolated import command tests.
final class CactiTemplate {
	public static array $call = [];
	public static ?object $result = null;

	public static function previewImport(string $xml, int $profile_id, bool $remove_orphans, bool $replace_svalues) : object {
		self::$call = ['preview', $xml, $profile_id, $remove_orphans, $replace_svalues];

		return self::$result ?? self::success();
	}

	public static function import(string $xml, int $profile_id, bool $remove_orphans, bool $replace_svalues) : object {
		self::$call = ['import', $xml, $profile_id, $remove_orphans, $replace_svalues];

		return self::$result ?? self::success();
	}

	private static function success() : object {
		return (object) ['details' => ['graph_template' => [[]]], 'error' => null, 'messages' => []];
	}
}
