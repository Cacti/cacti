<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Regression #9266: a refused report action returns to the reports page of
 * this branch (reports_admin.php or reports_user.php), not to reports.php,
 * which does not exist on 1.2. The refused-action statements are cut out of
 * lib/html_reports.php without the exit that follows them and run unchanged.
 */

namespace ReportRefusedRedirectTest;

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['raised'][] = $id;
}

function header($line) {
	$GLOBALS['location'] = $line;
}

function get_reports_page() {
	return 'reports_admin.php';
}

/* the refused-action statements of lib/html_reports.php, without the exit that follows them */
function refused_report_blocks() : array {
	$text = file_get_contents(dirname(__DIR__, 3) . '/lib/html_reports.php');

	preg_match_all('~(raise_message\(\'permission_denied\'\);\n\t+header\([^\n]*\);)\n\n?\t+exit;~', $text, $matches);

	return $matches[1];
}

test('#9266 refused report actions go to the reports page of this branch', function () {
	$blocks = refused_report_blocks();

	// reports_form_save() and reports_edit() have one each
	expect(count($blocks))->toBeGreaterThanOrEqual(2);

	foreach ($blocks as $block) {
		$GLOBALS['raised']   = array();
		$GLOBALS['location'] = '';

		$temporary = tempnam(sys_get_temp_dir(), 'refused-report-');
		file_put_contents($temporary, '<?php namespace ' . __NAMESPACE__ . ";\n" . $block);
		require $temporary;
		unlink($temporary);

		expect($GLOBALS['raised'])->toBe(array('permission_denied'))
			->and($GLOBALS['location'])->toBe('Location: reports_admin.php');
	}

	expect(file_exists(dirname(__DIR__, 3) . '/reports.php'))->toBeFalse();
});
