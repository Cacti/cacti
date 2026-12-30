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

/**
 * Where AutomationRuleApi reads and writes Automation Graph Rules.
 *
 * An item is a row of automation_match_rule_items or automation_graph_rule_items
 * with the keys sequence, operation, field, operator and pattern, all as text.
 *
 * The methods that return a list throw a RuntimeException when the read fails,
 * so that a failure is not taken for an empty list.
 */
interface AutomationRuleStore {
	/** @return list<int> The Graph Rules linked to the Automation Templates of a Device Template. */
	public function linkedRuleIds(int $host_template_id) : array;

	/** The Data Query with this hash, or 0. */
	public function queryIdByHash(string $hash) : int;

	/** The Graph Template variant of a Data Query with this hash, or 0. */
	public function graphTypeIdByHash(int $query_id, string $hash) : int;

	/** Whether the Device Template uses the Data Query. */
	public function templateHasQuery(int $host_template_id, int $query_id) : bool;

	/**
	 * The rules for this Data Query and variant, and the rules with this name.
	 *
	 * @return list<array{id: int, snmp_query_id: int, graph_type_id: int, enabled: string}>
	 */
	public function rules(int $query_id, int $graph_type_id, string $name) : array;

	/** @return list<array<string, string>> The Device match items of a rule, by sequence. */
	public function matchItems(int $rule_id) : array;

	/** @return list<array<string, string>> The criteria items of a rule, by sequence. */
	public function criteriaItems(int $rule_id) : array;

	/** Take the lock that serializes rule setup. */
	public function lock() : bool;

	public function unlock() : void;

	/** Whether the rule tables can be written in one transaction. */
	public function transactional() : bool;

	public function begin() : bool;

	public function commit() : bool;

	public function rollback() : void;

	/** @return int The new rule, or 0 when it was not saved. */
	public function insertRule(string $name, int $query_id, int $graph_type_id) : int;

	/** @param array<string, string> $item */
	public function insertMatchItem(int $rule_id, array $item) : bool;

	/** @param array<string, string> $item */
	public function insertCriteriaItem(int $rule_id, array $item) : bool;
}

/** One requested rule, resolved to the IDs of this installation. */
final readonly class AutomationRuleEntry {
	/**
	 * @param string                      $graph_type    The name the request gave the rule.
	 * @param string                      $name          The rule name.
	 * @param int                         $query_id      The Data Query.
	 * @param int                         $graph_type_id The Graph Template variant of the Data Query.
	 * @param array<string, string>       $device        The item that matches the Device Template.
	 * @param list<array<string, string>> $criteria      The items that select the Data Query rows.
	 */
	public function __construct(
		public string $graph_type,
		public string $name,
		public int $query_id,
		public int $graph_type_id,
		public array $device,
		public array $criteria
	) {
	}
}

/** What apply() would do. Nothing is written unless $ok is true. */
final readonly class AutomationRulePlan {
	/**
	 * @param bool                      $ok        Whether there are no errors and no conflicts.
	 * @param list<string>              $errors    Requests that could not be resolved.
	 * @param list<AutomationRuleEntry> $keep      Rules that exist as requested.
	 * @param list<AutomationRuleEntry> $add       Rules that would be written.
	 * @param list<string>              $conflicts Rules that exist in another form.
	 */
	public function __construct(
		public bool $ok,
		public array $errors = [],
		public array $keep = [],
		public array $add = [],
		public array $conflicts = []
	) {
	}
}

/** What apply() did. A failed apply writes nothing. */
final readonly class AutomationRuleApplyResult {
	/**
	 * @param bool         $ok        Whether the rules are in place.
	 * @param int          $added     Rules written.
	 * @param int          $kept      Rules that were already in place.
	 * @param list<string> $errors    Why the rules were not written.
	 * @param list<string> $conflicts Rules that exist in another form.
	 */
	public function __construct(
		public bool $ok,
		public int $added = 0,
		public int $kept = 0,
		public array $errors = [],
		public array $conflicts = []
	) {
	}
}

/** The Cacti database as an AutomationRuleStore. */
final class AutomationRuleDatabaseStore implements AutomationRuleStore {
	private const ITEM_COLUMNS = ['sequence', 'operation', 'field', 'operator', 'pattern'];

