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
	//login page
	$('.cactiLoginLogo').html("<i class='ti ti-send'/>");
	$('.cactiLogoutLogo').html("<i class='ti ti-send'/>");

	classicThemeReady({
		pageBottom: function() {
			return '<div id="cactiPageBottom" class="cactiPageBottom"><a class="bottom_scroll_up action-icon-user" href="#"><i class="ti ti-circle-arrow-up"></i></a></div>';
		},
		graphIds: true,
		graphSpans: true,
		loggedInAs: true,
		stopSlides: true,
		scrollUp: true,
		importFile: true
	});
}

function setMenuVisibility() {
	classicThemeMenuVisibility(true);
}
