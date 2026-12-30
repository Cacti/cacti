<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Assert {
	/** Stand-ins for the two validator constraints graphs_new.php builds for a custom data field. */
	class NotBlank {
	}

	class Regex {
		public function __construct(public string $pattern) {
		}
	}
}

namespace GraphsNewForm {
	/** Records the redirect header; resolves before the built-in inside the sliced page functions. */
	function header(string $header) : void {
		$GLOBALS['headers'][] = $header;
	}
}

namespace {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);
		exit;
	}

	require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
	require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

	$root = dirname(__DIR__, 3);

	require $root . '/include/global_constants.php';

	/*
	 * host_new_graphs_save() turns the posted New Graphs form into suggested
	 * values and creates the graphs from them.  The checked-in function runs
	 * against a database of one graph template, with the graph creation itself
	 * recorded, so each form shows what is applied, what is refused and what the
	 * user is told.  The refusal that sends the form back ends the request with
	 * exit, so it runs on its own (scenario "resend").
	 */
	$GLOBALS['saved']    = [];
	$GLOBALS['messages'] = [];
	$GLOBALS['headers']  = [];

	function isrv(string $name) : bool {
		return isset($_POST[$name]);
	}

	function gfrv(string $name) : int {
		return (int) ($_POST[$name] ?? 0);
	}

	function __(string $text, mixed ...$args) : string {
		return $args ? vsprintf($text, $args) : $text;
	}

	function gnrv(string $name, string $default = '') : string {
		return (string) ($_POST[$name] ?? $default);
	}

	function cacti_unserialize(string $data) : mixed {
		return unserialize($data, ['allowed_classes' => false]);
	}

	function cacti_sizeof(mixed $value) : int {
		return is_array($value) ? count($value) : 0;
	}

	function input_validate_input_number(mixed $value, string $name) : void {
	}

	function is_error_message() : bool {
		return isset($_SESSION[SESS_ERROR_FIELDS]) && cacti_sizeof($_SESSION[SESS_ERROR_FIELDS]) > 0;
	}

	function raise_message(mixed $id, string $text = '', int $level = MESSAGE_LEVEL_NONE) : void {
		$GLOBALS['messages'][] = [$id, $text, $level];
	}

	function debug_log_clear(string $type) : void {
	}

	function kill_session_var(string $name) : void {
		unset($_SESSION[$name]);
	}

	function create_save_graph(int $host_id, string $form_type, mixed $id, mixed $form_array, array $values) : void {
		$GLOBALS['saved'][] = [$host_id, $form_type, $id, $values];
	}

	/** The custom data validation of lib/CactiValidator.php, for the two constraints used. */
	class CactiValidator {
		public static function validateInput(mixed $value, string $name, array $constraints, mixed $message_id = 3) : mixed {
			$invalid = false;

			foreach ($constraints as $constraint) {
				$invalid = $invalid || ($constraint instanceof Assert\NotBlank && $value === '')
					|| ($constraint instanceof Assert\Regex && $value !== '' && !preg_match($constraint->pattern, (string) $value));
			}

			if ($invalid) {
				$_SESSION[SESS_ERROR_FIELDS][$name] = $message_id;
				raise_message($message_id);
			}

			return $value;
		}
	}

	$db = new PDO('sqlite::memory:');
	$db->exec("CREATE TABLE graph_templates_graph (graph_template_id INTEGER, local_graph_id INTEGER, t_title TEXT, title TEXT, t_width TEXT, width TEXT);
		INSERT INTO graph_templates_graph VALUES (7,0,'on','Traffic','on','120'), (8,0,'','Locked','','120');
		CREATE TABLE graph_templates_item (id INTEGER, graph_template_id INTEGER, local_graph_id INTEGER, task_item_id INTEGER, text_format TEXT);
		INSERT INTO graph_templates_item VALUES (4,7,0,10,'Usage');
		CREATE TABLE graph_template_input (id INTEGER, graph_template_id INTEGER, column_name TEXT);
		INSERT INTO graph_template_input VALUES (1,7,'text_format'), (2,7,'text_format');
		CREATE TABLE graph_template_input_defs (graph_template_input_id INTEGER, graph_template_item_id INTEGER);
		INSERT INTO graph_template_input_defs VALUES (1,4);
		CREATE TABLE data_template_rrd (id INTEGER, data_template_id INTEGER, local_data_id INTEGER, t_rrd_maximum TEXT, rrd_maximum TEXT);
		INSERT INTO data_template_rrd VALUES (10,20,0,'on','');
		CREATE TABLE data_template_data (id INTEGER, local_data_id INTEGER, data_template_id INTEGER, data_input_id INTEGER, t_name TEXT, name TEXT);
		INSERT INTO data_template_data VALUES (30,0,20,2,'on','Source');
		CREATE TABLE data_input_fields (id INTEGER, data_input_id INTEGER, input_output TEXT, regexp_match TEXT, allow_nulls TEXT);
		INSERT INTO data_input_fields VALUES (40,2,'in','^[0-9]+\$','');
		CREATE TABLE data_input_data (data_input_field_id INTEGER, data_template_data_id INTEGER, t_value TEXT, value TEXT);
		INSERT INTO data_input_data VALUES (40,30,'on','5');");

	function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
		global $db;

		$statement = $db->prepare($sql);
		$statement->execute($params);

		return $statement->fetchAll(PDO::FETCH_ASSOC);
	}

	function db_fetch_row_prepared(string $sql, array $params = []) : array {
		return db_fetch_assoc_prepared($sql, $params)[0] ?? [];
	}

	function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
		return reset(db_fetch_row_prepared($sql, $params));
	}

	$text                    = ['method' => 'textbox', 'max_length' => '255'];
	$struct_graph            = ['title' => $text, 'width' => $text];
	$struct_graph_item       = ['text_format' => $text];
	$struct_data_source      = ['name' => $text];
	$struct_data_source_item = ['rrd_maximum' => $text];

	require $root . '/lib/graph_creation_fields.php';
	class_alias(Assert\NotBlank::class, 'GraphsNewForm\\Assert\\NotBlank');
	class_alias(Assert\Regex::class, 'GraphsNewForm\\Assert\\Regex');

	// Both page functions share a namespace, so form_save() calls this host_new_graphs_save() and its redirect is recorded.
	cacti_fixture_source_function($root . '/graphs_new.php', 'host_new_graphs_save', 'GraphsNewForm');
	cacti_fixture_source_function($root . '/graphs_new.php', 'form_save', 'GraphsNewForm');

	$run = static function (array $post, bool $form = true) : array {
		$GLOBALS['saved']    = [];
		$GLOBALS['messages'] = [];
		$_POST               = $post + ['selected_graphs_array' => serialize(['cg' => [7 => [7 => true]]])];
		$_SESSION            = $form ? ['sess_graphs_new_form' => '{"form":1}'] : [];
		http_response_code(200);

		ob_start();
		$result = GraphsNewForm\host_new_graphs_save(5);
		$output = ob_get_clean();

		return [
			'result'   => $result,
			'status'   => http_response_code(),
			'saved'    => $GLOBALS['saved'],
			'messages' => array_column($GLOBALS['messages'], 1),
			'fields'   => array_keys($_SESSION[SESS_ERROR_FIELDS] ?? []),
			'output'   => $output,
		];
	};

	$page = static function (array $post) : array {
		$GLOBALS['saved']    = [];
		$GLOBALS['messages'] = [];
		$GLOBALS['headers']  = [];
		$_POST               = $post + ['selected_graphs_array' => serialize(['cg' => [7 => [7 => true]]])];
		$_SESSION            = [];
		http_response_code(200);

		ob_start();
		GraphsNewForm\form_save();
		$output = ob_get_clean();

		return ['status' => http_response_code(), 'saved' => count($GLOBALS['saved']), 'headers' => $GLOBALS['headers'], 'output' => $output];
	};

	if (($argv[1] ?? '') === 'resend') {
		// A refused value sends the form back through the browser and ends the request.
		register_shutdown_function(static function () : void {
			$output = ob_get_clean();

			print json_encode([
				'output'   => $output,
				'saved'    => $GLOBALS['saved'],
				'messages' => array_column($GLOBALS['messages'], 1),
				'fields'   => array_keys($_SESSION[SESS_ERROR_FIELDS] ?? []),
				'form'     => $_SESSION['sess_graphs_new_form'] ?? null,
			], JSON_THROW_ON_ERROR);
		});

		$GLOBALS['saved']    = [];
		$GLOBALS['messages'] = [];
		$_POST               = ['selected_graphs_array' => serialize(['cg' => [7 => [7 => true]]]), 'g_0_7_width' => 'wide'];
		$_SESSION            = ['sess_graphs_new_form' => '{"form":1}'];

		ob_start();
		GraphsNewForm\host_new_graphs_save(5);

		throw new RuntimeException('a refused form must end the request');
	}

	$results = [
		'accepted'          => $run([
			'g_0_7_title'              => 'Office',
			'gi_0_7_1_text_format'     => 'Usage 2',
			'd_0_7_20_name'            => 'Source 2',
			'di_0_7_20_10_rrd_maximum' => '100',
			'c_0_7_20_40'              => '42',
		]),
		'query'             => $run(['g_3_7_title' => 'Port', 'd_3_7_20_name' => 'Port source']),
		'refused width'     => $run(['g_0_7_title' => 'Office', 'g_0_7_width' => 'wide'], false),
		'locked template'   => $run(['g_0_8_title' => 'Mine'], false),
		'invalid custom'    => $run(['c_0_7_20_40' => 'abc'], false),
		'blank custom'      => $run(['c_0_7_20_40' => ''], false),
		'array value'       => $run(['g_0_7_title' => ['a', 'b']]),
		'unknown input'     => $run(['gi_0_7_99_text_format' => 'x']),
		'wrong input'       => $run(['gi_0_7_1_task_item_id' => '1']),
		// Input 2 has no graph items; the form draws it all the same.
		'empty input'       => $run(['g_0_7_title' => 'Office', 'gi_0_7_2_text_format' => 'x']),
		'empty, column'     => $run(['gi_0_7_2_color_id' => '1']),
		'empty, template'   => $run(['gi_0_8_2_text_format' => 'x']),
		'unknown custom'    => $run(['c_0_7_20_999' => '1']),
		'trailing text'     => $run(['g_0_7_title-x' => 'x']),
		'unknown prefix'    => $run(['d_x' => '1']),
		'other fields'      => $run(['host_id' => '5', 'title' => 'x']),
		'page saved'        => $page(['save_component_new_graphs' => '1', 'host_id' => '5', 'g_0_7_title' => 'Office']),
		'page refused'      => $page(['save_component_new_graphs' => '1', 'host_id' => '5', 'g_0_7_width' => 'wide']),
	];

	print json_encode($results, JSON_THROW_ON_ERROR);
}
