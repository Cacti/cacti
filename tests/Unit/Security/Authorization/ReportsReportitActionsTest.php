<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * ReportIt's reports on the Reports page go by ReportIt's own realms: the
 * bulk action confirmation lists, and posts back, only the ones the user owns
 * with Create Reports, or any with Manage Reports, the actions reach
 * ReportIt's report functions only for those, and the combined list filters
 * each kind of report by its own owner rule and sorts only by columns both
 * kinds of report have.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 3) . '/fixtures/report_reportit_review.php';

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', 'sanitize_unserialize_selected_items', 'CactiReportReportitReview');

foreach (array('reports_form_actions', 'reports_page_actions', 'reports_owner_filter', 'reports_reportit_access', 'reports_reportit_available', 'reports_reportit_authorized', 'reports_reportit_form_actions', 'reports_reportit_list') as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html_reports.php', $function, 'CactiReportReportitReview');
}

/**
 * Runs part of the Reports page as user 1, holding ReportIt's Manage Reports
 * realm ('admin'), its Create Reports realm ('owner') or neither (''), and
 * Reports Administration or not.
 */
function reportit_review(string $access, bool $reports_admin, array $request, callable $run) : array {
	$saved = array($_SESSION ?? array(), $_POST, $GLOBALS['config'] ?? null);

	$_SESSION['sess_user_id']       = 1;
	$_POST                          = $request;
	$GLOBALS['config']['base_path'] = sys_get_temp_dir() . '/no-cacti';
	$GLOBALS['reportit_admin']      = $reports_admin;
	$GLOBALS['reportit_realms']     = array('admin' => array(REPORTIT_USER_ADMIN), 'owner' => array(REPORTIT_USER_OWNER), '' => array())[$access];
	$GLOBALS['reportit_enabled']    = true;
	$GLOBALS['reportit_request']    = $request;
	$GLOBALS['reportit_calls']      = array();
	$GLOBALS['reportit_sql']        = array();
	$GLOBALS['reportit_reports']    = array(
		21 => array('user_id' => 1, 'name' => 'Mine <daily>'),
		22 => array('user_id' => 2, 'name' => 'Theirs'),
		23 => array('user_id' => 1, 'name' => 'Mine, running', 'running' => true),
	);
	$GLOBALS['reports_actions']     = array(REPORTS_DELETE => 'Delete') + ($reports_admin ? array(REPORTS_OWN => 'Take Ownership') : array());

	ob_start();

	try {
		try {
			$run();
		} catch (RuntimeException $e) {
			if ($e->getMessage() !== 'redirect') {
				throw $e;
			}
		}

		return array(ob_get_contents(), $GLOBALS['reportit_calls'], $GLOBALS['reportit_sql']);
	} finally {
		ob_end_clean();
		[$_SESSION, $_POST, $GLOBALS['config']] = $saved;
	}
}

test('the confirmation lists and posts back only the ReportIt reports the user may act on', function (string $access, bool $reports_admin, string $listed, array $posted) {
	[$page] = reportit_review($access, $reports_admin, array('drp_action' => REPORTS_DELETE, 'chk_reportit_21' => 'on', 'chk_reportit_22' => 'on'), '\CactiReportReportitReview\reports_form_actions');

	expect($page)->toContain($listed)
		->and($page)->toContain("name='selected_reportit' value='" . serialize($posted) . "'");
})->with(array(
	'a report owner'                            => array('owner', false, '<li>Mine &lt;daily&gt;</li>', array('21')),
	'a reports admin owning ReportIt reports'   => array('owner', true, '<li>Mine &lt;daily&gt;</li>', array('21')),
	'a ReportIt administrator'                  => array('admin', false, '<li>Mine &lt;daily&gt;</li><li>Theirs</li>', array('21', '22')),
));

test('ReportIt reports are not offered without the plugin or a ReportIt realm', function (string $access, bool $enabled) {
	[$page] = reportit_review($access, true, array('drp_action' => REPORTS_DELETE, 'chk_reportit_21' => 'on'), function () use ($enabled) {
		$GLOBALS['reportit_enabled'] = $enabled;

		\CactiReportReportitReview\reports_form_actions();
	});

	expect($page)->not->toContain('Mine');
})->with(array(
	'plugin disabled'   => array('admin', false),
	'no ReportIt realm' => array('', true),
));

test('actions reach ReportIt only for the reports the user may act on', function (string $access, bool $reports_admin, int $action, array $calls) {
	$request = array(
		'drp_action'        => $action,
		'selected_items'    => '',
		'selected_reportit' => serialize(array('21', '22', '0')),
		'name_format'       => '<name> (copy)',
	);

	[, $made] = reportit_review($access, $reports_admin, $request, '\CactiReportReportitReview\reports_form_actions');

	expect($made)->toBe($calls);
})->with(array(
	'delete'                                   => array('owner', false, REPORTS_DELETE, array('delete 21')),
	'duplicate'                                => array('owner', false, REPORTS_DUPLICATE, array('duplicate 21 <report_title> (copy)')),
	'enable'                                   => array('owner', false, REPORTS_ENABLE, array('enable 21')),
	'disable'                                  => array('owner', false, REPORTS_DISABLE, array('disable 21')),
	'send now'                                 => array('owner', false, REPORTS_SEND_NOW, array('run 21')),
	'take ownership'                           => array('owner', false, REPORTS_OWN, array()),
	'reports admin take ownership'             => array('owner', true, REPORTS_OWN, array()),
	'reports admin delete'                     => array('owner', true, REPORTS_DELETE, array('delete 21')),
	'reports admin without a ReportIt realm'   => array('', true, REPORTS_DELETE, array()),
	'ReportIt admin take ownership'            => array('admin', false, REPORTS_OWN, array('own 21 1', 'own 22 1')),
	'ReportIt admin delete'                    => array('admin', false, REPORTS_DELETE, array('delete 21', 'delete 22')),
));

