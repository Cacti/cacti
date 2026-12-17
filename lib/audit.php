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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

require_once(__DIR__ . '/audit_database.php');
require_once(__DIR__ . '/audit_syslog.php');

/**
 * Determines whether the current session user holds the Audit Log Admin
 * realm (32), i.e. is an audit administrator. Called from audit.php to
 * gate the admin-only syslog test/retry/purge actions, and from the
 * Settings page to restrict the Audit tab.
 *
 * @return bool True when the current user is an audit administrator.
 */
function audit_user_is_admin(): bool {
	return is_realm_allowed(32);
}

/**
 * Determines whether the audit_log table currently exists, so callers can
 * skip logging safely during install/upgrade before the table has been
 * created. Called throughout Audit's event-recording functions
 * before writing to audit_log.
 *
 * db_table_exists() remembers a missing table for the rest of the process,
 * and every install or upgrade process asks here, through
 * audit_capture_request(), before it creates audit_log.  That answer would
 * then hide the new table from the upgrade itself, so the table is looked up
 * directly and only its presence is remembered.
 *
 * @return bool True when the audit_log table exists.
 */
function audit_log_table_available(): bool {
	if (empty($GLOBALS['audit_log_table_available'])) {
		$GLOBALS['audit_log_table_available'] = db_fetch_cell("SHOW TABLES LIKE 'audit_log'", '', false) == 'audit_log';
	}

	return $GLOBALS['audit_log_table_available'];
}

/**
 * Determines whether the audit_log event schema is current enough to record
 * events, i.e. the table exists and carries the syslog_status column, the
 * newest column the 1.3.0 upgrade adds. Requests can reach the event
 * recorders before that upgrade has run; this lets them skip logging cleanly
 * instead of emitting "Unknown column" errors until the upgrade completes.
 * Called from audit_capture_request() and audit_record_event() before inserting.
 * Like audit_log_table_available(), only a ready schema is remembered.
 *
 * @return bool True when the syslog_status column is present on audit_log.
 */
function audit_event_schema_ready(): bool {
	$installing = defined('IN_CACTI_INSTALL');

	// Every page runs this, so a session that found the schema ready does not ask again
	if (empty($GLOBALS['audit_event_schema_ready']) && !$installing && !empty($_SESSION['audit_event_schema_ready'])) {
		$GLOBALS['audit_log_table_available'] = true;
		$GLOBALS['audit_event_schema_ready']  = true;
	}

	if (empty($GLOBALS['audit_event_schema_ready'])) {
		$GLOBALS['audit_event_schema_ready'] = audit_log_table_available() &&
			db_fetch_cell("SHOW COLUMNS FROM `audit_log` LIKE 'syslog_status'", '', false) == 'syslog_status';

		if ($GLOBALS['audit_event_schema_ready'] && !$installing && session_status() === PHP_SESSION_ACTIVE) {
			$_SESSION['audit_event_schema_ready'] = true;
		}
	}

	return $GLOBALS['audit_event_schema_ready'];
}

/**
 * Looks up display-friendly details (name/description/status, etc.) for
 * a bulk-selected set of Cacti objects (devices, templates, thresholds,
 * users, etc.) on a given admin page, for inclusion in that action's
 * audit event as human-readable context. Called from Cacti core's bulk-
 * action pages (via Audit's page-level integration) before
 * recording an audit event for a 'drp_action' submission.
 *
 * @param string            $page           The originating admin page's
 *                                          filename (e.g. 'host.php').
 * @param mixed             $drop_action    The submitted bulk action
 *                                          value; lookups are skipped
 *                                          only when this is strictly
 *                                          `false` (0, null, and ''
 *                                          still trigger the
 *                                          page-specific queries).
 * @param array<int,string> $selected_items The selected object ids to
 *                                          look up.
 *
 * @return string A JSON-encoded array of per-item detail rows for the
 *                recognized $page, or the literal '[]' (an empty JSON
 *                array) when $page is '' or unrecognized.
 */
function audit_process_page_data(string $page, mixed $drop_action, array $selected_items): string {
	$objects = [];

	if ($page === '') {
		return audit_json_encode($objects);
	}

	// Each item is one lookup, and the stored record keeps 1,000 fields in all,
	// so a large bulk action looks up its first items and counts the rest
	$limit   = 100;
	$omitted = max(0, cacti_sizeof($selected_items) - $limit);

	if ($omitted > 0) {
		$selected_items = array_slice($selected_items, 0, $limit);
	}

	if ($drop_action !== false) {
		switch ($page) {
			case 'host.php':
				// loop over array and perform query for each item
				foreach ($selected_items as $item) {
					$objects[] = db_fetch_assoc_prepared('SELECT id AS host_id,site_id,description,hostname,status,status_fail_date AS last_failed_date,status_rec_date AS last_recovered_date
						FROM host
						WHERE id IN (?)',
						[$item]);
				}

				break;
			case 'host_templates.php':
				foreach ($selected_items as $item) {
					$objects[] = db_fetch_assoc_prepared('SELECT name
						FROM host_template
						WHERE id IN (?)',
						[$item]);
				}

				break;
			case 'templates_export.php':
				foreach ($selected_items as $item) {
					$objects[] = db_fetch_assoc_prepared('SELECT name  FROM graph_templates
						WHERE id IN (?)',
						[$item]);
				}

				break;
			case 'automation_devices.php':
				foreach ($selected_items as $item) {
					$result = db_fetch_assoc_prepared('SELECT id, network_id,hostname,ip,sysName,syslocation,snmp,up
						FROM automation_devices
						WHERE id IN (?)',
						[$item]);

					if (is_array($result)) {
						foreach ($result as &$row) {
							$row['snmp'] = ($row['snmp'] == 1) ? 'UP' : 'Down';
							$row['up']   = ($row['up'] == 1) ? 'Yes' : 'No';
						}

						$objects[] = $result;
					}
				}

				break;
			case 'graph_templates.php':
				foreach ($selected_items as $item) {
					$objects[] = db_fetch_assoc_prepared('SELECT name
						FROM graph_templates
						WHERE id IN (?)',
						[$item]);
				}

				break;
			case 'thold.php':
				foreach ($selected_items as $item) {
					$objects[] = db_fetch_assoc_prepared('SELECT id,name_cache AS THOLD_NAME,data_source_name AS Data_Source
						FROM thold_data
						WHERE id IN (?)',
						[$item]);
				}

				break;
			case 'data_sources.php':
				foreach ($selected_items as $item) {
					$objects[] = db_fetch_assoc_prepared('select name_cache AS Data_Source_Name,active  from data_template_data
						WHERE local_data_id IN (?)',
						[$item]);
				}

				break;
			case 'data_templates.php':
				foreach ($selected_items as $item) {
					$objects[] = db_fetch_assoc_prepared('SELECT name
						FROM data_template
						WHERE id IN (?)',
						[$item]);
				}

				break;
			case 'aggregate_templates.php':
				foreach ($selected_items as $item) {
					$objects[] = db_fetch_assoc_prepared('SELECT name
						FROM aggregate_graph_templates
						WHERE id IN (?)',
						[$item]);
				}

				break;
			case 'thold_templates.php':
				foreach ($selected_items as $item) {
					$objects[] = db_fetch_assoc_prepared('SELECT name
						FROM thold_template
						WHERE id IN (?)',
						[$item]);
				}

				break;
			case 'user_admin.php':
				foreach ($selected_items as $item) {
					$objects[] = db_fetch_assoc_prepared('SELECT username
						FROM user_auth
						WHERE id IN (?)',
						[$item]);
				}

				break;
			case 'user_group_admin.php':
				foreach ($selected_items as $item) {
					$objects[] = db_fetch_assoc_prepared('SELECT name
						FROM user_auth_group
						WHERE id IN (?)',
						[$item]);
				}

				break;
		}
	}

	if ($omitted > 0 && cacti_sizeof($objects)) {
		array_unshift($objects, ['audit_omitted_items' => $omitted]);
	}

	return audit_json_encode($objects);
}

/**
 * Determines whether a field name looks like it holds a credential/secret
 * (password, token, API key, community string, etc.), based on a
 * case-insensitive keyword match. A Cacti custom data input value, posted
 * as value_<field id>, or by New Graphs as
 * c_<query>_<graph template>_<data template>_<field id>, is judged by its
 * data input field's name instead, since the posted name says nothing about
 * it.  One posted as
 * value_<data name>, as a Data Template does, is judged by the field of that
 * data name, and is redacted when that field is not known. Called from
 * audit_redact_sensitive_data() to decide which fields to redact before
 * logging request data.
 *
 * @param mixed              $key   The field name to check.
 * @param array<string,bool> $named Sensitivity of the data names posted with it,
 *                                  from audit_named_input_sensitivity().
 *
 * @return int|false The number of regex matches (1 when sensitive), or
 *                   false on a regex engine error.
 */
function audit_is_sensitive_key(mixed $key, array $named = []): int|false {
	$key = (string) $key;

	if (preg_match(audit_input_field_key_pattern(), $key, $matches)) {
		return audit_is_sensitive_input_field((int) $matches[1]) ? 1 : 0;
	}

	if (preg_match('/^value_(.+)$/s', $key, $matches)) {
		return ($named[$matches[1]] ?? true) ? 1 : 0;
	}

	return audit_is_sensitive_name($key);
}

/**
 * The settings Cacti draws as password fields, which hold a secret whatever
 * they are named.
 *
 * @return list<string>
 */
function audit_password_setting_names(): array {
	global $settings;

	static $names = [];

	// Settings are defined once per request; until then there is nothing to remember
	if ($names === []) {
		$names = [];

		foreach (is_array($settings ?? null) ? $settings : [] as $tab) {
			foreach (is_array($tab) ? $tab : [] as $name => $field) {
				if (is_array($field) && ($field['method'] ?? '') === 'textbox_password') {
					$names[] = (string) $name;
				}
			}
		}
	}

	return $names;
}

/**
 * Whether a name contains one of the words that mark a credential.
 *
 * @param string $name The field or data input field name.
 *
 * @return int|false 1 when sensitive, 0 when not, false on a regex error.
 */
function audit_is_sensitive_name(string $name): int|false {
	// Cacti's password control posts a second field named <field>_confirm
	$name = preg_replace('/_confirm$/i', '', $name) ?? $name;

	if (in_array($name, audit_password_setting_names(), true)) {
		return 1;
	}

	// SAMLResponse and SAMLRequest carry the signed authentication assertion
	return preg_match('/(?:pass(?:word)?|phrase|pwd|pw$|token|secret|api[_-]?key|priv(?:ate)?[_-]?key|community|(?:read|write)string|credential|authorization|authentication|saml(?:response|request)|^(?:key|psk|pin|otp|totp)$)/i', $name);
}

/**
 * Whether a Cacti data input field holds a credential, judged by its name
 * and data name. A field that cannot be read is treated as sensitive, since
 * its value cannot be shown to be harmless.
 *
 * @param int $id The data_input_fields id.
 *
 * @return bool
 */
function audit_is_sensitive_input_field(int $id): bool {
	return audit_input_fields_sensitivity([$id])[$id];
}

/**
 * Whether each of the given data input fields holds a credential, looked up
 * in one query and cached for the request. At most 1000 uncached ids are
 * looked up per call; any further id is treated as sensitive unread, so a
 * request cannot multiply the queries this makes.
 *
 * @param array<int,int> $ids The data_input_fields ids.
 *
 * @return array<int,bool> Sensitivity keyed by id.
 */
function audit_input_fields_sensitivity(array $ids): array {
	static $cache = [];

	$ids      = array_values(array_unique(array_map('intval', $ids)));
	$uncached = array_values(array_diff($ids, array_keys($cache)));
	$pending  = array_slice($uncached, 0, 1000);

	// Ids past the bound, and ids the query does not return, stay redacted.
	foreach ($uncached as $id) {
		$cache[$id] = true;
	}

	if ($pending !== []) {
		$rows = db_fetch_assoc_prepared('SELECT id, name, data_name
			FROM data_input_fields
			WHERE id IN (' . implode(', ', array_fill(0, count($pending), '?')) . ')',
			$pending);

		foreach (is_array($rows) ? $rows : [] as $row) {
			$cache[(int) $row['id']] = audit_is_sensitive_name((string) ($row['data_name'] ?? '')) !== 0
				|| audit_is_sensitive_name((string) ($row['name'] ?? '')) !== 0;
		}
	}

	$sensitivity = [];

	foreach ($ids as $id) {
		$sensitivity[$id] = $cache[$id] ?? true;
	}

	return $sensitivity;
}

/**
 * Recursively redacts sensitive fields (per audit_is_sensitive_key()) and
 * sensitive-looking values (per audit_redact_sensitive_value()) within an
 * array of request/response data before it is persisted to the audit
 * log. Called from audit_record_event() and Audit's CLI/request
 * capture functions before storing submitted data.
 *
 * @param mixed              $data     The data to redact; non-array values are
 *                                     returned unchanged.
 * @param bool               $resolved Whether the data input fields named anywhere
 *                                     in $data were already looked up; true on
 *                                     recursion.
 * @param array<string,bool> $named    On recursion, the sensitivity of the data
 *                                     names posted in the whole tree.
 *
 * @return mixed The redacted data, or the original value when $data is
 *               not an array.
 */
function audit_redact_sensitive_data(mixed $data, bool $resolved = false, array $named = []): mixed {
	if (!is_array($data)) {
		return $data;
	}

	// One bounded lookup for every custom data input value in the whole tree,
	// so nesting the fields in sibling arrays can not multiply the queries.
	if (!$resolved) {
		$input_ids = audit_input_field_ids($data);

		if ($input_ids !== []) {
			audit_input_fields_sensitivity($input_ids);
		}

		$named = audit_named_input_sensitivity($data);
	}

	$redacted = [];

	foreach ($data as $key => $value) {
		if (audit_is_sensitive_key($key, $named)) {
			$redacted[$key] = '[REDACTED]';
		} elseif (is_array($value)) {
			$redacted[$key] = audit_redact_sensitive_data($value, true, $named);
		} else {
			$redacted[$key] = audit_redact_sensitive_value($value);
		}
	}

	return $redacted;
}

/**
 * The keys a form posts a custom data value under, naming the data input
 * field by id: value_<field id> on the Data Source and Device forms, and
 * c_<query>_<graph template>_<data template>_<field id> on New Graphs.
 *
 * @return string The pattern, which captures the field id.
 */
function audit_input_field_key_pattern(): string {
	return '/^(?:value_|c_[0-9]+_[0-9]+_[0-9]+_)([0-9]+)$/';
}

/**
 * The data input field ids of every custom data key anywhere in a tree.
 *
 * @param array $data The submitted data.
 *
 * @return array<int,int>
 */
function audit_input_field_ids(array $data): array {
	$ids = [];

	foreach ($data as $key => $value) {
		if (preg_match(audit_input_field_key_pattern(), (string) $key, $matches)) {
			$ids[] = (int) $matches[1];
		}

		if (is_array($value)) {
			array_push($ids, ...audit_input_field_ids($value));
		}
	}

	return $ids;
}

/**
 * The data names of every value_<data name> key anywhere in a tree.
 *
 * @param array $data The submitted data.
 *
 * @return list<string>
 */
function audit_input_data_names(array $data): array {
	$names = [];

	foreach ($data as $key => $value) {
		if (preg_match('/^value_(.+)$/s', (string) $key, $matches) && !ctype_digit($matches[1])) {
			$names[] = $matches[1];
		}

		if (is_array($value)) {
			array_push($names, ...audit_input_data_names($value));
		}
	}

	return $names;
}

/**
 * Whether each custom data input value posted by data name holds a
 * credential, judged by the field of that data name in the posted
 * data_input_id's data input method, in one query for at most 1000 names.
 * A name that is not looked up, or not found, is left out, so its value is
 * redacted.
 *
 * @param array $data The submitted data.
 *
 * @return array<string,bool> Sensitivity keyed by data name.
 */
function audit_named_input_sensitivity(array $data): array {
	$names    = array_slice(array_values(array_unique(audit_input_data_names($data))), 0, 1000);
	$input_id = is_scalar($data['data_input_id'] ?? null) ? (int) $data['data_input_id'] : 0;
	$named    = [];

	if ($names === [] || $input_id <= 0) {
		return $named;
	}

	$rows = db_fetch_assoc_prepared('SELECT name, data_name
		FROM data_input_fields
		WHERE data_input_id = ?
		AND data_name IN (' . implode(', ', array_fill(0, count($names), '?')) . ')',
		array_merge([$input_id], $names));

	foreach (is_array($rows) ? $rows : [] as $row) {
		$named[(string) $row['data_name']] = audit_is_sensitive_name((string) $row['data_name']) !== 0
			|| audit_is_sensitive_name((string) ($row['name'] ?? '')) !== 0;
	}

	return $named;
}

