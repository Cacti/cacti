<?php
declare(strict_types = 1);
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
 |                                                                         |
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 |                                                                         |
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/lib/AutomationRuleApi.php';

/**
 * An in-memory store. Every call is recorded, and a test can replace the
 * answer of any one method.
 */
final class AutomationRuleMemoryStore implements AutomationRuleStore {
	/** @var list<string> */
	public array $events = [];

	/** @var array<int, array{name: string, snmp_query_id: int, graph_type_id: int, enabled: string}> */
	public array $rules = [];

	/** @var array<int, list<array<string, string>>> */
	public array $match = [];

	/** @var array<int, list<array<string, string>>> */
	public array $criteria = [];

	/** @param array<string, Closure> $answers */
	public function __construct(private array $answers = []) {
	}

	private function answer(string $method, mixed $default, mixed ...$arguments) : mixed {
		$this->events[] = $method;

		return isset($this->answers[$method]) ? ($this->answers[$method])($this, ...$arguments) : $default;
	}

	public function linkedRuleIds(int $host_template_id) : array {
		return $this->answer(__FUNCTION__, [], $host_template_id);
	}

	public function queryIdByHash(string $hash) : int {
		// Like the real table, each hash names its own row: q1 is 10, q2 is 11.
		return $this->answer(__FUNCTION__, 9 + (int) substr($hash, 1), $hash);
	}

	public function graphTypeIdByHash(int $query_id, string $hash) : int {
		return $this->answer(__FUNCTION__, 19 + (int) substr($hash, 1), $query_id, $hash);
	}

	public function templateHasQuery(int $host_template_id, int $query_id) : bool {
		return $this->answer(__FUNCTION__, true, $host_template_id, $query_id);
	}

	public function rules(int $query_id, int $graph_type_id, string $name) : array {
		$found = [];

		foreach ($this->rules as $id => $rule) {
			if (($rule['snmp_query_id'] === $query_id && $rule['graph_type_id'] === $graph_type_id) || $rule['name'] === $name) {
				$found[] = ['id' => $id] + $rule;
			}
		}

		return $this->answer(__FUNCTION__, $found, $query_id, $graph_type_id, $name);
	}

	public function matchItems(int $rule_id) : array {
		return $this->answer(__FUNCTION__, $this->match[$rule_id] ?? [], $rule_id);
	}

	public function criteriaItems(int $rule_id) : array {
		return $this->answer(__FUNCTION__, $this->criteria[$rule_id] ?? [], $rule_id);
	}

	public function lock() : bool {
		return $this->answer(__FUNCTION__, true);
	}

	public function unlock() : void {
		$this->answer(__FUNCTION__, null);
	}

	public function transactional() : bool {
		return $this->answer(__FUNCTION__, true);
	}

	public function begin() : bool {
		return $this->answer(__FUNCTION__, true);
	}

	public function commit() : bool {
		return $this->answer(__FUNCTION__, true);
	}

	public function rollback() : void {
		$this->answer(__FUNCTION__, null);
	}

	public function insertRule(string $name, int $query_id, int $graph_type_id) : int {
		$id               = count($this->rules) + 101;
		$this->rules[$id] = ['name' => $name, 'snmp_query_id' => $query_id, 'graph_type_id' => $graph_type_id, 'enabled' => 'on'];

		return $this->answer(__FUNCTION__, $id, $name, $query_id, $graph_type_id);
	}

	public function insertMatchItem(int $rule_id, array $item) : bool {
		$this->match[$rule_id][] = $item;

		return $this->answer(__FUNCTION__, true, $rule_id, $item);
	}

	public function insertCriteriaItem(int $rule_id, array $item) : bool {
		$this->criteria[$rule_id][] = $item;

		return $this->answer(__FUNCTION__, true, $rule_id, $item);
	}
}

/** @return array<string, string> One automation rule item that matches a value exactly. */
function automation_rule_item(string $field, string $pattern) : array {
	return ['sequence' => '1', 'operation' => '0', 'field' => $field, 'operator' => (string) AUTOMATION_OP_MATCHES, 'pattern' => $pattern];
}

/** @return list<string> The store calls that write or end the transaction. */
function automation_rule_writes(AutomationRuleMemoryStore $store) : array {
	return array_values(array_filter($store->events, static fn (string $event) : bool => in_array($event,
		['lock', 'unlock', 'begin', 'commit', 'rollback', 'insertRule', 'insertMatchItem', 'insertCriteriaItem'], true)));
}

