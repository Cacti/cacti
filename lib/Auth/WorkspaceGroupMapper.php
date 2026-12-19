<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

namespace Cacti\Auth;

/**
 * Maps Microsoft 365 (Entra ID) and Google Workspace identity claims to
 * Cacti realms while enforcing tenant / hosted-domain allowlists.
 */
final class WorkspaceGroupMapper {
	/**
	 * Verify that an Entra ID (tid) or Google Workspace (hd) claim matches
	 * the configured allowlist when one is provided.
	 *
	 * @param array<string, mixed> $claims
	 * @param list<string>         $allowedTenants
	 * @param list<string>         $allowedDomains
	 */
	public static function isOrganizationAllowed(array $claims, array $allowedTenants = [], array $allowedDomains = []) : bool {
		if ($allowedTenants !== []) {
			$tid = strtolower(trim((string) ($claims['tid'] ?? '')));

			if ($tid === '' || !in_array($tid, array_map('strtolower', $allowedTenants), true)) {
				return false;
			}
		}

		if ($allowedDomains !== []) {
			$hd = strtolower(trim((string) ($claims['hd'] ?? '')));

			if ($hd === '' || !in_array($hd, array_map('strtolower', $allowedDomains), true)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Map Entra ID / Google Workspace group claims to Cacti realm IDs.
	 *
	 * @param array<string, mixed>     $claims
	 * @param array<string, list<int>> $groupMap
	 * @param list<string>             $allowedTenants
	 * @param list<string>             $allowedDomains
	 *
	 * @return array{allowed: bool, groups: list<string>, realms: list<int>, overage: bool}
	 */
	public static function mapClaimsToRealms(array $claims, array $groupMap,
		array $allowedTenants = [], array $allowedDomains = []) : array {
		if (!self::isOrganizationAllowed($claims, $allowedTenants, $allowedDomains)) {
			return [
				'allowed' => false,
				'groups'  => [],
				'realms'  => [],
				'overage' => false,
			];
		}

		$claimNames = $claims['_claim_names'] ?? null;
		$overage    = is_array($claimNames) && isset($claimNames['groups']);

		$rawGroups = $claims['groups'] ?? [];
		$groups    = [];

		if (is_array($rawGroups)) {
			foreach ($rawGroups as $group) {
				if (is_string($group) && trim($group) !== '') {
					$groups[] = trim($group);
				}
			}
		}

		$groups = array_values(array_unique($groups));
		$realms = [];

		foreach ($groups as $group) {
			if (!isset($groupMap[$group])) {
				continue;
			}

			foreach ($groupMap[$group] as $realmId) {
				$id = (int) $realmId;

				if ($id > 0) {
					$realms[$id] = $id;
				}
			}
		}

		ksort($realms);

		return [
			'allowed' => true,
			'groups'  => $groups,
			'realms'  => array_values($realms),
			'overage' => $overage,
		];
	}
}
