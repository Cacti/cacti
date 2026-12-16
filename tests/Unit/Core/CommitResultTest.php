<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The server rolls the changes back when a commit fails, so the code that saved
 * them must not report success, nor remove what they were made from.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function commit_result(string $scenario, string $commit): array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/CommitResult.php', [$scenario, $commit]);
}

dataset('commit results', [
	'the 1.2.32 upgrade keeps the settings it moves' => ['upgrade', ['deleted' => ['debounce_poller_down:7']], ['deleted' => []]],
	'a Graph Item Input is saved'                    => ['input save', ['raised' => [1]], ['raised' => [2]]],
	'a Graph Item Input is removed'                  => ['input remove', ['raised' => []], ['raised' => [2]]],
	'the Graph Item Inputs of a Graph are saved'     => ['graph inputs', ['raised' => []], ['raised' => ['graph_input_update_failed']]],
	'a Graph is duplicated'                          => ['duplicate', ['result' => 20], ['result' => false]],
	'a MIB is installed'                             => ['mib', ['result' => true], ['result' => false]],
	'the SNMP agent cache is rebuilt'                => ['snmp agent', ['result' => true, 'raised' => ['snmpagent_cache_install']], ['result' => false, 'raised' => []]],
]);

test('a commit that succeeds is reported', function (string $scenario, array $success) {
	expect(commit_result($scenario, '1'))->toMatchArray($success + ['transactions' => ['begin', 'commit']]);
})->with('commit results');

test('a commit that fails is rolled back and reported', function (string $scenario, array $success, array $failure) {
	expect(commit_result($scenario, '0'))->toMatchArray($failure + ['transactions' => ['begin', 'commit', 'rollback']]);
})->with('commit results');

test('a page that copies Graphs or rebuilds the SNMP agent cache reports a failed commit', function (string $scenario, array $messages, array $failures) {
	expect(commit_result($scenario, '1')['raised'])->toBe($messages);
	expect(commit_result($scenario, '0')['raised'])->toBe($failures);
})->with([
	'Graphs'               => ['duplicate graphs', [], [2, 2]],
	'Graph Templates'      => ['duplicate templates', [], [2, 2]],
	'the SNMP agent cache' => ['rebuild the agent', ['snmpagent_cache_install'], [2]],
]);

test('the 1.2.32 upgrade moves nothing without a transaction', function () {
	expect(commit_result('upgrade', 'no begin'))->toMatchArray(['transactions' => ['begin'], 'deleted' => []]);
});
