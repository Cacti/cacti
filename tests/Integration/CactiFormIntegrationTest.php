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
 +-------------------------------------------------------------------------+
 */

require_once CACTI_PATH_LIBRARY . '/CactiForm.php';

it('hydrates and renders through the real Cacti form helpers', function () {
	$form = new CactiForm([
		'name' => [
			'method'        => 'textbox',
			'friendly_name' => 'Name',
			'description'   => 'Site name',
			'value'         => '|arg1:name|',
			'max_length'    => '100',
		],
	]);

	ob_start();
	$form->withValues(['name' => 'Datacenter'])->withoutFormTag()->render();
	$html = ob_get_clean();

	expect($html)->toContain("name='name'")
		->and($html)->toContain("value='Datacenter'")
		->and($html)->not->toContain("<form class='cactiForm'");
});

it('renders literal entity names, quotes and punctuation as form text', function () {
	$text = 'West &amp; East "HQ" <2>';
	$form = new CactiForm([
		'campus' => ['method' => 'textbox', 'friendly_name' => $text, 'value' => $text, 'max_length' => 40, 'validate' => []],
		'floor'  => ['method' => 'textarea', 'friendly_name' => 'Floor', 'value' => $text, 'textarea_rows' => 3, 'textarea_cols' => 40, 'placeholder' => $text, 'validate' => []],
		'active' => ['method' => 'checkbox', 'friendly_name' => $text, 'value' => 'on', 'validate' => []],
	]);

	ob_start();
	$form->withoutFormTag()->render();
	$document = new DOMDocument();
	$document->loadHTML(ob_get_clean());
	$page = new DOMXPath($document);

	expect($page->evaluate('string(//label[@for="campus"])'))->toBe($text)
		->and($page->evaluate('string(//input[@id="campus"]/@value)'))->toBe($text)
		->and($page->evaluate('string(//textarea[@id="floor"])'))->toBe($text)
		->and($page->evaluate('string(//textarea[@id="floor"]/@placeholder)'))->toBe($text)
		->and($page->evaluate('string(//input[@id="active"]/@title)'))->toBe($text)
		->and($page->evaluate('string(//label[@class="checkboxLabel"][@for="active"])'))->toBe($text)
		->and($page->evaluate('count(//*[@onchange])'))->toBe(0.0);
});

it('retains rejected requests for the matching named editor exactly once', function () {
	$request = $_REQUEST;
	$session = $_SESSION;
	$cached  = $GLOBALS['_CACTI_REQUEST'] ?? [];

	try {
		$_REQUEST = [
			'site_title'  => '',
			'site_detail' => '0',
			'site_city'   => ['invalid'],
			'site_tz'     => 'UTC',
			'legacy'      => 'ignored',
		];

		$GLOBALS['_CACTI_REQUEST'] = ['site_detail' => 'cached & saved'];
		$fields                    = [
			'site_title'  => ['method' => 'textbox', 'friendly_name' => 'Name', 'value' => 'Original', 'default' => 'Default', 'max_length' => 30, 'description' => 'Site name', 'validate' => ['required' => true]],
			'site_detail' => ['method' => 'textarea', 'friendly_name' => 'Notes', 'value' => '', 'textarea_rows' => 2, 'textarea_cols' => 20, 'validate' => []],
			'site_city'   => ['method' => 'textbox', 'friendly_name' => 'City', 'value' => 'Old', 'max_length' => 30, 'validate' => []],
			'site_tz'     => ['method' => 'drop_callback', 'friendly_name' => 'Zone', 'value' => '', 'id' => '', 'action' => 'ajax_tz', 'sql' => '', 'validate' => []],
		];

		$form   = (new CactiForm($fields))->named('site-1')->withoutFormTag();
		$result = $form->submit();
		expect($result->values)->toBe(['site_detail' => 'cached & saved', 'site_tz' => 'UTC'])
			->and($result->messages)->toHaveKeys(['site_title', 'site_city']);

		$render = static function (CactiForm $form) : DOMXPath {
			ob_start();
			$form->render();
			$document = new DOMDocument();
			$document->loadHTML(ob_get_clean());

			return new DOMXPath($document);
		};

		expect($render($form->named('site-2'))->evaluate('string(//input[@id="site_title"]/@value)'))->toBe('Original');
		$page = $render($form);
		expect($page->evaluate('string(//input[@id="site_title"]/@value)'))->toBe('')
			->and($page->evaluate('string(//label[@for="site_title"])'))->toBe('Name')
			->and($page->evaluate('string(//*[@id="site_title_help"])'))->toBe('Site name')
			->and($page->evaluate('string(//input[@id="site_title"]/@aria-describedby)'))->toBe('site_title_help site_title_error')
			->and($page->evaluate('string(//input[@id="site_title"]/@aria-invalid)'))->toBe('true')
			->and($page->evaluate('string(//input[@id="site_title"]/@aria-required)'))->toBe('true')
			->and($page->evaluate('string(//a[@id="site_title_error"]/@href)'))->toBe('#site_title')
			->and($page->evaluate('string(//a[@id="site_title_error"])'))->toBe($result->messages['site_title'])
			->and($page->evaluate('string(//textarea[@id="site_detail"])'))->toBe('cached & saved')
			->and($page->evaluate('string(//select[@id="site_tz"]/option[@selected]/@value)'))->toBe('UTC')
			->and($render($form)->evaluate('string(//input[@id="site_title"]/@value)'))->toBe('Original');
	} finally {
		$_REQUEST                  = $request;
		$_SESSION                  = $session;
		$GLOBALS['_CACTI_REQUEST'] = $cached;
	}
});