	public function linkedRuleIds(int $host_template_id) : array {
		$ids = db_fetch_assoc_prepared('SELECT DISTINCT atr.rule_id
			FROM automation_templates_rules AS atr
			INNER JOIN automation_templates AS at
			ON at.id = atr.template_id
			WHERE at.host_template = ?
			AND atr.rule_type = 1
			ORDER BY atr.rule_id',
			[$host_template_id]);

		if (!is_array($ids)) {
			throw new RuntimeException('Failed reading the linked Automation Template rules.');
		}

		return array_map(intval(...), array_column($ids, 'rule_id'));
	}

	public function queryIdByHash(string $hash) : int {
		return (int) db_fetch_cell_prepared('SELECT id FROM snmp_query WHERE hash = ?', [$hash]);
	}

	public function graphTypeIdByHash(int $query_id, string $hash) : int {
		return (int) db_fetch_cell_prepared('SELECT id FROM snmp_query_graph WHERE snmp_query_id = ? AND hash = ?', [$query_id, $hash]);
	}

	public function templateHasQuery(int $host_template_id, int $query_id) : bool {
		return (int) db_fetch_cell_prepared('SELECT COUNT(*)
			FROM host_template_snmp_query
			WHERE host_template_id = ?
			AND snmp_query_id = ?',
			[$host_template_id, $query_id]) > 0;
	}

	public function rules(int $query_id, int $graph_type_id, string $name) : array {
		$rows = db_fetch_assoc_prepared('SELECT id, snmp_query_id, graph_type_id, enabled
			FROM automation_graph_rules
			WHERE (snmp_query_id = ? AND graph_type_id = ?)
			OR name = ?
			ORDER BY id',
			[$query_id, $graph_type_id, $name]);

		if (!is_array($rows)) {
			throw new RuntimeException('Failed reading the existing automation rules.');
		}

		return array_values(array_map(static fn (array $row) : array => [
			'id'            => (int) $row['id'],
			'snmp_query_id' => (int) $row['snmp_query_id'],
			'graph_type_id' => (int) $row['graph_type_id'],
			'enabled'       => (string) $row['enabled'],
		], $rows));
	}

	public function matchItems(int $rule_id) : array {
		return self::items(db_fetch_assoc_prepared('SELECT sequence, operation, field, operator, pattern
			FROM automation_match_rule_items
			WHERE rule_id = ?
			AND rule_type = ?
			ORDER BY sequence',
			[$rule_id, AUTOMATION_RULE_TYPE_GRAPH_MATCH]));
	}

	public function criteriaItems(int $rule_id) : array {
		return self::items(db_fetch_assoc_prepared('SELECT sequence, operation, field, operator, pattern
			FROM automation_graph_rule_items
			WHERE rule_id = ?
			ORDER BY sequence',
			[$rule_id]));
	}

	public function lock() : bool {
		return (int) db_fetch_cell("SELECT GET_LOCK(CONCAT('cacti.automation.rules.', SHA1(DATABASE())), 10)") === 1;
	}

	public function unlock() : void {
		db_fetch_cell("SELECT RELEASE_LOCK(CONCAT('cacti.automation.rules.', SHA1(DATABASE())))");
	}

