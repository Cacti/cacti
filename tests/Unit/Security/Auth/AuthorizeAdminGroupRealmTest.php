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
 * Pins how cacti_authorize_is_admin() treats the System Administration realm
 * granted through a User Group. cacti_authorize_has_realm() counts a realm of
 * an enabled group, cacti_authorize_is_admin() reads only the user's own
 * realms, so a group administrator does not get the administrator bypass of
 * cacti_authorize_resource() for reports. Trees are managed by any holder of
 * the Trees realm, granted to the user or an enabled group.
 *
 * Making the two agree would widen who may edit other users' reports, so it
 * waits for a maintainer decision. These tests record the current behaviour;
 * change them together with that decision.
 */

namespace AuthorizeAdminGroupRealmTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

foreach (['cacti_authorize_resource', 'cacti_authorize_has_realm', 'cacti_authorize_is_admin'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $function, __NAMESPACE__);
}

function authorize_admin_db() : \PDO {
	static $pdo = null;

	if ($pdo === null) {
		$pdo = new \PDO('sqlite::memory:');
		$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

		$pdo->exec('CREATE TABLE user_auth_realm (realm_id INTEGER, user_id INTEGER)');
		$pdo->exec('CREATE TABLE user_auth_group (id INTEGER, enabled TEXT)');
		$pdo->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
		$pdo->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)');
		$pdo->exec('CREATE TABLE graph_tree (id INTEGER, user_id INTEGER)');

		// user 2 holds System Administration itself, user 3 through group 1, user 4 through disabled group 2
		$pdo->exec("INSERT INTO user_auth_realm VALUES (1, 2)");
		$pdo->exec("INSERT INTO user_auth_group VALUES (1, 'on'), (2, '')");
		$pdo->exec('INSERT INTO user_auth_group_members VALUES (1, 3), (2, 4)');
		$pdo->exec('INSERT INTO user_auth_group_realm VALUES (1, 1), (2, 1)');

		// tree 10 belongs to user 5; user 6 holds the Trees realm itself and user 7 through group 1
		$pdo->exec('INSERT INTO graph_tree VALUES (10, 5)');
		$pdo->exec('INSERT INTO user_auth_realm VALUES (4, 6)');
		$pdo->exec('INSERT INTO user_auth_group_members VALUES (1, 7)');
		$pdo->exec('INSERT INTO user_auth_group_realm VALUES (1, 4)');
	}

	return $pdo;
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	$statement = authorize_admin_db()->prepare($sql);
	$statement->execute($params);

	return $statement->fetchColumn();
}

test('System Administration granted by a group counts as the realm but not as admin (deferred: needs user decision)', function () : void {
	expect(cacti_authorize_has_realm(2, 1))->toBeTrue()
		->and(cacti_authorize_is_admin(2))->toBeTrue();

	expect(cacti_authorize_has_realm(3, 1))->toBeTrue()
		->and(cacti_authorize_is_admin(3))->toBeFalse();

	expect(cacti_authorize_has_realm(4, 1))->toBeFalse()
		->and(cacti_authorize_is_admin(4))->toBeFalse();
});

test('a user-level administrator, the owner or a holder of the Trees realm may manage a tree owned by another user', function () : void {
	expect(cacti_authorize_resource(2, 10, 'graph_tree'))->toBeTrue()
		->and(cacti_authorize_resource(5, 10, 'graph_tree'))->toBeTrue()
		->and(cacti_authorize_resource(6, 10, 'graph_tree'))->toBeTrue()
		->and(cacti_authorize_resource(7, 10, 'graph_tree'))->toBeTrue()
		->and(cacti_authorize_resource(4, 10, 'graph_tree'))->toBeFalse();
});

test('no one may act on a tree that no longer exists', function (int $user_id) : void {
	expect(cacti_authorize_resource($user_id, 11, 'graph_tree'))->toBeFalse();
})->with(array(
	'administrator'                     => array(2),
	'owner of another tree'             => array(5),
	'holder of the Trees realm'         => array(6),
	'holder of the Trees realm by group' => array(7),
));