/**
 * Redacts an individual scalar value that looks like a credential even
 * though its field name didn't match (PEM private keys, Bearer/Basic
 * auth headers, JWT-shaped tokens), and masks any embedded userinfo
 * password in URL-like strings. Called from audit_redact_sensitive_data()
 * for each non-array field value.
 *
 * @param mixed $value The value to inspect and possibly redact.
 *
 * @return mixed The redacted value, or the original value when it is not
 *               a string or doesn't look sensitive.
 */
function audit_redact_sensitive_value(mixed $value): mixed {
	if (!is_string($value)) {
		return $value;
	}

	if (preg_match('/-----BEGIN (?:[A-Z ]+ )?PRIVATE KEY-----/', $value) ||
		preg_match('/^(?:Bearer|Basic)\s+[A-Za-z0-9+\/_=.-]+$/i', trim($value)) ||
		preg_match('/^[A-Za-z0-9_-]{20,}\.[A-Za-z0-9_-]{20,}\.[A-Za-z0-9_-]{20,}$/', trim($value))) {
		return '[REDACTED]';
	}

	return preg_replace('#^([a-z][a-z0-9+.-]*://[^:/@\s]+):[^@\s]+@#i', '$1:[REDACTED]@', $value);
}

/**
 * Recursively bounds a data structure to safe limits before it is
 * logged: truncates any string longer than 64KB, caps the total number
 * of array fields visited across the whole structure at 1000, and caps
 * recursion depth at 12. Called from audit_json_encode() before encoding
 * any data for storage, to prevent unbounded/adversarial payloads from
 * exhausting resources.
 *
 * @param mixed       $data  The data to bound.
 * @param int         $depth The current recursion depth; defaults to 0
 *                           for the initial call.
 * @param object|null $state Shared mutable state (a field counter)
 *                           threaded through the recursion; created
 *                           automatically on the initial call.
 *
 * @return mixed The bounded data, with oversized strings truncated and
 *               an 'audit_truncated' marker added to arrays that exceeded
 *               the field-count limit.
 */
function audit_bound_log_data(mixed $data, int $depth = 0, ?object $state = null): mixed {
	$state ??= (object) ['fields' => 0];

	if ($depth >= 12) {
		return '[MAXIMUM DEPTH REACHED]';
	}

	if (is_array($data)) {
		$bounded = [];

		foreach ($data as $key => $value) {
			// @phpstan-ignore-next-line (property.notFound: dynamic property on stdClass state object)
			if ($state->fields >= 1000) {
				$bounded['audit_truncated'] = 'Additional fields were omitted.';

				break;
			}

			$state->fields++;
			$bounded[$key] = audit_bound_log_data($value, $depth + 1, $state);
		}

		return $bounded;
	}

	if (is_string($data) && strlen($data) > 65536) {
		return substr($data, 0, 65536) . '[TRUNCATED]';
	}

	return $data;
}

/**
 * Options of particular CLI scripts that carry a secret under a name that
 * does not say so, by script file name.
 *
 * @return array<string,list<string>>
 */
function audit_cli_secret_options(): array {
	return [
		// The password salt and the Two-Factor secret of the new account
		'copy_user.php' => ['-p', '-P', '-t', '-T'],
	];
}

/**
 * Redacts CLI argument values that look like credentials, handling
 * '--flag=value', separate '--flag value' and setting-in-value
 * '--snmp=SnmpCommunity:value' forms, and masks any
 * embedded userinfo password in URL-like arguments. Called when logging
 * a CLI script's invocation arguments to the audit log.
 *
 * @param array<int,string> $arguments The raw CLI arguments to redact.
 *
 * @return array<int,string> The redacted arguments, in the same order.
 */
function audit_redact_cli_arguments(array $arguments): array {
	$redacted    = [];
	$redact_next = false;
	$secrets     = audit_cli_secret_options()[basename((string) ($arguments[0] ?? ''))] ?? [];

	$input_fields_next = false;

	foreach ($arguments as $argument) {
		if ($redact_next) {
			$redacted[]  = '[REDACTED]';
			$redact_next = false;

			continue;
		}

		if ($input_fields_next) {
			$redacted[]        = audit_redact_input_fields_option((string) $argument);
			$input_fields_next = false;

			continue;
		}

		$option = explode('=', (string) $argument, 2);

		// add_graphs.php takes custom data as --input-fields='[data template:]data name=value ...'
		if ($option[0] === '--input-fields') {
			if (isset($option[1])) {
				$redacted[] = '--input-fields=' . audit_redact_input_fields_option($option[1]);
			} else {
				$redacted[]        = $argument;
				$input_fields_next = true;
			}

			continue;
		}

		if (in_array($option[0], $secrets, true)) {
			if (isset($option[1])) {
				$redacted[] = $option[0] . '=[REDACTED]';
			} else {
				$redacted[]  = $argument;
				$redact_next = true;
			}

			continue;
		}

		if (preg_match('/^(--?[^=]*(?:pass(?:word)?|phrase|token|secret|api[_-]?key|private[_-]?key|community|credential|authorization|authentication)[^=]*)=(.*)$/i', $argument, $matches)) {
			$redacted[] = $matches[1] . '=[REDACTED]';

			continue;
		}

		if (preg_match('/^--?[^=]*(?:pass(?:word)?|phrase|token|secret|api[_-]?key|private[_-]?key|community|credential|authorization|authentication)/i', $argument)) {
			$redacted[]  = $argument;
			$redact_next = true;

			continue;
		}

		// A setting named inside the value, as in --snmp=SnmpCommunity:public
		if (preg_match('/^((?:--?[^=]*=)?[\w.-]*(?:pass(?:word)?|phrase|token|secret|api[_-]?key|private[_-]?key|community|credential|authorization|authentication)[\w.-]*):(.*)$/i', $argument, $matches)) {
			$redacted[] = $matches[1] . ':[REDACTED]';

			continue;
		}

		// Userinfo may follow an option prefix, as in --proxy=http://user:pass@host
		$redacted[] = preg_replace('#([a-z][a-z0-9+.-]*://[^:/@\s]+):[^@\s]+@#i', '$1:[REDACTED]@', $argument) ?? $argument;
	}

	return $redacted;
}

/**
 * Redacts the values of add_graphs.php's --input-fields that are custom data
 * a data input field holds a secret in.  Each value is named by its field's
 * data name, which is looked up once for them all; a name no field has, or
 * one of a sensitive field, keeps no value.
 *
 * @param string $value The space separated '[data template:]data name=value' pairs.
 *
 * @return string The pairs, with sensitive values redacted.
 */
function audit_redact_input_fields_option(string $value): string {
	$pairs = explode(' ', $value);
	$names = [];

	foreach ($pairs as $pair) {
		$key     = explode('=', $pair, 2)[0];
		$names[] = str_contains($key, ':') ? substr($key, strpos($key, ':') + 1) : $key;
	}

	$sensitive = audit_data_names_sensitivity($names);

	foreach ($pairs as $index => $pair) {
		if (!str_contains($pair, '=')) {
			continue;
		}

		if ($sensitive[$names[$index]] ?? true) {
			$pairs[$index] = explode('=', $pair, 2)[0] . '=[REDACTED]';
		}
	}

	return implode(' ', $pairs);
}

/**
 * Whether the data input fields of each data name, in any data input method,
 * hold a secret, in one query for at most 1000 names.  A name no field has is
 * left out, so its value is redacted.
 *
 * @param list<string> $names The data names.
 *
 * @return array<string,bool> Sensitivity keyed by data name.
 */
function audit_data_names_sensitivity(array $names): array {
	$names     = array_slice(array_values(array_unique($names)), 0, 1000);
	$sensitive = [];

	if ($names === []) {
		return $sensitive;
	}

	$rows = db_fetch_assoc_prepared('SELECT name, data_name
		FROM data_input_fields
		WHERE data_name IN (' . implode(', ', array_fill(0, count($names), '?')) . ')',
		$names);

	foreach (is_array($rows) ? $rows : [] as $row) {
		$name = (string) $row['data_name'];

		$sensitive[$name] = ($sensitive[$name] ?? false)
			|| audit_is_sensitive_name($name) !== 0
			|| audit_is_sensitive_name((string) ($row['name'] ?? '')) !== 0;
	}

	return $sensitive;
}

/**
 * Encodes data as JSON after bounding it via audit_bound_log_data(),
 * falling back to a minimal error object when encoding itself fails.
 * Used throughout Audit whenever data is persisted to the audit
 * log or rendered for export/display.
 *
 * @param mixed $data    The data to encode.
 * @param int   $options Additional json_encode() option flags to OR in;
 *                       defaults to 0.
 *
 * @return string The encoded JSON, or a fallback
 *                '{"audit_encoding_error":...}' object when encoding
 *                fails.
 */
function audit_json_encode(mixed $data, int $options = 0): string {
	$json = json_encode(audit_bound_log_data($data), JSON_INVALID_UTF8_SUBSTITUTE | $options, 16);

	if ($json === false) {
		$fallback = json_encode(['audit_encoding_error' => json_last_error_msg()]);

		return $fallback !== false ? $fallback : '{}';
	}

	return $json;
}

/**
 * Encodes data as JSON in full, for values that were bounded when they were
 * stored, such as an event's serialized post, object_data and details, so
 * encoding them again does not cut them at the logging bound.  Falls back to
 * audit_json_encode() when the data cannot be encoded.
 *
 * @param mixed $data    The data to encode.
 * @param int   $options Additional json_encode() option flags.
 *
 * @return string The encoded JSON.
 */
function audit_json_encode_complete(mixed $data, int $options = 0): string {
	$json = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | $options, 32);

	return $json !== false ? $json : audit_json_encode($data, $options);
}

/**
 * Safely decodes a JSON string, capturing any decoding error message
 * instead of throwing, for callers that need to distinguish a
 * successfully-decoded null from a decoding failure. Used throughout
 * Audit when reading back previously stored audit_log JSON
 * columns.
 *
 * @param mixed       $json  The JSON string to decode.
 * @param string|null $error Reference, set to the decoding error message
 *                           on failure, or null on success.
 *
 * @return mixed The decoded value, or null when decoding failed.
 */
function audit_json_decode(mixed $json, ?string &$error = null): mixed {
	$error = null;

	try {
		return json_decode($json, true, 16, JSON_THROW_ON_ERROR);
	} catch (Throwable $exception) {
		$error = $exception->getMessage();

		return null;
	}
}

/**
 * Generates a cryptographically random RFC 4122 version-4 UUID. Called
 * from audit_request_correlation_id() and Audit's event-recording
 * functions to assign each audit event a unique identifier.
 *
 * @return string A version-4 UUID in canonical
 *                8-4-4-4-12 hyphenated hex form.
 */
function audit_uuid_v4(): string {
	$bytes    = random_bytes(16);
	$bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
	$bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
	$hex      = bin2hex($bytes);

	return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' .
		substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
}

/**
 * Returns a UUID that is stable for the duration of the current request,
 * generating one on first use and reusing it for every subsequent call
 * within the same request. Called throughout Audit's event-
 * recording functions so that multiple audit events from the same
 * request share a common correlation id.
 *
 * @return string The current request's correlation UUID.
 */
function audit_request_correlation_id(): string {
	static $correlation_id = null;

	$correlation_id ??= audit_uuid_v4();

	return $correlation_id;
}

/**
 * Formats a Unix timestamp (with microsecond precision) as a UTC
 * 'Y-m-d H:i:s.uuuuuu' string, suitable for consistent, sortable event
 * timestamps regardless of the server's local timezone. Called
 * throughout Audit's event-recording functions to timestamp audit
 * events.
 *
 * @param float|null $microtime The Unix timestamp (with fractional
 *                              seconds) to format; defaults to the
 *                              current time when null.
 *
 * @return string The formatted UTC timestamp.
 */
function audit_utc_time(?float $microtime = null): string {
	$microtime ??= microtime(true);
	$seconds   = (int) $microtime;
	$micros    = (int) round(($microtime - $seconds) * 1000000);

	if ($micros >= 1000000) {
		$seconds++;
		$micros = 0;
	}

	return gmdate('Y-m-d H:i:s', $seconds) . '.' . sprintf('%06d', $micros);
}

/**
 * Computes a SHA-256 integrity hash over an audit event's stable
 * identifying fields (uuid, correlation id, type, user, action, time,
 * outcome, target, details), so tampering with a stored event can later
 * be detected. Called from audit_record_event() before an event is
 * inserted into audit_log. A whole-second event_time is hashed without a
 * fraction, so an event the plugin stored in a TIMESTAMP column still
 * verifies once that column is datetime(6).
 *
 * @param array<string,mixed> $event   The event fields to hash.
 * @param bool                $bounded Hash the logging-bounded form the
 *                                     plugin used, to verify its events.
 *
 * @return string The computed SHA-256 hex hash.
 */
function audit_event_integrity_hash(array $event, bool $bounded = false): string {
	$event_time = $event['event_time'] ?? '';

	if (is_string($event_time)) {
		$event_time = preg_replace('/\.0+$/', '', $event_time) ?? $event_time;
	}

	$material = [
		'event_uuid'       => $event['event_uuid'] ?? '',
		'correlation_id'   => $event['correlation_id'] ?? '',
		'event_type'       => $event['event_type'] ?? '',
		'user_id'          => $event['user_id'] ?? 0,
		'action'           => $event['action'] ?? '',
		'event_time'       => $event_time,
		'operation_outcome'=> $event['operation_outcome'] ?? '',
		'target_type'      => $event['target_type'] ?? '',
		'target_id'        => $event['target_id'] ?? '',
		'details'          => $event['details'] ?? ''
	];

	// The whole material is hashed, so a change past the logging bound is still seen
	return hash('sha256', $bounded
		? audit_json_encode($material, JSON_UNESCAPED_SLASHES)
		: audit_json_encode_complete($material, JSON_UNESCAPED_SLASHES));
}

/**
 * Whether an event records a CLI script run.  The request's action can be
 * chosen by a browser, so only the event type and target the CLI capture
 * writes identify one.
 *
 * @param array<string,mixed> $event The audit_log row.
 *
 * @return bool
 */
function audit_event_is_cli(array $event): bool {
	return ($event['event_type'] ?? '') === 'cacti.cli.executed' && ($event['target_type'] ?? '') === 'cli_command';
}

/**
 * The name of whoever an event belongs to: the operating system account of a
 * CLI event, otherwise the Cacti user, or '' when there is none. A
 * user_auth.username already joined into $event is used instead of a lookup.
 * get_username() is not used, because user id 0 names the session user.
 *
 * @param array<string,mixed> $event The audit_log row.
 *
 * @return string
 */
function audit_event_actor_name(array $event): string {
	if (audit_event_is_cli($event)) {
		return (string) ($event['user_agent'] ?? '');
	}

	$user_id = (int) ($event['user_id'] ?? 0);

	if ($user_id <= 0) {
		return '';
	}

	if (array_key_exists('username', $event)) {
		return (string) $event['username'];
	}

	return (string) db_fetch_cell_prepared('SELECT username
		FROM user_auth
		WHERE id = ?',
		[$user_id]);
}

/**
 * Derives a normalized dotted event-type identifier (e.g.
 * 'cacti.host_php.save') from a request's page filename and action/mode
 * value, for use as an audit_log.event_type when no more specific type
 * is supplied. Called from Audit's generic request-capture flow.
 *
 * @param mixed $page   The originating page's filename.
 * @param mixed $action The request's action/mode value.
 *
 * @return string The derived event type string.
 */
function audit_event_type_for_request(mixed $page, mixed $action): string {
	$page_name = preg_replace('/\.php$/', '', (string) $page);
	$page_name = preg_replace('/[^a-z0-9_]+/i', '_', $page_name ?? '');
	$verb      = preg_replace('/[^a-z0-9_]+/i', '_', strtolower((string) $action));
	$verb      = trim($verb ?? '', '_');

	return 'cacti.' . ($page_name !== '' ? $page_name : 'request') . '.' .
		($verb !== '' && $verb !== 'none' ? $verb : 'submitted');
}

/**
 * Extracts the subset of an audit event's fields that are forwarded to
 * external log destinations (file/Syslog), in a stable field order.
 * Called from audit_deliver_external_event() and Syslog delivery before
 * formatting an event for external shipment.
 *
 * @param array<string,mixed> $event The full audit_log event row.
 *
 * @return array<string,mixed> The subset of fields destined for external
 *                             delivery, each defaulting to null when
 *                             absent from $event.
 */
function audit_external_event_data(array $event): array {
	$fields = [
		'id', 'event_uuid', 'correlation_id', 'event_type', 'event_category',
		'severity', 'actor_type', 'page', 'user_id', 'action', 'request_status',
		'operation_outcome', 'outcome_reason', 'target_type', 'target_id',
		'ip_address', 'user_agent', 'http_method', 'http_status', 'event_time',
		'completed_time', 'duration_ms', 'post', 'object_data', 'details',
		'previous_hash', 'integrity_hash'
	];
	$data = [];

	foreach ($fields as $field) {
		$data[$field] = $event[$field] ?? null;
	}

	return $data;
}

