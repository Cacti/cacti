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

// My API Keys sub-tab and the key create, renew and revoke actions.

/**
 * Handle a key action and redirect back.
 *
 * @param string $action  create|renew|revoke.
 * @param int    $user_id Acting user.
 *
 * @return never
 */
function rest_api_keys_post(string $action, int $user_id) : never {
	global $config;

	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
		header('Allow: POST');
		http_response_code(405);

		exit;
	}

	// csrf-magic documents csrf_check() as returning true; it returns false for a bad token.
	/** @var bool $csrf_ok */
	$csrf_ok = csrf_check(false);

	if (!$csrf_ok) {
		http_response_code(403);

		exit;
	}

	$return = get_nfilter_request_var('return');

	if (!in_array($return, ['auth_profile.php?tab=rest_api', 'rest_api.php?tab=mykeys'], true)) {
		$return = 'rest_api.php?tab=mykeys';
	}

	$blocked = rest_api_change_blocked($action);

	if ($blocked !== '') {
		raise_message('rest_api_err', $blocked, MESSAGE_LEVEL_ERROR);
	} elseif ($action === 'create') {
		rest_api_keys_create($user_id);
	} else {
		$id  = rest_api_int(get_filter_request_var('id'));
		$own = db_fetch_cell_prepared('SELECT user_id
			FROM rest_api_keys
			WHERE id = ?',
			[$id]);

		if (empty($own) || rest_api_int($own) !== $user_id) {
			raise_message('rest_api_err', __('That key does not exist.'), MESSAGE_LEVEL_ERROR);
		} elseif ($action === 'revoke') {
			if (rest_api_key_revoke($id, $user_id, 'revoked by owner')) {
				raise_message('rest_api_ok', __('The key was revoked.'), MESSAGE_LEVEL_INFO);
			} else {
				raise_message('rest_api_err', __('The key could not be revoked.'), MESSAGE_LEVEL_ERROR);
			}
		} else {
			$name = db_fetch_cell_prepared('SELECT name
				FROM rest_api_keys
				WHERE id = ?',
				[$id]);

			$new = rest_api_key_rotate($id, $user_id);

			if ($new !== false) {
				$_SESSION['rest_api_new_key'] = ['name' => $name, 'token' => $new['token']];

				raise_message('rest_api_ok', __('A replacement key was issued. The old key keeps working for %d days.', rest_api_setting_int('rest_api_key_grace_days', 0, 90)), MESSAGE_LEVEL_INFO);
			} else {
				raise_message('rest_api_err', __('The key could not be renewed. It has expired or was already renewed, or you have more active keys than allowed.'), MESSAGE_LEVEL_ERROR);
			}
		}
	}

	header('Location: ' . $config['url_path'] . $return);

	exit;
}

/**
 * Validate the create form and issue a key.
 *
 * @param int $user_id Acting user.
 *
 * @return void
 */
function rest_api_keys_create(int $user_id) : void {
	$name = trim(rest_api_str(get_nfilter_request_var('name')));
	$days = rest_api_int(get_filter_request_var('days'));

	if ($name === '' || mb_strlen($name) > 64) {
		raise_message('rest_api_err', __('Give the key a name of up to 64 characters.'), MESSAGE_LEVEL_ERROR);

		return;
	}

	if (!isset(rest_api_ui_lifetimes()[$days])) {
		raise_message('rest_api_err', __('Choose a valid lifetime.'), MESSAGE_LEVEL_ERROR);

		return;
	}

	if (rest_api_key_limit_reached($user_id)) {
		raise_message('rest_api_err', __('You already have the maximum number of active keys.'), MESSAGE_LEVEL_ERROR);

		return;
	}

	$requested = get_nfilter_request_var('scopes');
	$requested = is_array($requested) ? $requested : ['*'];
	$choices   = rest_api_scope_choices($user_id);
	$scopes    = [];

	foreach ($requested as $scope) {
		$scope = rest_api_str($scope);

		if ($scope === '*') {
			$scopes = ['*'];

			break;
		}

		if (isset($choices[$scope])) {
			$scopes[] = $scope;
		}
	}

	$scopes = rest_api_scopes_normalize($scopes);

	if ($scopes === false) {
		raise_message('rest_api_err', __('Select the resources the key may use.'), MESSAGE_LEVEL_ERROR);

		return;
	}

	$cidrs = rest_api_cidrs_normalize(rest_api_str(get_nfilter_request_var('cidrs')));

	if ($cidrs === false) {
		raise_message('rest_api_err', __('Allowed Networks must be IP addresses or CIDR ranges.'), MESSAGE_LEVEL_ERROR);

		return;
	}

	try {
		$new = rest_api_key_issue($user_id, 0, function () use ($user_id, $name, $days, $scopes, $cidrs) : array|false {
			return rest_api_key_create($user_id, $name, $days, $scopes, $cidrs, $user_id);
		});
	} catch (Rest_Api_Error $e) {
		$new = false;
	}

	if ($new === null) {
		raise_message('rest_api_err', __('You already have the maximum number of active keys.'), MESSAGE_LEVEL_ERROR);

		return;
	}

	if ($new === false) {
		raise_message('rest_api_err', __('The key could not be created. See the Cacti log.'), MESSAGE_LEVEL_ERROR);

		return;
	}

	$_SESSION['rest_api_new_key'] = ['name' => $name, 'token' => $new['token']];
}