	public function transactional() : bool {
		return (int) db_fetch_cell("SELECT COUNT(*)
			FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = DATABASE()
			AND ENGINE = 'InnoDB'
			AND TABLE_NAME IN ('automation_graph_rules', 'automation_graph_rule_items', 'automation_match_rule_items')", '', false) === 3;
	}

	public function begin() : bool {
		return db_begin_transaction();
	}

	public function commit() : bool {
		return db_commit_transaction();
	}

	public function rollback() : void {
		db_rollback_transaction();
	}

	public function insertRule(string $name, int $query_id, int $graph_type_id) : int {
		return (int) sql_save([
			'id'            => 0,
			'hash'          => get_hash_automation(0, 'automation_graph_rules'),
			'name'          => $name,
			'snmp_query_id' => $query_id,
			'graph_type_id' => $graph_type_id,
			'enabled'       => 'on',
		], 'automation_graph_rules');
	}

	public function insertMatchItem(int $rule_id, array $item) : bool {
		$save = ['id' => 0, 'hash' => get_hash_automation(0, 'automation_match_rule_items'), 'rule_id' => $rule_id, 'rule_type' => AUTOMATION_RULE_TYPE_GRAPH_MATCH];

		return (int) sql_save($save + self::item($item), 'automation_match_rule_items') > 0;
	}

	public function insertCriteriaItem(int $rule_id, array $item) : bool {
		$save = ['id' => 0, 'hash' => get_hash_automation(0, 'automation_graph_rule_items'), 'rule_id' => $rule_id];

		return (int) sql_save($save + self::item($item), 'automation_graph_rule_items') > 0;
	}

	/**
	 * @param array<string, string> $item
	 *
	 * @return array<string, string>
	 */
	private static function item(array $item) : array {
		return array_intersect_key($item, array_flip(self::ITEM_COLUMNS));
	}

	/** @return list<array<string, string>> */
	private static function items(mixed $rows) : array {
		if (!is_array($rows)) {
			throw new RuntimeException('Failed reading the automation rule items.');
		}

		$items = [];

		foreach ($rows as $row) {
			$items[] = array_map(strval(...), array_intersect_key((array) $row, array_flip(self::ITEM_COLUMNS)));
		}

		return $items;
	}
}

/**
 * Declarative planner and transactional applier for Cacti Automation Graph Rules.
 * Keeps equivalent rules, enforces linked Automation Template restrictions,
 * and writes nothing on a conflict or an error.
 *
 * A requested rule is an array with the keys graph_type, query_hash and
 * variant_hash, and optionally name_prefix, field and matches.
 */
final class AutomationRuleApi {
	public function __construct(private readonly AutomationRuleStore $store) {
	}

	/**
	 * Plan the rules for a Device Template without writing anything.
	 *
	 * @param array<mixed> $rules            The requested rules.
	 * @param int          $host_template_id The Device Template.
	 */
	public function plan(array $rules, int $host_template_id) : AutomationRulePlan {
		try {
			return $this->resolve($rules, $host_template_id);
		} catch (RuntimeException $error) {
			return new AutomationRulePlan(false, [$error->getMessage()]);
		}
	}

	/** @param array<mixed> $rules */
	private function resolve(array $rules, int $host_template_id) : AutomationRulePlan {
		if ($host_template_id <= 0 || $rules === []) {
			return new AutomationRulePlan(false, ['Valid host_template_id and non-empty rules list are required.']);
		}

		$errors    = [];
		$conflicts = [];
		$keep      = [];
		$add       = [];
		$linked    = $this->store->linkedRuleIds($host_template_id);
		$requested = [];

		foreach ($rules as $item) {
			$graph_type   = self::text($item, 'graph_type');
			$query_hash   = self::text($item, 'query_hash');
			$variant_hash = self::text($item, 'variant_hash');

			if ($graph_type === '' || $query_hash === '' || $variant_hash === '') {
				$errors[] = 'Rule entry is missing graph_type, query_hash, or variant_hash.';

				continue;
			}

			// An optional value that is not text would silently widen the rule.
			foreach (['name_prefix', 'field', 'matches'] as $key) {
				if (!self::optionalText($item, $key)) {
					$errors[] = 'Rule entry has a ' . $key . ' that is not text for: ' . $graph_type;

					continue 2;
				}
			}

			$query_id      = $this->store->queryIdByHash($query_hash);
			$graph_type_id = $query_id > 0 ? $this->store->graphTypeIdByHash($query_id, $variant_hash) : 0;

			if ($query_id <= 0 || $graph_type_id <= 0) {
				$errors[] = 'Missing imported query or variant for: ' . $graph_type;

				continue;
			}

			if (!$this->store->templateHasQuery($host_template_id, $query_id)) {
				$errors[] = 'Query is not associated with host template for: ' . $graph_type;

				continue;
			}

			$field    = self::text($item, 'field');
			$entry    = new AutomationRuleEntry(
				$graph_type,
				(isset($item['name_prefix']) ? self::text($item, 'name_prefix') : 'Rule: ') . $graph_type,
				$query_id,
				$graph_type_id,
				self::matching('h.host_template_id', (string) $host_template_id),
				$field === '' ? [] : [self::matching($field, self::text($item, 'matches'))]
			);

			// Two requests for one rule would both be added, as neither exists yet.
			$keys = [$query_id . ':' . $graph_type_id, 'name:' . $entry->name];

			if (array_intersect_key($requested, array_flip($keys)) !== []) {
				$conflicts[] = 'Rule ' . $graph_type . ' is requested more than once.';

				continue;
			}

			$requested += array_fill_keys($keys, true);
			$found      = false;
			$applicable = $linked === [];

			foreach ($this->store->rules($query_id, $graph_type_id, $entry->name) as $rule) {
				$same = $rule['snmp_query_id'] === $query_id && $rule['graph_type_id'] === $graph_type_id && $rule['enabled'] === 'on';

				if ($same && $this->store->matchItems($rule['id']) === [$entry->device] && $this->store->criteriaItems($rule['id']) === $entry->criteria) {
					$found      = true;
					$applicable = $applicable || in_array($rule['id'], $linked, true);
				} else {
					$conflicts[] = 'Existing rule ' . $rule['id'] . ' conflicts with ' . $graph_type;
				}
			}

			if (!$applicable) {
				$conflicts[] = 'Host template uses linked Automation Template rules; link ' . $graph_type . ' first.';

				continue;
			}

			if ($found) {
				$keep[] = $entry;
			} else {
				$add[] = $entry;
			}
		}

		return new AutomationRulePlan($errors === [] && $conflicts === [], $errors, $keep, $add, $conflicts);
	}

