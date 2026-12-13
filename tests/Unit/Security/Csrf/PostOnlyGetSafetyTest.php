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
 * csrf_require_post() and the $bad_actions guard answer a GET of a POST-only
 * action with an empty 405, which the browser shows as a blank page. Nothing may
 * send the browser there by GET: not a redirect, not a link, not a page load.
 *
 * The POST-only actions are read from the guards themselves, so a new guard is
 * covered without maintaining a list here.
 */

namespace CactiPostOnlyReplay {
	function validate_redirect_url(string $url = '', string $default = 'index.php') : string {
		return $url === '' ? $default : $url;
	}

	function cacti_sizeof(mixed $value) : int {
		return is_array($value) ? count($value) : 0;
	}
}

namespace {
	require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

	if (!function_exists('CactiPostOnlyReplay\\csrf_timeout_redirect_url')) {
		cacti_fixture_source_function(dirname(__DIR__, 4) . '/include/csrf.php', 'csrf_timeout_redirect_url', 'CactiPostOnlyReplay');
	}

	/**
	 * The actions each top-level page script refuses without POST: a top-level
	 * case that guards itself or calls a function that guards its whole body, and
	 * the actions listed in an in_array(grv('action'), [...]) guard.
	 *
	 * @return array<string, array<int, string>> Script name to action names, '*' for every script.
	 */
	function post_only_actions() : array {
		static $map = null;

		if ($map !== null) {
			return $map;
		}

		$root  = dirname(__DIR__, 4);
		$guard = '/csrf_require_post\(\)|REQUEST_METHOD\'\][^\n]*!==\s*\'POST\'/';
		$map   = [];

		foreach (glob($root . '/*.php') as $path) {
			$script = basename($path);
			$src    = str_replace("\t", '    ', file_get_contents($path));

			if (preg_match_all('/in_array\(grv\(\'action\'\), \[([^\]]*)\], true\)\) \{\s*csrf_require_post\(\);/', $src, $blocks)) {
				foreach ($blocks[1] as $block) {
					preg_match_all("/'([^']+)'/", $block, $names);

					foreach ($names[1] as $name) {
						$map[$script][] = $name;
					}
				}
			}

			$guarded = [];

			if (preg_match_all('/^function\s+(\w+)\s*\([^\n]*\n(.*?)^\}/ms', $src, $functions, PREG_SET_ORDER)) {
				foreach ($functions as $function) {
					if (preg_match('/^ {4}(?:csrf_require_post\(\)|if \(.*REQUEST_METHOD)/m', $function[2])) {
						$guarded[] = $function[1];
					}
				}
			}

			$lines = explode("\n", $src);
			$count = count($lines);

			for ($i = 0; $i < $count; $i++) {
				if (!preg_match("/^ {4}case\s+'([\w-]+)'\s*:/", $lines[$i], $match)) {
					continue;
				}

				$labels = [$match[1]];

				while ($i + 1 < $count && preg_match("/^ {4}case\s+'([\w-]+)'\s*:/", $lines[$i + 1], $match)) {
					$labels[] = $match[1];
					$i++;
				}

				$block = '';

				for ($j = $i + 1; $j < $count && !preg_match('/^( {4}(case\s|default\s*:)|\})/', $lines[$j]); $j++) {
					$block .= $lines[$j] . "\n";
				}

				$post_only = preg_match($guard, $block) === 1;

				foreach ($guarded as $function) {
					if (preg_match('/\b' . preg_quote($function, '/') . '\s*\(/', $block)) {
						$post_only = true;
					}
				}

				if ($post_only) {
					foreach ($labels as $label) {
						$map[$script][] = $label;
					}
				}
			}
		}

		$global = file_get_contents($root . '/include/global.php');
		$start  = strpos($global, '$bad_actions = [');

		preg_match_all("/'([^']+)'/", substr($global, $start, strpos($global, '];', $start) - $start), $bad);

		$map['*'] = $bad[1];

		return $map;
	}

	function post_only_action_is_refused(string $script, string $action) : bool {
		$map = post_only_actions();

		return in_array($action, $map['*'], true) || in_array($action, $map[$script] ?? [], true);
	}

