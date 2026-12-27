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

// Documentation sub-tabs: Endpoints, Column Reference and Graph Export.

/**
 * Base URL and authentication summary shown above the documentation
 * sub-tabs.
 *
 * @return void
 */
function rest_api_docs_header() : void {
	rest_api_ui_help_start('connect', __('Cacti REST API'), true);

	rest_api_ui_header([__('Base URL'), __('Authentication'), __('OpenAPI')]);

	form_alternate_row('rest_api_docs_row', true);

	print "<td><code class='restApiMono'>" . html_escape(rest_api_ui_absolute_base()) . '</code></td>';
	print '<td>' . __('Authorization: Bearer &lt;key&gt; &mdash; manage keys under') . " <a class='linkEditMain' href='" . html_escape(rest_api_ui_url('rest_api.php?tab=mykeys')) . "'>" . __('My API Keys') . '</a></td>';
	print "<td><a class='linkEditMain' href='" . html_escape(rest_api_ui_url('rest_api.php?action=spec')) . "' download='cacti-openapi.json'>" . __('Download OpenAPI JSON') . '</a></td>';

	form_end_row();

	rest_api_ui_help_end(true);
}

/**
 * Endpoints: every request the user may make, grouped by collection, from
 * the same OpenAPI document the API serves.
 *
 * @param int $user_id User id.
 *
 * @return void
 */