it('keeps what was typed in the other fields after an error, but no credentials', function () {
	$request = $_REQUEST;
	$session = $_SESSION;
	$cached  = $GLOBALS['_CACTI_REQUEST'] ?? [];

	try {
		$GLOBALS['_CACTI_REQUEST'] = [];
		$_REQUEST                  = [
			'mode'   => '0', 'name' => '', 'port' => '1161', 'plain' => 'typed', 'community' => 'typed too',
			'secret' => 'typed secret', 'phrase' => 'typed phrase', 'key' => 'typed key', 'list' => ['x']
		];
		$field  = ['method' => 'textbox', 'friendly_name' => 'Field', 'value' => 'stored', 'max_length' => 30];
		$form   = (new CactiForm([
			'mode'      => ['method' => 'drop_array', 'friendly_name' => 'Mode', 'value' => '1', 'array' => ['Off', 'On'], 'validate' => []],
			'name'      => ['validate' => ['required' => true]] + $field,
			'port'      => ['validate' => ['type' => 'integer', 'when' => ['mode' => ['1']]]] + $field,
			'plain'     => $field,
			'community' => ['type' => 'masked'] + $field,
			'secret'    => ['secret' => true] + $field,
			'phrase'    => ['method' => 'textbox_password'] + $field,
			'key'       => ['method' => 'privkey'] + $field,
			'list'      => $field,
			'absent'    => $field
		]))->named('device-1')->withoutFormTag();
		$result = $form->submit();

		expect($result->error)->toBe('invalid_request')->and($result->values)->toBe(['mode' => '0'])
			->and(array_diff_key($_SESSION[SESS_FIELD_VALUES], ['_cacti_forms' => 1]))->toBe(['plain' => 'typed', 'community' => 'typed too'])
			->and($_SESSION[SESS_FIELD_VALUES]['_cacti_forms']['device-1']['input'])->toBe(['mode' => '0', 'name' => '', 'port' => '1161'])
			->and(json_encode($_SESSION))->not->toContain('typed secret')->not->toContain('typed phrase')->not->toContain('typed key');
	} finally {
		$_REQUEST                  = $request;
		$_SESSION                  = $session;
		$GLOBALS['_CACTI_REQUEST'] = $cached;
	}
});

it('runs the documented plugin callback with a shared field group only for the named editor', function () {
	require_once dirname(__DIR__) . '/Fixtures/Core/CactiFormPlugin.php';

	$group = [
		'enabled' => ['method' => 'checkbox', 'friendly_name' => 'Enabled', 'value' => '|arg1:enabled|', 'validate' => []],
	];

	$extend = static fn (string $name) => api_plugin_run_plugin_hook_function(
		'probe_form_fields', 'example', 'example_form_fields', ['name' => $name, 'fields' => $group]
	);
	$form = (new CactiForm($extend('probe')['fields']))->named('probe');

	expect($extend('other')['fields'])->toBe($group)
		->and($form->submit(['enabled' => 'on', 'retries' => '11'])->messages)->toHaveKey('retries')
		->and($form->submit(['enabled' => 'on', 'retries' => '0'])->values)->toBe(['enabled' => 'on', 'retries' => '0'])
		->and($form->submit(['retries' => '11']))->toEqual(new CactiFormResult(null, [], ['enabled' => '']));
});

