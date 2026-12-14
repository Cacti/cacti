<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * An index parsed from an OID can look like an IPv6 address with a zone. Such
 * an address has no binary form, so the value stays as it was parsed.
 */

namespace DataQueryShortenIpFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

test('an address without a binary form keeps the parsed value', function () {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/data_query.php', 'data_query_shorten_ip', __NAMESPACE__);

	expect(data_query_shorten_ip('2001:0DB8:0000:0000:0000:0000:0000:0001', '20:01'))->toBe('2001:db8::1')
		->and(data_query_shorten_ip('FE80:0000:0000:0000:0000:0000:0000:0001%1', 'FE:80'))->toBe('FE:80');
});

test('each shortened address goes through the helper', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/data_query.php');

	expect($source)->not->toContain('inet_ntop(inet_pton(')
		->and(substr_count($source, 'data_query_shorten_ip($ip_value'))->toBe(3);
});