/**
 * Formats an external event data array as either a single-line
 * key="value" text record or a JSON line, decoding any nested JSON string
 * fields (post/object_data/details) back into structured data first when
 * formatting as JSON. Called from audit_deliver_external_event() before
 * appending an event to the configured external log file.
 *
 * @param array<string,mixed> $data   The event data to format, as
 *                                    returned by
 *                                    audit_external_event_data().
 * @param string              $format The output format: 'text' for a
 *                                    key="value" line, anything else
 *                                    for a JSON line; defaults to
 *                                    'json'.
 *
 * @return string The formatted record, terminated with a newline.
 */
function audit_external_log_format(array $data, string $format = 'json'): string {
	if ($format === 'text') {
		$fields = [];

		foreach ($data as $name => $value) {
			if (is_array($value) || is_object($value)) {
				$value = audit_json_encode_complete($value);
			} elseif ($value === null) {
				$value = '';
			} elseif (is_bool($value)) {
				$value = $value ? 'true' : 'false';
			}

			$value = str_replace(
				['\\', "\r", "\n", "\t", '"'],
				['\\\\', '\r', '\n', '\t', '\"'],
				(string) $value
			);
			$fields[] = $name . '="' . $value . '"';
		}

		return implode(' ', $fields) . "\n";
	}

	foreach (['post', 'object_data', 'details'] as $name) {
		if (isset($data[$name]) && is_string($data[$name])) {
			$decoded = audit_json_decode($data[$name], $error);

			if ($error === null) {
				$data[$name] = $decoded;
			}
		}
	}

	// The stored payloads were bounded when written, so they go out whole
	return audit_json_encode_complete($data, JSON_UNESCAPED_SLASHES) . "\n";
}

/**
 * Prefixes a value with a single quote when it begins with a character
 * (=, +, -, @) that spreadsheet applications interpret as the start of a
 * formula, preventing CSV formula-injection when the audit log is
 * exported and opened in Excel/LibreOffice/Sheets. Called from
 * audit_export_rows() for every exported cell value.
 *
 * @param mixed $value The cell value to sanitize.
 *
 * @return string The value as a string, prefixed with a single quote
 *                when it looks like it could be interpreted as a
 *                formula.
 */
function audit_csv_safe_cell(mixed $value): string {
	$value = (string) $value;

	if (preg_match('/^[=+\-@]/', ltrim($value))) {
		return "'" . $value;
	}

	return $value;
}

/**
 * Computes the UTC cutoff timestamp before which audit_log rows are
 * eligible for retention-based cleanup, given a retention period in
 * days. Called from Audit's poller/cleanup routines to determine
 * which rows are old enough to purge.
 *
 * @param mixed                  $retention The retention period in days
 *                                          (coerced to a non-negative
 *                                          int).
 * @param DateTimeImmutable|null $now       The reference "now" to
 *                                          subtract from; defaults to the
 *                                          current UTC time when null.
 *
 * @return DateTimeImmutable The computed UTC cutoff instant.
 */
function audit_retention_cutoff(mixed $retention, ?DateTimeImmutable $now = null): DateTimeImmutable {
	$now = $now instanceof DateTimeImmutable
		? $now->setTimezone(new DateTimeZone('UTC'))
		: new DateTimeImmutable('now', new DateTimeZone('UTC'));

	return $now->sub(new DateInterval('P' . max(0, (int) $retention) . 'D'));
}

/**
 * Why an external audit log path may not be written, or '' when it may.
 *
 * Audit events carry text any client can submit, so the file must never be
 * one the web server executes or serves. As Cacti requires of its own log
 * paths, the path must be absolute, end in .log and hold no markup or control
 * characters; and when it lies under the Cacti directory it must be in log/,
 * which Cacti protects from web access. Its directory must exist.
 *
 * @param string $path The configured external log path.
 *
 * @return string The reason the path is refused, or '' when it is usable.
 */
function audit_external_log_path_error(string $path): string {
	global $config;

	if ($path === '') {
		return 'Destination is not configured.';
	}

	if (!str_ends_with(strtolower($path), '.log') ||
		preg_match('/[\x00-\x1f\x7f<>"\'`]/', $path) ||
		!preg_match('#^(?:/|[A-Za-z]:[\\\\/])#', $path)) {
		return 'Destination must be an absolute path to a .log file without markup or control characters.';
	}

	$resolved = realpath(dirname($path));

	if ($resolved === false) {
		return 'Destination directory does not exist.';
	}

	// Both the directory as written, which is how a web server maps it, and
	// the directory it resolves to are checked against the Cacti directory as
	// written and as resolved, so a symlinked plugin or Cacti directory can not
	// carry the file out of the check, while a symlinked log/ still passes.
	$base_path = defined('CACTI_PATH_BASE') ? CACTI_PATH_BASE : (string) ($config['base_path'] ?? '');
	$bases     = array_unique(array_filter([audit_lexical_path($base_path), audit_lexical_path((string) realpath($base_path))]));
	$logs      = array_filter([audit_lexical_path($base_path . '/log'), audit_lexical_path((string) realpath($base_path . '/log'))]);

	foreach ([audit_lexical_path(dirname($path)), audit_lexical_path($resolved)] as $directory) {
		foreach ($bases as $base) {
			if (($directory === $base || str_starts_with($directory . '/', $base . '/')) && !in_array($directory, $logs, true)) {
				return 'Destination inside the Cacti directory must be in its log directory.';
			}
		}
	}

	return '';
}

/**
 * Normalize an absolute path without resolving symbolic links: unify
 * separators and fold '.', '..' and repeated separators.
 *
 * @param string $path The path.
 *
 * @return string The normalized path, or '' for an empty path.
 */
function audit_lexical_path(string $path): string {
	if ($path === '') {
		return '';
	}

	$path     = str_replace('\\', '/', $path);
	$prefix   = preg_match('#^[A-Za-z]:#', $path) ? substr($path, 0, 2) : '';
	$segments = [];

	foreach (explode('/', substr($path, strlen($prefix))) as $segment) {
		if ($segment === '..') {
			array_pop($segments);
		} elseif ($segment !== '' && $segment !== '.') {
			$segments[] = $segment;
		}
	}

	return $prefix . '/' . implode('/', $segments);
}

/**
 * Appends a message to an existing external log file under an exclusive
 * lock, refusing to write to a missing file, non-regular file, or
 * symlink (to avoid a misconfigured/tampered destination silently
 * dropping or redirecting audit data), or to a path that
 * audit_external_log_path_error() refuses. Called from
 * audit_deliver_external_event() and audit_retry_external_logs() when
 * delivering an event to the configured external log path.
 *
 * @param string $path    The absolute path to the external log file;
 *                        must already exist as a regular file.
 * @param string $message The formatted record to append (including its
 *                        own trailing newline).
 *
 * @return array<string,string> An array with 'status' set to 'delivered'
 *                              (and empty 'error') on success, or
 *                              'failed' with a descriptive 'error'
 *                              message on failure.
 */
function audit_append_external_log(string $path, string $message): array {
	$error = audit_external_log_path_error($path);

	if ($error !== '') {
		return ['status' => 'failed', 'error' => $error];
	}

	if (!is_file($path) || is_link($path)) {
		return ['status' => 'failed', 'error' => 'Destination is not a regular file or is a symbolic link.'];
	}

	$written = file_put_contents($path, $message, FILE_APPEND | LOCK_EX);

	if ($written !== strlen($message)) {
		return ['status' => 'failed', 'error' => 'Unable to append a complete record.'];
	}

	return ['status' => 'delivered', 'error' => ''];
}

/**
 * Records the outcome of an attempt to deliver an audit event to its
 * configured external log file, incrementing the attempt counter and
 * timestamping the last attempt/delivery time. Called from
 * audit_deliver_external_event() and audit_retry_external_logs() after
 * each delivery attempt.
 *
 * @param int    $id     The audit_log.id being updated.
 * @param string $status The new external_status value (e.g. 'delivered',
 *                       'failed').
 * @param string $error  The delivery error message, or '' on success;
 *                       defaults to ''.
 *
 * @return void
 */
function audit_set_external_status(int $id, string $status, string $error = ''): void {
	if (!audit_log_table_available()) {
		return;
	}

	db_execute_prepared('UPDATE audit_log
		SET external_status = ?,
			external_error = ?,
			external_attempts = external_attempts + 1,
			external_last_attempt = UTC_TIMESTAMP(6),
			external_delivered_time = CASE WHEN ? = \'delivered\' THEN UTC_TIMESTAMP(6) ELSE external_delivered_time END
		WHERE id = ?',
		[$status, $error, $status, $id]);
}

/**
 * Whether the validated external log path is a regular file to append to,
 * creating it, readable by its owner only, when it does not exist yet.  The
 * file is created exclusively, so neither a file nor a symbolic link that
 * appears in its place is followed or overwritten.  CLI, authentication and
 * retried events reach the file through here, not only page requests.
 *
 * @param string $path A path audit_external_log_path_error() accepted.
 *
 * @return bool
 */
function audit_external_log_ready(string $path): bool {
	if (!file_exists($path) && !is_link($path) && is_writable(dirname($path))) {
		// The mode is set as the file is created, since chmod() would follow a link put in its place
		$mask = umask(0777 & ~audit_external_log_mode(dirname($path)));

		try {
			$file = @fopen($path, 'x');
		} finally {
			umask($mask);
		}

		if ($file !== false) {
			fclose($file);
			audit_external_log_adopt_directory($path);
		}
	}

	return is_file($path) && !is_link($path);
}

/**
 * The mode of a new external log file: readable by its owner alone, and by
 * its group too when the directory lets that group write.
 *
 * @param string $directory The directory the log is created in.
 *
 * @return int
 */
function audit_external_log_mode(string $directory): int {
	$stat = @stat($directory);

	return is_array($stat) && ($stat['mode'] & 0020) ? 0660 : 0600;
}

/**
 * Gives a log file just created the owner and group of its directory when
 * root created it, so a CLI run as root does not leave a file the web server
 * that owns the log directory can no longer write.  lchown() and lchgrp() act
 * on a link put in the file's place rather than on the file it names.
 *
 * @param string   $path The new log file.
 * @param int|null $euid The effective user, read from POSIX when null.
 *
 * @return void
 */
function audit_external_log_adopt_directory(string $path, ?int $euid = null): void {
	$euid ??= function_exists('posix_geteuid') ? posix_geteuid() : -1;

	if ($euid !== 0) {
		return;
	}

	// The file was just created there, so its directory can be read
	$directory = stat(dirname($path));

	if (is_array($directory)) {
		@lchown($path, $directory['uid']);
		@lchgrp($path, $directory['gid']);
	}
}

/**
 * Delivers a single audit event to its configured external log file, when
 * external logging is enabled, the event has finished processing, and it
 * hasn't already been delivered. Called from audit_record_event() and
 * audit_finalize_request() immediately after an event is recorded/
 * completed.
 *
 * @param int $id The audit_log.id to deliver.
 *
 * @return void
 */
function audit_deliver_external_event(int $id): void {
	if (!audit_log_table_available() || read_config_option('audit_log_external') != 'on') {
		return;
	}

	$event = db_fetch_row_prepared('SELECT * FROM audit_log WHERE id = ?', [$id]);

	if (!is_array($event) || $event    === [] ||
		($event['request_status'] ?? '')  === 'started' ||
		($event['external_status'] ?? '') === 'delivered') {
		return;
	}

	$path = (string) read_config_option('audit_log_external_path');

	if (audit_external_log_path_error($path) !== '') {
		audit_set_external_status($id, 'failed', audit_external_log_path_error($path));

		return;
	}

	if (!audit_external_log_ready($path)) {
		audit_set_external_status($id, 'failed', 'Destination is not a regular file or is a symbolic link.');

		return;
	}

	$format   = read_config_option('audit_log_external_format') === 'text' ? 'text' : 'json';
	$message  = audit_external_log_format(audit_external_event_data($event), $format);
	$delivery = audit_append_external_log($path, $message);
	audit_set_external_status($id, $delivery['status'], $delivery['error']);
}

/**
 * Re-attempts delivery of up to 100 previously pending/failed external
 * log events (oldest first), stopping at the first delivery that still
 * fails so a persistently broken destination doesn't get hammered.
 * Called from Audit's poller routine on each polling cycle when
 * external logging is enabled.
 *
 * @return void
 */
function audit_retry_external_logs(): void {
	if (!audit_log_table_available() || read_config_option('audit_log_external') != 'on') {
		return;
	}

	$path = (string) read_config_option('audit_log_external_path');

	if (audit_external_log_path_error($path) !== '' || !audit_external_log_ready($path)) {
		return;
	}

	$format = read_config_option('audit_log_external_format');
	$format = $format === 'text' ? 'text' : 'json';

	$events = db_fetch_assoc("SELECT *
		FROM audit_log
		WHERE external_status IN ('pending', 'failed')
		AND request_status <> 'started'
		ORDER BY id
		LIMIT 100");

	if (is_array($events)) {
		foreach ($events as $event) {
			$message  = audit_external_log_format(audit_external_event_data($event), $format);
			$delivery = audit_append_external_log($path, $message);
			audit_set_external_status($event['id'], $delivery['status'], $delivery['error']);

			if ($delivery['status'] != 'delivered') {
				break;
			}
		}
	}
}

/**
 * Classifies a completed request as 'completed' or 'failed', based on
 * whether a fatal PHP error occurred or the HTTP status code indicates a
 * client/server error. Called from audit_finalize_request() to determine
 * an event's final request_status.
 *
 * @param array<string,mixed>|null $error       The result of
 *                                              error_get_last(), or
 *                                              null when no error
 *                                              occurred.
 * @param int                      $status_code The response's HTTP
 *                                              status code; defaults to
 *                                              200.
 *
 * @return string 'failed' when a fatal error occurred or the status code
 *                is >= 400; otherwise 'completed'.
 */
function audit_request_status(?array $error = null, int $status_code = 200): string {
	$fatal_types = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];

	if ((is_array($error) && in_array($error['type'] ?? null, $fatal_types, true)) ||
		$status_code >= 400) {
		return 'failed';
	}

	return 'completed';
}

/**
 * Builds a deferred "verifier" descriptor for requests whose real
 * outcome can only be confirmed by re-reading the database after the
 * request completes - currently, user_admin.php's realm-permissions save
 * form. Captures the target user id and the set of realm ids the
 * request expects to be granted, for later comparison by
 * audit_verify_operation(). Called from Audit's generic request-
 * capture flow before a request is processed.
 *
 * @param string              $page The originating page's filename.
 * @param array<string,mixed> $post The submitted POST data.
 *
 * @return array<string,mixed>|null The verifier descriptor, or null when
 *                                  this request/page doesn't need
 *                                  deferred verification.
 */
function audit_operation_verifier_for_request(string $page, array $post): ?array {
	if ($page != 'user_admin.php' || !array_key_exists('save_component_realm_perms', $post)) {
		return null;
	}

	$target_user_id = $post['id'] ?? null;

	if (!is_scalar($target_user_id) ||
		!preg_match('/^[1-9][0-9]*$/', (string) $target_user_id)) {
		return [
			'type'           => 'invalid',
			'outcome_reason' => 'realm_permissions_request_invalid'
		];
	}

	$expected_realm_ids = [];

	foreach ($post as $field => $value) {
		$field = (string) $field;

		if (!str_starts_with($field, 'section')) {
			continue;
		}

		if (!preg_match('/^section([1-9][0-9]*)$/', $field, $matches)) {
			return [
				'type'           => 'invalid',
				'outcome_reason' => 'realm_permissions_request_invalid'
			];
		}

		$expected_realm_ids[] = (int) $matches[1];
	}

	$expected_realm_ids = array_values(array_unique($expected_realm_ids));
	sort($expected_realm_ids, SORT_NUMERIC);

	return [
		'type'               => 'user_realm_permissions',
		'target_user_id'     => (int) $target_user_id,
		'expected_realm_ids' => $expected_realm_ids
	];
}

/**
 * Confirms whether a deferred operation (currently only user realm-
 * permissions saves) actually took effect, by re-querying the database
 * and comparing actual state against the expected outcome captured by
 * audit_operation_verifier_for_request(). Called from
 * audit_finalize_request() after a request completes successfully.
 *
 * @param mixed $verifier The verifier descriptor produced by
 *                        audit_operation_verifier_for_request(), or
 *                        anything else to short-circuit as 'unknown'.
 *
 * @return array<string,mixed> An array with 'outcome' ('success',
 *                             'failure', or 'unknown') and 'reason' (a
 *                             machine-readable reason code, or null).
 */