it('links a conditional checkbox to the native selector without requiring scripts', function () {
	$form = new CactiForm([
		'kind' => [
			'method'        => 'drop_array',
			'friendly_name' => 'Version',
			'array'         => [0 => 'None', 3 => 'v3'],
			'value'         => '0',
			'validate'      => ['required' => true],
		],
		'active' => [
			'method'        => 'checkbox',
			'friendly_name' => 'Active',
			'value'         => '',
			'validate'      => ['when' => ['kind' => ['3']]],
		],
	]);

	ob_start();
	$form->withoutFormTag()->render();
	$document = new DOMDocument();
	$document->loadHTML(ob_get_clean());
	$page = new DOMXPath($document);

	expect($page->evaluate('string(//select[@id="kind"]/@aria-required)'))->toBe('true')
		->and($page->evaluate('string(//input[@id="active"]/@data-cacti-when)'))->toBe('{"kind":["3"]}')
		->and($page->evaluate('count(//input[@id="active"][@disabled])'))->toBe(0.0);
});

it('keeps the selected callback option and its accessible name in classic dropdown mode', function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	require_once dirname(__DIR__) . '/Helpers/FakeMySQLPDO.php';

	$original = $config;
	$sessions = $database_sessions;
	$key      = "$database_hostname:$database_port:$database_default";

	try {
		$database_sessions[$key]              = new FakeMySQLPDO();
		$config[OPTIONS_CLI]['autocomplete']  = '1';
		$form                                 = new CactiForm([
			'tz' => [
				'method'        => 'drop_callback',
				'friendly_name' => 'Timezone',
				'validate'      => ['required' => true],
				'action'        => 'ajax_tz',
				'sql'           => "SELECT 'UTC' AS id, 'UTC' AS name",
				'id'            => 'UTC',
				'value'         => 'UTC',
			],
		]);

		ob_start();
		$form->withoutFormTag()->render();
		$document = new DOMDocument();
		$document->loadHTML(ob_get_clean());
		$page = new DOMXPath($document);

		expect($page->evaluate('string(//label[@for="tz"])'))->toBe('Timezone')
			->and($page->evaluate('string(//select[@id="tz"]/@aria-required)'))->toBe('true')
			->and($page->evaluate('string(//select[@id="tz"]/option[@selected]/@value)'))->toBe('UTC')
			->and($page->evaluate('count(//select[@id="tz"][@data-action])'))->toBe(0.0);
	} finally {
		$config            = $original;
		$database_sessions = $sessions;
	}
});

it('preserves the controller save and redirect contract', function (string $editor) {
	require_once dirname(__DIR__) . '/Helpers/IsolatedProbe.php';

	$result = cacti_test_isolated_probe(dirname(__DIR__) . '/Fixtures/Core/CactiFormSubmission.php', [$editor]);
	expect($result['ok'])->toBeTrue();
})->with(['site', 'device']);

it('preserves legacy entities and control metadata', function () {
	ob_start();
	form_text_box('Name', 'A &amp; B', '', 32, 20, 'text', 1, "Editor's choice");
	form_text_area('Notes', 'A &amp; B', 3, 20, '', 'comment', "update('Notes')", 'A &amp; B');
	form_checkbox('Active', 'on', 'A &amp; B', '', 1, 'option', "update('Active')", 'A &amp; B');
	$document = new DOMDocument();
	$document->loadHTML(ob_get_clean());
	$page = new DOMXPath($document);

	expect($page->evaluate('string(//input[@id="Name"]/@value)'))->toBe('A & B')
		->and($page->evaluate('string(//input[@id="Name"]/@placeholder)'))->toBe("Editor's choice")
		->and($page->evaluate('string(//textarea[@id="Notes"])'))->toBe('A & B')
		->and($page->evaluate('string(//textarea[@id="Notes"]/@placeholder)'))->toBe('A & B')
		->and($page->evaluate('string(//textarea[@id="Notes"]/@onchange)'))->toBe("update('Notes')")
		->and($page->evaluate('string(//label[@for="Active"])'))->toBe('A & B')
		->and($page->evaluate('string(//input[@id="Active"]/@title)'))->toBe('A & B')
		->and($page->evaluate('string(//input[@id="Active"]/@onchange)'))->toBe("update('Active')");
});
