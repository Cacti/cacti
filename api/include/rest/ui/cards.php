<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

/*
 * Card dashboards (Usage and Status) on Cacti's shared Card API: the card
 * chrome and grid markup that include/js/cards.js drives, the per user card
 * layout, and the severity of a reading against its limit. The card bodies
 * are drawn with core's card_*() widgets in page_admin.php.
 */

// A reading at or above this share of its limit is shown as a warning.
const REST_API_CARD_WARN_PERCENT = 80;

/**
 * A reading as a percentage of its limit, clamped to 0-100.
 *
 * @param float $value Reading.
 * @param float $limit Limit; 0 or less means unlimited.
 *
 * @return float
 */
function rest_api_card_percent(float $value, float $limit) : float {
	if ($limit <= 0) {
		return 0.0;
	}

	return max(0.0, min(100.0, $value / $limit * 100));
}

/**
 * Severity of a reading against its limit: up below the warning share,
 * warn from REST_API_CARD_WARN_PERCENT, down at or above the limit. Without
 * a limit the reading is neutral.
 *
 * @param float $value Reading.
 * @param float $limit Limit; 0 or less means unlimited.
 *
 * @return string up|warn|down|none
 */
function rest_api_card_severity(float $value, float $limit) : string {
	if ($limit <= 0) {
		return 'none';
	}

	$percent = $value / $limit * 100;

	if ($percent >= 100) {
		return 'down';
	}

	return $percent >= REST_API_CARD_WARN_PERCENT ? 'warn' : 'up';
}

/**
 * The worst of several severities (down, then warn, then up, then none).
 *
 * @param array<int,string> $severities Severities.
 *
 * @return string
 */
function rest_api_card_worst(array $severities) : string {
	foreach (['down', 'warn', 'up'] as $severity) {
		if (in_array($severity, $severities, true)) {
			return $severity;
		}
	}

	return 'none';
}

/**
 * The settings_user name a dashboard layout is stored under.
 *
 * @param string $dash Dashboard name.
 *
 * @return string
 */
function rest_api_cards_setting(string $dash) : string {
	return 'rest_api_cards_' . $dash;
}

/**
 * Normalise a layout against the catalogue: known cards only, each once, in
 * the saved order, followed by any card the layout does not mention yet
 * (a card added in a later release shows up rather than staying hidden).
 *
 * @param mixed                $layout  Decoded layout, ['order' => [...], 'hidden' => [...]].
 * @param array<string,string> $catalog Card key => title.
 *
 * @return array{order:array<int,string>,hidden:array<int,string>}
 */
function rest_api_cards_normalize(mixed $layout, array $catalog) : array {
	$layout = is_array($layout) ? $layout : [];
	$order  = [];
	$hidden = [];

	foreach ((array) ($layout['hidden'] ?? []) as $key) {
		if (is_string($key) && isset($catalog[$key]) && !in_array($key, $hidden, true)) {
			$hidden[] = $key;
		}
	}

	foreach ((array) ($layout['order'] ?? []) as $key) {
		if (is_string($key) && isset($catalog[$key]) && !in_array($key, $order, true) && !in_array($key, $hidden, true)) {
			$order[] = $key;
		}
	}

	foreach (array_keys($catalog) as $key) {
		if (!in_array($key, $order, true) && !in_array($key, $hidden, true)) {
			$order[] = $key;
		}
	}

	return ['order' => $order, 'hidden' => $hidden];
}

/**
 * The caller's saved layout of a dashboard.
 *
 * @param string               $dash    Dashboard name.
 * @param array<string,string> $catalog Card key => title.
 *
 * @return array{order:array<int,string>,hidden:array<int,string>}
 */
function rest_api_cards_layout(string $dash, array $catalog) : array {
	$saved = rest_api_str(read_user_setting(rest_api_cards_setting($dash), ''));

	return rest_api_cards_normalize($saved !== '' ? json_decode($saved, true) : [], $catalog);
}

