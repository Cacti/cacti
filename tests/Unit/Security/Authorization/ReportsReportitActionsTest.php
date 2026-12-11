<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * ReportIt's reports on the Reports page: the bulk action confirmation lists,
 * and posts back, only the ones the user owns or administers, the actions
 * reach ReportIt's report functions only for those, and the combined list
 * sorts only by columns both kinds of report have.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 3) . '/fixtures/report_reportit_review.php';

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', 'sanitize_unserialize_selected_items', 'CactiReportReportitReview');

foreach (array('reports_form_actions', 'reports_reportit_available', 'reports_reportit_authorized', 'reports_reportit_form_actions', 'reports_reportit_list') as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html_reports.php', $function, 'CactiReportReportitReview');
}

function reportit_review(bool $admin, array $request, callable $run) : array {
	$saved = array($_SESSION ?? array(), $_POST, $GLOBALS['config'] ?? null);

	$_SESSION['sess_user_id']       = 1;
	$_POST                          = $request;
	$GLOBALS['config']['base_path'] = sys_get_temp_dir() . '/no-cacti';
	$GLOBALS['reportit_admin']      = $admin;
	$GLOBALS['reportit_enabled']    = true;
	$GLOBALS['reportit_request']    = $request;
	$GLOBALS['reportit_calls']      = array();
	$GLOBALS['reportit_sql']        = array();
	$GLOBALS['reportit_reports']    = array(
		21 => array('user_id' => 1, 'name' => 'Mine <daily>'),
		22 => array('user_id' => 2, 'name' => 'Theirs'),
	);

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

test('the confirmation lists and posts back only the ReportIt reports the user owns', function () {
	[$page] = reportit_review(false, array('drp_action' => REPORTS_DELETE, 'chk_reportit_21' => 'on', 'chk_reportit_22' => 'on'), '\CactiReportReportitReview\reports_form_actions');

	expect($page)->toContain('<li>Mine &lt;daily&gt;</li>')
		->and($page)->not->toContain('Theirs')
		->and($page)->toContain("name='selected_reportit' value='" . serialize(array('21')) . "'");
});

test('a reports administrator may act on every ReportIt report', function () {
	[$page] = reportit_review(true, array('drp_action' => REPORTS_DELETE, 'chk_reportit_21' => 'on', 'chk_reportit_22' => 'on'), '\CactiReportReportitReview\reports_form_actions');

	expect($page)->toContain('<li>Mine &lt;daily&gt;</li><li>Theirs</li>');
});

test('ReportIt reports are not offered when the plugin is disabled', function () {
	[$page] = reportit_review(false, array('drp_action' => REPORTS_DELETE, 'chk_reportit_21' => 'on'), function () {
		$GLOBALS['reportit_enabled'] = false;

		\CactiReportReportitReview\reports_form_actions();
	});

	expect($page)->not->toContain('Mine');
});

test('actions reach ReportIt only for the reports the user may act on', function (bool $admin, int $action, array $calls) {
	$request = array(
		'drp_action'        => $action,
		'selected_items'    => '',
		'selected_reportit' => serialize(array('21', '22', '0')),
		'name_format'       => '<name> (copy)',
	);

	[, $made] = reportit_review($admin, $request, '\CactiReportReportitReview\reports_form_actions');

	expect($made)->toBe($calls);
})->with(array(
	'delete'               => array(false, REPORTS_DELETE, array('delete 21')),
	'duplicate'            => array(false, REPORTS_DUPLICATE, array('duplicate 21 <report_title> (copy)')),
	'enable'               => array(false, REPORTS_ENABLE, array('enable 21')),
	'disable'              => array(false, REPORTS_DISABLE, array('disable 21')),
	'send now'             => array(false, REPORTS_SEND_NOW, array('run 21')),
	'take ownership'       => array(false, REPORTS_OWN, array()),
	'admin take ownership' => array(true, REPORTS_OWN, array('own 21 1', 'own 22 1')),
	'admin delete'         => array(true, REPORTS_DELETE, array('delete 21', 'delete 22')),
));

test('a selection the sanitizer rejects does nothing', function (string $selection) {
	[, $made] = reportit_review(true, array('drp_action' => REPORTS_DELETE, 'selected_items' => '', 'selected_reportit' => $selection), '\CactiReportReportitReview\reports_form_actions');

	expect($made)->toBe(array());
})->with(array(
	'not serialized'    => array('garbage'),
	'a non-numeric id'  => array(serialize(array('21', 'x'))),
	'an object'         => array('a:1:{i:0;O:8:"stdClass":0:{}}'),
));

test('the combined list sorts only by columns both kinds of report have', function (array $request, string $order, int $params) {
	[, , $sql] = reportit_review(false, $request + array('page' => 1), fn () => \CactiReportReportitReview\reports_reportit_list('LEFT JOIN user_auth ON user_auth.id = reports.user_id', 'WHERE reports.user_id = ?', array(1), 30));

	expect($sql[0][0])->toContain('COUNT(*)')
		->and($sql[1][0])->toContain($order . ' LIMIT 0,30')
		->and($sql[1][1])->toHaveCount($params);
})->with(array(
	'by type'               => array(array('sort_column' => 'type', 'sort_direction' => 'DESC'), 'ORDER BY type DESC', 2),
	'by an unknown column'  => array(array('sort_column' => 'reports.id; DROP', 'sort_direction' => 'x'), 'ORDER BY name ASC', 2),
	'ReportIt reports only' => array(array('report_type' => 'reportit', 'sort_column' => 'mailtime'), 'ORDER BY mailtime ASC', 1),
));
