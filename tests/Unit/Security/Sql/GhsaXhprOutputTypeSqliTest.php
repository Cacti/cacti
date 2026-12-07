<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * GHSA-xhpr-w454-cc9w: update_poller_cache() interpolated the stored
 * data-query output_type value straight into the snmp_query_graph_rrd lookup,
 * so a stored non-numeric output_type reached the poller-cache query unescaped.
 *
 * The real function is loaded unchanged into this namespace; its dependencies
 * are stubbed so the only behaviour under test is the SQL it builds. The
 * db_fetch_assoc_prepared() stub captures the query that carries the
 * output_type fragment and aborts before the function touches anything else.
 */

namespace Cacti\Test\GhsaXhprOutputTypeSqli;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

use PHPUnit\Framework\TestCase;

const DATA_INPUT_TYPE_SNMP_QUERY         = 3;
const DATA_INPUT_TYPE_SCRIPT_QUERY       = 4;
const DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER = 6;
const SQL_NO_CACHE                       = '';

/* A non-functional sentinel: a numeric lead, a quote and a marker. If the
 * value is interpolated raw the quote and marker survive into the query; an
 * (int) cast keeps only the leading 7. */
const SQLI_MARKER = "7'__CACTI_XHPR_MARKER__";

/* Thrown by the capturing stub to stop update_poller_cache() the moment it has
 * built the query we care about. */
class CapturedQuery extends \RuntimeException {
	public string $sql;

	public function __construct(string $sql) {
		$this->sql = $sql;
		parent::__construct('captured');
	}
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/../lib/utility.php', 'update_poller_cache', __NAMESPACE__);

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return 1;
}

function db_fetch_row_prepared($sql, $params = array()) {
	return array(
		'id'                   => 2,
		'type_id'              => DATA_INPUT_TYPE_SNMP_QUERY,
		'data_template_data_id' => 100,
		'data_template_id'     => 1,
		'active'               => 'off',
		'rrd_step'             => 300,
	);
}

function data_input_whitelist_check($id) {
	return true;
}

function data_query_field_list($data_template_data_id) {
	return array('output_type' => $GLOBALS['ghsa_xhpr_output_type']);
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	/* Only the snmp_query_graph_rrd lookup carries the output_type fragment. */
	if (strpos($sql, 'snmp_query_graph_rrd') !== false) {
		throw new CapturedQuery($sql);
	}

	return array();
}

/*
 * Drive the real update_poller_cache() with a stored output_type value and
 * return the WHERE fragment the snmp_query_graph_rrd lookup was built with.
 */
function captured_output_type_sql($output_type) : string {
	$GLOBALS['ghsa_xhpr_output_type'] = $output_type;

	$tmp = sys_get_temp_dir() . '/cacti-xhpr-lib-' . bin2hex(random_bytes(6));
	mkdir($tmp, 0700, true);
	file_put_contents($tmp . '/data_query.php', "<?php\n");
	file_put_contents($tmp . '/api_poller.php', "<?php\n");
	$GLOBALS['config']['library_path'] = $tmp;

	try {
		update_poller_cache(array('id' => 1, 'host_id' => 1, 'data_template_id' => 1), false);
		throw new \RuntimeException('snmp_query_graph_rrd query was never built');
	} catch (CapturedQuery $captured) {
		return $captured->sql;
	} finally {
		@unlink($tmp . '/data_query.php');
		@unlink($tmp . '/api_poller.php');
		@rmdir($tmp);
	}
}

class GhsaXhprOutputTypeSqliTest extends TestCase {
	public function testStoredOutputTypeMarkerCannotReachTheQueryUnescaped() : void {
		$sql = captured_output_type_sql(SQLI_MARKER);

		/* The fix casts output_type to int, so the quote and the marker must
		 * not survive into the query. */
		$this->assertStringNotContainsString("__CACTI_XHPR_MARKER__", $sql,
			'output_type reached the poller-cache query without an int cast (GHSA-xhpr-w454-cc9w)');
		$this->assertStringNotContainsString("'", $sql,
			'a stored quote reached the poller-cache query (GHSA-xhpr-w454-cc9w)');

		/* The legitimate numeric lead is kept. */
		$this->assertStringContainsString('sqgr.snmp_query_graph_id = 7', $sql);
	}

	public function testNumericOutputTypeStillFiltersTheQuery() : void {
		$sql = captured_output_type_sql('7');

		$this->assertStringContainsString('sqgr.snmp_query_graph_id = 7', $sql);
	}
}