function audit_verify_operation(mixed $verifier): array {
	if (!is_array($verifier) || empty($verifier['type'])) {
		return ['outcome' => 'unknown', 'reason' => null];
	}

	if ($verifier['type'] == 'invalid') {
		return [
			'outcome' => 'unknown',
			'reason'  => $verifier['outcome_reason'] ?? 'verification_request_invalid'
		];
	}

	if ($verifier['type'] != 'user_realm_permissions') {
		return ['outcome' => 'unknown', 'reason' => 'verification_type_unsupported'];
	}

	$target_user_id     = (int) ($verifier['target_user_id'] ?? 0);
	$expected_realm_ids = $verifier['expected_realm_ids'] ?? [];
	$user_count         = db_fetch_cell_prepared('SELECT COUNT(*) FROM user_auth WHERE id = ?', [$target_user_id]);

	if ($user_count === false) {
		return ['outcome' => 'unknown', 'reason' => 'realm_permissions_verification_failed'];
	}

	if ((int) $user_count !== 1) {
		return ['outcome' => 'failure', 'reason' => 'target_user_not_found'];
	}

	$rows = db_fetch_assoc_prepared('SELECT realm_id
		FROM user_auth_realm
		WHERE user_id = ?
		ORDER BY realm_id',
		[$target_user_id]);

	if (!is_array($rows)) {
		return ['outcome' => 'unknown', 'reason' => 'realm_permissions_verification_failed'];
	}

	$actual_realm_ids = [];

	foreach ($rows as $row) {
		if (!isset($row['realm_id']) || !is_numeric($row['realm_id'])) {
			return ['outcome' => 'unknown', 'reason' => 'realm_permissions_verification_failed'];
		}

		$actual_realm_ids[] = (int) $row['realm_id'];
	}

	$actual_realm_ids = array_values(array_unique($actual_realm_ids));
	sort($actual_realm_ids, SORT_NUMERIC);

	if ($actual_realm_ids === $expected_realm_ids) {
		return ['outcome' => 'success', 'reason' => 'realm_permissions_verified'];
	}

	return ['outcome' => 'failure', 'reason' => 'realm_permissions_mismatch'];
}

/**
 * Finalizes the in-flight audit_log row for the current request: computes
 * its final request_status (and, when a verifier was captured, its
 * confirmed operation_outcome/outcome_reason), records the HTTP status
 * code, completion time, and duration, recomputes its integrity hash, and
 * triggers external log/Syslog delivery. Called once at the end of
 * request processing (e.g. via a shutdown handler) for every request
 * that started an audit event.
 *
 * @param int                      $id         The audit_log.id to
 *                                             finalize.
 * @param float|null               $started_at The request's start time
 *                                             (from microtime(true)),
 *                                             used to compute
 *                                             duration_ms; defaults to
 *                                             null (no duration
 *                                             recorded).
 * @param array<string,mixed>|null $verifier   The deferred verifier
 *                                             descriptor from
 *                                             audit_operation_verifier_for_request(),
 *                                             or null when the
 *                                             request's outcome was
 *                                             already known at insert
 *                                             time.
 *
 * @return void
 */
function audit_finalize_request(int $id, ?float $started_at = null, ?array $verifier = null): void {
	// audit_capture_request() only registers this shutdown callback once the
	// schema is ready, so this re-check mainly skips the rare never-migrated
	// case. It cannot catch a table dropped mid-request:
	// db_table_exists()/db_column_exists() are request-cached and still report
	// the pre-drop schema. The writes below pass $log = false so a raced-away
	// table fails quietly instead of logging a DB error at shutdown.
	if (!audit_event_schema_ready()) {
		return;
	}

	$status_code    = http_response_code();
	$status_code    = is_int($status_code) ? $status_code : 200;
	$request_status = audit_request_status(error_get_last(), $status_code);
	$outcome        = $request_status == 'failed' ? 'failure' : 'unknown';
	$outcome_reason = $request_status == 'failed' ? 'request_failed' : null;

	if ($request_status == 'completed' && $verifier !== null) {
		$verification   = audit_verify_operation($verifier);
		$outcome        = $verification['outcome'];
		$outcome_reason = $verification['reason'];
	}

	$duration_ms    = $started_at === null ? null : max(0, (int) round((microtime(true) - $started_at) * 1000));
	$completed_time = audit_utc_time();

	db_execute_prepared("UPDATE audit_log
		SET request_status = ?,
			outcome_reason = CASE WHEN operation_outcome = 'unknown' THEN ? ELSE outcome_reason END,
			operation_outcome = CASE WHEN operation_outcome = 'unknown' THEN ? ELSE operation_outcome END,
			http_status = ?,
			completed_time = ?,
			duration_ms = ?
		WHERE id = ?
		AND request_status = 'started'",
		[$request_status, $outcome_reason, $outcome, $status_code, $completed_time, $duration_ms, $id], false);

	$event = db_fetch_row_prepared('SELECT * FROM audit_log WHERE id = ?', [$id], false);

	if (is_array($event) && cacti_sizeof($event)) {
		db_execute_prepared('UPDATE audit_log SET integrity_hash = ? WHERE id = ?',
			[audit_event_integrity_hash($event), $id]);
	}

	audit_deliver_external_event($id);
	audit_enqueue_syslog_event($id);
}

/**
 * Inserts a new audit_log event row (assigning a UUID, correlation id,
 * timestamps, redacted/bounded details, and an integrity hash), then
 * (unless deferred) triggers external log/Syslog delivery for it. This is
 * the primary entry point used throughout Cacti core and the Audit Log
 * page to record a security-relevant event.
 *
 * @param string              $event_type A dotted event-type identifier
 *                                        (e.g. 'audit.log.purged').
 * @param array<string,mixed> $options    Optional overrides/extra fields:
 *                                        event_uuid, correlation_id,
 *                                        user_id, page, action,
 *                                        event_time, details,
 *                                        ip_address, user_agent,
 *                                        event_category, severity,
 *                                        actor_type, target_type,
 *                                        target_id, operation_outcome,
 *                                        outcome_reason, http_method,
 *                                        http_status, completed_time,
 *                                        duration_ms, and defer_delivery
 *                                        (skip immediate external/Syslog
 *                                        delivery when truthy).
 *
 * @return int The new audit_log.id, or 0 when auditing is disabled, the
 *             audit_log table doesn't exist yet, or the insert failed.
 */
function audit_record_event(string $event_type, array $options = []): int {
	if (read_config_option('audit_enabled') != 'on' || !audit_event_schema_ready()) {
		return 0;
	}

	$event_uuid     = $options['event_uuid'] ?? audit_uuid_v4();
	$correlation_id = $options['correlation_id'] ?? audit_request_correlation_id();
	$user_id        = $options['user_id'] ?? ($_SESSION['sess_user_id'] ?? 0);
	$page           = $options['page'] ?? basename($_SERVER['SCRIPT_NAME'] ?? 'cli');
	$event_suffix   = strrchr($event_type, '.');
	$action         = $options['action'] ?? ($event_suffix === false ? $event_type : substr($event_suffix, 1));
	$event_time     = $options['event_time'] ?? audit_utc_time();
	$details        = audit_json_encode(audit_redact_sensitive_data($options['details'] ?? []));
	$external       = read_config_option('audit_log_external') == 'on';
	$ip_address     = $options['ip_address'] ?? (function_exists('get_client_addr') ? get_client_addr() : '');
	$user_agent     = $options['user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? '');

	$inserted = db_execute_prepared('INSERT INTO audit_log (
			page, user_id, action, request_status, ip_address, user_agent, event_time,
			post, object_data, external_status, event_uuid, correlation_id, event_type,
			event_category, severity, actor_type, target_type, target_id,
			operation_outcome, outcome_reason, http_method, http_status,
			completed_time, duration_ms, details, syslog_status
		) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
		[
			$page, $user_id, $action, 'completed', $ip_address, $user_agent, $event_time,
			'{}', '[]', $external ? 'pending' : 'disabled', $event_uuid, $correlation_id,
			$event_type, $options['event_category'] ?? 'security',
			$options['severity'] ?? 'info', $options['actor_type'] ?? ($user_id ? 'user' : 'system'),
			$options['target_type'] ?? null, isset($options['target_id']) ? (string) $options['target_id'] : null,
			$options['operation_outcome'] ?? 'success', $options['outcome_reason'] ?? null,
			$options['http_method'] ?? ($_SERVER['REQUEST_METHOD'] ?? null),
			$options['http_status'] ?? null, $options['completed_time'] ?? $event_time,
			$options['duration_ms'] ?? 0, $details, audit_syslog_intent_status()
		]);

	if (!$inserted) {
		return 0;
	}

	$id = (int) db_fetch_insert_id();

	if ($id <= 0) {
		return 0;
	}

	$event = db_fetch_row_prepared('SELECT * FROM audit_log WHERE id = ?', [$id]);

	if (is_array($event)) {
		db_execute_prepared('UPDATE audit_log SET integrity_hash = ? WHERE id = ?',
			[audit_event_integrity_hash($event), $id]);
	}

	if (empty($options['defer_delivery'])) {
		audit_deliver_external_event($id);
		audit_enqueue_syslog_event($id);
	}

	return $id;
}

/**
 * Stashes the logging-out user's identity/correlation id (for
 * audit_logout_post_session_destroy() to confirm session teardown after
 * $_SESSION is gone) and records the initial
 * 'authentication.logout'/'authentication.session.expired' audit event.
 * Called from logout.php just before the session is destroyed, regardless
 * of whether auth auditing is enabled, so the stash is available if the
 * setting is toggled on between this call and the post-destroy one.
 *
 * @return void
 */
function audit_logout_pre_session_destroy(): void {
	// Stash the logging-out user identity and request correlation id so the
	// post-destroy call can confirm session teardown after $_SESSION is gone.
	// This runs regardless of the auth-audit switch so the stash is available
	// if the switch is toggled on between the two calls (unlikely but safe).
	audit_logout_stash([
		'user_id'        => (int) ($_SESSION['sess_user_id'] ?? 0),
		'correlation_id' => audit_request_correlation_id(),
		'reason'         => get_nfilter_request_var('action', 'user')
	]);

	$reason = get_nfilter_request_var('action', 'user');
	$type   = $reason === 'timeout' ? 'authentication.session.expired' : 'authentication.logout';

	audit_record_event($type, [
		'event_category' => 'authentication',
		'action'         => $reason === 'timeout' ? 'timeout' : 'logout',
		'details'        => ['reason' => $reason]
	]);
}

/**
 * Per-request stash shared between the pre- and post-destroy logout
 * hooks, holding the logging-out user's id/correlation id/reason across
 * the point where $_SESSION is destroyed. Called from
 * audit_logout_pre_session_destroy() to set the stash, and from
 * audit_logout_post_session_destroy() to read (and later clear) it.
 *
 * @param array<string,mixed>|null $set When provided, replaces the
 *                                      stashed value; when null, the
 *                                      current stash is left unchanged.
 *
 * @return array<string,mixed> The current stashed value.
 */
function audit_logout_stash(?array $set = null): array {
	static $stash = [];

	if (is_array($set)) {
		$stash = $set;
	}

	return $stash;
}

/**
 * Records the 'authentication.logout.completed' audit event confirming
 * the session was actually destroyed, using the identity stashed by
 * audit_logout_pre_session_destroy(), then clears the stash. Called from
 * Cacti core's logout flow immediately after the session has been
 * destroyed, when both auditing and auth-event logging are enabled.
 *
 * @return void
 */
function audit_logout_post_session_destroy(): void {
	if (read_config_option('audit_enabled') !== 'on') {
		return;
	}

	if (read_config_option('audit_auth_log_enabled') !== 'on') {
		return;
	}

	$stash = audit_logout_stash();

	if (empty($stash)) {
		return;
	}

	audit_record_event('authentication.logout.completed', [
		'event_category'    => 'authentication',
		'action'            => 'logout_completed',
		'user_id'           => $stash['user_id'] ?? 0,
		'correlation_id'    => $stash['correlation_id'] ?? audit_request_correlation_id(),
		'operation_outcome' => 'success',
		'details'           => [
			'reason'            => $stash['reason'] ?? 'user',
			'session_destroyed' => true
		]
	]);

	audit_logout_stash([]);
}

/**
 * Maps a Cacti user_log result code to an audit event descriptor (event
 * type, severity, outcome, action, and explanatory details). Called from
 * audit_poll_user_log() for each newly observed user_log row.
 *
 * Cacti writes user_log rows with result codes:
 *   0 = Failed login
 *   1 = Credentials accepted (written BEFORE enabled/realm/2FA checks)
 *   2 = Success - Token (remember-me or 2FA)
 *   3 = Password Change OR failed 2FA (user_id is omitted, defaulting to 0)
 *
 * Cacti writes result=1 before verifying that the account is enabled,
 * authorized for any realm, or has completed 2FA, so it does not prove an
 * authenticated session was established. It is recorded as credentials
 * accepted with operation_outcome=unknown, not success.
 *
 * Cacti's password-change inserts and the develop branch's failed-2FA inserts
 * both write result=3 with user_id=0, so user_log alone cannot disambiguate
 * them; that combination is recorded as an ambiguous event with
 * operation_outcome=unknown. No current Cacti path writes result=3 with
 * user_id>0, but a future version may; that is treated defensively as a
 * password change with outcome=unknown rather than claiming a confirmed
 * password change.
 *
 * Any unsupported result code is recorded as an explicit unknown event rather
 * than falling through to a password-change or 2FA event.
 *
 * @param int $result  The user_log.result code to classify.
 * @param int $user_id The user_log.user_id associated with the row.
 *
 * @return array{event_type:string,severity:string,outcome:string,action:string,details:array<string,mixed>}
 */
function audit_user_log_event_descriptor(int $result, int $user_id): array {
	return match (true) {
		$result === 0 => [
			'event_type' => 'cacti.auth.login.failed',
			'severity'   => 'warning',
			'outcome'    => 'failure',
			'action'     => 'login_failed',
			'details'    => []
		],
		$result === 1 => [
			'event_type' => 'cacti.auth.login.credentials_accepted',
			'severity'   => 'info',
			'outcome'    => 'unknown',
			'action'     => 'credentials_accepted',
			'details'    => [
				'note' => __('Cacti records this outcome before verifying account enabled, realm authorization, or 2FA completion; a session may not have been established.')
			]
		],
		$result === 2 => [
			'event_type' => 'cacti.auth.login.token',
			'severity'   => 'info',
			'outcome'    => 'success',
			'action'     => 'login_token',
			'details'    => []
		],
		$result === 3 && $user_id > 0 => [
			'event_type' => 'cacti.auth.password.changed',
			'severity'   => 'info',
			'outcome'    => 'unknown',
			'action'     => 'password_changed',
			'details'    => [
				'note' => __('No current Cacti path writes this signature; recorded defensively as a possible password change with an unconfirmed outcome.')
			]
		],
		$result === 3 => [
			'event_type' => 'cacti.auth.password_change_or_2fa_failed',
			'severity'   => 'info',
			'outcome'    => 'unknown',
			'action'     => 'pwd_or_2fa_failed',
			'details'    => [
				'ambiguous' => true,
				'note'      => __('Cacti user_log result=3 with user_id=0 may be a password change or a failed 2FA challenge; the table cannot disambiguate.')
			]
		],
		default => [
			'event_type' => 'cacti.auth.login.unknown',
			'severity'   => 'info',
			'outcome'    => 'unknown',
			'action'     => 'unknown_result',
			'details'    => [
				'unsupported_result_code' => $result
			]
		]
	};
}

/**
 * Deterministically derives a version-5-shaped UUID for a user_log row
 * from its stable identity (username, user_id, source epoch, row id and
 * the collector whose user_log it is), so the same source row always maps
 * to the same audit event UUID even if re-processed, and two collectors
 * never share one. Called from audit_poll_user_log() when recording an
 * audit event for a newly observed user_log row.
 *
 * @param string $username     The user_log.username value.
 * @param int    $user_id      The user_log.user_id value.
 * @param int    $source_epoch The user_log row's Unix timestamp.
 * @param int    $source_id    The user_log.id value, or 0 for a row read
 *                             before user_log had one.
 * @param int    $poller_id    The collector whose user_log holds the row.
 *
 * @return string The derived, deterministic UUID.
 */
function audit_user_log_event_uuid(string $username, int $user_id, int $source_epoch, int $source_id = 0, int $poller_id = 1): string {
	// Rows read before user_log had an id, and the main poller's rows, keep the identity they were given
	$identity = "cacti-audit-user-log\0{$username}\0{$user_id}\0{$source_epoch}" .
		($source_id > 0 ? "\0{$source_id}" : '') .
		($poller_id > 1 ? "\0poller{$poller_id}" : '');
	$hex      = hash('sha256', $identity);
	$variant  = dechex((hexdec($hex[16]) & 0x3) | 0x8);

	return substr($hex, 0, 8) . '-' .
		substr($hex, 8, 4) . '-5' .
		substr($hex, 13, 3) . '-' . $variant .
		substr($hex, 17, 3) . '-' .
		substr($hex, 20, 12);
}

