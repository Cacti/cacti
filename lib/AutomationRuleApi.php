<?php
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
 * Declarative planner and transactional applier for Cacti Automation Graph Rules.
 * Preserves equivalent rules, enforces linked Automation Template restrictions,
 * and aborts without partial writes on conflicts or errors.
 */
class AutomationRuleApi {
	/**
	 * Plan automation graph rule additions without mutating the database.
	 *
	 * @param list<array<string, mixed>> $rules          Declarative rule specs.
	 * @param int                        $hostTemplateId Target host_template.id.
	 * @param array<string, callable>    $store          Repository callbacks.
	 *
	 * @return array{
	 *     ok: bool,
	 *     errors: list<string>,
	 *     keep: list<array<string, mixed>>,
	 *     add: list<array<string, mixed>>,
	 *     conflicts: list<string>
	 * }
	 */
	public static function plan(array $rules, int $hostTemplateId, array $store) : array {
		$result = [
			'ok'        => false,
			'errors'    => [],
			'keep'      => [],
			'add'       => [],
			'conflicts' => [],
		];

		if ($hostTemplateId <= 0 || $rules === []) {
			$result['errors'][] = 'Valid host_template_id and non-empty rules list are required.';

			return $result;
		}

		$linkedIds  = isset($store['getLinkedRuleIds']) ? array_map('intval', (array) $store['getLinkedRuleIds']($hostTemplateId)) : [];
		$restricted = $linkedIds !== [];

		foreach ($rules as $item) {
			$graphType   = (string) ($item['graph_type'] ?? '');
			$queryHash   = (string) ($item['query_hash'] ?? '');
			$variantHash = (string) ($item['variant_hash'] ?? '');

			if ($graphType === '' || $queryHash === '' || $variantHash === '') {
				$result['errors'][] = 'Rule entry is missing graph_type, query_hash, or variant_hash.';

				continue;
			}

			$qid = (int) ($store['findQueryByHash']($queryHash));
			$gid = $qid > 0 ? (int) ($store['findVariantByHash']($qid, $variantHash)) : 0;

			if ($qid <= 0 || $gid <= 0) {
				$result['errors'][] = 'Missing imported query or variant for: ' . $graphType;

				continue;
			}

			if (!(bool) $store['hasTemplateQuery']($hostTemplateId, $qid)) {
				$result['errors'][] = 'Query is not associated with host template for: ' . $graphType;

				continue;
			}

			$name     = (string) ($item['name_prefix'] ?? 'Rule: ') . $graphType;
			$device   = [['sequence' => '1', 'operation' => '0', 'field' => 'h.host_template_id', 'operator' => (string) AUTOMATION_OP_MATCHES, 'pattern' => (string) $hostTemplateId]];
			$criteria = !isset($item['field']) || $item['field'] === null
				? []
				: [['sequence' => '1', 'operation' => '0', 'field' => (string) $item['field'], 'operator' => (string) AUTOMATION_OP_MATCHES, 'pattern' => (string) ($item['matches'] ?? '')]];

			$existing   = (array) $store['findExistingRules']($qid, $gid, $name);
			$found      = false;
			$applicable = !$restricted;

			foreach ($existing as $rule) {
				$ruleId        = (int) ($rule['id'] ?? 0);
				$matchItems    = (array) $store['getMatchItems']($ruleId);
				$criteriaItems = (array) $store['getCriteriaItems']($ruleId);

				if ((int) ($rule['snmp_query_id'] ?? 0) === $qid
					&& (int) ($rule['graph_type_id'] ?? 0) === $gid
					&& ($rule['enabled'] ?? '')            === 'on'
					&& $matchItems == $device
					&& $criteriaItems == $criteria
				) {
					$found      = true;
					$applicable = $applicable || in_array($ruleId, $linkedIds, true);
				} else {
					$result['conflicts'][] = 'Existing rule ' . $ruleId . ' conflicts with ' . $graphType;
				}
			}

			if (!$applicable) {
				$result['conflicts'][] = 'Host template uses linked Automation Template rules; link ' . $graphType . ' first.';

				continue;
			}

			$entry = [
				'graph_type' => $graphType,
				'name'       => $name,
				'qid'        => $qid,
				'gid'        => $gid,
				'device'     => $device[0],
				'criteria'   => $criteria,
			];

			if ($found) {
				$result['keep'][] = $entry;
			} else {
				$result['add'][] = $entry;
			}
		}

		$result['ok'] = ($result['errors'] === [] && $result['conflicts'] === []);

		return $result;
	}