function rest_api_docs_page(int $user_id) : void {
	rest_api_docs_header();

	$groups = rest_api_docs_endpoints(rest_api_openapi_spec($user_id));
	$names  = array_keys($groups);
	$tag    = rest_api_str(get_nfilter_request_var('tag'));

	if (!isset($groups[$tag])) {
		$tag = 'all';
	}

	print "<form method='get' class='restApiFilter' action='" . html_escape(rest_api_ui_url('rest_api.php')) . "'><input type='hidden' name='tab' value='docs'>";

	html_start_box(__('Endpoints'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td><table class='filterTable'><tr><td>" . __('Group') . "</td><td><select name='tag' class='restApiAutoSubmit'>";
	print "<option value='all'" . ($tag === 'all' ? ' selected' : '') . '>' . __esc('All') . '</option>';

	foreach ($names as $name) {
		print "<option value='" . html_escape((string) $name) . "'" . ((string) $name === $tag ? ' selected' : '') . '>' . html_escape((string) $name) . '</option>';
	}

	print "</select></td><td><button type='submit' class='ui-button ui-corner-all ui-widget'>" . __esc('Show') . '</button></td></tr></table></td></tr>';

	html_end_box();

	print '</form>';

	foreach ($groups as $name => $endpoints) {
		if ($tag !== 'all' && (string) $name !== $tag) {
			continue;
		}

		html_start_box(html_escape((string) $name), '100%', false, 3, 'center', '');

		rest_api_ui_header([
			['display' => __('Method'), 'nohide' => true],
			['display' => __('Path'), 'nohide' => true],
			__('Description'),
			__('Parameters'),
		]);

		foreach ($endpoints as $endpoint) {
			form_alternate_row('', true);

			print "<td class='restApiMono'>" . html_escape($endpoint['method']) . '</td>';
			print "<td class='restApiMono nowrap'>" . html_escape($endpoint['path']) . '</td>';
			print '<td>' . html_escape($endpoint['summary']) . '</td>';
			print "<td class='restApiFields'>" . html_escape(implode(', ', $endpoint['parameters'])) . '</td>';

			form_end_row();
		}

		html_end_box();
	}
}

/**
 * The operations of an OpenAPI document by their first tag. A required
 * parameter is marked with an asterisk, and the fields of a request body are
 * listed after the parameters.
 *
 * @param array<string,mixed> $spec OpenAPI document.
 *
 * @return array<string,array<int,array{method:string,path:string,summary:string,parameters:array<int,string>}>>
 */
function rest_api_docs_endpoints(array $spec) : array {
	$groups = [];

	foreach ((array) ($spec['paths'] ?? []) as $path => $operations) {
		foreach ((array) $operations as $method => $operation) {
			if (!is_array($operation) || !in_array($method, ['get', 'post', 'patch', 'delete'], true)) {
				continue;
			}

			$parameters = [];

			foreach ((array) ($operation['parameters'] ?? []) as $parameter) {
				if (is_array($parameter) && isset($parameter['$ref'])) {
					$name      = basename(rest_api_str($parameter['$ref']));
					$parameter = $spec['components']['parameters'][$name] ?? ['name' => $name];
				}

				if (is_array($parameter) && ($parameter['in'] ?? '') !== 'path' && isset($parameter['name'])) {
					$parameters[] = rest_api_str($parameter['name']) . (empty($parameter['required']) ? '' : '*');
				}
			}

			$schema = $operation['requestBody']['content']['application/json']['schema'] ?? [];

			if (is_array($schema)) {
				$required = (array) ($schema['required'] ?? []);

				foreach (array_keys((array) ($schema['properties'] ?? [])) as $field) {
					$parameters[] = $field . (in_array($field, $required, true) ? '*' : '');
				}
			}

			$tag = rest_api_str($operation['tags'][0] ?? __('General'));

			$groups[$tag][] = [
				'method'     => strtoupper((string) $method),
				'path'       => (string) $path,
				'summary'    => rest_api_str($operation['summary'] ?? ''),
				'parameters' => $parameters,
			];
		}
	}

	ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);

	return $groups;
}

/**
 * Column Reference: the columns of the view chosen in the Object dropdown,
 * or of every view the user can query.
 *
 * @param int $user_id User id.
 *
 * @return void
 */
function rest_api_docs_columns(int $user_id) : void {
	rest_api_docs_header();

	$entries  = rest_api_column_reference($user_id);
	$paths    = array_column($entries, 'path');
	$selected = rest_api_str(get_nfilter_request_var('resource'));

	if ($selected !== 'all' && !in_array($selected, $paths, true)) {
		$selected = rest_api_str($paths[0] ?? 'all');
	}

	print "<form method='get' class='restApiFilter' action='" . html_escape(rest_api_ui_url('rest_api.php')) . "'><input type='hidden' name='tab' value='columns'>";

	html_start_box(__('Columns'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td><table class='filterTable'><tr><td>" . __('Object') . "</td><td><select name='resource' class='restApiAutoSubmit'>";
	print "<option value='all'" . ($selected === 'all' ? ' selected' : '') . '>' . __esc('All Objects') . '</option>';

	foreach ($entries as $entry) {
		print "<option value='" . html_escape($entry['path']) . "'" . ($entry['path'] === $selected ? ' selected' : '') . '>' . html_escape($entry['title'] . ' (' . $entry['path'] . ')') . '</option>';
	}

	print "</select></td><td><button type='submit' class='ui-button ui-corner-all ui-widget'>" . __esc('Show') . '</button></td></tr></table></td></tr>';

	html_end_box();

	print '</form>';

	rest_api_ui_help_start('columns', __('How to Query'));

	print '<ul class="restApiHelp">';
	print '<li>' . __('Choose columns with %s (or %s for every column you may see). Every row also carries its resource name, such as %s.', '<code>readMask=id,description,status</code>', '<code>readMask=*</code>', '<code>devices/12</code>') . '</li>';
	print '<li>' . __('Filter with one AIP-160 expression using the comparators in the Filters column, e.g. %s or %s.', '<code>filter=host_template_id = 5</code>', '<code>filter=last_updated &gt;= &quot;2026-12-01&quot;</code>') . '</li>';
	print '<li>' . __('Combine restrictions with AND, OR, NOT and parentheses; %s matches a substring, %s a non-empty value, and a bare word searches the Search columns, e.g. %s.', '<code>:</code>', '<code>:*</code>', '<code>/devices?filter=site_id = 3 AND location = &quot;NYC*&quot; AND (status = 1 OR status = 2)</code>') . '</li>';
	print '<li>' . __('Order with %s. Page with %s and the %s of the previous response, or read any row range with %s.', '<code>orderBy=availability desc, description</code>', '<code>pageSize</code>', '<code>nextPageToken</code>', '<code>skip</code>') . '</li>';
	print '<li>' . __('Only the columns and rows your Cacti permissions allow are listed and returned. Credentials such as SNMP communities and passwords are never available.') . '</li>';
	print '</ul>';

	rest_api_ui_help_end();

	foreach ($entries as $entry) {
		if ($selected === 'all' || $entry['path'] === $selected) {
			rest_api_ui_column_table($entry);
		}
	}
}

/**
 * Graph Export help: pick a graph template and see the columns every graph
 * of that template returns from /graphs/{id}:export, with example requests
 * and the available time spans.
 *
 * @param int $user_id User id.
 *
 * @return void
 */
function rest_api_docs_export(int $user_id) : void {
	rest_api_docs_header();

	$res = rest_api_resource('graphTemplates');

	if ($res === null || !rest_api_resource_allowed($res, $user_id) || !rest_api_user_has_realm($user_id, rest_api_resource('graphs')['realm'] ?? [])) {
		html_start_box(__('Graph Export'), '100%', false, 3, 'center', '');
		print "<tr class='even'><td>" . __('Your account cannot view graphs or graph templates.') . '</td></tr>';
		html_end_box();

		return;
	}

	$templates = rest_api_rows(db_fetch_assoc('SELECT gt.id, gt.name, COUNT(gl.id) AS graphs
		FROM graph_templates AS gt
		INNER JOIN graph_local AS gl
		ON gl.graph_template_id = gt.id
		GROUP BY gt.id, gt.name
		ORDER BY gt.name'));

	$selected = rest_api_int(get_filter_request_var('template_id'));

	if (!in_array($selected, array_map('intval', array_column($templates, 'id')), true)) {
		$selected = cacti_sizeof($templates) ? (int) $templates[0]['id'] : 0;
	}

	$base = rest_api_ui_absolute_base();

	print "<form method='get' class='restApiFilter' action='" . html_escape(rest_api_ui_url('rest_api.php')) . "'><input type='hidden' name='tab' value='export'>";

	html_start_box(__('Export Columns by Graph Template'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td><table class='filterTable'><tr><td>" . __('Graph Template') . "</td><td><select name='template_id' class='restApiAutoSubmit'>";

	foreach ($templates as $t) {
		print "<option value='" . (int) $t['id'] . "'" . ((int) $t['id'] === $selected ? ' selected' : '') . '>' . html_escape($t['name']) . ' (' . __('%d graphs', (int) $t['graphs']) . ')</option>';
	}

	print "</select></td><td><button type='submit' class='ui-button ui-corner-all ui-widget'>" . __esc('Show') . '</button></td></tr></table></td></tr>';

	html_end_box();

	print '</form>';

	rest_api_ui_help_start('export', __('Graph Data Export'));

	print '<p>' . __('%s returns the same content as Cacti\'s graph export (Export Graph CSV): Title, Vertical Label, Start and End Date, Step, Total, Expected and Missing Rows, Graph ID, Host ID, Nth Percentile and Summation lines, then one row per step with a value for each exported graph item.', '<code>GET /graphs/{id}:export</code>') . '</p>';
	print '<ul class="restApiHelp">';
	print '<li>' . __('Time range: %s with a Cacti time span name or id (the graph page time selector, anchored at the last poller run like Cacti, or %s), or %s and %s as unix time, relative (%s) or a date (%s). Without either, your Cacti default time span is used.', '<code>timespan=last_day</code>', '<code>anchor=now</code>', '<code>start</code>', '<code>end</code>', '<code>-6h</code>', '<code>2026-12-01T08:00:00Z</code>') . '</li>';
	print '<li>' . __('Columns: %s returns only those columns. The columns are numbered in graph item order; the table below lists them for every graph of the chosen template.', '<code>columns=col1,col3</code>') . '</li>';
	print '<li>' . __('%s returns the CSV layout of Cacti\'s export instead of JSON.', '<code>format=csv</code>') . '</li>';
	print '<li>' . __('Per graph, %s gives the columns with the legends filled in; per template, %s.', '<code>/graphs/{id}:listColumns</code>', '<code>/graphTemplates/{id}:listColumns</code>') . '</li>';
	print '</ul>';

	rest_api_ui_help_end();

	if ($selected > 0) {
		$columns = rest_api_template_export_columns($selected);
		$graph   = db_fetch_cell_prepared('SELECT gl.id
			FROM graph_local AS gl
			WHERE gl.graph_template_id = ?
			AND gl.id IN (' . rest_api_acl_graph_sql($user_id) . ')
			ORDER BY gl.id
			LIMIT 1',
			[$selected]);

		html_start_box(__('Columns Returned by /graphs/{id}:export'), '100%', false, 3, 'center', '');

		rest_api_ui_header([
			['display' => __('Column'), 'nohide' => true],
			['display' => __('Legend (CSV header)'), 'nohide' => true],
			__('Item Type'),
			__('Data Source'),
			__('Consolidation'),
			__('CDEF'),
		]);

		if (!cacti_sizeof($columns)) {
			print "<tr class='tableRow'><td colspan='6'><em>" . __('This template has no exportable items (only AREA, STACK and LINE items without a VDEF are exported).') . '</em></td></tr>';
		}

		foreach ($columns as $column) {
			form_alternate_row('', true);

			print "<td class='restApiMono'>" . html_escape($column['name']) . '</td>';
			print '<td>' . html_escape($column['legend']) . '</td>';
			print '<td>' . html_escape($column['item_type']) . '</td>';
			print "<td class='restApiMono'>" . html_escape($column['data_source']) . '</td>';
			print '<td>' . html_escape($column['consolidation_function']) . '</td>';
			print '<td>' . html_escape($column['cdef'] ?? '') . '</td>';

			form_end_row();
		}

		html_end_box();

		$names   = array_column($columns, 'name');
		$example = $graph ? rest_api_int($graph) : '{id}';
		$sample  = implode(',', array_slice($names, 0, 2));

		html_start_box(__('Examples'), '100%', false, 3, 'center', '');

		print "<tr class='even'><td>";
		print '<p>' . __('Legend variables such as |host_description| or |query_ifName| are filled in per graph. Graphs of this template you may see:') . ' <code>' . html_escape(rest_api_base_url() . '/graphTemplates/' . $selected . '/graphs?readMask=id,title') . '</code></p>';
		print "<pre class='restApiExample'>";
		print html_escape("curl -g -H 'Authorization: Bearer <key>' \\\n  '" . $base . '/graphs/' . $example . ':export?timespan=last_day' . ($sample !== '' ? '&columns=' . $sample : '') . "'") . "\n\n";
		print html_escape("curl -g -H 'Authorization: Bearer <key>' \\\n  '" . $base . '/graphs/' . $example . ":export?start=2026-12-01T00:00:00Z&end=2026-12-02T00:00:00Z&format=csv'");
		print '</pre></td></tr>';

		html_end_box();
	}

	rest_api_ui_help_start('timespans', __('Time Spans (timespan=)'), true);

	rest_api_ui_header([__('Id'), __('Name'), __('timespan='), rest_api_ui_num(__('Current Start')), rest_api_ui_num(__('Current End'))]);

	foreach (rest_api_timespans() as $span) {
		[$start, $end] = rest_api_timespan_window($span['id'], 'poller', $user_id);

		form_alternate_row('', true);

		print '<td>' . (int) $span['id'] . '</td>';
		print '<td>' . html_escape($span['name']) . '</td>';
		print "<td class='restApiMono'>" . html_escape($span['slug']) . '</td>';
		print "<td class='right'>" . date('Y-m-d H:i:s', $start) . '</td>';
		print "<td class='right'>" . date('Y-m-d H:i:s', $end) . '</td>';

		form_end_row();
	}

	rest_api_ui_help_end(true);
}