const AUTOMATION_RULE_CPU = ['graph_type' => 'CPU', 'query_hash' => 'q1', 'variant_hash' => 'v1', 'field' => 'hrProcessorLoad', 'matches' => '1'];

test('a plan keeps an equivalent rule, adds a missing one and reports a typed entry', function () : void {
	$store                  = new AutomationRuleMemoryStore();
	$store->rules[5]        = ['name' => 'Rule: CPU', 'snmp_query_id' => 10, 'graph_type_id' => 20, 'enabled' => 'on'];
	$store->match[5]        = [automation_rule_item('h.host_template_id', '7')];
	$store->criteria[5]     = [automation_rule_item('hrProcessorLoad', '1')];

	$plan = (new AutomationRuleApi($store))->plan([AUTOMATION_RULE_CPU, ['graph_type' => 'Mem', 'query_hash' => 'q2', 'variant_hash' => 'v2']], 7);

	expect($plan)->toBeInstanceOf(AutomationRulePlan::class)
		->and($plan->ok)->toBeTrue()
		->and($plan->keep)->toEqual([new AutomationRuleEntry('CPU', 'Rule: CPU', 10, 20, automation_rule_item('h.host_template_id', '7'), [automation_rule_item('hrProcessorLoad', '1')])])
		->and($plan->add)->toEqual([new AutomationRuleEntry('Mem', 'Rule: Mem', 11, 21, automation_rule_item('h.host_template_id', '7'), [])])
		->and(automation_rule_writes($store))->toBe([]);
});

test('a plan reports invalid input as errors, not as a TypeError', function (array $rules, int $host_template_id) : void {
	$plan = (new AutomationRuleApi(new AutomationRuleMemoryStore()))->plan($rules, $host_template_id);

	expect($plan->ok)->toBeFalse()
		->and($plan->errors)->not->toBeEmpty()
		->and($plan->add)->toBe([]);
})->with([
	'no rules'               => [[], 7],
	'no host template'       => [[AUTOMATION_RULE_CPU], 0],
	'missing keys'           => [[['graph_type' => '']], 7],
	'values that are arrays' => [[['graph_type' => ['CPU'], 'query_hash' => 'q1', 'variant_hash' => 'v1']], 7],
	'an entry that is text'  => [['CPU'], 7],
	'a list as the field'    => [[['field' => ['hrProcessorLoad']] + AUTOMATION_RULE_CPU], 7],
	'a list as the pattern'  => [[['matches' => ['1']] + AUTOMATION_RULE_CPU], 7],
]);

test('a plan refuses two requests for the same rule', function (array $second) : void {
	$plan = (new AutomationRuleApi(new AutomationRuleMemoryStore()))->plan([AUTOMATION_RULE_CPU, $second], 7);

	expect($plan->ok)->toBeFalse()
		->and($plan->conflicts)->toBe(['Rule CPU is requested more than once.'])
		->and($plan->add)->toHaveCount(1);
})->with([
	'same query and variant' => [['graph_type' => 'CPU', 'query_hash' => 'q1', 'variant_hash' => 'v1', 'name_prefix' => 'Other: ']],
	'same name'              => [['graph_type' => 'CPU', 'query_hash' => 'q1', 'variant_hash' => 'v2']],
]);

test('a plan reports a missing query or variant and a query the template does not use', function (array $answers) : void {
	$plan = (new AutomationRuleApi(new AutomationRuleMemoryStore($answers)))->plan([AUTOMATION_RULE_CPU], 7);

	expect($plan->ok)->toBeFalse()->and($plan->errors)->toHaveCount(1);
})->with([
	'no query'            => [['queryIdByHash' => static fn () : int => 0]],
	'no variant'          => [['graphTypeIdByHash' => static fn () : int => 0]],
	'query not on device' => [['templateHasQuery' => static fn () : bool => false]],
]);