/**
 * Writes a WARNING-level entry to the Cacti poller log for authentication
 * audit ingestion problems. Called from
 * audit_report_ingestion_unavailable() and elsewhere in the user_log
 * polling flow to surface ingestion issues in the standard Cacti log.
 *
 * @param string $message The warning message to log.
 *
 * @return void
 */
function audit_log_ingestion_warning(string $message): void {
	cacti_log('WARNING: ' . $message, false, 'POLLER');
}

/**
 * Logs (and, at most once per hour, also records as an audit event) that
 * authentication-event ingestion from user_log is currently unavailable
 * (e.g. because a required table is missing). Called from
 * audit_poll_user_log() when a precondition for polling isn't met.
 *
 * @param string $reason A short machine-readable reason code.
 *
 * @return void
 */
function audit_report_ingestion_unavailable(string $reason): void {
	audit_log_ingestion_warning('Authentication audit ingestion unavailable: ' . $reason);

	$now  = time();
	$last = (int) read_config_option('audit_auth_ingestion_last_alert', true);

	if ($last > 0 && ($now - $last) < 3600) {
		return;
	}

	set_config_option('audit_auth_ingestion_last_alert', (string) $now);
	audit_record_event('audit.authentication.ingestion.unavailable', [
		'event_category'    => 'audit',
		'severity'          => 'warning',
		'action'            => 'ingest',
		'target_type'       => 'authentication_auditing',
		'operation_outcome' => 'failure',
		'outcome_reason'    => $reason
	]);
}

/**
 * Records that a user_log row's ingestion was permanently abandoned after
 * exhausting its retry budget, both as a Cacti ERROR log entry (the
 * primary, always-available evidence channel) and as a best-effort
 * 'audit.authentication.ingestion.dropped' audit event. Called from
 * audit_poll_user_log() at its two retry-exhaustion paths, when a
 * retry marker reaches its terminal retry count.
 *
 * @param string $username     The dropped row's user_log.username.
 * @param int    $user_id      The dropped row's user_log.user_id.
 * @param int    $source_epoch The dropped row's Unix timestamp.
 * @param int    $result       The dropped row's user_log.result code.
 *
 * @return void
 */
function audit_report_dropped_user_log_row(string $username, int $user_id, int $source_epoch, int $result): void {
	$details = compact('username', 'user_id', 'source_epoch', 'result');

	// The primary evidence channel must remain available when audit_log writes
	// are the failure that exhausted retries. The structured event is best effort.
	cacti_log(
		'ERROR: Authentication audit dropped user_log row after retry exhaustion ' . audit_json_encode($details),
		false,
		'POLLER'
	);
	audit_record_event('audit.authentication.ingestion.dropped', [
		'event_category'    => 'audit',
		'severity'          => 'error',
		'action'            => 'drop',
		'target_type'       => 'user_log_row',
		'target_id'         => $username,
		'operation_outcome' => 'failure',
		'outcome_reason'    => 'maximum_retries_exhausted',
		'details'           => $details
	]);
}

/**
 * Reaps stale audit_user_log_state tracking rows: retry markers that have
 * exhausted their retry budget and aged past 7 days (optionally warning
 * about terminal markers first), and already-processed markers that have
 * fallen behind the replay floor and aged past 7 days. Called from
 * audit_poll_user_log() at the start of every polling cycle to bound the
 * tracking table's growth.
 *
 * Reaps at least one ingestion batch per poller cycle. Marker age is
 * based on claim time, while source_epoch remains the immutable source-
 * row identity.
 *
 * @param int      $max_retries     The retry count at which a marker is
 *                                  considered terminal; defaults to 5.
 * @param int|null $budget          The maximum number of rows to delete
 *                                  per query, clamped to [1, 5000];
 *                                  defaults to the
 *                                  'audit_user_log_batch_size' setting
 *                                  when null.
 * @param bool     $report_terminal Whether to log a warning when terminal
 *                                  retry markers are found; defaults to
 *                                  false.
 *
 * @return void
 */
function audit_cleanup_user_log_state(int $max_retries = 5, ?int $budget = null, bool $report_terminal = false): void {
	if (!db_table_exists('audit_user_log_state')) {
		return;
	}

	$budget       = max(1, min(5000, $budget ?? (int) read_config_option('audit_user_log_batch_size')));
	$watermark    = max(0, (int) read_config_option('audit_user_log_watermark_epoch', true));
	$replay_floor = max(0, $watermark - 300);

	if ($report_terminal) {
		$terminal_count = (int) db_fetch_cell_prepared(
			'SELECT COUNT(*) FROM audit_user_log_state WHERE audit_id = 0 AND retry_count >= ?',
			[$max_retries]
		);

		if ($terminal_count > 0) {
			cacti_log(
				'WARNING: Authentication audit has ' . $terminal_count . ' terminal retry marker(s)',
				false,
				'POLLER'
			);
		}
	}

	// Reap at least one ingestion batch per poller cycle. Marker age is based on
	// claim time, while source_epoch remains the immutable source-row identity.
	db_execute_prepared('DELETE FROM audit_user_log_state
		WHERE audit_id = 0
		AND retry_count >= ?
		AND source_time < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)
		LIMIT ' . (int) $budget,
		[$max_retries]);

	db_execute_prepared('DELETE FROM audit_user_log_state
		WHERE audit_id > 0
		AND source_epoch < ?
		AND source_time < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)
		LIMIT ' . (int) $budget,
		[$replay_floor]);
}

/**
 * Cacti's helper that makes the process registry cluster-safe, when this
 * Cacti has one (1.2.32 and later). Unit tests put a stand-in in
 * $GLOBALS['audit_task_registry_ensure'].
 *
 * @return callable|null
 */
function audit_task_registry_ensure(): ?callable {
	$ensure = $GLOBALS['audit_task_registry_ensure'] ?? 'cacti_process_registry_ensure_table';

	return is_callable($ensure) ? $ensure : null;
}

/**
 * Whether Cacti's process registry records the host of each row, so that
 * poller maintenance on one host never retires a holder on another host
 * (Cacti develop/1.3.0 through Cacti/cacti#9353, and 1.2.x once
 * Cacti/cacti#9360 is released). Such a core's register_process() also
 * reports whether its own insert won. Unit tests put a stand-in in
 * $GLOBALS['audit_task_registry_hostname'].
 *
 * @return bool
 */
function audit_task_registry_host_aware(): bool {
	return is_callable($GLOBALS['audit_task_registry_hostname'] ?? 'cacti_process_registry_hostname');
}

/**
 * Whether the process registry can admit exactly one holder across a
 * cluster: the core must be host-aware, and the table InnoDB with the unique
 * task key. A registry whose maintenance prunes rows of other hosts (Cacti
 * 1.2.29 to 1.2.32 without Cacti/cacti#9360) is not, so the caller keeps its
 * named lock there.
 *
 * @return bool
 */
function audit_task_registry_ready(): bool {
	if (!audit_task_registry_host_aware()) {
		return false;
	}

	$ensure = audit_task_registry_ensure();

	if ($ensure !== null) {
		return (bool) $ensure();
	}

	return audit_task_registry_converted();
}

/**
 * Whether the processes table is InnoDB with the unique `task` key, as the
 * Cacti 1.3.0 upgrade leaves it. The answer is cached for the process in
 * $GLOBALS['audit_task_registry_converted'], which unit tests unset.
 *
 * @return bool
 */
function audit_task_registry_converted(): bool {
	if (!isset($GLOBALS['audit_task_registry_converted'])) {
		$table = db_fetch_row_prepared('SELECT t.ENGINE AS engine,
			(SELECT COUNT(*)
				FROM information_schema.STATISTICS AS s
				WHERE s.TABLE_SCHEMA = t.TABLE_SCHEMA
				AND s.TABLE_NAME = t.TABLE_NAME
				AND s.INDEX_NAME = \'task\'
				AND s.NON_UNIQUE = 0) AS task_key
			FROM information_schema.TABLES AS t
			WHERE t.TABLE_SCHEMA = SCHEMA()
			AND t.TABLE_NAME = \'processes\'');

		$GLOBALS['audit_task_registry_converted'] = is_array($table)
			&& strcasecmp((string) ($table['engine'] ?? ''), 'InnoDB') === 0
			&& (int) ($table['task_key'] ?? 0)                         === 3;
	}

	return $GLOBALS['audit_task_registry_converted'];
}

/**
 * Register this process on a task; true only when this insert won and its
 * row id is known. The id comes from the winning insert on this connection
 * and is kept in $GLOBALS['audit_task_lock_rows'], so that only this row is
 * ever released: a pid alone may also name a process on another host. When
 * the id is not available the task counts as not held, and the row expires.
 *
 * @param string $task    Task name.
 * @param int    $taskid  Task id.
 * @param int    $timeout Seconds after which the entry counts as abandoned.
 *
 * @return bool
 */
function audit_task_register(string $task, int $taskid, int $timeout): bool {
	if (!register_process('audit', $task, $taskid, (int) getmypid(), $timeout)) {
		return false;
	}

	$id = db_fetch_insert_id();

	if (!is_numeric($id) || (int) $id <= 0) {
		return false;
	}

	$GLOBALS['audit_task_lock_rows'][$task . ':' . $taskid] = (int) $id;

	audit_task_release_on_shutdown();

	return true;
}

/**
 * Register audit_task_release_all() as a shutdown function, once per process.
 *
 * @return void
 */
function audit_task_release_on_shutdown(): void {
	static $registered = false;

	if (!$registered) {
		$registered = true;

		register_shutdown_function('audit_task_release_all');
	}
}

/**
 * Release every task this process still holds. Runs at shutdown, so a holder
 * that stops on a fatal error or exit(), which skip its finally block, frees
 * its row at once. A process that is killed outright runs no shutdown
 * function; its row expires after the short timeout it registered with.
 *
 * @return void
 */
function audit_task_release_all(): void {
	foreach (array_keys($GLOBALS['audit_task_lock_rows'] ?? []) as $key) {
		$split = strrpos((string) $key, ':');

		if ($split === false) {
			continue;
		}

		audit_task_unlock(substr((string) $key, 0, $split), (int) substr((string) $key, $split + 1));
	}
}

/**
 * Hold an Audit task in Cacti's process registry instead of a named lock.
 *
 * GET_LOCK() belongs to one database server, so two Galera nodes can grant
 * the same lock (Cacti/plugin_syslog#502). A host-aware registry is an
 * InnoDB table with a unique task key whose maintenance only prunes its own
 * host's rows, and its register_process() reports whether its insert won, so
 * one holder is admitted across the cluster and across Cacti hosts.
 * Otherwise the caller keeps its named lock.
 *
 * register_process_start() is not used: it treats a holder running another
 * script as dead and takes over, and signals a holder that outlives its
 * timeout. Here a holder is never signalled. An entry older than $timeout
 * seconds is retired on age alone, so $timeout must exceed the longest
 * legitimate run; keep it short, since it is also how long a killed holder
 * blocks the task. A holder that ends normally or on a fatal error releases
 * its row at once.
 *
 * @param string $task    Task name, unique among Audit tasks.
 * @param int    $taskid  Task id.
 * @param int    $wait    Seconds to wait for another holder; 0 tries once.
 * @param int    $timeout Seconds after which the entry counts as abandoned.
 *
 * @return bool|null Whether the task was acquired, or null when the caller
 *                   must use its named lock.
 */
function audit_task_lock(string $task, int $taskid, int $wait, int $timeout): ?bool {
	if (!audit_task_registry_ready()) {
		return null;
	}

	$clock    = $GLOBALS['audit_task_lock_clock'] ?? 'audit_task_lock_clock';
	$deadline = $clock(0) + $wait;

	while (true) {
		$registered = audit_task_register($task, $taskid, $timeout);

		if ($registered) {
			return true;
		}

		$swept = db_execute_prepared('DELETE FROM processes
			WHERE tasktype = ?
			AND taskname = ?
			AND taskid = ?
			AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
			['audit', $task, $taskid]);

		if ($swept && db_affected_rows() > 0 && audit_task_register($task, $taskid, $timeout)) {
			return true;
		}

		if ($clock(0) >= $deadline) {
			return false;
		}

		$clock(250000);
	}
}

/**
 * Pause, then read the time, for audit_task_lock(). Unit tests put a fake
 * clock in $GLOBALS['audit_task_lock_clock'] so a wait costs no real time.
 *
 * @param int $usec Microseconds to pause; 0 only reads the time.
 *
 * @return float The current Unix time.
 */
function audit_task_lock_clock(int $usec): float {
	usleep($usec);

	return microtime(true);
}

/**
 * Release a task taken by audit_task_lock(). Only the row this process won
 * is removed, by its id, so a holder whose entry was retired cannot release
 * a successor, even one on another host with the same pid.
 *
 * @param string $task   Task name passed to audit_task_lock().
 * @param int    $taskid Task id passed to audit_task_lock().
 *
 * @return void
 */
function audit_task_unlock(string $task, int $taskid): void {
	$key = $task . ':' . $taskid;
	$id  = $GLOBALS['audit_task_lock_rows'][$key] ?? 0;

	unset($GLOBALS['audit_task_lock_rows'][$key]);

	db_execute_prepared('DELETE FROM processes
		WHERE id = ?
		AND tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		[$id, 'audit', $task, $taskid]);
}

/**
 * Give each unfinished marker the plugin wrote a marker keyed on the
 * user_log id of its row, so the retry, which reads rows by id, finishes the
 * event however far below the replay floor the row is.  The plugin named a
 * row by user, user id and second, and a row the upgrade is still copying
 * back into user_log is matched on a later cycle.  Of two rows in the same
 * second, the first that no marker names yet is taken.  The plugin's marker
 * stays until the event is finished, as the record that the plugin may
 * already have recorded the event under its own UUID.
 *
 * @return void
 */
function audit_user_log_rekey_legacy_markers(): void {
	$markers = db_fetch_assoc_prepared('SELECT legacy.source_username, legacy.source_user_id,
			legacy.source_epoch, legacy.source_time, legacy.retry_count, legacy.processed_time,
			MIN(ul.id) AS source_id
		FROM audit_user_log_state AS legacy
		INNER JOIN user_log AS ul
			ON ul.username = legacy.source_username
			AND ul.user_id = legacy.source_user_id
			AND ul.time = FROM_UNIXTIME(legacy.source_epoch)
		LEFT JOIN audit_user_log_state AS keyed
			ON keyed.source_id = ul.id
		WHERE legacy.source_id = 0
		AND legacy.audit_id = 0
		AND keyed.source_id IS NULL
		AND NOT EXISTS (
			SELECT 1
			FROM audit_user_log_state AS rekeyed
			WHERE rekeyed.source_id > 0
			AND rekeyed.source_username = legacy.source_username
			AND rekeyed.source_user_id = legacy.source_user_id
			AND rekeyed.source_epoch = legacy.source_epoch
		)
		GROUP BY legacy.source_username, legacy.source_user_id, legacy.source_epoch,
			legacy.source_time, legacy.retry_count, legacy.processed_time
		LIMIT 100',
		[]);

	if (!is_array($markers)) {
		return;
	}

	foreach ($markers as $marker) {
		db_execute_prepared('INSERT IGNORE INTO audit_user_log_state
			(source_id, source_username, source_user_id, source_epoch, source_time, audit_id, retry_count, processed_time)
			VALUES (?, ?, ?, ?, ?, 0, ?, ?)',
			[
				(int) $marker['source_id'], (string) $marker['source_username'], (int) $marker['source_user_id'],
				(int) $marker['source_epoch'], $marker['source_time'], (int) $marker['retry_count'], $marker['processed_time']
			]);
	}
}

/**
 * Whether the plugin left an unfinished marker for a user_log row, so its
 * event may already exist under the UUID the plugin gave it.
 *
 * @param string $username     The user_log.username value.
 * @param int    $user_id      The user_log.user_id value.
 * @param int    $source_epoch The user_log row's Unix timestamp.
 *
 * @return bool
 */
function audit_user_log_has_legacy_marker(string $username, int $user_id, int $source_epoch): bool {
	return (bool) db_fetch_cell_prepared('SELECT 1
		FROM audit_user_log_state
		WHERE source_id = 0
		AND audit_id = 0
		AND source_username = ?
		AND source_user_id = ?
		AND source_epoch = ?',
		[$username, $user_id, $source_epoch]);
}

/**
 * Whether the 1.3.0 upgrade is still copying the old user_log back in the
 * background (lib/log_retention.php), so rows older than those already in
 * user_log can still arrive.
 *
 * @return bool
 */
function audit_user_log_copy_pending(): bool {
	include_once(__DIR__ . '/log_retention.php');

	return db_table_exists(log_retention_old_table('user_log'), false);
}