test('a selection the sanitizer rejects does nothing', function (string $selection) {
	[, $made] = reportit_review('admin', true, array('drp_action' => REPORTS_DELETE, 'selected_items' => '', 'selected_reportit' => $selection), '\CactiReportReportitReview\reports_form_actions');

	expect($made)->toBe(array());
})->with(array(
	'not serialized'   => array('garbage'),
	'a non-numeric id' => array(serialize(array('21', 'x'))),
	'an object'        => array('a:1:{i:0;O:8:"stdClass":0:{}}'),
));

test('each kind of report keeps its own owner rule in the combined list', function () {
	[, , $sql] = reportit_review('owner', true, array('page' => 1, 'report_type' => '-1'), function () {
		$where = 'WHERE (reports.name LIKE ?)';

		\CactiReportReportitReview\reports_reportit_list(
			\CactiReportReportitReview\reports_owner_filter(true, $where, array('%a%')),
			\CactiReportReportitReview\reports_owner_filter(false, $where, array('%a%')),
			30
		);
	});

	[$classic, $reportit] = explode('UNION ALL', $sql[1][0]);

	expect($classic)->toContain('LEFT JOIN user_auth')
		->and($classic)->not->toContain('user_auth.id = ?')
		->and($reportit)->toContain('INNER JOIN user_auth')
		->and($reportit)->toContain('user_auth.id = ?')
		->and($sql[1][1])->toBe(array('%a%', '%a%', 1))
		->and($sql[0][1])->toBe($sql[1][1]);
});

test('the combined list sorts only by a column both kinds of report select', function (array $request, string $column, string $direction, int $params) {
	[, , $sql] = reportit_review('admin', false, $request + array('page' => 1), fn () => \CactiReportReportitReview\reports_reportit_list(
		array('LEFT JOIN user_auth ON user_auth.id = reports.user_id', 'WHERE reports.user_id = ?', array(1)),
		array('LEFT JOIN user_auth ON user_auth.id = reports.user_id', 'WHERE reports.user_id = ?', array(1)),
		30
	));

	expect($sql[0][0])->toContain('COUNT(*)')
		->and($sql[1][0])->toMatch("/ORDER BY $column $direction, type, id LIMIT 0,30$/")
		->and($sql[1][1])->toHaveCount($params);

	// the sort term is a bare name that every SELECT of the list returns
	foreach (explode('UNION ALL', $sql[1][0]) as $select) {
		expect($select)->toMatch("/(AS |reports\\.|user_auth\\.){$column}[,\\s]/");
	}
})->with(array(
	'by type'               => array(array('sort_column' => 'type', 'sort_direction' => 'DESC'), 'type', 'DESC', 2),
	'by owner'              => array(array('sort_column' => 'full_name'), 'full_name', 'ASC', 2),
	'by last run'           => array(array('sort_column' => 'lastsent'), 'lastsent', 'ASC', 2),
	'by an unknown column'  => array(array('sort_column' => 'reports.id; DROP', 'sort_direction' => 'x'), 'name', 'ASC', 2),
	'ReportIt reports only' => array(array('report_type' => 'reportit', 'sort_column' => 'mailtime'), 'mailtime', 'ASC', 1),
));

test('a running ReportIt report is neither offered nor acted on', function () {
	[$page] = reportit_review('admin', false, array('drp_action' => REPORTS_DELETE, 'chk_reportit_21' => 'on', 'chk_reportit_23' => 'on'), '\CactiReportReportitReview\reports_form_actions');

	expect($page)->toContain('<li>Mine &lt;daily&gt;</li>')
		->and($page)->not->toContain('running');

	[, $made] = reportit_review('admin', false, array('drp_action' => REPORTS_DELETE, 'selected_items' => '', 'selected_reportit' => serialize(array('21', '23'))), '\CactiReportReportitReview\reports_form_actions');

	expect($made)->toBe(array('delete 21'));
});

test('Take Ownership is offered to ReportIt administrators too', function (string $access, bool $reports_admin, bool $offered) {
	[$page] = reportit_review($access, $reports_admin, array(), function () {
		print serialize(\CactiReportReportitReview\reports_page_actions());
	});

	expect(isset(unserialize($page)[REPORTS_OWN]))->toBe($offered);

	// the confirmation asks to take ownership only of those who may
	[$page] = reportit_review($access, $reports_admin, array('drp_action' => REPORTS_OWN, 'chk_reportit_21' => 'on'), '\CactiReportReportitReview\reports_form_actions');

	expect(str_contains($page, 'take ownership of the following'))->toBe($offered);
})->with(array(
	'ReportIt administrator'          => array('admin', false, true),
	'reports administrator'           => array('owner', true, true),
	'ReportIt report owner'           => array('owner', false, false),
));