test('a rule that differs from the request is a conflict, and nothing is written', function () : void {
	$store                  = new AutomationRuleMemoryStore();
	$store->rules[9]        = ['name' => 'Rule: CPU', 'snmp_query_id' => 10, 'graph_type_id' => 20, 'enabled' => ''];
	$store->match[9]        = [automation_rule_item('h.host_template_id', '7')];
	$store->criteria[9]     = [automation_rule_item('hrProcessorLoad', '1')];

	$result = (new AutomationRuleApi($store))->apply([AUTOMATION_RULE_CPU], 7);

	expect($result)->toBeInstanceOf(AutomationRuleApplyResult::class)
		->and($result->ok)->toBeFalse()
		->and($result->conflicts)->toBe(['Existing rule 9 conflicts with CPU'])
		->and($result->added)->toBe(0)
		->and(automation_rule_writes($store))->toBe(['lock', 'unlock']);
});

test('a host template that uses linked rules needs the rule linked first', function () : void {
	$store                  = new AutomationRuleMemoryStore(['linkedRuleIds' => static fn () : array => [99]]);
	$plan                   = (new AutomationRuleApi($store))->plan([AUTOMATION_RULE_CPU], 7);

	expect($plan->ok)->toBeFalse()
		->and($plan->conflicts)->toBe(['Host template uses linked Automation Template rules; link CPU first.']);

	// A rule that is already linked is kept.
	$store->rules[99]    = ['name' => 'Rule: CPU', 'snmp_query_id' => 10, 'graph_type_id' => 20, 'enabled' => 'on'];
	$store->match[99]    = [automation_rule_item('h.host_template_id', '7')];
	$store->criteria[99] = [automation_rule_item('hrProcessorLoad', '1')];

	expect((new AutomationRuleApi($store))->plan([AUTOMATION_RULE_CPU], 7)->keep)->toHaveCount(1);
});

test('apply writes the missing rules in one transaction under the lock', function () : void {
	$store  = new AutomationRuleMemoryStore();
	$result = (new AutomationRuleApi($store))->apply([AUTOMATION_RULE_CPU], 7);

	expect($result->ok)->toBeTrue()
		->and($result->added)->toBe(1)
		->and($result->kept)->toBe(0)
		->and(automation_rule_writes($store))->toBe(['lock', 'begin', 'insertRule', 'insertMatchItem', 'insertCriteriaItem', 'commit', 'unlock'])
		->and($store->match[101])->toBe([automation_rule_item('h.host_template_id', '7')]);

	// The same request again keeps the rule it wrote.
	$again = (new AutomationRuleApi($store))->apply([AUTOMATION_RULE_CPU], 7);
	expect($again->ok)->toBeTrue()->and($again->added)->toBe(0)->and($again->kept)->toBe(1);
});

test('a lock that is not granted ends apply before it plans or writes', function () : void {
	$store  = new AutomationRuleMemoryStore(['lock' => static fn () : bool => false]);
	$result = (new AutomationRuleApi($store))->apply([AUTOMATION_RULE_CPU], 7);

	expect($result->ok)->toBeFalse()
		->and($result->errors)->toBe(['Unable to acquire automation setup lock.'])
		->and($store->events)->toBe(['lock']);
});

test('a failed write rolls back, releases the lock and reports nothing added', function (array $answers, string $error) : void {
	$store  = new AutomationRuleMemoryStore($answers);
	$result = (new AutomationRuleApi($store))->apply([AUTOMATION_RULE_CPU, ['graph_type' => 'Mem', 'query_hash' => 'q2', 'variant_hash' => 'v2']], 7);

	expect($result->ok)->toBeFalse()
		->and($result->added)->toBe(0)
		->and($result->errors)->toBe([$error])
		->and(array_slice(automation_rule_writes($store), -2))->toBe(['rollback', 'unlock']);
})->with([
	'rule'     => [['insertRule' => static fn () : int => 0], 'Failed writing automation rule: CPU'],
	'match'    => [['insertMatchItem' => static fn () : bool => false], 'Failed writing automation rule: CPU'],
	'criteria' => [['insertCriteriaItem' => static fn () : bool => false], 'Failed writing automation criteria: CPU'],
	'commit'   => [['commit' => static fn () : bool => false], 'Failed committing automation rule transaction.'],
	'error'    => [['insertRule' => static fn () : int => throw new TypeError('engine error')], 'engine error'],
]);

