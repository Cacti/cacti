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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Read-only context handed to plugin handler functions. It exposes the
 * caller's identity, validated filters and ready made permission SQL, but
 * never the raw request.
 */
final class Rest_Api_Context {
	private int $user_id;
	private array $resource;
	private array $filters;
	private string $search;

	/**
	 * @param int                 $user_id  Caller.
	 * @param array<string,mixed> $resource Resource being served.
	 * @param array<int,array>    $filters  Validated filters: [field, op, values].
	 * @param string              $search   Validated search term.
	 */
	public function __construct(int $user_id, array $resource, array $filters, string $search = '') {
		$this->user_id  = $user_id;
		$this->resource = $resource;
		$this->filters  = $filters;
		$this->search   = $search;
	}

	/**
	 * Calling user id.
	 *
	 * @return int
	 */
	public function userId() : int {
		return $this->user_id;
	}

	/**
	 * Resource name (without the plugin prefix).
	 *
	 * @return string
	 */
	public function resourceName() : string {
		return $this->resource['name'];
	}

	/**
	 * Validated filters as a list of [field, op, values]. restapi applies them
	 * again to the rows a handler returns, so using them is an optimisation.
	 *
	 * @return array<int,array{0:string,1:string,2:array<int,mixed>}>
	 */
	public function filters() : array {
		return $this->filters;
	}

	/**
	 * Validated search term, '' when none.
	 *
	 * @return string
	 */
	public function search() : string {
		return $this->search;
	}

	/**
	 * Permission SQL for the caller. Pass the columns holding device, site,
	 * graph or tree ids; empty strings are skipped. Returns '1 = 1' when no
	 * column is given.
	 *
	 * @param string $device_column Column holding a device id.
	 * @param string $site_column   Column holding a site id.
	 * @param string $graph_column  Column holding a graph id.
	 * @param string $tree_column   Column holding a tree id.
	 *
	 * @return string
	 */
	public function aclWhere(string $device_column = '', string $site_column = '', string $graph_column = '', string $tree_column = '') : string {
		$acl = array_filter([
			'device' => $device_column,
			'site'   => $site_column,
			'graph'  => $graph_column,
			'tree'   => $tree_column,
		]);

		$clauses = rest_api_acl_where($acl, $this->user_id);

		return cacti_sizeof($clauses) ? implode(' AND ', $clauses) : '1 = 1';
	}

	/**
	 * Parameters for aclWhere(). The permission SQL is fully literal, so
	 * this is always empty; it exists so handlers can always merge it.
	 *
	 * @return array<int,mixed>
	 */
	public function aclParams() : array {
		return [];
	}
}

/**
 * Plugins type their handlers with RestApiContext, the name in the REST API
 * plugin's documentation. That plugin declares the same name, so the alias is
 * made only when a handler is about to run and never in the poller, where
 * both can be loaded.
 *
 * @return void
 */
function rest_api_context_alias() : void {
	if (!class_exists('RestApiContext', false)) {
		class_alias(Rest_Api_Context::class, 'RestApiContext');
	}
}