	/**
	 * Plan and transactionally apply missing automation graph rules under a lock.
	 *
	 * @param list<array<string, mixed>> $rules          Declarative rule specs.
	 * @param int                        $hostTemplateId Target host_template.id.
	 * @param array<string, callable>    $store          Repository and transaction callbacks.
	 *
	 * @return array{
	 *     ok: bool,
	 *     added: int,
	 *     kept: int,
	 *     errors: list<string>,
	 *     conflicts: list<string>
	 * }
	 */
	public static function apply(array $rules, int $hostTemplateId, array $store) : array {
		if (isset($store['acquireLock']) && !(bool) $store['acquireLock']()) {
			return [
				'ok'        => false,
				'added'     => 0,
				'kept'      => 0,
				'errors'    => ['Unable to acquire automation setup lock.'],
				'conflicts' => [],
			];
		}

		$inTx = false;
		$plan = ['keep' => []];

		try {
			// Plan under the lock, so a rule that another run just added is kept
			// rather than added again.
			$plan = self::plan($rules, $hostTemplateId, $store);

			if (!$plan['ok']) {
				return [
					'ok'        => false,
					'added'     => 0,
					'kept'      => count($plan['keep']),
					'errors'    => $plan['errors'],
					'conflicts' => $plan['conflicts'],
				];
			}

			if (isset($store['checkTransactional']) && !(bool) $store['checkTransactional']()) {
				return [
					'ok'        => false,
					'added'     => 0,
					'kept'      => count($plan['keep']),
					'errors'    => ['Transactional InnoDB tables are required.'],
					'conflicts' => [],
				];
			}

			if (!(bool) $store['beginTransaction']()) {
				return [
					'ok'        => false,
					'added'     => 0,
					'kept'      => count($plan['keep']),
					'errors'    => ['Failed to start transaction.'],
					'conflicts' => [],
				];
			}

			$inTx  = true;
			$added = 0;

			foreach ($plan['add'] as $entry) {
				$ruleId = (int) $store['insertRule']($entry['name'], $entry['qid'], $entry['gid']);

				if ($ruleId <= 0 || !(bool) $store['insertMatchItem']($ruleId, $entry['device'])) {
					throw new RuntimeException('Failed writing automation rule: ' . $entry['graph_type']);
				}

				foreach ($entry['criteria'] as $crit) {
					if (!(bool) $store['insertCriteriaItem']($ruleId, $crit)) {
						throw new RuntimeException('Failed writing automation criteria: ' . $entry['graph_type']);
					}
				}

				$added++;
			}

			if (!(bool) $store['commit']()) {
				throw new RuntimeException('Failed committing automation rule transaction.');
			}

			$inTx = false;

			return [
				'ok'        => true,
				'added'     => $added,
				'kept'      => count($plan['keep']),
				'errors'    => [],
				'conflicts' => [],
			];
		} catch (Throwable $e) {
			if ($inTx && isset($store['rollback'])) {
				$store['rollback']();
			}

			return [
				'ok'        => false,
				'added'     => 0,
				'kept'      => count($plan['keep']),
				'errors'    => [$e->getMessage()],
				'conflicts' => [],
			];
		} finally {
			if (isset($store['releaseLock'])) {
				$store['releaseLock']();
			}
		}
	}
}