	/**
	 * The actions the page loader sends by POST even when linked by URL, read from
	 * cactiIsPostActionUrl() in include/layout.js.
	 *
	 * @return array<string, array<int, string>> Script name to action names.
	 */
	function post_only_loader_actions() : array {
		$js    = file_get_contents(dirname(__DIR__, 4) . '/include/layout.js');
		$start = strpos($js, 'function cactiIsPostActionUrl(');

		if ($start === false || !preg_match('/var actions = (\{.*?\n\});/s', substr($js, $start), $match)) {
			return [];
		}

		return json_decode($match[1], true) ?? [];
	}

	/**
	 * Non-test PHP sources, relative to the repository root.
	 *
	 * @return array<int, string>
	 */
	function post_only_source_files() : array {
		$root  = dirname(__DIR__, 4);
		$files = [];
		$it    = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

		foreach ($it as $file) {
			$path = substr($file->getPathname(), strlen($root) + 1);

			if (substr($path, -4) === '.php' && !preg_match('#^(tests|include/vendor|plugins|cache|log|node_modules)/#', $path)) {
				$files[] = $path;
			}
		}

		sort($files);

		return $files;
	}

	test('the POST-only map is read from the guards', function () {
		$map = post_only_actions();

		expect($map['host.php'] ?? [])->toContain('reindex', 'query_reload')
			->and($map['tree.php'] ?? [])->toContain('lock')
			->and($map['host.php'])->not->toContain('edit')
			->and($map['*'])->toContain('save', 'item_remove');
	});

	test('no redirect sends the browser to a POST-only action by GET', function () {
		$root     = dirname(__DIR__, 4);
		$offences = [];

		foreach (post_only_source_files() as $file) {
			foreach (explode("\n", file_get_contents($root . '/' . $file)) as $number => $line) {
				if (preg_match('/header\s*\(\s*[\'"]Location:\s*(?:[\w\/]*\/)?([\w]+\.php)\?[^\'"]*?\baction=([\w-]+)/', $line, $match)
					&& post_only_action_is_refused($match[1], $match[2])) {
					$offences[] = $file . ':' . ($number + 1) . ' ' . $match[1] . '?action=' . $match[2];
				}
			}
		}

		expect($offences)->toBe([]);
	});

	test('no link or page load requests a POST-only action by GET', function () {
		$root     = dirname(__DIR__, 4);
		$posted   = post_only_loader_actions();
		$offences = [];

		expect($posted)->not->toBe([]);

		foreach (post_only_source_files() as $file) {
			foreach (explode("\n", file_get_contents($root . '/' . $file)) as $number => $line) {
				if (strpos($line, 'href=\'#\'') !== false || strpos($line, 'href="#"') !== false) {
					continue;
				}

				if (!preg_match('/href=|\$\.get\(|document\.location\s*=/', $line)) {
					continue;
				}

				if (preg_match_all('/([\w]+\.php)\?[^\'"\s]*?\baction=([\w-]+)/', $line, $matches, PREG_SET_ORDER)) {
					foreach ($matches as $match) {
						$sent_by_post = strpos($line, 'href=') !== false && in_array($match[2], $posted[$match[1]] ?? [], true);

						if (post_only_action_is_refused($match[1], $match[2]) && !$sent_by_post) {
							$offences[] = $file . ':' . ($number + 1) . ' ' . $match[1] . '?action=' . $match[2];
						}
					}
				}
			}
		}

		expect($offences)->toBe([]);
	});

	test('a CSRF timeout replays a POST without its action', function () {
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$_SERVER['REQUEST_URI'] = '/cacti/host.php?action=query_reload&id=3&host_id=9';
		expect(CactiPostOnlyReplay\csrf_timeout_redirect_url())->toBe('/cacti/host.php?id=3&host_id=9');

		$_SERVER['REQUEST_URI'] = '/cacti/tree.php?action=lock';
		expect(CactiPostOnlyReplay\csrf_timeout_redirect_url())->toBe('/cacti/tree.php');

		$_SERVER['REQUEST_URI'] = '/cacti/graphs.php?header=false&%61ction=save&rows=5';
		expect(CactiPostOnlyReplay\csrf_timeout_redirect_url())->toBe('/cacti/graphs.php?header=false&rows=5');

		$_SERVER['REQUEST_URI'] = '/cacti/host.php';
		expect(CactiPostOnlyReplay\csrf_timeout_redirect_url())->toBe('/cacti/host.php');
	});

	test('a CSRF timeout of a GET keeps the whole URL', function () {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/cacti/host.php?action=edit&id=3';

		expect(CactiPostOnlyReplay\csrf_timeout_redirect_url())->toBe('/cacti/host.php?action=edit&id=3');
	});
}
