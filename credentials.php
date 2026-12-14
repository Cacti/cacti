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
	case 'edit':
		top_header();

		credentials_edit();

		bottom_footer();

		break;
	default:
		top_header();

		credentials_list();

		bottom_footer();

		break;
}

/**
 * Persist a credential from the edit form. Secret fields are encrypted with the
 * Cacti core secret functions; a blank secret on an existing credential keeps
 * the previously stored value. Switching the credential type replaces the
 * type-specific properties entirely (the user is warned client-side first).
 *
 * @return never
 */
function form_save(): never {
	/* saving changes state: require POST so the request carries Cacti's CSRF
	 * token and cannot be triggered through a crafted GET link */
	if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== 'POST') {
		cacti_redirect('credentials.php');
	}

	if (!isset_request_var('save_component_credential')) {
		cacti_redirect('credentials.php');
	}

	get_filter_request_var('id');

	$id   = get_nfilter_request_var('id');
	$type = get_nfilter_request_var('type');

	$definition = credentials_get_type($type);

	if ($definition === false) {
		raise_message('cred_badtype', __('The selected credential type is not valid.'), MESSAGE_LEVEL_ERROR);
		cacti_redirect('credentials.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null]);
	}

	$name = trim(get_nfilter_request_var('name'));

	if ($name == '') {
		raise_message('cred_noname', __('A credential name is required.'), MESSAGE_LEVEL_ERROR);
		cacti_redirect('credentials.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
	}

	/* the secret provider backing this credential: 0 = local encrypted store,
	 * otherwise a credential_providers row whose driver resolves references */
	$provider_id = isset_request_var('provider_id') ? (int) get_nfilter_request_var('provider_id') : 0;

	if ($provider_id > 0) {
		$provider_row = db_fetch_row_prepared('SELECT id, enabled FROM credential_providers WHERE id = ?', [$provider_id]);

		if (!is_array($provider_row) || !cacti_sizeof($provider_row)) {
			raise_message('cred_badprovider', __('The selected secret provider does not exist.'), MESSAGE_LEVEL_ERROR);
			cacti_redirect('credentials.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
		}

		if ($provider_row['enabled'] != 'on') {
			raise_message('cred_disprovider', __('The selected secret provider is disabled.'), MESSAGE_LEVEL_ERROR);
			cacti_redirect('credentials.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
		}
	}

	$use_provider = ($provider_id > 0);

	// previous row + properties, used to preserve unchanged secrets
	$prev_props = [];
	$prev_type  = '';
	$prev_owner = 0;

	if (!empty($id)) {
		$existing = db_fetch_row_prepared('SELECT * FROM credentials WHERE id = ?', [$id]);

		if (is_array($existing) && cacti_sizeof($existing)) {
			$prev_type     = $existing['type'];
			$prev_owner    = $existing['user_id'];
			$prev_provider = isset($existing['provider_id']) ? (int) $existing['provider_id'] : 0;

			/* only reuse stored properties when BOTH the type and the backing
			 * provider are unchanged; otherwise the stored secret fields hold a
			 * different kind of value (local ciphertext vs. provider reference)
			 * and a blank input must not silently preserve the old value */
			if ($prev_type == $type && $prev_provider == $provider_id) {
				$prev_props = credentials_properties($existing);
			}
		}
	}

	/* if any secret is being set and core encryption is unavailable, fail closed
	 * - provider-backed credentials store references, so they never encrypt */
	$needs_encryption = false;

	if (!$use_provider) {
		foreach ($definition['fields'] as $fname => $field) {
			if (!empty($field['secret'])) {
				$posted = isset_request_var($fname) ? get_nfilter_request_var($fname) : '';

				if ($posted !== '') {
					$needs_encryption = true;
				}
			}
		}
	}

	if ($needs_encryption && !credentials_encryption_available()) {
		raise_message('cred_noenc', __('Cannot store a secret: the Cacti core secret encryption functions are unavailable on this installation.'), MESSAGE_LEVEL_ERROR);
		cacti_redirect('credentials.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
	}

	$props = [];

	foreach ($definition['fields'] as $fname => $field) {
		$is_secret = !empty($field['secret']);

		if ($is_secret) {
			$posted = isset_request_var($fname) ? get_nfilter_request_var($fname) : '';

			if ($use_provider) {
				/* a provider-backed secret stores a reference (a path/locator),
				 * not ciphertext: keep it in clear, it is not itself a secret */
				if ($posted === '' && !empty($field['required'])) {
					raise_message('cred_req_' . $fname, __('A reference for \'%s\' is required.', $field['friendly_name']), MESSAGE_LEVEL_ERROR);
					cacti_redirect('credentials.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type, 'provider_id' => $provider_id]);
				}

				$props[$fname] = $posted;

				continue;
			}

			// short secrets (textbox_password) require a matching confirm box
			if (empty($field['long'])) {
				$confirm = isset_request_var($fname . '_confirm') ? get_nfilter_request_var($fname . '_confirm') : $posted;

				if ($posted !== $confirm) {
					raise_message('cred_mismatch', __('The value and its confirmation for \'%s\' do not match.', $field['friendly_name']), MESSAGE_LEVEL_ERROR);
					cacti_redirect('credentials.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
				}
			}

			if ($posted === '') {
				if (isset_request_var($fname . '_clear')) {
					if (!empty($field['required'])) {
						raise_message('cred_req_' . $fname, __('\'%s\' is required.', $field['friendly_name']), MESSAGE_LEVEL_ERROR);
						cacti_redirect('credentials.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
					}

					// an optional secret the user chose to clear stays empty
					continue;
				}

				// keep the existing encrypted value when left blank
				if (isset($prev_props[$fname]) && $prev_props[$fname] !== '') {
					$props[$fname] = $prev_props[$fname];
				} elseif (!empty($field['required'])) {
					// required with no preserved value (new, or a type switch cleared it)
					raise_message('cred_req_' . $fname, __('\'%s\' is required.', $field['friendly_name']), MESSAGE_LEVEL_ERROR);
					cacti_redirect('credentials.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
				}
			} else {
				[$enc_ok, $enc_val] = credentials_try_encrypt($posted);

				if (!$enc_ok) {
					raise_message('cred_encfail', __('Could not encrypt the secret. Verify the Cacti encryption key configuration and try again.'), MESSAGE_LEVEL_ERROR);
					cacti_redirect('credentials.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
				}

				$props[$fname] = $enc_val;
			}
		} else {
			$value = isset_request_var($fname) ? get_nfilter_request_var($fname) : '';

			// constrain drop_array values to their declared options
			if ($field['method'] == 'drop_array' && isset($field['array']) && !array_key_exists($value, $field['array'])) {
				$value = $field['default'] ?? '';
			}

			if ($value === '' && !empty($field['required'])) {
				raise_message('cred_req_' . $fname, __('\'%s\' is required.', $field['friendly_name']), MESSAGE_LEVEL_ERROR);
				cacti_redirect('credentials.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
			}

			$props[$fname] = $value;
		}
	}

	$cross_error = credentials_cross_field_error($type, $props);

	if ($cross_error !== '') {
		raise_message('cred_cross', $cross_error, MESSAGE_LEVEL_ERROR);
		cacti_redirect('credentials.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
	}

	$encoded_props = json_encode($props);

	/* an invalid-UTF-8 byte in any field makes json_encode() return false; refuse
	   to persist it so sql_save() cannot blank the stored properties - including
	   the encrypted secrets preserved above - while still reporting success */
	if ($encoded_props === false) {
		raise_message('cred_encode', __('The credential could not be saved because one of its fields contains invalid characters. Please re-enter the affected values and try again.'), MESSAGE_LEVEL_ERROR);
		cacti_redirect('credentials.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
	}

	$save                = [];
	$save['id']          = $id;
	$save['name']        = $name;
	$save['description'] = get_nfilter_request_var('description');
	$save['type']        = $type;
	$save['provider_id'] = $provider_id;
	$save['enabled']     = isset_request_var('enabled') ? 'on' : '';
	$save['properties']  = $encoded_props;

	// preserve the original owner on edit; stamp the current user on create
	if (!empty($id) && !empty($prev_owner)) {
		$save['user_id'] = $prev_owner;
	} else {
		$save['user_id'] = ($_SESSION['sess_user_id'] ?? 0);
	}

	if ($provider_id > 0) {
		/* persist under a transaction that locks the provider row, so a
		 * concurrent provider delete (which locks the same row before counting
		 * references) cannot remove it between validation and save and leave
		 * this credential pointing at a missing provider */
		db_execute('START TRANSACTION');

		$locked = db_fetch_row_prepared('SELECT id, enabled FROM credential_providers WHERE id = ? FOR UPDATE', [$provider_id]);

		if (!is_array($locked) || !cacti_sizeof($locked) || $locked['enabled'] != 'on') {
			db_execute('ROLLBACK');
			raise_message('cred_provgone', __('The selected secret provider is no longer available. Please choose another provider.'), MESSAGE_LEVEL_ERROR);
			cacti_redirect('credentials.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
		}

		$new_id = sql_save($save, 'credentials');

		db_execute('COMMIT');
	} else {
		$new_id = sql_save($save, 'credentials');
	}

	if ($new_id) {
		credentials_replicate_config();

		raise_message('cred_saved', __('Credential saved.'), MESSAGE_LEVEL_INFO);
		cacti_redirect('credentials.php', ['action' => 'edit', 'id' => $new_id]);
	}

	raise_message('cred_savefail', __('Failed to save the credential.'), MESSAGE_LEVEL_ERROR);
	cacti_redirect('credentials.php', ['action' => 'edit', 'id' => $id > 0 ? $id : null, 'type' => $type]);
}

/**
 * Process the bulk action form (delete / enable / disable) against the selected
 * credentials.
 *
 * @return void
 */
function form_actions(): void {
	global $actions;

	/* bulk actions are state-changing: require POST so the request carries
	 * Cacti's CSRF token and cannot be triggered through a crafted GET */
	if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== 'POST') {
		cacti_redirect('credentials.php');
	}

	if (isset_request_var('selected_items')) {
		$selected_items = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected_items != false) {
			$action = get_nfilter_request_var('drp_action');

			foreach ($selected_items as $id) {
				$id = intval($id);

				if ($action == '1') {
					db_execute_prepared('DELETE FROM credentials WHERE id = ?', [$id]);
				} elseif ($action == '2') {
					db_execute_prepared('UPDATE credentials SET enabled = \'on\' WHERE id = ?', [$id]);
				} elseif ($action == '3') {
					db_execute_prepared('UPDATE credentials SET enabled = \'\' WHERE id = ?', [$id]);
				}
			}

			credentials_replicate_config();
		}

		cacti_redirect('credentials.php');
	}

	$ilist  = '';
	$iarray = [];

	foreach (array_keys($_POST) as $var) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			input_validate_input_number($matches[1], 'chk_id');

			$name = db_fetch_cell_prepared('SELECT name
				FROM credentials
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
			'page'       => 'credentials.php',
			'actions'    => $actions,
			'optvar'     => 'drp_action',
			'item_array' => $iarray,
			'item_list'  => $ilist,
		],
		'options' => [
			1 => [
				'message' => __('Delete the following credential(s)?'),
				'cont'    => __('Delete'),
			],
			2 => [
				'message' => __('Enable the following credential(s)?'),
				'cont'    => __('Enable'),
			],
			3 => [
				'message' => __('Disable the following credential(s)?'),
				'cont'    => __('Disable'),
			],
		],
	];

	form_continue_confirmation($form_data);
}

/**
 * Render the credential list with filtering, sorting, paging and bulk actions.
 *
 * @return void
 */
function credentials_list(): void {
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
		'type' => [
			'filter'  => FILTER_CALLBACK,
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

	validate_store_request_vars($filters, 'sess_cred');

	$allowed_sort = [
		'name'         => 'c.name',
		'type'         => 'c.type',
		'provider'     => 'provider',
		'description'  => 'c.description',
		'enabled'      => 'c.enabled',
		'owner'        => 'owner',
		'last_updated' => 'c.last_updated',
	];

	$sort_key    = get_request_var('sort_column');
	$sort_column = $allowed_sort[$sort_key] ?? 'c.name';
	$sort_dir    = (strtoupper(get_request_var('sort_direction')) == 'DESC') ? 'DESC' : 'ASC';

	$sql_where = '';
	$params    = [];

	if (get_request_var('filter') != '') {
		$sql_where = 'WHERE (c.name LIKE ? OR c.description LIKE ?)';
		$params[]  = '%' . get_request_var('filter') . '%';
		$params[]  = '%' . get_request_var('filter') . '%';
	}

	if (get_request_var('type') != '' && credentials_get_type(get_request_var('type')) !== false) {
		$sql_where .= ($sql_where == '' ? 'WHERE ' : ' AND ') . 'c.type = ?';
		$params[]   = get_request_var('type');
	}

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*)
		FROM credentials AS c
		$sql_where", $params);

	$rows_per_page = get_request_var('rows');

	if ($rows_per_page == -1) {
		$rows_per_page = $total_rows;
	}

	$rows_per_page = max(1, (int) $rows_per_page);
	$page          = max(1, (int) get_request_var('page'));
	$sql_limit     = ' LIMIT ' . ($rows_per_page * ($page - 1)) . ',' . $rows_per_page;

	$credentials = db_fetch_assoc_prepared("SELECT c.*, ua.username AS owner, cp.name AS provider
		FROM credentials AS c
		LEFT JOIN user_auth AS ua
		ON ua.id = c.user_id
		LEFT JOIN credential_providers AS cp
		ON cp.id = c.provider_id
		$sql_where
		ORDER BY $sort_column $sort_dir
		$sql_limit", $params);

	$types = credentials_types();

	?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute(); ?>>
	function applyFilter() {
		strURL  = 'credentials.php?header=false';
		strURL += '&filter=' + encodeURIComponent($('#filter').val());
		strURL += '&type='   + encodeURIComponent($('#type').val());
		strURL += '&rows='   + encodeURIComponent($('#rows').val());
		strURL += '&page=1';
		loadUrl({ url: strURL });
	}

	function clearFilter() {
		strURL = 'credentials.php?clear=true&header=false';
		loadUrl({ url: strURL });
	}

	$(function() {
		$('#refresh').click(function() { applyFilter(); });
		$('#clear').click(function() { clearFilter(); });
		$('#form_credentials').submit(function(event) {
			event.preventDefault();
			applyFilter();
		});
	});
	</script>
	<?php

	html_start_box(__('Credentials'), '100%', false, 3, 'center', 'credentials.php?action=edit');

	?>
	<tr class='even noprint'>
		<td>
		<form id='form_credentials' action='credentials.php' method='get'>
			<table class='filterTable' role='presentation'>
				<tr>
					<td><label for='filter'><?php print __('Search'); ?></label></td>
					<td>
						<input type='text' class='ui-state-default ui-corner-all' id='filter' size='30' value='<?php print html_escape_attr(get_request_var('filter')); ?>'>
					</td>
					<td><label for='type'><?php print __('Type'); ?></label></td>
					<td>
						<select id='type'>
							<option value=''<?php if (get_request_var('type') == '') {
								print ' selected';
							}?>><?php print __('Any'); ?></option>
							<?php
							foreach (credentials_type_options() as $code => $label) {
								print "<option value='" . html_escape_attr($code) . "'" . (get_request_var('type') == $code ? ' selected' : '') . '>' . html_escape($label) . '</option>';
							}
	?>
						</select>
					</td>
					<td><label for='rows'><?php print __('Credentials'); ?></label></td>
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

	$nav = html_nav_bar('credentials.php', MAX_DISPLAY_PAGES, $page, $rows_per_page, $total_rows, 7, __('Credentials'), 'page', 'main');

	print $nav;

	form_start('credentials.php', 'chk');

	html_start_box('', '100%', false, 3, 'center', '');

	$display_text = [
		'name'         => ['display' => __('Name'),         'sort' => 'ASC', 'align' => 'left'],
		'type'         => ['display' => __('Type'),         'sort' => 'ASC', 'align' => 'left'],
		'provider'     => ['display' => __('Secret Provider'), 'sort' => 'ASC', 'align' => 'left'],
		'description'  => ['display' => __('Description'),   'sort' => 'ASC', 'align' => 'left', 'nohide' => true],
		'owner'        => ['display' => __('Owner'),        'sort' => 'ASC', 'align' => 'left'],
		'enabled'      => ['display' => __('Enabled'),      'sort' => 'ASC', 'align' => 'left'],
		'last_updated' => ['display' => __('Last Updated'), 'sort' => 'DESC', 'align' => 'left'],
	];

	html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	if (cacti_sizeof($credentials)) {
		foreach ($credentials as $row) {
			$type_name     = isset($types[$row['type']]) ? $types[$row['type']]['name'] : $row['type'];
			$provider_name = ($row['provider_id'] > 0 && $row['provider'] != '') ? $row['provider'] : __('Local Database');

			form_alternate_row('line' . $row['id'], true);

			form_selectable_cell('<a class="linkEditMain" href="' . html_escape_attr('credentials.php?action=edit&id=' . $row['id']) . '">' . html_escape($row['name']) . '</a>', $row['id']);
			form_selectable_cell(html_escape($type_name), $row['id']);
			form_selectable_cell(html_escape($provider_name), $row['id']);
			form_selectable_cell(html_escape($row['description']), $row['id']);
			form_selectable_cell(html_escape($row['owner'] != '' ? $row['owner'] : __('N/A')), $row['id']);
			form_selectable_cell($row['enabled'] == 'on' ? __('Yes') : __('No'), $row['id']);
			form_selectable_cell(html_escape($row['last_updated']), $row['id']);
			form_checkbox_cell($row['name'], $row['id']);

			form_end_row();
		}
	} else {
		print "<tr class='tableRow odd'><td colspan='8'><em>" . __('No Credentials Found') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($credentials)) {
		print $nav;
	}

	draw_actions_dropdown($actions);

	form_end();
}

/**
 * Render the add/edit form for a single credential. Base fields (name,
 * description, type, enabled) are followed by the fields specific to the
 * selected credential type; secret fields are rendered masked.
 *
 * @return void
 */
function credentials_edit(): void {
	global $config;

	get_filter_request_var('id');

	$id  = isempty_request_var('id') ? 0 : get_request_var('id');
	$row = ['id' => 0, 'name' => '', 'description' => '', 'type' => '', 'provider_id' => 0, 'enabled' => 'on'];

	if (!empty($id)) {
		$fetched = db_fetch_row_prepared('SELECT * FROM credentials WHERE id = ?', [$id]);

		if (is_array($fetched) && cacti_sizeof($fetched)) {
			$row = $fetched;
		} else {
			$id = 0;
		}
	}

	$props = credentials_properties($row);

	$options = credentials_type_options();

	/* the displayed type: an explicit ?type= (type switch) wins, else the
	 * stored type, else the first available type for a brand-new credential */
	if (isset_request_var('type') && credentials_get_type(get_nfilter_request_var('type')) !== false) {
		$type = get_nfilter_request_var('type');
	} elseif ($row['type'] != '' && credentials_get_type($row['type']) !== false) {
		$type = $row['type'];
	} else {
		$type = key($options);
	}

	/* if the shown type differs from the stored type, the stored properties do
	 * not apply to the fields we are about to render */
	if ($type != $row['type']) {
		$props = [];
	}

	/* the displayed secret provider: an explicit ?provider_id= (provider switch)
	 * wins, else the stored provider, else the local encrypted store (0) */
	$stored_provider = isset($row['provider_id']) ? (int) $row['provider_id'] : 0;
	$provider_opts   = credentials_provider_options($stored_provider);

	if (isset_request_var('provider_id')) {
		$provider_id = (int) get_nfilter_request_var('provider_id');
	} else {
		$provider_id = $stored_provider;
	}

	if (!isset($provider_opts[$provider_id])) {
		$provider_id = 0;
	}

	/* switching the backing provider changes how secret fields are rendered
	 * (masked local secrets vs. plain references), so the stored secret values
	 * no longer apply; drop them while keeping the non-secret field values */
	if ($provider_id != $stored_provider && is_array(credentials_get_type($type))) {
		foreach (credentials_get_type($type)['fields'] as $sname => $sf) {
			if (!empty($sf['secret'])) {
				unset($props[$sname]);
			}
		}
	}

	$provider_driver = $provider_id > 0 ? credentials_provider_driver(db_fetch_cell_prepared('SELECT type FROM credential_providers WHERE id = ?', [$provider_id])) : null;

	$definition = credentials_get_type($type);

	$header = ($id > 0) ? __esc('Credential [edit: %s]', $row['name']) : __('Credential [new]');

	$fields = [
		'name' => [
			'method'        => 'textbox',
			'friendly_name' => __('Name'),
			'description'   => __('A unique, meaningful name for this credential.'),
			'value'         => $row['name'],
			'max_length'    => 128,
			'size'          => 60,
		],
		'description' => [
			'method'        => 'textbox',
			'friendly_name' => __('Description'),
			'description'   => __('An optional description of where this credential is used.'),
			'value'         => $row['description'],
			'max_length'    => 255,
			'size'          => 60,
		],
		'type' => [
			'method'        => 'drop_array',
			'friendly_name' => __('Credential Type'),
			'description'   => __('The type of credential. Changing the type on an existing credential discards the previously stored type-specific values when you save.'),
			'value'         => $type,
			'array'         => $options,
		],
		'provider_id' => [
			'method'        => 'drop_array',
			'friendly_name' => __('Secret Provider'),
			'description'   => __('Where the secret values for this credential live. Choose the local encrypted database, or an external secret store. When an external provider is selected, each secret field holds a reference the provider resolves at poll time instead of the secret itself.'),
			'value'         => $provider_id,
			'array'         => $provider_opts,
		],
		'enabled' => [
			'method'        => 'checkbox',
			'friendly_name' => __('Enabled'),
			'description'   => __('Whether this credential is available for use.'),
			'value'         => $row['enabled'],
			'default'       => 'on',
			'form_id'       => $id,
		],
	];

	if (is_array($definition)) {
		foreach ($definition['fields'] as $fname => $f) {
			$is_secret      = !empty($f['secret']);
			$render_as_ref  = $is_secret && $provider_id > 0;

			$field = [
				'friendly_name' => $f['friendly_name'] . (!empty($f['required']) ? ' *' : ''),
				'method'        => $render_as_ref ? 'textbox' : $f['method'],
				'description'   => $f['description'],
			];

			if ($field['method'] == 'drop_array') {
				$field['array'] = $f['array'];

				if (isset($f['default'])) {
					$field['default'] = $f['default'];
				}
			}

			if ($field['method'] == 'textbox' || $field['method'] == 'textbox_password') {
				$field['max_length'] = $render_as_ref ? 1024 : ($f['max_length'] ?? 255);
				$field['size']       = 60;
			}

			if ($field['method'] == 'textarea') {
				$field['textarea_rows'] = 6;
				$field['textarea_cols'] = 60;
				$field['class']         = 'textAreaNotes';
			}

			if ($render_as_ref) {
				/* a provider-backed secret field holds a non-sensitive reference
				 * (a path/locator) the provider resolves, so it is shown in clear
				 * and editable like any other field */
				$field['friendly_name'] = $f['friendly_name'] . ' ' . ($provider_driver !== null ? '(' . $provider_driver->referenceLabel() . ')' : __('(reference)')) . (!empty($f['required']) ? ' *' : '');
				$field['value']         = $props[$fname] ?? '';

				if ($provider_driver !== null) {
					$field['description'] .= '<br><br>' . $provider_driver->referenceHint();
				}
			} elseif ($is_secret) {
				// never echo a stored secret back to the browser
				$field['value'] = '';

				if ($field['method'] == 'textbox_password' && credentials_secret_is_set($props, $fname)) {
					/* core notes the stored value and offers its clear checkbox; the
					 * placeholder only tells it a value exists and is never printed */
					$field['secret']  = true;
					$field['value']   = 'stored';
					$field['form_id'] = (int) $row['id'];
				} elseif (credentials_secret_is_set($props, $fname)) {
					$field['description'] .= '<br><br><strong>' . __('A value is currently stored (encrypted).') . '</strong> ' . __('Leave this blank to keep it, or enter a new value to replace it.');
				} else {
					$field['description'] .= '<br><br><em>' . __('No value stored yet.') . '</em>';
				}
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

	$fields['save_component_credential'] = [
		'method' => 'hidden',
		'value'  => '1',
	];

	form_start('credentials.php', 'credentials_edit');

	html_start_box($header, '100%', true, 3, 'center', '');

	// form_start() above opens the form, so draw_edit_form() must not open a second one
	draw_edit_form([
		'config' => ['no_form_tag' => true],
		'fields' => $fields,
	]);

	html_end_box(true, true);

	?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute(); ?>>
	var credentialsId              = <?php print (int) $row['id']; ?>;
	var credentialsOriginalType    = <?php print json_encode($row['type']); ?>;
	var credentialsCurrentType     = <?php print json_encode($type); ?>;
	var credentialsProviderCurrent = <?php print (int) $provider_id; ?>;
	var credentialsStrings      = <?php print json_encode([
		'title'    => __('Change Credential Type?'),
		'body'     => __('Changing the Credential Type will discard the values stored for the current type when you save this credential. Do you want to continue?'),
		'continue' => __('Continue'),
		'cancel'   => __('Cancel'),
	], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

	// bind after cactiReady(), which unbinds the form controls on a full page load
	$(function() {
		credentialsInitTypeWarning();
	});
	</script>
	<?php

	form_save_button('credentials.php', 'return', 'id');
}