/**
 * Atomically move the authentication auditing state from the value this
 * caller observed to a new one; true only when this update made the change.
 * A missing state row is created with the observed value first.
 *
 * @param string $expected The state value the caller read.
 * @param string $state    The state to move to.
 *
 * @return bool
 */
function audit_swap_auth_log_state(string $expected, string $state): bool {
	db_execute_prepared('INSERT IGNORE INTO settings (name, value)
		VALUES (?, ?)',
		['audit_auth_log_last_state', $expected]);

	// Error logging can run queries of its own and change the affected-row count
	$updated = db_execute_prepared('UPDATE settings
		SET value = ?
		WHERE name = ?
		AND value = ?',
		[$state, 'audit_auth_log_last_state', $expected]);

	return $updated && db_affected_rows() > 0;
}

/**
 * Raise an epoch setting to at least the given value in one statement, so a
 * late write of an older epoch leaves a newer one in place.
 *
 * @param string $name  The setting name.
 * @param int    $epoch The epoch to raise it to.
 *
 * @return bool Whether the write succeeded.
 */
function audit_raise_epoch_setting(string $name, int $epoch): bool {
	// A value that is not a plain integer is replaced, so the casts never meet
	// one, which strict SQL mode would reject.
	return (bool) db_execute_prepared('INSERT INTO settings (name, value)
		VALUES (?, ?)
		ON DUPLICATE KEY UPDATE value = IF(value REGEXP \'^[0-9]+$\', GREATEST(CAST(value AS UNSIGNED), CAST(VALUES(value) AS UNSIGNED)), VALUES(value))',
		[$name, (string) $epoch]);
}

/**
 * Poll Cacti's user_log table for new login/logout/token/password-change
 * outcomes and record them as audit events. The user_log table is the
 * authoritative source across all auth methods (local, LDAP, basic, domains)
 * and is stable across the 1.2.x and develop branches, so this avoids
 * relying on the local-auth-only login_process hook. Called from
 * audit_poller_bottom() on every polling cycle when authentication
 * auditing is enabled.
 *
 * Deduplication is durable and database-backed: each processed user_log
 * primary-key tuple (username, user_id, UNIX_TIMESTAMP(time)) is recorded in
 * audit_user_log_state. Explicit typed columns define identity once; a marker
 * with audit_id=0 claims the source row before event creation without relying
 * on transactions that Cacti's per-statement retry layer cannot preserve.
 *
 * Each cycle selects a bounded batch of stale retry markers followed by new
 * rows above the high-water floor. Pending markers never lower that floor.
 *
 * @return void
 */
function audit_poll_user_log(): void {
	$auth_enabled = read_config_option('audit_enabled') === 'on' &&
		read_config_option('audit_auth_log_enabled')       === 'on';
	$last_state   = (string) read_config_option('audit_auth_log_last_state', true);

	if (!$auth_enabled) {
		if ($last_state !== 'off') {
			set_config_option('audit_auth_log_last_state', 'off');
		}

		return;
	}

	if (!function_exists('db_table_exists') || !db_table_exists('user_log')) {
		audit_report_ingestion_unavailable('user_log_missing');

		return;
	}

	if (!db_table_exists('audit_user_log_state')) {
		audit_report_ingestion_unavailable('audit_user_log_state_missing');

		return;
	}

	if (!audit_user_log_identity_supported()) {
		audit_report_ingestion_unavailable('user_log_identity_unsupported');

		return;
	}

	if ($last_state !== 'on') {
		if (!audit_user_log_indexes_available()) {
			audit_report_ingestion_unavailable('user_log_indexes_unavailable');

			return;
		}

		// Serialize the off->on transition so two pollers racing on a
		// concurrently-observed 'off' state can't each read a different
		// clock value and overwrite each other's watermark; rows created
		// between the two reads would otherwise fall below the final
		// activation floor and never be ingested. The process registry is
		// shared by every database node; without a cluster-safe registry the
		// named lock is kept. The transition is a few writes, so a 30 second
		// expiry is ample and bounds how long a killed holder blocks it.
		$registered    = audit_task_lock('auth_log_activation', 0, 5, 30);
		$lock_acquired = $registered ?? (bool) db_fetch_cell("SELECT GET_LOCK('audit_auth_log_activation', 5)");

		if (!$lock_acquired) {
			// Another poller is mid-transition; retry next cycle.
			return;
		}

		try {
			// Re-read state now that we hold the lock: the other poller may
			// have already completed the transition while we were waiting.
			$last_state = (string) read_config_option('audit_auth_log_last_state', true);

			if ($last_state === 'on') {
				return;
			}

			$activation_epoch = (int) db_fetch_cell_prepared('SELECT UNIX_TIMESTAMP()');

			if ($activation_epoch <= 0) {
				audit_report_ingestion_unavailable('database_clock_unavailable');

				return;
			}

			// The lock can expire while its holder stalls, so the transition is
			// published by compare-and-set: claim it as 'activating:<epoch>',
			// raise both epochs, then move the claim to 'on'. Only 'on' starts
			// ingestion, so an unfinished claim is redone by the next poller
			// rather than read as an activation, and a holder overtaken by a
			// successor's claim publishes nothing. Epochs only ever rise, and a
			// successor never claims an epoch older than the claim it replaces,
			// so a stalled holder's late writes can not undo a successor's.
			if (str_starts_with($last_state, 'activating:')) {
				$activation_epoch = max($activation_epoch, (int) substr($last_state, 11));
			}

			$claim = 'activating:' . $activation_epoch;

			if (!audit_swap_auth_log_state($last_state, $claim)) {
				return;
			}

			// Publish only once both epochs are written; otherwise the claim stays
			// unfinished and the next cycle redoes it.
			if (audit_raise_epoch_setting('audit_user_log_watermark_epoch', $activation_epoch) &&
				audit_raise_epoch_setting('audit_user_log_activation_epoch', $activation_epoch)) {
				audit_swap_auth_log_state($claim, 'on');
			} else {
				audit_report_ingestion_unavailable('activation_epoch_write_failed');
			}
		} finally {
			if ($registered !== null) {
				audit_task_unlock('auth_log_activation', 0);
			} else {
				db_execute("SELECT RELEASE_LOCK('audit_auth_log_activation')");
			}
		}

		// Begin on the next cycle so every selected row is strictly newer than
		// the activation watermark.
		return;
	}

	$batch_size = (int) read_config_option('audit_user_log_batch_size');

	if ($batch_size < 1) {
		$batch_size = 1000;
	} elseif ($batch_size > 5000) {
		$batch_size = 5000;
	}

	$retention = (int) read_config_option('audit_retention');

	if ($retention <= 0) {
		$retention = 90;
	}

	$retention_epoch  = audit_retention_cutoff($retention)->getTimestamp();
	$watermark        = max(0, (int) read_config_option('audit_user_log_watermark_epoch', true));
	$replay_floor     = $watermark > 0 ? $watermark - 300 : 0;
	$activation_floor = max(0, (int) read_config_option('audit_user_log_activation_epoch', true));
	$lower_bound      = max($retention_epoch, $replay_floor, $activation_floor);
	$max_retries      = 5;
	$pending_limit    = $batch_size > 1 ? max(1, intdiv($batch_size, 2)) : 1;

	audit_user_log_rekey_legacy_markers();

	// MySQL LIMIT placeholders may be string-bound under emulated prepares.
	// These integers are fixed or clamped above before interpolation.
	$pending_rows    = db_fetch_assoc_prepared(
		'SELECT ul.id AS source_id, ul.username, ul.user_id, ul.result, ul.ip,
				UNIX_TIMESTAMP(ul.time) AS source_epoch,
				auls.audit_id AS state_audit_id,
				auls.retry_count
			FROM audit_user_log_state AS auls
			INNER JOIN user_log AS ul
				ON ul.id = auls.source_id
			WHERE auls.audit_id = 0
			AND auls.source_id > 0
			AND auls.retry_count < ?
			AND auls.processed_time < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 5 MINUTE)
				ORDER BY ul.time ASC, ul.id ASC
				LIMIT ' . (int) $pending_limit,
		[$max_retries]
	);

	if ($pending_rows === false) {
		audit_log_ingestion_warning('Authentication audit retry query failed');

		return;
	}

	// While the upgrade copies the old user_log back, a live login read now
	// would raise the floor above rows still to arrive, so only retries run
	$remaining = audit_user_log_copy_pending() ? 0 : max(0, $batch_size - count($pending_rows));
	$new_rows  = [];

	if ($remaining > 0) {
		$new_rows = db_fetch_assoc_prepared(
			'SELECT ul.id AS source_id, ul.username, ul.user_id, ul.result, ul.ip,
					UNIX_TIMESTAMP(ul.time) AS source_epoch,
					auls.audit_id AS state_audit_id
				FROM user_log AS ul
				LEFT JOIN audit_user_log_state AS auls
					ON auls.source_id = ul.id
				WHERE ul.time > FROM_UNIXTIME(?)
				AND auls.source_id IS NULL
				AND NOT EXISTS (
					SELECT 1
					FROM audit_user_log_state AS legacy
					WHERE legacy.source_username = ul.username
					AND legacy.source_user_id = ul.user_id
					AND legacy.source_epoch = UNIX_TIMESTAMP(ul.time)
					AND legacy.source_id = 0
				)
				ORDER BY ul.time ASC, ul.id ASC
				LIMIT ' . (int) $remaining,
			[$lower_bound]
		);

		if ($new_rows === false) {
			audit_log_ingestion_warning('Authentication audit new-row query failed');

			return;
		}
	}

	$rows = array_merge($pending_rows, $new_rows);

	if ($rows === []) {
		return;
	}

	$retry_failures  = 0;
	$retry_exhausted = 0;

	foreach ($rows as $row) {
		$result       = (int) $row['result'];
		$user_id      = (int) $row['user_id'];
		$source_epoch = (int) $row['source_epoch'];
		$source_id    = (int) $row['source_id'];
		$username     = (string) $row['username'];

		if (isset($row['state_audit_id'])) {
			$claimed = db_execute_prepared('UPDATE audit_user_log_state
				SET processed_time = UTC_TIMESTAMP(6),
					retry_count = retry_count + 1
				WHERE source_id = ?
				AND audit_id = 0
				AND processed_time < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 5 MINUTE)',
				[$source_id]);
		} else {
			$claimed = db_execute_prepared('INSERT IGNORE INTO audit_user_log_state
				(source_id, source_username, source_user_id, source_epoch, source_time, audit_id, retry_count, processed_time)
				VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), 0, 0, UTC_TIMESTAMP(6))',
				[$source_id, $username, $user_id, $source_epoch]);
		}

		if (!$claimed) {
			audit_log_ingestion_warning('Authentication audit source-row claim failed; ingestion cycle stopped');

			return;
		}

		$claimed_rows = db_affected_rows();

		if ($claimed_rows !== 1) {
			continue;
		}

		$descriptor = audit_user_log_event_descriptor($result, $user_id);
		$event_uuid = audit_user_log_event_uuid($username, $user_id, $source_epoch, $source_id, defined('POLLER_ID') ? (int) POLLER_ID : 1);

		// An event a collector recorded before its uuid named the collector is
		// found by the old one, and one the plugin recorded for a marker it left
		// unfinished by the plugin's, which did not include the row id
		$legacy   = isset($row['state_audit_id']) && audit_user_log_has_legacy_marker($username, $user_id, $source_epoch);
		$audit_id = (int) db_fetch_cell_prepared(
			'SELECT id FROM audit_log WHERE event_uuid IN (?, ?, ?) ORDER BY id LIMIT 1',
			[
				$event_uuid,
				audit_user_log_event_uuid($username, $user_id, $source_epoch, $source_id),
				$legacy ? audit_user_log_event_uuid($username, $user_id, $source_epoch) : $event_uuid
			]
		);

		if ($audit_id <= 0) {
			$audit_id = audit_record_event($descriptor['event_type'], [
				'event_uuid'        => $event_uuid,
				'event_category'    => 'authentication',
				'action'            => $descriptor['action'],
				'severity'          => $descriptor['severity'],
				'operation_outcome' => $descriptor['outcome'],
				'actor_type'        => $user_id > 0 ? 'user' : 'anonymous',
				'target_type'       => 'user_account',
				'target_id'         => $user_id > 0 ? (string) $user_id : $username,
				'ip_address'        => (string) ($row['ip'] ?? ''),
				'user_agent'        => '',
				'user_id'           => $user_id,
				'page'              => 'user_log.php',
				'event_time'        => gmdate('Y-m-d H:i:s', $source_epoch),
				'defer_delivery'    => true,
				'details'           => [
					'username'     => $username,
					'result_code'  => $result,
					'source_table' => 'user_log',
					'descriptor'   => $descriptor['details']
				]
			]);
		}

		if ($audit_id <= 0) {
			$retry_increment = isset($row['state_audit_id']) ? 0 : 1;
			db_execute_prepared('UPDATE audit_user_log_state
				SET retry_count = retry_count + ?,
					processed_time = UTC_TIMESTAMP(6)
				WHERE source_id = ?
				AND audit_id = 0',
				[$retry_increment, $source_id]);
			$retry_failures++;

			if ((int) ($row['retry_count'] ?? 0) + 1 >= $max_retries) {
				$retry_exhausted++;
				audit_report_dropped_user_log_row($username, $user_id, $source_epoch, $result);
			}

			continue;
		}

		// Queue the Syslog delivery first: once the marker is final the row is
		// never read again, so an event queued later could be lost
		$finalized = audit_enqueue_syslog_event($audit_id) && db_execute_prepared(
			'UPDATE audit_user_log_state
				SET audit_id = ?
				WHERE source_id = ?
				AND audit_id = 0',
			[$audit_id, $source_id]
		);

		if (!$finalized || db_affected_rows() !== 1) {
			// The event is kept: a worker that recovered the expired claim may
			// already have finalized it, and a retry finds it by its event_uuid
			$retry_increment = isset($row['state_audit_id']) ? 0 : 1;
			db_execute_prepared('UPDATE audit_user_log_state
				SET retry_count = retry_count + ?,
					processed_time = UTC_TIMESTAMP(6)
				WHERE source_id = ?
				AND audit_id = 0',
				[$retry_increment, $source_id]);
			$retry_failures++;

			if ((int) ($row['retry_count'] ?? 0) + 1 >= $max_retries) {
				$retry_exhausted++;
				audit_report_dropped_user_log_row($username, $user_id, $source_epoch, $result);
			}

			continue;
		}

		if ($legacy) {
			db_execute_prepared('UPDATE audit_user_log_state
				SET audit_id = ?
				WHERE source_id = 0
				AND audit_id = 0
				AND source_username = ?
				AND source_user_id = ?
				AND source_epoch = ?',
				[$audit_id, $username, $user_id, $source_epoch]);
		}

		db_execute_prepared(
			'INSERT INTO settings (name, value) VALUES (?, ?)
				ON DUPLICATE KEY UPDATE value = GREATEST(CAST(value AS UNSIGNED), VALUES(value))',
			['audit_user_log_watermark_epoch', (string) $source_epoch]
		);

		audit_deliver_external_event($audit_id);
	}

	if ($retry_failures > 0) {
		audit_log_ingestion_warning(sprintf(
			'Authentication audit retained %d source row(s) for retry; %d exhausted the %d-attempt limit',
			$retry_failures,
			$retry_exhausted,
			$max_retries
		));
	}
}

/**
 * Detects a global spike in failed login attempts (per user_log) within a
 * configurable sliding window and, when it exceeds a configurable
 * threshold, records a single 'cacti.auth.failed_login_volume_anomaly'
 * critical audit event, using an atomic settings-table claim so
 * concurrent pollers cannot double-alert for the same window. Called
 * from Audit's poller routine on every polling cycle when
 * authentication auditing and brute-force detection are both enabled.
 *
 * This intentionally describes aggregate installation-wide activity
 * rather than attributing unrelated failures to one attacker.
 *
 * @return void
 */