/**
 * Turn the card order the browser reports into a layout to save: every
 * catalogue card missing from the grid was removed by the user.
 *
 * @param string               $json    JSON object with an "order" list of card keys.
 * @param array<string,string> $catalog Card key => title.
 *
 * @return array{order:array<int,string>,hidden:array<int,string>}|null Null for malformed input.
 */
function rest_api_cards_parse(string $json, array $catalog) : ?array {
	$data = json_decode($json, true);

	if (!is_array($data) || !isset($data['order']) || !is_array($data['order'])) {
		return null;
	}

	$order = array_values(array_filter($data['order'], function (mixed $key) use ($catalog): bool {
		return is_string($key) && isset($catalog[$key]);
	}));

	return rest_api_cards_normalize([
		'order'  => $order,
		'hidden' => array_values(array_diff(array_keys($catalog), $order)),
	], $catalog);
}

/**
 * The auto-refresh choices of a card dashboard: No Refresh, then Cacti's
 * page refresh intervals shorter than a day.
 *
 * @return array<int,string> Seconds => label.
 */
function rest_api_cards_refresh_options() : array {
	global $page_refresh_interval;

	$options = [0 => __('No Refresh')];

	foreach (is_array($page_refresh_interval ?? null) && cacti_sizeof($page_refresh_interval) ? $page_refresh_interval : [30 => '30 Seconds', 60 => '1 Minute', 300 => '5 Minutes'] as $seconds => $label) {
		// Cacti's "Never" is a 9999999 second interval; No Refresh covers it.
		if ((int) $seconds > 0 && (int) $seconds < 86400) {
			$options[(int) $seconds] = rest_api_str($label);
		}
	}

	return $options;
}

/**
 * A posted auto-refresh interval, if it is one of the choices.
 *
 * @param string $value Posted seconds.
 *
 * @return int|null Seconds, null when not offered.
 */
function rest_api_cards_refresh_parse(string $value) : ?int {
	if (!preg_match('/^\d+$/', $value) || !isset(rest_api_cards_refresh_options()[(int) $value])) {
		return null;
	}

	return (int) $value;
}

/**
 * The caller's auto-refresh interval of a dashboard in seconds, 0 for none.
 *
 * @param string $dash Dashboard name.
 *
 * @return int
 */
function rest_api_cards_refresh(string $dash) : int {
	return rest_api_cards_refresh_parse(rest_api_str(read_user_setting(rest_api_cards_setting($dash) . '_refresh', '0'))) ?? 0;
}

/**
 * A card: the shared chrome (drag handle, title, maximize, refresh and
 * remove tools) around a body.
 *
 * @param string $key      Card key (data-card).
 * @param string $title    Title.
 * @param int    $span     Columns of the 8 column grid.
 * @param string $severity Header accent: up, warn, down or none.
 * @param string $body     Body HTML.
 *
 * @return string
 */
function rest_api_card_chrome(string $key, string $title, int $span, string $severity, string $body) : string {
	$severity = in_array($severity, ['up', 'warn', 'down'], true) ? $severity : 'none';
	$tools    = '';

	foreach ([
		'maximize' => ['fa-window-maximize', __('Open in a dialog')],
		'refresh'  => ['fa-sync-alt', __('Refresh')],
		'remove'   => ['fa-times', __('Remove from page')],
	] as $tool => [$icon, $label]) {
		$tools .= "<button type='button' class='ccTool' data-tool='" . $tool . "' aria-label='" . html_escape($label) . "' title='" . html_escape($label) . "'><i class='fas " . $icon . "' aria-hidden='true'></i></button>";
	}

	return "<section class='ccCard ccW" . max(1, min(8, $span)) . "' data-card='" . html_escape($key) . "' data-severity='" . $severity . "' data-expanded='0'>"
		. "<header class='ccCardHeader'>"
		. "<button type='button' class='ccDrag' aria-label='" . __esc('Drag to reorder card') . "'><i class='fas fa-bars' aria-hidden='true'></i></button>"
		. "<h2 class='ccTitle'>" . html_escape($title) . '</h2>'
		. "<span class='ccTools'>" . $tools . '</span>'
		. '</header>'
		. "<div class='ccCardBody'>" . $body . '</div>'
		. '</section>';
}

