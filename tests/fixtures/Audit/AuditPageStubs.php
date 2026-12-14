<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Stand-ins for the page and form helpers audit.php calls, on top of the
 * Audit Log stand-ins in bootstrap.php.  They print plain markers, so a
 * scenario in AuditPageProbe.php can read back what the page rendered.
 */

if (!defined('MAX_DISPLAY_PAGES')) {
	define('MAX_DISPLAY_PAGES', 21);
}

if (!defined('MESSAGE_LEVEL_INFO')) {
	define('MESSAGE_LEVEL_INFO', 4);
}

$GLOBALS['item_rows'] = [10 => '10', 25 => '25'];

/**
 * Captures what the export writes to php://output, which it opens after it
 * has ended every output buffer.
 */
class AuditPageOutputStream {
	/** @var resource|null */
	public $context;

	public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool {
		return $path === 'php://output';
	}

	public function stream_write(string $data): int {
		$GLOBALS['audit_page_export'] = ($GLOBALS['audit_page_export'] ?? '') . $data;

		return strlen($data);
	}

	public function stream_close(): void {
	}
}

/**
 * A php:// wrapper that opens nothing, as a request whose output is gone.
 */
class AuditPageClosedStream {
	/** @var resource|null */
	public $context;

	public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool {
		return false;
	}
}

if (!function_exists('html_escape_attr')) {
	function html_escape_attr(mixed $value): string {
		return htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

if (!function_exists('array_rekey')) {
	function array_rekey(mixed $array, string $key, string $value): array {
		$rekeyed = [];

		foreach (is_array($array) ? $array : [] as $row) {
			$rekeyed[$row[$key]] = $row[$value];
		}

		return $rekeyed;
	}
}

if (!function_exists('set_default_action')) {
	function set_default_action(string $default = ''): void {
		$GLOBALS['__test_request']['action'] ??= $default;
	}
}

if (!function_exists('validate_store_request_vars')) {
	function validate_store_request_vars(array $filters, string $session_prefix = ''): void {
		foreach ($filters as $name => $filter) {
			$GLOBALS['__test_request'][$name] ??= $filter['default'];
		}
	}
}

if (!function_exists('get_order_string')) {
	function get_order_string(): string {
		return 'ORDER BY ' . get_request_var('sort_column') . ' ' . get_request_var('sort_direction');
	}
}

if (!function_exists('csrf_check')) {
	function csrf_check(bool $fatal = true): bool {
		return $GLOBALS['audit_page_csrf'] ?? true;
	}
}

if (!function_exists('get_username')) {
	function get_username(mixed $user_id = 0): string {
		return 'user' . (int) $user_id;
	}
}

if (!function_exists('get_md5_include_js')) {
	function get_md5_include_js(string $path): string {
		return "<script src='" . $path . "'></script>";
	}
}

if (!function_exists('filter_value')) {
	function filter_value(mixed $value, mixed $filter, string $href = ''): string {
		return html_escape((string) $value);
	}
}

if (!function_exists('top_header')) {
	function top_header(): void {
		print '<!-- top_header -->';
	}
}

if (!function_exists('bottom_footer')) {
	function bottom_footer(): void {
		print '<!-- bottom_footer -->';
	}
}

if (!function_exists('html_start_box')) {
	function html_start_box(string $title, string $width, bool $div, int $cell_padding, string $align, string $add_text): void {
		print '<table title="' . html_escape($title) . '">';
	}
}

if (!function_exists('html_end_box')) {
	function html_end_box(bool $trailing_br = true): void {
		print '</table>';
	}
}

if (!function_exists('html_header_sort')) {
	function html_header_sort(array $header, string $sort_column, string $sort_direction): void {
		print '<tr>';

		foreach ($header as $column => $item) {
			print '<th>' . html_escape($item['display']) . '</th>';
		}
		print '</tr>';
	}
}

if (!function_exists('html_nav_bar')) {
	function html_nav_bar(string $base_url, int $max_pages, mixed $current_page, mixed $rows_per_page, mixed $total_rows, int $colspan, string $object, string $page_var, string $return_to): string {
		return '<nav rows="' . (int) $total_rows . '"></nav>';
	}
}

if (!function_exists('form_alternate_row')) {
	function form_alternate_row(string $row_id = '', bool $light = false): void {
		print "<tr id='" . $row_id . "'>";
	}
}

if (!function_exists('form_end_row')) {
	function form_end_row(): void {
		print '</tr>';
	}
}

if (!function_exists('form_selectable_cell')) {
	function form_selectable_cell(mixed $contents, mixed $id, string $width = '', string $style_or_class = ''): void {
		print '<td>' . $contents . '</td>';
	}
}

if (!function_exists('form_selectable_ecell')) {
	function form_selectable_ecell(mixed $contents, mixed $id, string $width = '', string $style_or_class = ''): void {
		print '<td>' . html_escape((string) $contents) . '</td>';
	}
}