function audit_detect_failed_login_volume(): void {
	if (read_config_option('audit_enabled') !== 'on') {
		return;
	}

	if (read_config_option('audit_auth_log_enabled') !== 'on') {
		return;
	}

	if (read_config_option('audit_brute_force_enabled') !== 'on') {
		return;
	}

	if (!function_exists('db_table_exists') || !db_table_exists('user_log')) {
		return;
	}

	$window = (int) read_config_option('audit_brute_force_window_minutes');

	if ($window < 1) {
		$window = 5;
	} elseif ($window > 1440) {
		$window = 1440;
	}

	$threshold = (int) read_config_option('audit_brute_force_threshold');

	if ($threshold < 1) {
		$threshold = 10;
	} elseif ($threshold > 1000) {
		$threshold = 1000;
	}

	$metrics = db_fetch_row_prepared(
		'SELECT COUNT(*) AS failed_attempts,
				COUNT(DISTINCT username) AS distinct_usernames,
				COUNT(DISTINCT ip) AS distinct_ips
			FROM user_log
			WHERE result = 0
			AND time >= DATE_SUB(NOW(), INTERVAL ? MINUTE)',
		[$window]
	);
	$count = (int) ($metrics['failed_attempts'] ?? 0);

	if ($count < $threshold) {
		return;
	}

	// Atomically claim the alert slot so two concurrent pollers cannot both
	// emit for the same window. The conditional UPDATE only succeeds if the
	// last alert is empty or older than the window; the affected-row count
	// proves ownership. The settings row is created defensively first so a
	// fresh install can participate in the same atomic claim.
	$now = gmdate('Y-m-d H:i:s');

	$initialized = db_execute_prepared(
		'INSERT IGNORE INTO settings (name, value) VALUES (?, ?)',
		['audit_brute_force_last_alert', '']
	);

	if (!$initialized) {
		return;
	}

	$claimed = db_execute_prepared(
		"UPDATE settings
			SET value = ?
			WHERE name = 'audit_brute_force_last_alert'
			AND (value = '' OR value = '0'
				OR STR_TO_DATE(value, '%Y-%m-%d %H:%i:%s') < DATE_SUB(?, INTERVAL ? MINUTE))",
		[$now, $now, $window]
	);

	if (!$claimed || db_affected_rows() < 1) {
		return;
	}

	$audit_id = audit_record_event('cacti.auth.failed_login_volume_anomaly', [
		'event_category'    => 'authentication',
		'action'            => 'login_volume_anomaly',
		'severity'          => 'critical',
		'operation_outcome' => 'failure',
		'actor_type'        => 'system',
		'target_type'       => 'authentication_environment',
		'target_id'         => 'global',
		'details'           => [
			'scope'              => 'global',
			'failed_attempts'    => $count,
			'distinct_usernames' => (int) ($metrics['distinct_usernames'] ?? 0),
			'distinct_ips'       => (int) ($metrics['distinct_ips'] ?? 0),
			'window_minutes'     => $window,
			'threshold'          => $threshold
		]
	]);

	// Keep the claimed timestamp after a confirmed successful audit insert.
	// If the insert failed, release the slot so the next poller can retry.
	if ($audit_id > 0) {
		set_config_option('audit_brute_force_last_alert', $now);
	} else {
		set_config_option('audit_brute_force_last_alert', '');
	}
}

/**
 * Records an authorization-denied event. Called from include/auth.php and
 * permission_denied.php whenever a user is denied access to a page, before
 * Cacti renders its permission-denied response.
 *
 * @return void
 */
function audit_access_denied(): void {
	if (read_config_option('audit_enabled') !== 'on') {
		return;
	}

	if (read_config_option('audit_auth_log_enabled') !== 'on') {
		return;
	}

	$page     = basename($_SERVER['SCRIPT_NAME'] ?? '');
	$referer  = $_SERVER['HTTP_REFERER'] ?? '';
	$user_id  = (int) ($_SESSION['sess_user_id'] ?? 0);

	// Record only the referer origin. Paths and query strings can both contain
	// tokens, reset hashes, OAuth state, or session identifiers.
	$safe_referer = '';

	if ($referer !== '') {
		$parsed   = parse_url((string) $referer);
		$safe_ref = '';

		if (is_array($parsed)) {
			if (isset($parsed['scheme']) && isset($parsed['host'])) {
				$safe_ref = $parsed['scheme'] . '://' . $parsed['host'];

				if (isset($parsed['port'])) {
					$safe_ref .= ':' . $parsed['port'];
				}
			}
		}

		$safe_referer = $safe_ref !== '' ? $safe_ref : '[unparseable]';
	}

	audit_record_event('cacti.auth.authorization.denied', [
		'event_category'    => 'authentication',
		'action'            => 'authorization_denied',
		'severity'          => 'warning',
		'operation_outcome' => 'failure',
		'actor_type'        => $user_id > 0 ? 'user' : 'anonymous',
		'target_type'       => 'page',
		'target_id'         => $page,
		'page'              => $page,
		'details'           => [
			'requested_page'   => $page,
			'referer_origin'   => $safe_referer,
			'referer_redacted' => $referer !== $safe_referer
		]
	]);
}

/**
 * Determines which logical groups of Audit settings fields (Syslog
 * delivery, authentication/brute-force) are present in a submitted
 * settings.php form, so the save-handling logic can apply the right
 * authorization/validation checks per group. Called from
 * audit_enforce_syslog_settings_request() when processing an Audit tab
 * settings save.
 *
 * @param  array<string,mixed>          $post
 * @return array{syslog:bool,auth:bool}
 */
function audit_settings_field_groups(array $post): array {
	$groups = ['syslog' => false, 'auth' => false];

	foreach ($post as $name => $value) {
		$name = (string) $name;

		if (str_starts_with($name, 'audit_syslog_')) {
			$groups['syslog'] = true;
		} elseif (
			str_starts_with($name, 'audit_auth_') ||
			str_starts_with($name, 'audit_brute_force_') ||
			str_starts_with($name, 'audit_log_external') ||
			$name === 'audit_enabled' ||
			$name === 'audit_retention' ||
			$name === 'audit_user_log_batch_size'
		) {
			$groups['auth'] = true;
		}
	}

	return $groups;
}

/**
 * Intercepts submissions of the Audit Settings tab (settings.php, action
 * 'save', tab 'audit') to enforce that only audit administrators can
 * change Syslog/authentication settings, that authentication auditing
 * can't be enabled without its required database prerequisites, and that
 * an invalid/incomplete Syslog configuration can't be saved while
 * enabled or actively being configured - recording a denial/rejection
 * audit event and redirecting back to the settings page for any
 * violation. Called from audit_capture_request() at the top of the
 * generic request-capture flow, before Cacti core processes the
 * settings save.
 *
 * @param array|null $post  The submitted POST fields, given with $query in
 *                          place of the request.
 * @param array|null $query The query string fields, given with $post in
 *                          place of the request.
 *
 * @return void
 */
function audit_enforce_syslog_settings_request(?array $post = null, ?array $query = null): void {
	$page = basename($_SERVER['SCRIPT_NAME'] ?? '');

	// settings.php saves on any method, so a GET save is guarded as a POST is
	if ($page !== 'settings.php') {
		return;
	}

	// settings.php reads its action, tab and fields from $_REQUEST, which
	// request_order fills, so the same source decides what is being saved
	if ($post === null && $query === null) {
		$post = $_REQUEST;
	} else {
		$post = array_merge($query ?? [], $post ?? []);
	}

	// set_default_action() takes element 0 of an array action, whatever the
	// key order, and settings.php passes the tab through
	// sanitize_search_string(), so compare what it will act on
	$action = $post['action'] ?? '';
	$action = is_array($action) ? ($action[0] ?? '') : $action;
	$tab    = $post['tab'] ?? '';
	$tab    = is_scalar($tab) ? sanitize_search_string((string) $tab) : '';

	if ($action !== 'save' || $tab !== 'audit') {
		return;
	}

	$groups            = audit_settings_field_groups($post);
	$has_syslog_fields = $groups['syslog'];
	$has_auth_fields   = $groups['auth'];

	// The Audit settings are defined for every user so their defaults apply,
	// but settings.php resets an unposted checkbox, so even an Audit save
	// that posts no fields would change them; only an audit administrator
	// may save this tab.
	if (!audit_user_is_admin()) {
		// Preserve the syslog-specific denied event when syslog fields are
		// part of the unauthorized save; use a generic audit-configuration
		// event when only authentication/brute-force fields are present.
		if ($has_syslog_fields) {
			audit_record_event('audit.syslog.configuration.denied', [
				'event_category'    => 'audit',
				'severity'          => 'warning',
				'action'            => 'save',
				'target_type'       => 'syslog_configuration',
				'operation_outcome' => 'failure',
				'outcome_reason'    => 'audit_admin_required'
			]);
		} else {
			audit_record_event('audit.configuration.denied', [
				'event_category'    => 'audit',
				'severity'          => 'warning',
				'action'            => 'save',
				'target_type'       => 'audit_configuration',
				'operation_outcome' => 'failure',
				'outcome_reason'    => 'audit_admin_required'
			]);
		}

		raise_message(
			'audit_configuration_authorization',
			__('Audit administration permission is required to save these settings.'),
			MESSAGE_LEVEL_ERROR
		);
		cacti_redirect('settings.php', ['tab' => 'audit']);
	}

	if (!$has_syslog_fields && !$has_auth_fields) {
		return;
	}

	// settings.php saves a posted checkbox as on whatever its value
	$enabling_auth = isset($post['audit_auth_log_enabled']);

	if ($enabling_auth && (!audit_user_log_identity_supported() || !audit_user_log_indexes_available())) {
		raise_message(
			'audit_authentication_prerequisites',
			__('Authentication auditing was not enabled because the user_log table is missing the indexes it requires.  Run the Cacti database upgrade to restore them.'),
			MESSAGE_LEVEL_ERROR
		);
		cacti_redirect('settings.php', ['tab' => 'audit']);
	}

	// Validated exactly as Cacti will store it, so a value accepted here is one later writes accept.
	$external_path = isset($post['audit_log_external_path']) && is_scalar($post['audit_log_external_path'])
		? (string) $post['audit_log_external_path']
		: '';
	$path_error    = $external_path !== '' ? audit_external_log_path_error($external_path) : '';

	if ($path_error !== '') {
		// @codeCoverageIgnoreStart
		raise_message(
			'audit_external_log_path',
			__('The External Audit Log File Path was not saved: %s', $path_error),
			MESSAGE_LEVEL_ERROR
		);
		cacti_redirect('settings.php', ['tab' => 'audit']);
		// @codeCoverageIgnoreEnd
	}

	$names = [
		'receiver', 'port', 'transport', 'format', 'facility', 'application',
		'node_id', 'timeout', 'udp_max_size', 'retry_base', 'retry_max',
		'max_attempts', 'batch_size', 'pending_age_warning',
		'dead_letter_warning', 'tls_ca_file', 'tls_client_cert',
		'tls_client_key'
	];
	$overrides = [];

	foreach ($names as $name) {
		$setting          = 'audit_syslog_' . $name;
		$overrides[$name] = isset($post[$setting]) && is_scalar($post[$setting])
			? (string) $post[$setting]
			: '';
	}

	$config      = audit_syslog_config($overrides);
	$enabling    = isset($post['audit_syslog_enabled']);
	$configuring = trim($overrides['receiver'] ?? '') !== '';

	if (($enabling || $configuring) && !$config['valid']) {
		audit_record_event('audit.syslog.configuration.rejected', [
			'event_category'    => 'audit',
			'severity'          => 'warning',
			'action'            => 'save',
			'target_type'       => 'syslog_configuration',
			'operation_outcome' => 'failure',
			'outcome_reason'    => 'configuration_invalid',
			'details'           => ['errors' => $config['errors']]
		]);

		raise_message(
			'audit_syslog_configuration',
			__('Remote Syslog settings were not saved: %s', implode(', ', $config['errors'])),
			MESSAGE_LEVEL_ERROR
		);
		cacti_redirect('settings.php', ['tab' => 'audit']);
	}
}

/**
 * Whether the logged-in user holds the realm Cacti requires for a core page,
 * as include/auth.php will check after audit_capture_request() has run. A
 * request without a session user, or for a page Cacti maps to no realm, is
 * not allowed.
 *
 * @param string $page The requested page's file name.
 *
 * @return bool
 */
function audit_request_page_allowed(string $page): bool {
	global $user_auth_realm_filenames;

	if (empty($_SESSION['sess_user_id']) || !function_exists('is_realm_allowed')) {
		return false;
	}

	$realm = (int) ($user_auth_realm_filenames[$page] ?? 0);

	// Passing the user id skips the session-cache upkeep, which can print a
	// redirect marker and exit before this request is audited.
	return $realm > 0 && is_realm_allowed($realm, (int) $_SESSION['sess_user_id']);
}

/**
 * The bulk-action object ids and action a request submitted, for
 * audit_process_page_data(). audit_capture_request() runs before Cacti checks
 * the login and the page's realm, so they are only decoded for a user Cacti
 * will let use the page; otherwise no objects are looked up.
 *
 * @param array  $post The submitted POST fields.
 * @param string $page The requested page's file name.
 *
 * @return array{0: array, 1: mixed} The selected ids, and the drp_action
 *                                   value or false when none applies.
 */
function audit_request_selected_items(array $post, string $page): array {
	if (!isset($post['selected_items']) || !is_string($post['selected_items']) || !audit_request_page_allowed($page)) {
		return [[], false];
	}

	$selected_items = sanitize_unserialize_selected_items($post['selected_items']);

	return [is_array($selected_items) ? $selected_items : [], $post['drp_action'] ?? false];
}

/**
 * Reports whether the current process is a command-line run whose
 * arguments may be audited. A web SAPI can populate $_SERVER['argv'] from
 * the query string when register_argc_argv is on, so only the CLI SAPI
 * qualifies.
 *
 * @param string $sapi The server API name, normally PHP_SAPI.
 *
 * @return bool True for a CLI process with at least one argument.
 */
function audit_cli_arguments_capturable(string $sapi = PHP_SAPI): bool {
	return $sapi === 'cli' && isset($_SERVER['argv']) && is_array($_SERVER['argv']) && cacti_sizeof($_SERVER['argv']);
}

/**
 * The connection the db_* functions use when none is passed.
 *
 * @return mixed The connection, or null when there is none yet.
 */
function audit_default_connection(): mixed {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	return $database_sessions["$database_hostname:$database_port:$database_default"] ?? null;
}

/**
 * The details db_connect_real() recorded for a connection, without the
 * connection itself, so the server can be reached again once it is closed.
 *
 * @param mixed $connection The connection.
 *
 * @return array<string,mixed>|null The details, or null when none were recorded.
 */
function audit_connection_details(mixed $connection): ?array {
	global $database_details;

	if (!is_object($connection)) {
		return null;
	}

	$details = $database_details[cacti_object_hash($connection)] ?? null;

	if (!is_array($details)) {
		return null;
	}

	unset($details['database_conn']);

	return $details;
}

/**
 * Opens a new connection to the server described by audit_connection_details().
 *
 * @param array<string,mixed> $details The recorded details.
 *
 * @return mixed The connection, or false when it could not be opened.
 */
function audit_reconnect(array $details): mixed {
	return db_connect_real(
		(string) $details['database_hostname'],
		(string) $details['database_username'],
		(string) $details['database_password'],
		(string) $details['database_default'],
		(string) ($details['database_type'] ?? 'mysql'),
		(int) ($details['database_port'] ?? 3306),
		(int) ($details['database_retries'] ?? 2),
		(bool) ($details['database_ssl'] ?? false),
		(string) ($details['database_ssl_key'] ?? ''),
		(string) ($details['database_ssl_cert'] ?? ''),
		(string) ($details['database_ssl_ca'] ?? ''),
		(string) ($details['database_ssl_capath'] ?? ''),
		(bool) ($details['database_ssl_verify_server_cert'] ?? true),
		(bool) ($details['database_persist'] ?? false)
	);
}

/**
 * Finalizes a captured event on the connection it was written to.  A CLI
 * script on a remote collector writes its event locally and may then switch
 * the default connection to the main database, where the same id names
 * another event, so the finalizer, its hash and its delivery run on the
 * original connection and the switch is put back afterwards.
 *
 * A page that renders its footer has closed that connection with db_close(),
 * which kills it on the server and forgets its details, so the finalizer
 * reaches the same database again, on a live connection to it or a new one
 * it closes when it is done.  While it does, the default connection names
 * that database, so db_connect_real() checks the schema of the new handle.
 *
 * @param mixed      $connection The connection the event was inserted on.
 * @param int        $id         The audit_log.id to finalize.
 * @param float|null $started_at When the request started.
 * @param array|null $verifier   The deferred outcome check, if any.
 * @param array|null $details    The connection's audit_connection_details().
 *
 * @return void
 */
function audit_finalize_on_connection(mixed $connection, int $id, ?float $started_at = null, ?array $verifier = null, ?array $details = null): void {
	global $database_sessions, $database_details, $database_hostname, $database_port, $database_default;

	$saved  = null;
	$opened = null;

	// A connection switched out of its slot, as on a remote collector, keeps its details
	if (is_object($connection) && $details !== null && !isset(((array) $database_details)[cacti_object_hash($connection)])) {
		$saved = [$database_hostname, $database_port, $database_default];

		$database_hostname = $details['database_hostname'];
		$database_port     = $details['database_port'];
		$database_default  = $details['database_default'];
	}

	$key     = "$database_hostname:$database_port:$database_default";
	$current = $database_sessions[$key] ?? null;

	if ($saved !== null && $details !== null) {
		if (is_object($current)) {
			$connection = $current;
		} else {
			$opened = audit_reconnect($details);

			if (!is_object($opened)) {
				[$database_hostname, $database_port, $database_default] = $saved;

				cacti_log('WARNING: The audit event ' . $id . ' could not be finalized because its database could not be reached again.', false, 'AUDIT');

				return;
			}

			$connection = $opened;
		}
	}

	if ($connection !== null) {
		$database_sessions[$key] = $connection;
	}

	try {
		audit_finalize_request($id, $started_at, $verifier);
	} finally {
		if ($connection !== null) {
			$database_sessions[$key] = $current;
		}

		// db_connect_real() opened the slot just restored, so only the server holds it now
		if ($opened !== null) {
			db_close($opened);
		}

		if ($saved !== null) {
			[$database_hostname, $database_port, $database_default] = $saved;
		}
	}
}