test('apply refuses tables without transactions and a transaction that does not start', function (array $answers, string $error) : void {
	$store  = new AutomationRuleMemoryStore($answers);
	$result = (new AutomationRuleApi($store))->apply([AUTOMATION_RULE_CPU], 7);

	expect($result->ok)->toBeFalse()
		->and($result->errors)->toBe([$error])
		->and(automation_rule_writes($store))->toBe(array_values(array_filter(['lock', isset($answers['begin']) ? 'begin' : null, 'unlock'])));
})->with([
	'no transactions' => [['transactional' => static fn () : bool => false], 'Transactional InnoDB tables are required.'],
	'no transaction'  => [['begin' => static fn () : bool => false], 'Failed to start transaction.'],
]);

test('a rule that another run added before the lock was granted is kept', function () : void {
	$store = new AutomationRuleMemoryStore(['lock' => static function (AutomationRuleMemoryStore $store) : bool {
		$store->rules[5]    = ['name' => 'Rule: CPU', 'snmp_query_id' => 10, 'graph_type_id' => 20, 'enabled' => 'on'];
		$store->match[5]    = [automation_rule_item('h.host_template_id', '7')];
		$store->criteria[5] = [automation_rule_item('hrProcessorLoad', '1')];

		return true;
	}]);

	$result = (new AutomationRuleApi($store))->apply([AUTOMATION_RULE_CPU], 7);

	expect($result->ok)->toBeTrue()->and($result->added)->toBe(0)->and($result->kept)->toBe(1);
});

test('a failed read ends plan and apply with an error and writes nothing', function (string $method) : void {
	$store = new AutomationRuleMemoryStore([$method => static fn () : array => throw new RuntimeException('Failed reading automation data.')]);

	$store->rules[5] = ['name' => 'Rule: CPU', 'snmp_query_id' => 10, 'graph_type_id' => 20, 'enabled' => 'on'];
	$store->match[5] = [automation_rule_item('h.host_template_id', '7')];

	$plan   = (new AutomationRuleApi($store))->plan([AUTOMATION_RULE_CPU], 7);
	$result = (new AutomationRuleApi($store))->apply([AUTOMATION_RULE_CPU], 7);

	expect($plan->ok)->toBeFalse()
		->and($plan->errors)->toBe(['Failed reading automation data.'])
		->and($plan->add)->toBe([])
		->and($result->ok)->toBeFalse()
		->and($result->errors)->toBe(['Failed reading automation data.'])
		->and($result->added)->toBe(0)
		->and(automation_rule_writes($store))->toBe(['lock', 'unlock']);
})->with(['linkedRuleIds', 'rules', 'matchItems', 'criteriaItems']);

test('the database store does not take a failed query for an empty result', function (string $method, array $arguments, string $error) : void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$session = "$database_hostname:$database_port:$database_default";
	$prior   = $database_sessions[$session] ?? null;

	// A query that the server refuses makes db_fetch_assoc_prepared() return false, not an empty list.
	$database_sessions[$session] = new class extends FakeMySQLPDO {
		public function prepare(string $query, array $options = []) : PDOStatement|false {
			return new class extends PDOStatement {
				public function execute(?array $params = null) : bool {
					throw new PDOException("Table doesn't exist", 1146);
				}

				public function closeCursor() : bool {
					return true;
				}
			};
		}
	};

	try {
		expect(static fn () : array => (new AutomationRuleDatabaseStore())->$method(...$arguments))->toThrow(RuntimeException::class, $error);
	} finally {
		if ($prior === null) {
			unset($database_sessions[$session]);
		} else {
			$database_sessions[$session] = $prior;
		}
	}
})->with([
	'linked rules'   => ['linkedRuleIds', [7], 'Failed reading the linked Automation Template rules.'],
	'existing rules' => ['rules', [10, 20, 'Rule: CPU'], 'Failed reading the existing automation rules.'],
	'match items'    => ['matchItems', [5], 'Failed reading the automation rule items.'],
	'criteria items' => ['criteriaItems', [5], 'Failed reading the automation rule items.'],
]);