/**
 * A card dashboard: the toolbar (add card, auto-refresh interval, refresh now), the grid with the cards of the
 * layout, and the dialog used to maximize a card. include/js/rest_api.js connects it
 * to include/js/cards.js.
 *
 * @param string                                                  $dash    Dashboard name, sent back when a card is fetched.
 * @param array<string,string>                                    $catalog Card key => title.
 * @param array{order:array<int,string>,hidden:array<int,string>} $layout  Layout from rest_api_cards_layout().
 * @param callable(string):string                                 $render  Renders a whole card by key.
 * @param array<string,int|string>                                $params  Request parameters the cards depend on.
 * @param string                                                  $lead    Toolbar controls before Add Card, such as the page's own pickers.
 *
 * @return string
 */
function rest_api_cards_grid(string $dash, array $catalog, array $layout, callable $render, array $params, string $lead = '') : string {
	$html = "<div class='ccToolbar restApiCardsToolbar'>" . $lead
		. "<label class='ccToolbarLabel' for='rest_api_cards_add'>" . __('Add Card') . '</label>'
		. "<select id='rest_api_cards_add' class='ccAdd'><option value=''>" . __esc('Choose a card') . '</option>';

	foreach ($layout['hidden'] as $key) {
		$html .= "<option value='" . html_escape($key) . "'>" . html_escape($catalog[$key]) . '</option>';
	}

	$html .= '</select>';

	$refresh = rest_api_cards_refresh($dash);

	$html .= "<div class='ccRefresh'><label class='ccToolbarLabel' for='rest_api_cards_refresh'>" . __('Refresh') . '</label>'
		. "<select id='rest_api_cards_refresh' class='ccRefreshInterval'>";

	foreach (rest_api_cards_refresh_options() as $seconds => $label) {
		$html .= "<option value='" . $seconds . "'" . ($seconds === $refresh ? ' selected' : '') . '>' . html_escape($label) . '</option>';
	}

	$html .= '</select>'
		. "<button type='button' id='rest_api_cards_refresh_now' class='ccTool' aria-label='" . __esc('Refresh') . "' title='" . __esc('Refresh') . "'><i class='fas fa-sync-alt' aria-hidden='true'></i></button>"
		. '</div></div>';

	$html .= "<div id='rest_api_cards' class='ccGrid restApiCards'"
		. " data-refresh='" . $refresh . "'"
		. " data-dash='" . html_escape($dash) . "'"
		. " data-params='" . html_escape((string) json_encode($params)) . "'"
		. " data-catalog='" . html_escape((string) json_encode($catalog)) . "'>";

	foreach ($layout['order'] as $key) {
		$html .= $render($key);
	}

	return $html . "</div><div id='rest_api_cards_dialog' hidden></div>";
}

/**
 * The requests per minute that fall in a window: the $window whole minutes
 * ending with the current minute. The Usage query can return one minute
 * more at an exact minute boundary, and nothing after the current minute
 * belongs to the window, so both are left out.
 *
 * @param array<int,mixed> $totals Requests keyed by the unix time of their minute.
 * @param int              $window Window in minutes.
 * @param int              $now    Unix time at the end of the window.
 *
 * @return array<int,mixed>
 */
function rest_api_card_in_window(array $totals, int $window, int $now) : array {
	$last  = intdiv($now, 60) * 60;
	$first = $last - (max(1, $window) - 1) * 60;

	return array_filter($totals, function (int $ts) use ($first, $last): bool {
		return $ts >= $first && $ts <= $last;
	}, ARRAY_FILTER_USE_KEY);
}

