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
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require('./include/auth.php');
require_once(CACTI_PATH_LIBRARY . '/credentials.php');

$actions = [
	1 => __('Delete'),
	2 => __('Enable'),
	3 => __('Disable'),
];

set_default_action();

switch (get_request_var('action')) {
	case 'save':
		// form_save() always redirects, so the request never falls through
		form_save();
	case 'actions':
		form_actions();

		break;
	case 'ajax_test':
		// provider_ajax_test() always ends the request, so it never falls through
		provider_ajax_test();
	case 'edit':
		top_header();

		provider_edit();

		bottom_footer();

		break;
	default:
		top_header();

		provider_list();

		bottom_footer();

		break;
}

/**
 * Persist a provider instance from the edit form. Secret configuration fields
 * (tokens, keys, client secrets) are encrypted with the Cacti core secret
 * functions; a blank secret on an existing provider keeps the previously stored
 * value. Switching the provider type replaces the type-specific configuration
 * entirely (the user is warned client-side first).
 *
 * @return never
 */
function form_save(): never {
	/* saving changes state: require POST so the request carries Cacti's CSRF
	 * token and cannot be triggered through a crafted GET link */
	if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== 'POST') {
		cacti_redirect('credential_providers.php');
	}

	if (!isset_request_var('save_component_provider')) {
		cacti_redirect('credential_providers.php');
	}

	get_filter_request_var('id');

	$id   = get_nfilter_request_var('id');
	$type = get_nfilter_request_var('type');

	$driver = credentials_provider_driver($type);

	if ($driver === null) {
		raise_message('prov_badtype', __('The selected provider type is not valid.'), MESSAGE_LEVEL_ERROR);
		cacti_redirect('credential_providers.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null]);
	}

	$name = trim(get_nfilter_request_var('name'));

	if ($name == '') {
		raise_message('prov_noname', __('A provider name is required.'), MESSAGE_LEVEL_ERROR);
		cacti_redirect('credential_providers.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
	}

	$config_fields = $driver->configFields();

	// previous row + properties, used to preserve unchanged secrets
	$prev_props = [];
	$prev_type  = '';

	if (!empty($id)) {
		$existing = db_fetch_row_prepared('SELECT * FROM credential_providers WHERE id = ?', [$id]);

		if (is_array($existing) && cacti_sizeof($existing)) {
			$prev_type = $existing['type'];

			if ($prev_type == $type) {
				$prev_props = credentials_provider_properties($existing);
			}
		}
	}

	// if any secret is being set and core encryption is unavailable, fail closed
	$needs_encryption = false;

	foreach ($config_fields as $fname => $field) {
		if (!empty($field['secret']) && (isset_request_var($fname) ? get_nfilter_request_var($fname) : '') !== '') {
			$needs_encryption = true;
		}
	}

	if ($needs_encryption && !credentials_encryption_available()) {
		raise_message('prov_noenc', __('Cannot store a secret: the Cacti core secret encryption functions are unavailable on this installation.'), MESSAGE_LEVEL_ERROR);
		cacti_redirect('credential_providers.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
	}

	// refuse an address, header value or path the driver would never send
	$submitted = [];

	foreach ($config_fields as $fname => $field) {
		$submitted[$fname] = isset_request_var($fname) ? (string) get_nfilter_request_var($fname) : '';
	}

	$config_errors = credentials_provider_validate_config($type, $submitted);

	if (cacti_sizeof($config_errors)) {
		raise_message('prov_invalid_' . array_key_first($config_errors), (string) reset($config_errors), MESSAGE_LEVEL_ERROR);
		cacti_redirect('credential_providers.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
	}

	/* a stored secret only stays valid for the destination it was entered for:
	 * when the address, account, region, auth method or TLS trust changes,
	 * every stored secret has to be entered again */
	$destination_fields  = ['address', 'vault_url', 'appliance_url', 'endpoint', 'region', 'account', 'tenant_id', 'project_id', 'namespace', 'auth_method', 'use_instance_role', 'use_instance_sa', 'tls_verify', 'ca_bundle_path'];
	$destination_changed = false;

	if (cacti_sizeof($prev_props)) {
		foreach ($destination_fields as $fname) {
			if (isset($config_fields[$fname])) {
				$posted = isset_request_var($fname) ? (string) get_nfilter_request_var($fname) : '';

				if ($posted !== (string) ($prev_props[$fname] ?? '')) {
					$destination_changed = true;
				}
			}
		}
	}

	$props = [];

	foreach ($config_fields as $fname => $field) {
		if (!empty($field['secret'])) {
			$posted = isset_request_var($fname) ? get_nfilter_request_var($fname) : '';

			// short secrets (textbox_password) require a matching confirm box
			if (empty($field['long'])) {
				$confirm = isset_request_var($fname . '_confirm') ? get_nfilter_request_var($fname . '_confirm') : $posted;

				if ($posted !== $confirm) {
					raise_message('prov_mismatch', __('The value and its confirmation for \'%s\' do not match.', $field['friendly_name']), MESSAGE_LEVEL_ERROR);
					cacti_redirect('credential_providers.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
				}
			}

			if ($posted === '') {
				if (isset_request_var($fname . '_clear')) {
					if (!empty($field['required'])) {
						raise_message('prov_req_' . $fname, __('\'%s\' is required.', $field['friendly_name']), MESSAGE_LEVEL_ERROR);
						cacti_redirect('credential_providers.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
					}

					// an optional secret the user chose to clear stays empty
					continue;
				}

				if (isset($prev_props[$fname]) && $prev_props[$fname] !== '') {
					if ($destination_changed) {
						raise_message('prov_reenter_' . $fname, __('The provider destination changed, so \'%s\' must be entered again.', $field['friendly_name']), MESSAGE_LEVEL_ERROR);
						cacti_redirect('credential_providers.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
					}

					$props[$fname] = $prev_props[$fname];
				} elseif (!empty($field['required'])) {
					raise_message('prov_req_' . $fname, __('\'%s\' is required.', $field['friendly_name']), MESSAGE_LEVEL_ERROR);
					cacti_redirect('credential_providers.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
				}
			} else {
				[$enc_ok, $enc_val] = credentials_try_encrypt($posted);

				if (!$enc_ok) {
					raise_message('prov_encfail', __('Could not encrypt the secret. Verify the Cacti encryption key configuration and try again.'), MESSAGE_LEVEL_ERROR);
					cacti_redirect('credential_providers.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
				}

				$props[$fname] = $enc_val;
			}
		} else {
			$value = isset_request_var($fname) ? get_nfilter_request_var($fname) : '';

			if ($field['method'] == 'drop_array' && isset($field['array']) && !array_key_exists($value, $field['array'])) {
				$value = $field['default'] ?? '';
			}

			if ($value === '' && !empty($field['required'])) {
				raise_message('prov_req_' . $fname, __('\'%s\' is required.', $field['friendly_name']), MESSAGE_LEVEL_ERROR);
				cacti_redirect('credential_providers.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
			}

			$props[$fname] = $value;
		}
	}

	$encoded_props = json_encode($props);

	if ($encoded_props === false) {
		raise_message('prov_encode', __('The provider could not be saved because one of its fields contains invalid characters. Please re-enter the affected values and try again.'), MESSAGE_LEVEL_ERROR);
		cacti_redirect('credential_providers.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
	}

	$save                = [];
	$save['id']          = $id;
	$save['name']        = $name;
	$save['description'] = get_nfilter_request_var('description');
	$save['type']        = $type;
	$save['enabled']     = isset_request_var('enabled') ? 'on' : '';
	$save['properties']  = $encoded_props;

	$new_id = sql_save($save, 'credential_providers');

	if ($new_id) {
		credentials_replicate_config();

		raise_message('prov_saved', __('Secret provider saved.'), MESSAGE_LEVEL_INFO);
		cacti_redirect('credential_providers.php', ['action' => 'edit', 'id' => $new_id]);
	}

	raise_message('prov_savefail', __('Failed to save the secret provider.'), MESSAGE_LEVEL_ERROR);
	cacti_redirect('credential_providers.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
}

/**
 * Process the bulk action form (delete / enable / disable). A provider that is
 * still referenced by one or more credentials is not deleted, so credentials
 * never silently lose their secret source.
 *
 * @return void
 */
function form_actions(): void {
	global $actions;

	/* bulk actions are state-changing: require POST so the request carries
	 * Cacti's CSRF token and cannot be triggered through a crafted GET */
	if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== 'POST') {
		cacti_redirect('credential_providers.php');
	}

	if (isset_request_var('selected_items')) {
		$selected_items = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected_items != false) {
			$action = get_nfilter_request_var('drp_action');

			foreach ($selected_items as $id) {
				$id = intval($id);

				if ($action == '1') {
					/* delete under a transaction that locks the provider row, so a
					 * concurrent credential save (which locks the same row before
					 * persisting) cannot slip a reference in between the usage
					 * count and the delete and leave an orphaned credential */
					db_execute('START TRANSACTION');
					db_fetch_row_prepared('SELECT id FROM credential_providers WHERE id = ? FOR UPDATE', [$id]);

					$in_use = db_fetch_cell_prepared('SELECT COUNT(*) FROM credentials WHERE provider_id = ?', [$id]);

					if ($in_use > 0) {
						db_execute('ROLLBACK');
						raise_message('prov_inuse_' . $id, __('A provider still used by %d credential(s) was not deleted.', $in_use), MESSAGE_LEVEL_WARN);
					} else {
						db_execute_prepared('DELETE FROM credential_providers WHERE id = ?', [$id]);
						db_execute('COMMIT');
					}
				} elseif ($action == '2') {
					db_execute_prepared('UPDATE credential_providers SET enabled = \'on\' WHERE id = ?', [$id]);
				} elseif ($action == '3') {
					db_execute_prepared('UPDATE credential_providers SET enabled = \'\' WHERE id = ?', [$id]);
				}
			}

			credentials_replicate_config();
		}

		cacti_redirect('credential_providers.php');
	}

	$ilist  = '';
	$iarray = [];

	foreach (array_keys($_POST) as $var) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			input_validate_input_number($matches[1], 'chk_id');

			$name = db_fetch_cell_prepared('SELECT name
				FROM credential_providers
				WHERE id = ?',
				[$matches[1]]);

			if ($name !== false && $name !== null) {
				$ilist .= '<li>' . html_escape($name) . '</li>';
				$iarray[] = (int) $matches[1];
			}
		}
	}

	$form_data = [
		'general' => [
			'page'       => 'credential_providers.php',
			'actions'    => $actions,
			'optvar'     => 'drp_action',
			'item_array' => $iarray,
			'item_list'  => $ilist,
		],
		'options' => [
			1 => [
				'message' => __('Delete the following secret provider(s)?'),
				'cont'    => __('Delete'),
			],
			2 => [
				'message' => __('Enable the following secret provider(s)?'),
				'cont'    => __('Enable'),
			],
			3 => [
				'message' => __('Disable the following secret provider(s)?'),
				'cont'    => __('Disable'),
			],
		],
	];

	form_continue_confirmation($form_data);
}

/**
 * AJAX endpoint: run a saved provider's connectivity/auth self-test and return
 * the outcome as JSON. State-reading but network-touching, so it requires POST
 * (carrying Cacti's CSRF token) and the Manage Credentials realm, which
 * include/auth.php enforces for this page.
 *
 * @return never
 */
function provider_ajax_test(): never {
	header('Content-Type: application/json; charset=utf-8');

	if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== 'POST') {
		print json_encode(['ok' => false, 'message' => __('Invalid request method.')]);

		exit;
	}

	get_filter_request_var('id');

	$id = (int) get_request_var('id');

	if ($id <= 0) {
		print json_encode(['ok' => false, 'message' => __('Save the provider before testing it.')]);

		exit;
	}

	[$ok, $message] = credentials_provider_test($id);

	print json_encode(['ok' => (bool) $ok, 'message' => $message]);

	exit;
}

/**
 * Render the provider management list.
 *
 * @return void
 */
function provider_list(): void {
	global $actions;

	$filters = [
		'rows' => [
			'filter'  => FILTER_VALIDATE_INT,
			'default' => read_config_option('num_rows_table'),
		],
		'page' => [
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '1',
		],
		'filter' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string'],
		],
		'sort_column' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'name',
			'options' => ['options' => 'sanitize_search_string'],
		],
		'sort_direction' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => ['options' => 'sanitize_search_string'],
		],
	];

	validate_store_request_vars($filters, 'sess_credprov');

	$allowed_sort = [
		'name'         => 'name',
		'type'         => 'type',
		'description'  => 'description',
		'enabled'      => 'enabled',
		'last_updated' => 'last_updated',
	];

	$sort_key    = get_request_var('sort_column');
	$sort_column = $allowed_sort[$sort_key] ?? 'name';
	$sort_dir    = (strtoupper(get_request_var('sort_direction')) == 'DESC') ? 'DESC' : 'ASC';

	$sql_where = '';
	$params    = [];

	if (get_request_var('filter') != '') {
		$sql_where = 'WHERE (name LIKE ? OR description LIKE ?)';
		$params[]  = '%' . get_request_var('filter') . '%';
		$params[]  = '%' . get_request_var('filter') . '%';
	}

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*) FROM credential_providers $sql_where", $params);

	$rows_per_page = get_request_var('rows');

	if ($rows_per_page == -1) {
		$rows_per_page = $total_rows;
	}

	$rows_per_page = max(1, (int) $rows_per_page);
	$page          = max(1, (int) get_request_var('page'));
	$sql_limit     = ' LIMIT ' . ($rows_per_page * ($page - 1)) . ',' . $rows_per_page;

	$providers = db_fetch_assoc_prepared("SELECT *
		FROM credential_providers
		$sql_where
		ORDER BY $sort_column $sort_dir
		$sql_limit", $params);

	$type_labels = credentials_provider_type_options();

	?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute(); ?>>
	function applyFilter() {
		strURL  = 'credential_providers.php?header=false';
		strURL += '&filter=' + encodeURIComponent($('#filter').val());
		strURL += '&rows='   + encodeURIComponent($('#rows').val());
		strURL += '&page=1';
		loadUrl({ url: strURL });
	}

	function clearFilter() {
		strURL = 'credential_providers.php?clear=true&header=false';
		loadUrl({ url: strURL });
	}

	$(function() {
		$('#refresh').click(function() { applyFilter(); });
		$('#clear').click(function() { clearFilter(); });
		$('#form_providers').submit(function(event) {
			event.preventDefault();
			applyFilter();
		});
	});
	</script>
	<?php

	html_start_box(__('Secret Providers'), '100%', false, 3, 'center', 'credential_providers.php?action=edit');

	?>
	<tr class='even noprint'>
		<td>
		<form id='form_providers' action='credential_providers.php' method='get'>
			<table class='filterTable' role='presentation'>
				<tr>
					<td><label for='filter'><?php print __('Search'); ?></label></td>
					<td>
						<input type='text' class='ui-state-default ui-corner-all' id='filter' size='30' value='<?php print html_escape_attr(get_request_var('filter')); ?>'>
					</td>
					<td><label for='rows'><?php print __('Providers'); ?></label></td>
					<td>
						<select id='rows'>
							<option value='-1'<?php if (get_request_var('rows') == '-1') {
								print ' selected';
							}?>><?php print __('All'); ?></option>
							<?php
							$row_options = [10, 20, 30, 50, 100, 250, 500];

	foreach ($row_options as $r) {
		print "<option value='$r'" . (get_request_var('rows') == $r ? ' selected' : '') . ">$r</option>";
	}
	?>
						</select>
					</td>
					<td>
						<span>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='refresh' value='<?php print __esc('Go'); ?>'>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='clear' value='<?php print __esc('Clear'); ?>'>
						</span>
					</td>
				</tr>
			</table>
		</form>
		</td>
	</tr>
	<?php

	html_end_box();

	$nav = html_nav_bar('credential_providers.php', MAX_DISPLAY_PAGES, $page, $rows_per_page, $total_rows, 6, __('Secret Providers'), 'page', 'main');

	print $nav;

	form_start('credential_providers.php', 'chk');

	html_start_box('', '100%', false, 3, 'center', '');

	$display_text = [
		'name'         => ['display' => __('Name'),         'sort' => 'ASC', 'align' => 'left'],
		'type'         => ['display' => __('Type'),         'sort' => 'ASC', 'align' => 'left'],
		'description'  => ['display' => __('Description'),   'sort' => 'ASC', 'align' => 'left', 'nohide' => true],
		'enabled'      => ['display' => __('Enabled'),      'sort' => 'ASC', 'align' => 'left'],
		'last_updated' => ['display' => __('Last Updated'), 'sort' => 'DESC', 'align' => 'left'],
	];

	html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	if (cacti_sizeof($providers)) {
		foreach ($providers as $row) {
			$type_name = $type_labels[$row['type']] ?? $row['type'];

			form_alternate_row('line' . $row['id'], true);

			form_selectable_cell('<a class="linkEditMain" href="' . html_escape_attr('credential_providers.php?action=edit&id=' . $row['id']) . '">' . html_escape($row['name']) . '</a>', $row['id']);
			form_selectable_cell(html_escape($type_name), $row['id']);
			form_selectable_cell(html_escape($row['description']), $row['id']);
			form_selectable_cell($row['enabled'] == 'on' ? __('Yes') : __('No'), $row['id']);
			form_selectable_cell(html_escape($row['last_updated']), $row['id']);
			form_checkbox_cell($row['name'], $row['id']);

			form_end_row();
		}
	} else {
		print "<tr class='tableRow odd'><td colspan='6'><em>" . __('No Secret Providers Found') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($providers)) {
		print $nav;
	}

	draw_actions_dropdown($actions);

	form_end();
}

/**
 * Render the add/edit form for a single provider instance. Base fields (name,
 * description, type, enabled) are followed by the fields specific to the
 * selected provider type; secret fields are rendered masked.
 *
 * @return void
 */
function provider_edit(): void {
	global $config;

	get_filter_request_var('id');

	$id  = isempty_request_var('id') ? 0 : get_request_var('id');
	$row = ['id' => 0, 'name' => '', 'description' => '', 'type' => '', 'enabled' => 'on'];

	if (!empty($id)) {
		$fetched = db_fetch_row_prepared('SELECT * FROM credential_providers WHERE id = ?', [$id]);

		if (is_array($fetched) && cacti_sizeof($fetched)) {
			$row = $fetched;
		} else {
			$id = 0;
		}
	}

	$props   = credentials_provider_properties($row);
	$options = credentials_provider_type_options();

	if (isset_request_var('type') && credentials_provider_driver(get_nfilter_request_var('type')) !== null) {
		$type = get_nfilter_request_var('type');
	} elseif ($row['type'] != '' && credentials_provider_driver($row['type']) !== null) {
		$type = $row['type'];
	} else {
		$type = key($options);
	}

	if ($type != $row['type']) {
		$props = [];
	}

	$driver = credentials_provider_driver($type);

	$header = ($id > 0) ? __esc('Secret Provider [edit: %s]', $row['name']) : __('Secret Provider [new]');

	$fields = [
		'name' => [
			'method'        => 'textbox',
			'friendly_name' => __('Name'),
			'description'   => __('A unique, meaningful name for this provider instance.'),
			'value'         => $row['name'],
			'max_length'    => 128,
			'size'          => 60,
		],
		'description' => [
			'method'        => 'textbox',
			'friendly_name' => __('Description'),
			'description'   => __('An optional description of this provider instance.'),
			'value'         => $row['description'],
			'max_length'    => 255,
			'size'          => 60,
		],
		'type' => [
			'method'        => 'drop_array',
			'friendly_name' => __('Provider Type'),
			'description'   => __('The external secret store this provider connects to. Changing the type on an existing provider discards the previously stored type-specific configuration when you save.'),
			'value'         => $type,
			'array'         => $options,
		],
		'enabled' => [
			'method'        => 'checkbox',
			'friendly_name' => __('Enabled'),
			'description'   => __('Whether this provider is available to resolve credential secrets.'),
			'value'         => $row['enabled'],
			'default'       => 'on',
			'form_id'       => $id,
		],
	];

	if ($driver !== null) {
		if ($driver->description() !== '') {
			$fields['type']['description'] .= '<br><br><em>' . $driver->description() . '</em>';
		}

		foreach ($driver->configFields() as $fname => $f) {
			$field = [
				'friendly_name' => $f['friendly_name'] . (!empty($f['required']) ? ' *' : ''),
				'method'        => $f['method'],
				'description'   => $f['description'],
			];

			if ($f['method'] == 'drop_array') {
				$field['array'] = $f['array'];

				if (isset($f['default'])) {
					$field['default'] = $f['default'];
				}
			}

			if ($f['method'] == 'checkbox') {
				$field['default'] = $f['default'] ?? '';
				$field['form_id'] = $id;
			}

			if ($f['method'] == 'textbox' || $f['method'] == 'textbox_password') {
				$field['max_length'] = $f['max_length'] ?? 255;
				$field['size']       = 60;
			}

			if ($f['method'] == 'textarea') {
				$field['textarea_rows'] = !empty($f['long']) ? 8 : 4;
				$field['textarea_cols'] = 60;
				$field['class']         = 'textAreaNotes';
			}

			if (!empty($f['secret'])) {
				// never echo a stored secret back to the browser
				$field['value'] = '';

				if ($field['method'] == 'textbox_password' && credentials_secret_is_set($props, $fname)) {
					/* core notes the stored value and offers its clear checkbox; the
					 * placeholder only tells it a value exists and is never printed */
					$field['secret']  = true;
					$field['value']   = 'stored';
					$field['form_id'] = $id;
				} elseif (credentials_secret_is_set($props, $fname)) {
					$field['description'] .= '<br><br><strong>' . __('A value is currently stored (encrypted).') . '</strong> ' . __('Leave this blank to keep it, or enter a new value to replace it.');
				} else {
					$field['description'] .= '<br><br><em>' . __('No value stored yet.') . '</em>';
				}
			} elseif ($f['method'] == 'checkbox') {
				$field['value'] = $props[$fname] ?? $f['default'] ?? '';
			} else {
				$field['value'] = $props[$fname] ?? $f['default'] ?? '';
			}

			$fields[$fname] = $field;
		}
	}

	$fields['original_type'] = [
		'method' => 'hidden',
		'value'  => $row['type'],
	];

	$fields['id'] = [
		'method' => 'hidden_zero',
		'value'  => $row['id'],
	];

	$fields['save_component_provider'] = [
		'method' => 'hidden',
		'value'  => '1',
	];

	form_start('credential_providers.php', 'provider_edit');

	html_start_box($header, '100%', true, 3, 'center', '');

	// form_start() above opens the form, so draw_edit_form() must not open a second one
	draw_edit_form([
		'config' => ['no_form_tag' => true],
		'fields' => $fields,
	]);

	html_end_box(true, true);

	if ($id > 0) {
		?>
		<div style='margin:8px 0;'>
			<input type='button' class='ui-button ui-corner-all ui-widget' id='provider_test' value='<?php print __esc('Test Connection'); ?>'>
			<span id='provider_test_result' style='margin-left:10px;'></span>
		</div>
		<?php
	}

	?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute(); ?>>
	var providerId           = <?php print (int) $row['id']; ?>;
	var providerOriginalType = <?php print json_encode($row['type']); ?>;
	var providerStrings      = <?php print json_encode([
		'title'    => __('Change Provider Type?'),
		'body'     => __('Changing the Provider Type will discard the configuration stored for the current type when you save this provider. Do you want to continue?'),
		'continue' => __('Continue'),
		'cancel'   => __('Cancel'),
		'testing'  => __('Testing...'),
		'failed'   => __('The test request failed.'),
	], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

	(function() {
		function initProviderForm() {
			var typeSelect = $('#type');

			if (typeSelect.length) {
				var lastType = typeSelect.val();

				function reloadForType(newType) {
					var url = 'credential_providers.php?action=edit&type=' + encodeURIComponent(newType);

					if (providerId > 0) {
						url += '&id=' + providerId;
					}

					/* reload the form in place via an AJAX callback rather than a
					   full page navigation; force past the unsaved-changes check
					   because switching the type intentionally rebuilds the form */
					loadUrl({ url: url, force: true });
				}

				typeSelect.off('change.provider').on('change.provider', function() {
					var newType = $(this).val();

					if (newType === lastType) {
						return;
					}

					if (providerId > 0 && newType !== providerOriginalType) {
						var $dlg = $('<div></div>').attr('title', providerStrings.title).html('<p>' + providerStrings.body + '</p>');

						$dlg.dialog({
							modal: true,
							width: 480,
							resizable: false,
							close: function() {
								typeSelect.val(lastType).trigger('change.select2');
								$(this).remove();
							},
							buttons: [
								{
									text: providerStrings['continue'],
									class: 'ui-button ui-corner-all ui-widget',
									click: function() { lastType = newType; $(this).dialog('close'); reloadForType(newType); }
								},
								{
									text: providerStrings.cancel,
									class: 'ui-button ui-corner-all ui-widget',
									click: function() { $(this).dialog('close'); }
								}
							]
						});
					} else {
						lastType = newType;
						reloadForType(newType);
					}
				});
			}

			$('#provider_test').off('click.provider').on('click.provider', function() {
				var $result = $('#provider_test_result');
				$result.css('color', '').text(providerStrings.testing);

				$.ajax({
					url: 'credential_providers.php?action=ajax_test',
					type: 'POST',
					data: { id: providerId, __csrf_magic: (typeof csrfMagicToken !== 'undefined' ? csrfMagicToken : '') },
					dataType: 'json'
				}).done(function(data) {
					if (data && data.ok) {
						$result.css('color', 'green').text('\u2714 ' + data.message);
					} else {
						$result.css('color', 'red').text('\u2718 ' + (data && data.message ? data.message : providerStrings.failed));
					}
				}).fail(function() {
					$result.css('color', 'red').text('\u2718 ' + providerStrings.failed);
				});
			});
		}

		// bind after cactiReady(), which unbinds the form controls on a full page load
		$(function() {
			initProviderForm();
		});
	})();
	</script>
	<?php

	form_save_button('credential_providers.php', 'return', 'id');
}
