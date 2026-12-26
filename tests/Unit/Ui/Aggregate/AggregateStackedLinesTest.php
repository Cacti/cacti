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

/*
 * An aggregate graph built from stacked lines draws every member as a line
 * stack, and the total either as its own line or as the top of the stack. The
 * line widths and graph types the aggregate graph ends up with decide what the
 * operator sees, so they are checked on the saved graph items.
 */

require_once dirname(__DIR__, 3) . '/Fixtures/Core/TemplateExchangeFixture.php';
require_once dirname(__DIR__, 4) . '/lib/api_aggregate.php';

beforeEach(function (): void {
	$this->conn  = new TemplateExchangePDO();
	$this->prior = template_exchange_wire($this->conn);

	$this->conn->exec('CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, local_graph_id INTEGER, graph_type_id INTEGER, line_width TEXT, text_format TEXT)');
	$this->conn->exec("INSERT INTO graph_templates_item (id, local_graph_id, graph_type_id, line_width, text_format) VALUES
		(1, 7, 20, '0.00', 'eth0'),
		(2, 7, 20, '0.00', 'eth1'),
		(3, 7, 20, '0.00', 'Total'),
		(4, 8, 20, '0.00', 'elsewhere')");

	$this->items = fn (int $graph = 7): array => $this->conn->query("SELECT text_format, graph_type_id, line_width FROM graph_templates_item WHERE local_graph_id = $graph ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
});

afterEach(function (): void {
	template_exchange_restore($this->prior);
});

describe('aggregate_handle_stacked_lines', function () {
	test('gives the stack its line width when there is no total', function (int $type, string $width) {
		aggregate_handle_stacked_lines(7, (string) $type, AGGREGATE_TOTAL_NONE, 'x', 'Total');

		expect(array_column(($this->items)(), 'line_width'))->toBe([$width, $width, $width]);
	})->with([
		'line1 stack' => [AGGREGATE_GRAPH_TYPE_LINE1_STACK, '1.00'],
		'line2 stack' => [AGGREGATE_GRAPH_TYPE_LINE2_STACK, '2.00'],
		'line3 stack' => [AGGREGATE_GRAPH_TYPE_LINE3_STACK, '3.00'],
	]);

	test('draws the total prefix item as a plain line and keeps the others stacked', function (int $type, int $line) {
		aggregate_handle_stacked_lines(7, (string) $type, AGGREGATE_TOTAL_ALL, 'x', 'Total');

		expect(array_column(($this->items)(), 'graph_type_id', 'text_format'))
			->toEqual(['eth0' => GRAPH_ITEM_TYPE_LINESTACK, 'eth1' => GRAPH_ITEM_TYPE_LINESTACK, 'Total' => $line]);
	})->with([
		'line1 stack' => [AGGREGATE_GRAPH_TYPE_LINE1_STACK, GRAPH_ITEM_TYPE_LINE1],
		'line2 stack' => [AGGREGATE_GRAPH_TYPE_LINE2_STACK, GRAPH_ITEM_TYPE_LINE2],
		'line3 stack' => [AGGREGATE_GRAPH_TYPE_LINE3_STACK, GRAPH_ITEM_TYPE_LINE3],
	]);

	test('never touches another graph', function () {
		aggregate_handle_stacked_lines(7, (string) AGGREGATE_GRAPH_TYPE_LINE2_STACK, AGGREGATE_TOTAL_ALL, 'x', 'Total');

		expect(($this->items)(8))->toEqual([['text_format' => 'elsewhere', 'graph_type_id' => 20, 'line_width' => '0.00']]);
	});

	test('turns a member already drawn as the line type back into a stacked line when the total is added', function () {
		// eth0 was a plain LINE2; with a total the plain line is the total's alone
		$this->conn->exec(sprintf("UPDATE graph_templates_item SET graph_type_id = %d, line_width = '2.00' WHERE id = 1", GRAPH_ITEM_TYPE_LINE2));
		// another line type on the same graph, and the same line type on another graph, are not the stack's to change
		$this->conn->exec(sprintf("INSERT INTO graph_templates_item (id, local_graph_id, graph_type_id, line_width, text_format) VALUES
			(5, 7, %d, '1.00', 'other line'),
			(6, 8, %d, '2.00', 'elsewhere line')", GRAPH_ITEM_TYPE_LINE1, GRAPH_ITEM_TYPE_LINE2));

		aggregate_handle_stacked_lines(7, (string) AGGREGATE_GRAPH_TYPE_LINE2_STACK, AGGREGATE_TOTAL_ALL, 'x', 'Total');

		expect(($this->items)())->toEqual([
			['text_format' => 'eth0', 'graph_type_id' => GRAPH_ITEM_TYPE_LINESTACK, 'line_width' => '0.01'],
			['text_format' => 'eth1', 'graph_type_id' => GRAPH_ITEM_TYPE_LINESTACK, 'line_width' => '0.01'],
			['text_format' => 'Total', 'graph_type_id' => GRAPH_ITEM_TYPE_LINE2, 'line_width' => '0.00'],
			['text_format' => 'other line', 'graph_type_id' => GRAPH_ITEM_TYPE_LINE1, 'line_width' => '1.00'],
		])->and(($this->items)(8))->toEqual([
			['text_format' => 'elsewhere', 'graph_type_id' => GRAPH_ITEM_TYPE_LINESTACK, 'line_width' => '0.00'],
			['text_format' => 'elsewhere line', 'graph_type_id' => GRAPH_ITEM_TYPE_LINE2, 'line_width' => '2.00'],
		]);
	});

	test('keeps a member drawn as the line type when there is no total', function () {
		$this->conn->exec(sprintf("UPDATE graph_templates_item SET graph_type_id = %d, line_width = '2.00' WHERE id = 1", GRAPH_ITEM_TYPE_LINE2));

		aggregate_handle_stacked_lines(7, (string) AGGREGATE_GRAPH_TYPE_LINE2_STACK, AGGREGATE_TOTAL_NONE, 'x', 'Total');

		expect(($this->items)())->toEqual([
			['text_format' => 'eth0', 'graph_type_id' => GRAPH_ITEM_TYPE_LINE2, 'line_width' => '2.00'],
			['text_format' => 'eth1', 'graph_type_id' => GRAPH_ITEM_TYPE_LINESTACK, 'line_width' => '2.00'],
			['text_format' => 'Total', 'graph_type_id' => GRAPH_ITEM_TYPE_LINE2, 'line_width' => '2.00'],
		]);
	});

	test('leaves a stack of areas alone apart from lines that would be invisible', function () {
		$this->conn->exec("UPDATE graph_templates_item SET line_width = '3.00' WHERE id = 1");
		$this->conn->exec('UPDATE graph_templates_item SET graph_type_id = 7 WHERE id = 2');

		aggregate_handle_stacked_lines(7, '7', AGGREGATE_TOTAL_NONE, 'x', 'Total');

		expect(($this->items)())->toEqual([
			['text_format' => 'eth0', 'graph_type_id' => 20, 'line_width' => '3.00'],
			['text_format' => 'eth1', 'graph_type_id' => 7, 'line_width' => '0.00'],
			['text_format' => 'Total', 'graph_type_id' => 20, 'line_width' => '0.01'],
		]);
	});
});