/**
 * Requests per minute across a window, as at most 60 columns: each column
 * is the average per minute over its share of the window, oldest first,
 * and the last column ends with the current minute.
 *
 * @param array<int,mixed> $totals Requests keyed by the unix time of their minute.
 * @param int              $window Window in minutes.
 * @param int              $now    Unix time at the end of the window.
 *
 * @return array<int,float>
 */
function rest_api_card_series(array $totals, int $window, int $now) : array {
	$window = max(1, $window);
	$bucket = (int) ceil($window / 60);
	$count  = (int) ceil($window / $bucket);
	$first  = intdiv($now, 60) * 60 - ($window - 1) * 60;
	$values = array_fill(0, $count, 0.0);

	foreach (rest_api_card_in_window($totals, $window, $now) as $ts => $total) {
		$values[intdiv($ts - $first, $bucket * 60)] += rest_api_float($total) / $bucket;
	}

	return $values;
}

/**
 * Keys by lifecycle status, and how many users hold a usable key.
 *
 * @param array<int,RestApiRow> $keys Key rows (revoked, expires, grace_until, user_id).
 * @param int|null              $now  Unix time, for tests.
 *
 * @return array{active:int,expiring:int,grace:int,expired:int,revoked:int,users:int}
 */
function rest_api_card_key_counts(array $keys, ?int $now = null) : array {
	$tally = ['active' => 0, 'expiring' => 0, 'grace' => 0, 'expired' => 0, 'revoked' => 0];
	$users = [];

	foreach ($keys as $key) {
		$status = rest_api_key_status($key, $now);

		$tally[$status] = ($tally[$status] ?? 0) + 1;

		if (in_array($status, ['active', 'expiring', 'grace'], true)) {
			$users[(int) $key['user_id']] = true;
		}
	}

	return [
		'active'   => $tally['active'],
		'expiring' => $tally['expiring'],
		'grace'    => $tally['grace'],
		'expired'  => $tally['expired'],
		'revoked'  => $tally['revoked'],
		'users'    => count($users),
	];
}

/**
 * The keys of one lifecycle status, classified as the API Keys card counts
 * them, so the All Keys list a card tile opens shows the tile's number.
 *
 * @param array<int,RestApiRow> $keys   Key rows (revoked, expires, grace_until).
 * @param string                $status active, expiring or grace.
 * @param int|null              $now    Unix time, for tests.
 *
 * @return array<int,RestApiRow>
 */
function rest_api_card_keys_with_status(array $keys, string $status, ?int $now = null) : array {
	return array_values(array_filter($keys, fn (array $key): bool => rest_api_key_status($key, $now) === $status));
}

/**
 * The Plugin Resources filter a resource row status falls under: a changed
 * definition and an invalid one both need attention.
 *
 * @param string $status Status from rest_api_resource_rows().
 *
 * @return string
 */
function rest_api_card_resource_group(string $status) : string {
	return in_array($status, ['changed', 'invalid'], true) ? 'attention' : $status;
}

/**
 * Plugin resource rows by Plugin Resources filter, counted from the same
 * rows the Plugin Resources tab lists.
 *
 * @param array<int,array{status:string}> $rows Rows from rest_api_resource_rows().
 *
 * @return array{served:int,hidden:int,unavailable:int,approved:int,pending:int,attention:int,disabled:int}
 */
function rest_api_card_resource_counts(array $rows) : array {
	$counts = ['served' => 0, 'hidden' => 0, 'unavailable' => 0, 'approved' => 0, 'pending' => 0, 'attention' => 0, 'disabled' => 0];

	foreach ($rows as $row) {
		$group = rest_api_card_resource_group($row['status']);

		if (isset($counts[$group])) {
			$counts[$group]++;
		}
	}

	return $counts;
}

/**
 * Card API stat tiles like core's card_tiles(), where a tile with an 'href'
 * is a link to the list behind its number, with 'title' as its tooltip.
 * Without links the tiles are core's own.
 *
 * @param array<int,array{value:string,label:string,severity?:string,href?:string,title?:string}> $tiles Tiles.
 *
 * @return string
 */
