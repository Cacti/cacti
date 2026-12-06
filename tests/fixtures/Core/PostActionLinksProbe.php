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

/*
 * Renders the links that send a state change as a POST: the add link of
 * html_start_box() (lib/html.php), the New link of the data template item box
 * (data_templates.php) and the plugin action and ordering links (plugins.php).
 * The unchanged production code is loaded with its original line numbers and
 * the page chrome is replaced by the small stand-ins below.
 *
 * Usage: php PostActionLinksProbe.php <start-box|tree-buttons|data-template|plugin-actions|plugin-order>
 */

namespace CactiPostActionLinksFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root     = dirname(__DIR__, 3);
$config   = array('url_path' => '/cacti/', 'base_path' => $root, 'poller_id' => 1);
$scenario = $argv[1] ?? '';

$GLOBALS['boxes']        = array();
$GLOBALS['translations'] = array();

function __esc($text) {
	/* like the real __esc(): the translation, escaped */
	return htmlspecialchars(__($text), ENT_QUOTES);
}

function __($text) {
	return $GLOBALS['translations'][$text] ?? $text;
}

function isempty_request_var($name) {
	return false;
}

function get_request_var($name) {
	return '7';
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function plugin_required_installed($plugin, $table) {
	return '';
}

function plugin_required_for_others($plugin, $table) {
	return '';
}

function html_start_box($title, $width, $div, $cell_padding, $align, $add_text, $add_label = false) {
	$GLOBALS['boxes'][] = array('title' => $title, 'add_text' => $add_text, 'add_label' => $add_label);
}

\cacti_fixture_source_function($root . '/lib/html.php', 'html_escape', __NAMESPACE__);

$html = '';

switch ($scenario) {
	case 'start-box':
		$add_label = 'New';
		$add_text  = array(
			array('post_url' => 'data_templates.php?action=rrd_add&id=7'),
			array('href' => 'device.php?action=edit', 'id' => 'add_device', 'class' => 'fa fa-cog', 'title' => 'Add <it>', 'callback' => true),
			array('post_url' => 'graphs.php?action=x&note=\'a\' "b" <c>'),
		);

		ob_start();
		\cacti_fixture_source_block($root . '/lib/html.php', __NAMESPACE__, '/(foreach\(\$add_text as \$icon\) \{.*?\n\t\t\t\t\t\}\n)\t\t\t\t\}\n\t\t\t\} else \{\n\t\t\t\tprint \'<span> <\/span>\';/s', array('add_text' => $add_text, 'add_label' => $add_label));
		$html = ob_get_clean();

		break;
	case 'tree-buttons':
		/* the tree page buttons, translated to text with apostrophes */
		$GLOBALS['translations'] = array(
			'Add Tree'               => "Ajouter l'arbre",
			'Sort Trees Ascending'   => "Trier l'ordre croissant",
			'Sort Trees Descending'  => "Trier l'ordre décroissant",
		);

		$vars = \cacti_fixture_source_block($root . '/tree.php', __NAMESPACE__, '/(\$buttons = array\(\n.*?\n\t\);\n)/s');

		ob_start();
		\cacti_fixture_source_block($root . '/lib/html.php', __NAMESPACE__, '/(foreach\(\$add_text as \$icon\) \{.*?\n\t\t\t\t\t\}\n)\t\t\t\t\}\n\t\t\t\} else \{\n\t\t\t\tprint \'<span> <\/span>\';/s', array('add_text' => $vars['buttons'], 'add_label' => 'Add'));
		$html = ob_get_clean();

		break;
	case 'data-template':
		foreach (array(false, true) as $readOnly) {
			\cacti_fixture_source_block($root . '/data_templates.php', __NAMESPACE__, '/(if \(!\$isSNMPGet && !\$readOnly\) \{\n\t\thtml_start_box\([^\n]*\n\t\} else \{\n\t\thtml_start_box\([^\n]*\n\t\})/', array('isSNMPGet' => false, 'readOnly' => $readOnly, 'template_rrd' => array('data_source_name' => 'proc')));
		}

		break;
	case 'plugin-actions':
		$pluginslist        = array();
		$plugins_integrated = array();

		\cacti_fixture_source_function($root . '/plugins.php', 'plugin_actions', __NAMESPACE__);

		foreach (array('0', '1', '3', '4') as $status) {
			$html .= \CactiPostActionLinksFixture\plugin_actions(array('status' => $status, 'directory' => 'thold', 'requires' => ''), 'plugins');
		}

		break;
	case 'plugin-order':
		$plugin = array('directory' => 'thold');

		foreach (array(array(false, false), array(true, true)) as $position) {
			$vars = \cacti_fixture_source_block($root . '/plugins.php', __NAMESPACE__, '/(if \(\$include_ordering\) \{.*?\$row \.= "<\/td>\\\\n";\n\t\})/s', array('row' => '', 'first_plugin' => $position[0], 'last_plugin' => $position[1], 'include_ordering' => true, 'plugin' => $plugin, 'config' => $config));
			$html .= $vars['row'];
		}

		break;
	default:
		throw new \RuntimeException('unknown scenario');
}

echo json_encode(array('html' => $html, 'boxes' => $GLOBALS['boxes']), JSON_THROW_ON_ERROR);
