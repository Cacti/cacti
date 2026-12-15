<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A data collector can be registered with any spelling of its IPv6 address.
 *
 * tests/fixtures/Core/RemoteAgentSameAddressProbe.php runs the unchanged
 * remote_client_authorized() of remote_agent.php.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function remote_agent_allows(array $scenario) : bool {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/RemoteAgentSameAddressProbe.php', array(json_encode($scenario)))['allowed'];
}

test('a collector address is accepted in any spelling', function ($registered, $client, $name, $allowed) {
	expect(remote_agent_allows(array('poller' => $registered, 'client' => $client, 'name' => $name)))->toBe($allowed);
})->with(array(
	'same text'         => array('192.0.2.7', '192.0.2.7', false, true),
	'expanded IPv6'     => array('2001:0DB8:0:0:0:0:0:5', '2001:db8::5', false, true),
	'other IPv6'        => array('2001:db8::6', '2001:db8::5', false, false),
	'name with IPv6'    => array('collector.example', '2001:db8::5', 'collector.example', true),
	'name elsewhere'    => array('collector.example', '2001:db8::6', 'collector.example', false),
	'not an address'    => array('', '2001:db8::5', false, false),
));

test('a collector named only in the hosts file is confirmed by the system resolver', function ($hosts, $dns, $allowed) {
	$scenario = array('poller' => 'collector.example', 'client' => '192.0.2.9', 'name' => 'collector.example', 'hosts' => $hosts);

	if ($dns !== null) {
		$scenario['dns'] = $dns;
	}

	expect(remote_agent_allows($scenario))->toBe($allowed);
})->with(array(
	'resolves to the client'          => array(array('192.0.2.9'), null, true),
	'resolves to the client, no DNS'  => array(array('192.0.2.9'), false, true),
	'resolves elsewhere'              => array(array('192.0.2.10'), null, false),
	'does not resolve at all'         => array(false, null, false),
	'no DNS and no hosts entry'       => array(false, false, false),
));