function rest_api_card_tiles(array $tiles) : string {
	if (!in_array(true, array_map(fn (array $tile): bool => ($tile['href'] ?? '') !== '', $tiles), true)) {
		return card_tiles($tiles);
	}

	$html = '<div class="ccTiles">';

	foreach ($tiles as $tile) {
		$class = 'ccTile ccTile--' . card_severity($tile['severity'] ?? 'none');
		$inner = '<span class="ccTileValue">' . html_escape($tile['value']) . '</span>'
			. '<span class="ccTileLabel">' . html_escape($tile['label']) . '</span>';

		if (($tile['href'] ?? '') === '') {
			$html .= '<div class="' . $class . '">' . $inner . '</div>';
		} else {
			$title = $tile['title'] ?? '';

			$html .= '<a class="' . $class . ' restApiDashTileLink" href="' . html_escape($tile['href']) . '"'
				. ($title !== '' ? ' title="' . html_escape($title) . '"' : '') . '>' . $inner . '</a>';
		}
	}

	return $html . '</div>';
}

/**
 * The items of a list that fit a panel of $rows rows, $per_row to a row.
 * When some are left out, the last row is kept for a "+N more" line; at
 * least one row of items is always kept.
 *
 * @template T
 *
 * @param array<int,T> $items   Items in display order.
 * @param int          $per_row Items to a row.
 * @param int|null     $rows    Rows available, null for no limit.
 *
 * @return array{0:array<int,T>,1:int} Items kept and how many were left out.
 */
function rest_api_card_fit(array $items, int $per_row, ?int $rows) : array {
	if ($rows === null || count($items) <= $rows * $per_row) {
		return [$items, 0];
	}

	$kept = array_slice($items, 0, max(1, $rows - 1) * $per_row);

	return [$kept, count($items) - count($kept)];
}

/**
 * The "+N more" line under a list cut to fit a panel, linking to the
 * dashboard that shows it all.
 *
 * @param int    $count Items left out.
 * @param string $url   Dashboard URL.
 *
 * @return string
 */
function rest_api_card_more(int $count, string $url) : string {
	return "<p class='ccBarLabel'><a href='" . html_escape($url) . "'>" . __('+%d more', $count) . '</a></p>';
}

/**
 * A short age such as "12 min", "3 h" or "2 d".
 *
 * @param int $seconds Age in seconds.
 *
 * @return string
 */
function rest_api_card_age(int $seconds) : string {
	$seconds = max(0, $seconds);

	if ($seconds < 3600) {
		return __('%d min', intdiv($seconds, 60));
	}

	if ($seconds < 86400) {
		return __('%d h', intdiv($seconds, 3600));
	}

	return __('%d d', intdiv($seconds, 86400));
}

/**
 * Enabled users whose user name or full name contains a term, for the
 * user picker callback. Labels are HTML escaped, as Cacti's select2
 * callback expects.
 *
 * @param string $term  Search term.
 * @param int    $limit Most users to return.
 *
 * @return array<int,array{id:int,label:string}>
 */
function rest_api_user_search(string $term, int $limit = 25) : array {
	$like = '%' . addcslashes($term, '%_\\') . '%';

	$rows = rest_api_rows(db_fetch_assoc_prepared('SELECT id, username, full_name
		FROM user_auth
		WHERE enabled = "on"
		AND (username LIKE ? OR full_name LIKE ?)
		ORDER BY username
		LIMIT ' . max(1, min(100, $limit)),
		[$like, $like]));

	$users = [];

	foreach ($rows as $row) {
		$label   = $row['username'] . ($row['full_name'] !== '' ? ' (' . $row['full_name'] . ')' : '');
		$users[] = ['id' => (int) $row['id'], 'label' => html_escape($label)];
	}

	return $users;
}