	/**
	 * Plan under the setup lock, then write the missing rules in one transaction.
	 *
	 * @param array<mixed> $rules            The requested rules.
	 * @param int          $host_template_id The Device Template.
	 */
	public function apply(array $rules, int $host_template_id) : AutomationRuleApplyResult {
		if (!$this->store->lock()) {
			return new AutomationRuleApplyResult(false, errors: ['Unable to acquire automation setup lock.']);
		}

		$kept        = 0;
		$transaction = false;

		try {
			// Plan under the lock, so a rule that another run just added is kept
			// rather than added again.
			$plan = $this->plan($rules, $host_template_id);
			$kept = count($plan->keep);

			if (!$plan->ok) {
				return new AutomationRuleApplyResult(false, 0, $kept, $plan->errors, $plan->conflicts);
			}

			if (!$this->store->transactional()) {
				return new AutomationRuleApplyResult(false, 0, $kept, ['Transactional InnoDB tables are required.']);
			}

			if (!$this->store->begin()) {
				return new AutomationRuleApplyResult(false, 0, $kept, ['Failed to start transaction.']);
			}

			$transaction = true;

			foreach ($plan->add as $entry) {
				$rule_id = $this->store->insertRule($entry->name, $entry->query_id, $entry->graph_type_id);

				if ($rule_id <= 0 || !$this->store->insertMatchItem($rule_id, $entry->device)) {
					throw new RuntimeException('Failed writing automation rule: ' . $entry->graph_type);
				}

				foreach ($entry->criteria as $criteria) {
					if (!$this->store->insertCriteriaItem($rule_id, $criteria)) {
						throw new RuntimeException('Failed writing automation criteria: ' . $entry->graph_type);
					}
				}
			}

			if (!$this->store->commit()) {
				throw new RuntimeException('Failed committing automation rule transaction.');
			}

			$transaction = false;

			return new AutomationRuleApplyResult(true, count($plan->add), $kept);
		} catch (Throwable $error) {
			if ($transaction) {
				$this->store->rollback();
			}

			return new AutomationRuleApplyResult(false, 0, $kept, [$error->getMessage()]);
		} finally {
			$this->store->unlock();
		}
	}

	/** @return array<string, string> An item that matches one value exactly. */
	private static function matching(string $field, string $pattern) : array {
		return ['sequence' => '1', 'operation' => '0', 'field' => $field, 'operator' => (string) AUTOMATION_OP_MATCHES, 'pattern' => $pattern];
	}

	/** Whether an optional value of a requested rule is absent, null or text. */
	private static function optionalText(array $item, string $key) : bool {
		$value = $item[$key] ?? null;

		return $value === null || is_string($value) || is_int($value);
	}

	/** A text value of a requested rule, or '' when it is missing or not text. */
	private static function text(mixed $item, string $key) : string {
		if (!is_array($item)) {
			return '';
		}

		$value = $item[$key] ?? '';

		return is_string($value) || is_int($value) ? (string) $value : '';
	}
}