test('the database store reads and writes the automation tables', function () : void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$session = "$database_hostname:$database_port:$database_default";
	$prior   = $database_sessions[$session] ?? null;
	$conn    = new FakeMySQLPDO();

	$conn->exec("CREATE TABLE snmp_query (id INTEGER PRIMARY KEY, hash TEXT DEFAULT '')");
	$conn->exec("CREATE TABLE snmp_query_graph (id INTEGER PRIMARY KEY, snmp_query_id INTEGER, hash TEXT DEFAULT '')");
	$conn->exec('CREATE TABLE host_template_snmp_query (host_template_id INTEGER, snmp_query_id INTEGER)');
	$conn->exec('CREATE TABLE automation_templates (id INTEGER PRIMARY KEY, host_template INTEGER)');
	$conn->exec('CREATE TABLE automation_templates_rules (id INTEGER PRIMARY KEY, template_id INTEGER, rule_type INTEGER, rule_id INTEGER)');
	$conn->exec("CREATE TABLE automation_graph_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', name TEXT DEFAULT '', snmp_query_id INTEGER DEFAULT 0, graph_type_id INTEGER DEFAULT 0, enabled TEXT DEFAULT '')");
	$conn->exec("CREATE TABLE automation_graph_rule_items (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', rule_id INTEGER DEFAULT 0, sequence INTEGER DEFAULT 0, operation INTEGER DEFAULT 0, field TEXT DEFAULT '', operator INTEGER DEFAULT 0, pattern TEXT DEFAULT '')");
	$conn->exec("CREATE TABLE automation_match_rule_items (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', rule_id INTEGER DEFAULT 0, rule_type INTEGER DEFAULT 0, sequence INTEGER DEFAULT 0, operation INTEGER DEFAULT 0, field TEXT DEFAULT '', operator INTEGER DEFAULT 0, pattern TEXT DEFAULT '')");
	$conn->exec("INSERT INTO snmp_query VALUES (10, 'q1')");
	$conn->exec("INSERT INTO snmp_query_graph VALUES (20, 10, 'v1'), (21, 11, 'v1')");
	$conn->exec('INSERT INTO host_template_snmp_query VALUES (7, 10)');
	$conn->exec('INSERT INTO automation_templates VALUES (1, 7), (2, 8)');
	$conn->exec('INSERT INTO automation_templates_rules VALUES (1, 1, 1, 50), (2, 1, 2, 51), (3, 2, 1, 52)');

	$database_sessions[$session] = $conn;

	try {
		$store = new AutomationRuleDatabaseStore();

		expect($store->queryIdByHash('q1'))->toBe(10)
			->and($store->queryIdByHash('missing'))->toBe(0)
			->and($store->graphTypeIdByHash(10, 'v1'))->toBe(20)
			->and($store->graphTypeIdByHash(12, 'v1'))->toBe(0)
			->and($store->templateHasQuery(7, 10))->toBeTrue()
			->and($store->templateHasQuery(8, 10))->toBeFalse()
			->and($store->linkedRuleIds(7))->toBe([50]);

		// transactional(), lock() and unlock() ask MariaDB, so the in-memory database does not cover them.
		$id = $store->insertRule('Rule: CPU', 10, 20);
		expect($id)->toBeGreaterThan(0)
			->and($store->insertMatchItem($id, automation_rule_item('h.host_template_id', '7')))->toBeTrue()
			->and($store->insertCriteriaItem($id, automation_rule_item('hrProcessorLoad', '1')))->toBeTrue()
			->and($store->rules(10, 20, 'other'))->toBe([['id' => $id, 'snmp_query_id' => 10, 'graph_type_id' => 20, 'enabled' => 'on']])
			->and($store->rules(11, 21, 'Rule: CPU'))->toHaveCount(1)
			->and($store->matchItems($id))->toBe([automation_rule_item('h.host_template_id', '7')])
			->and($store->criteriaItems($id))->toBe([automation_rule_item('hrProcessorLoad', '1')])
			->and($conn->query('SELECT rule_type FROM automation_match_rule_items')->fetchColumn())->toEqual(AUTOMATION_RULE_TYPE_GRAPH_MATCH)
			->and(strlen((string) $conn->query('SELECT hash FROM automation_graph_rules')->fetchColumn()))->toBe(32);

		// The plan reads the same rows back, so a second run keeps the rule.
		$plan = (new AutomationRuleApi($store))->plan([AUTOMATION_RULE_CPU], 7);
		expect($plan->conflicts)->toBe(['Host template uses linked Automation Template rules; link CPU first.']);

		$conn->exec('DELETE FROM automation_templates_rules');
		expect((new AutomationRuleApi($store))->plan([AUTOMATION_RULE_CPU], 7)->keep)->toHaveCount(1);
	} finally {
		if ($prior === null) {
			unset($database_sessions[$session]);
		} else {
			$database_sessions[$session] = $prior;
		}
	}
});