/**
 * The request body as stored with its event.  Without a signed-in user only
 * the field names are kept, so anyone who can reach a page cannot write
 * what they like into the log, and a body is kept to 64 KiB in all.
 *
 * @param array<string,mixed> $post    The redacted request body.
 * @param int                 $user_id The signed-in user, or 0.
 *
 * @return string The JSON to store.
 */
function audit_request_body(array $post, int $user_id): string {
	if ($user_id <= 0) {
		$post = array_fill_keys(array_keys($post), '[NOT RECORDED]');
	}

	$json = audit_json_encode($post);

	if (strlen($json) > 65536) {
		$json = audit_json_encode(['audit_truncated' => 'The request body was larger than 64 KiB.', 'fields' => array_keys($post)]);
	}

	// Long field names can fill the limit on their own
	if (strlen($json) > 65536) {
		$json = audit_json_encode(['audit_truncated' => 'The request body was larger than 64 KiB.', 'field_count' => cacti_sizeof($post)]);
	}

	return $json;
}

/**
 * Request-capture entry point: enforces Audit Settings save
 * protections, then (for otherwise-eligible requests) builds and inserts
 * an in-flight audit_log event from the current page/action/POST data
 * (redacting sensitive fields, resolving bulk-action object details via
 * audit_process_page_data(), and capturing a deferred verifier for
 * requests whose outcome can only be confirmed later). Called from
 * include/global.php near the start of every page request and CLI
 * process, when Audit determines the request is worth auditing (via
 * audit_log_valid_event()). Data collection processes are never audited.
 *
 * @return void
 *
 * @global string $action Set to a derived human-readable action label
 *                         for certain bulk operations (e.g. 'Delete
 *                         Device', 'Host Enabled'), for the caller's use.
 * @global array  $config Cacti global configuration array; used to
 *                         resolve the base path when CACTI_PATH_BASE
 *                         isn't already defined.
 */
function audit_capture_request(): void {
	global $action;

	audit_enforce_syslog_settings_request();

	// This runs for every request and CLI process, so the cheap checks come
	// before any schema lookup, and a data collection process, which needs
	// no query at all to be excluded, is excluded first.
	// The installer changes the schema this would ask about
	if (defined('IN_CACTI_INSTALL') || audit_cli_request_excluded() || read_config_option('audit_enabled') != 'on') {
		return;
	}

	// Skip logging until the upgrade has created the Audit Log schema.
	if (!audit_event_schema_ready()) {
		return;
	}

	if (audit_log_valid_event()) {
		$started_at = microtime(true);
		// prepare post
		$post = $_POST;

		// remove unsafe variables
		unset($post['__csrf_magic']);
		unset($post['header']);
		$post = audit_redact_sensitive_data($post);

		// A bulk action's number means something different on each page, so
		// it is recorded as the number, not guessed as delete or disable
		if (isset($post['drp_action']) && is_scalar($post['drp_action'])) {
			$action = 'bulk_' . preg_replace('/[^A-Za-z0-9_]/', '', (string) $post['drp_action']);
		}

		$page = basename($_SERVER['SCRIPT_NAME']);

		[$selected_items, $drop_action] = audit_request_selected_items($post, $page);

		$target_id   = $post['id'] ?? null;
		$verifier    = audit_operation_verifier_for_request($page, $post);
		$user_id     = (isset($_SESSION['sess_user_id']) ? $_SESSION['sess_user_id'] : 0);
		$post        = audit_request_body($post, (int) $user_id);
		$event_time  = audit_utc_time($started_at);

		// Retrieve IP address
		$ip_address  = get_client_addr();

		// Get the User Agent
		$user_agent  = $_SERVER['HTTP_USER_AGENT'] ?? '';

		if (empty($action) && isset_request_var('action')) {
			$action = get_nfilter_request_var('action');
		} elseif (empty($action)) {
			$action = 'none';
		}

		// The column holds 64 characters; a longer action keeps its start
		$action = mb_substr(is_scalar($action) ? (string) $action : 'none', 0, 64);

		$object_data = audit_process_page_data($page, $drop_action, $selected_items);

		switch ($page) {
			case 'automation_devices.php':
				switch ($drop_action) {
					case 2:
						$action = 'Delete Device';

						break;
					case 1:
						$action = 'Create Device';

						break;
				}

				break;
			case 'host.php':
				switch ($drop_action) {
					case 2:
						$action = 'Host Enabled';

						break;
					case 3:
						$action = 'Host Disabled';

						break;
				}

				break;
		}

		$audit_log        = read_config_option('audit_log_external_path');
		$external_logging = read_config_option('audit_log_external') == 'on';
		$external_status  = $external_logging ? 'pending' : 'disabled';

		$base = CACTI_PATH_BASE;

		$event_uuid     = audit_uuid_v4();
		$correlation_id = audit_request_correlation_id();
		$event_type     = audit_event_type_for_request($page, $action);
		$category       = in_array($page, ['user_admin.php', 'user_group_admin.php'], true) ? 'identity_access' : 'configuration';
		$inserted       = db_execute_prepared('INSERT INTO audit_log (
				page, user_id, action, request_status, ip_address, user_agent, event_time,
				post, object_data, external_status, event_uuid, correlation_id, event_type,
				event_category, severity, actor_type, target_type, target_id,
				operation_outcome, http_method, syslog_status
			) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
			[
				$page, $user_id, $action, 'started', $ip_address, $user_agent, $event_time,
				$post, $object_data, $external_status, $event_uuid, $correlation_id,
				$event_type, $category, 'info', $user_id ? 'user' : 'system',
				preg_replace('/\.php$/', '', $page), $target_id, 'unknown',
				$_SERVER['REQUEST_METHOD'] ?? null, audit_syslog_intent_status()
			]);

		// A failed insert leaves the id of an earlier event on the connection
		$audit_id = $inserted ? (int) db_fetch_insert_id() : 0;

		if ($audit_id <= 0) {
			return;
		}

		$connection = audit_default_connection();

		register_shutdown_function('audit_finalize_on_connection', $connection, $audit_id, $started_at, $verifier, audit_connection_details($connection));

		if ($external_logging && $audit_log == '') {
			set_config_option('audit_log_external_path', $base . '/log/audit.log');
			$audit_log = $base . '/log/audit.log';
		}

		$path_error = $external_logging ? audit_external_log_path_error((string) $audit_log) : '';

		if ($path_error !== '') {
			audit_set_external_status($audit_id, 'failed', $path_error);
			cacti_log(sprintf('ERROR: Audit Log file \'%s\' is refused: %s', $audit_log, $path_error), false, 'AUDIT');
		} elseif ($external_logging && !file_exists($audit_log)) {
			if (is_writable(dirname($audit_log))) {
				cacti_log(sprintf('NOTE: The Audit Log file \'%s\' does not exist.  Creating it.', $audit_log), false, 'AUDIT');

				if (!audit_external_log_ready($audit_log)) {
					cacti_log(sprintf('ERROR: Unable to create Audit Log file \'%s\'.', $audit_log), false, 'AUDIT');
				}
			} else {
				cacti_log(sprintf('ERROR: Audit Log file path \'%s\' does not exist and the path is not writeable.', $audit_log), false, 'AUDIT');
			}
		}

		if ($external_logging && $path_error === '' && (!is_file($audit_log) || is_link($audit_log))) {
			$error = 'Destination is not a regular file or is a symbolic link.';
			audit_set_external_status($audit_id, 'failed', $error);
			cacti_log(sprintf('ERROR: Audit Log file \'%s\' is not a regular file or is a symbolic link.', $audit_log), false, 'AUDIT');
		}
	} elseif (audit_cli_arguments_capturable()) {
		$started_at = microtime(true);
		$arguments  = audit_redact_cli_arguments($_SERVER['argv']);
		$page       = basename($arguments[0]);
		$user_id    = 0;
		$action     = 'cli';
		$ip_address = gethostbyname(php_uname('n'));
		$user_agent = get_execution_user();
		$event_time = audit_utc_time($started_at);
		$post       = implode(' ', $arguments);

		$external_status = read_config_option('audit_log_external') == 'on' ? 'pending' : 'disabled';
		$inserted        = db_execute_prepared('INSERT INTO audit_log (
				page, user_id, action, request_status, ip_address, user_agent, event_time,
				post, object_data, external_status, event_uuid, correlation_id, event_type,
				event_category, severity, actor_type, target_type, target_id,
				operation_outcome, syslog_status
			) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
			[
				$page, $user_id, $action, 'started', $ip_address, $user_agent,
				$event_time, $post, '[]', $external_status, audit_uuid_v4(),
				audit_request_correlation_id(), 'cacti.cli.executed', 'system',
				'info', 'system', 'cli_command', $page, 'unknown',
				audit_syslog_intent_status()
			]);

		$audit_id = $inserted ? (int) db_fetch_insert_id() : 0;

		if ($audit_id <= 0) {
			return;
		}

		// A CLI script on a remote collector can switch to the main database after this
		$connection = audit_default_connection();

		register_shutdown_function('audit_finalize_on_connection', $connection, $audit_id, $started_at, null, audit_connection_details($connection));
	}
}

/**
 * Whether this is a data collection process (the poller, cmd.php, the
 * script server, a data input script or a background *_process.php),
 * which is never audited. Web requests are never excluded.
 *
 * @return bool
 */
function audit_cli_request_excluded(): bool {
	if (PHP_SAPI !== 'cli' || !isset($_SERVER['argv'][0])) {
		return false;
	}

	$base   = realpath(CACTI_PATH_BASE);
	$script = realpath((string) $_SERVER['argv'][0]);

	if ($base === false || $script === false || !str_starts_with($script, $base . DIRECTORY_SEPARATOR)) {
		return false;
	}

	$script = str_replace(DIRECTORY_SEPARATOR, '/', substr($script, strlen($base) + 1));

	// Data input scripts run once per poll
	if (str_starts_with($script, 'scripts/')) {
		return true;
	}

	// So do plugin pollers and background workers, such as thold_process.php
	$name = basename($script);

	if (str_ends_with($name, '_process.php') || (str_starts_with($script, 'plugins/') && str_starts_with($name, 'poller'))) {
		return true;
	}

	return in_array($script, audit_collection_scripts(), true);
}

/**
 * The scripts, relative to the Cacti directory, that the data collectors
 * run on every polling cycle or in the background.  Administrative scripts,
 * such as those in cli/, are audited.
 *
 * @return list<string>
 */
function audit_collection_scripts(): array {
	return [
		'cactid.php',
		'cmd.php',
		'cmd_realtime.php',
		'poller.php',
		'poller_automation.php',
		'poller_boost.php',
		'poller_commands.php',
		'poller_dsstats.php',
		'poller_maintenance.php',
		'poller_realtime.php',
		'poller_recovery.php',
		'poller_reports.php',
		'poller_rrdcheck.php',
		'poller_spikekill.php',
		'script_server.php',
		'service_check.php',
		'snmpagent_mibcache.php',
		'snmpagent_mibcachechild.php',
		'snmpagent_persist.php',
		'install/background.php',
		'install/log_retention_copy.php',
	];
}

/**
 * Determines whether the current request represents a "valid" auditable
 * event for Audit's configuration-change logging (e.g. a POST
 * submission or a plugins.php mode change), excluding known noisy/
 * irrelevant pages such as graph_view.php and the login/password pages.
 * Called from audit_capture_request() to decide whether to build and
 * insert an audit_log row for the current request.
 *
 * @return bool True when the current request should be logged as a
 *              valid configuration-change event.
 *
 * @global string $action Set to the detected action ('purge', or the
 *                         plugins.php 'mode' value) for the caller to
 *                         include in its log entry.
 */
function audit_log_valid_event(): bool {
	global $action;

	$valid = false;

	if (read_config_option('audit_enabled') == 'on') {
		if (str_contains($_SERVER['SCRIPT_NAME'], 'graph_view.php')) {
			$valid = false;
		} elseif (str_contains($_SERVER['SCRIPT_NAME'], 'user_admin.php') &&
			isset_request_var('action') && get_nfilter_request_var('action') == 'checkpass') {
			$valid = false;
		} elseif (str_contains($_SERVER['SCRIPT_NAME'], 'plugins.php')) {
			if (isset_request_var('mode')) {
				$valid  = true;
				$action = get_nfilter_request_var('mode');
			}
		} elseif (str_contains($_SERVER['SCRIPT_NAME'], 'auth_profile.php')) {
			$valid = false;
		} elseif (str_contains($_SERVER['SCRIPT_NAME'], 'index.php')) {
			$valid = false;
		} elseif (str_contains($_SERVER['SCRIPT_NAME'], 'auth_changepassword.php')) {
			$valid = false;
		} elseif (str_contains($_SERVER['SCRIPT_NAME'], 'auth_resetpassword.php')) {
			// The reset form posts its bearer token as 'hash'
			$valid = false;
		} elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && cacti_sizeof($_POST)) {
			$valid = true;
		} elseif (isset_request_var('purge_continue')) {
			$valid  = true;
			$action = 'purge';
		}
	}

	return $valid;
}

/**
 * Runs the Audit Log's per-cycle maintenance: reclaims stale user-log-state marker
 * rows, retries external-log/Syslog deliveries, polls Cacti's user_log
 * table for new authentication events, detects aggregate failed-login
 * volume anomalies, and (once per day) purges audit_log rows past the
 * configured retention period (preserving any still in-flight Syslog
 * delivery). Called by poller.php at the end of each polling cycle, on
 * every data collector.
 *
 * Authentication events are captured by polling Cacti's user_log table,
 * which is authoritative across all auth methods (local, LDAP, basic,
 * domains) and stable across the 1.2.x and develop branches. Ingestion
 * runs every poller cycle with a bounded workload so login failures and
 * authorization events appear promptly; the deduplication table prevents
 * duplicate events across repeated and concurrent pollers.
 *
 * @return void
 */
function audit_poller_bottom(): void {
	$last_check = read_config_option('audit_last_check');
	$now        = gmdate('Y-m-d');
	$is_daily   = $last_check != $now;

	// Reclaim marker rows at the same maximum rate as ingestion so sustained
	// unauthenticated login traffic cannot create an unbounded state backlog.
	audit_cleanup_user_log_state(5, null, $is_daily);
	audit_retry_external_logs();
	audit_process_syslog_queue();

	// Authentication events are captured by polling Cacti's user_log table,
	// which is authoritative across all auth methods (local, LDAP, basic,
	// domains) and stable across the 1.2.x and develop branches. Ingestion
	// runs every poller cycle with a bounded workload so login failures and
	// authorization events appear promptly; the deduplication table prevents
	// duplicate events across repeated and concurrent pollers.
	audit_poll_user_log();

	// Detect aggregate failed-login volume after importing the current batch.
	audit_detect_failed_login_volume();

	if ($is_daily) {
		$retention = read_config_option('audit_retention');

		if ($retention > 0) {
			$cutoff = audit_retention_cutoff($retention);

			// Events still waiting to be queued for Syslog are kept as well.  The
			// rows go a batch at a time, so no statement holds its locks for long
			// on a large table, and the poller spends at most a minute on them.
			$rows     = 0;
			$deadline = microtime(true) + 60;

			do {
				$deleted = db_execute_prepared("DELETE FROM audit_log
					WHERE event_time < ?
					AND NOT EXISTS (
						SELECT 1
						FROM audit_syslog_delivery
						WHERE audit_syslog_delivery.audit_id = audit_log.id
						AND audit_syslog_delivery.state IN ('pending', 'retry', 'sending', 'dead_letter')
					)
					AND NOT (? = 1 AND syslog_status = 'pending' AND (request_status <> 'started' OR event_time > DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 DAY)))
					ORDER BY id
					LIMIT 10000",
					[$cutoff->format('Y-m-d H:i:s'), audit_syslog_enabled() ? 1 : 0]);
				$batch = $deleted ? db_affected_rows() : 0;
				$rows += $batch;
			} while ($batch == 10000 && microtime(true) < $deadline);

			cacti_log('NOTE: Purged ' . $rows . ' Audit Log Records from Cacti', false, 'POLLER');
		}
	}

	set_config_option('audit_last_check', $now);
}
