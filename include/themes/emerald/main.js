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

// The shared page setup is in include/themes/classic.js
function themeReady() {
	classicThemeReady({
		graphMenu: emeraldGraphMenu,
		helpMenu: emeraldHelpMenu,
		loggedInAs: true,
		resize: true
	});
}

/**
 * Builds the drop-down of graph views under the Graphs tab, setting each
 * label as text.
 *
 * @return {jQuery} The drop-down, not yet on the page
 */
function emeraldGraphMenu() {
	const views = $('<ul id="submenu-tab-graphs" class="submenuoptions" style="display:none;"></ul>');

	for (const [view, action, label] of [['tree-view', 'tree', treeView], ['list-view', 'list', listView], ['pre_view', 'preview', previewView]]) {
		$('<li></li>').append($('<a></a>').attr('id', 'tab-graphs-' + view).attr('href', urlPath + 'graph_view.php?action=' + action).text(label)).appendTo(views);
	}

	return $('<div class="dropdownMenu"></div>').append(views);
}

/**
 * Builds the help drop-down of the user menu, setting each label as text.
 *
 * @return {jQuery} The drop-down, not yet on the page
 */
function emeraldHelpMenu() {
	const help = $('<ul id="submenu-user-help" class="submenuoptions right" style="display:none;"></ul>');

	// null draws a separator; the last entry is the local About page.
	for (const link of [
		['https://www.cacti.net', cactiHome],
		['https://github.com/cacti', cactiProjectPage],
		null,
		['https://forums.cacti.net/', cactiCommunityForum],
		['https://github.com/Cacti/documentation/blob/develop/README.md', cactiDocumentation],
		null,
		['https://github.com/Cacti/cacti/issues/new', reportABug],
		[urlPath + 'about.php', aboutCacti, false],
	]) {
		if (link === null) {
			$('<li><hr class="menu"></li>').appendTo(help);
			continue;
		}

		const [href, label, external = true] = link;
		const anchor = $('<a></a>').attr('href', href).append($('<span></span>').text(label));

		if (external) {
			anchor.attr('target', '_blank').attr('rel', 'noopener');
		}

		$('<li></li>').append(anchor).appendTo(help);
	}

	return $('<div class="dropdownMenu"></div>').append(help);
}

function setMenuVisibility() {
	classicThemeMenuVisibility(true);
}
