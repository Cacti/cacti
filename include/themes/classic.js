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

/*
 * Page setup shared by the classic themes, every theme except midwinter.
 *
 * The page header loads this file before the selected theme's main.js. It
 * only declares functions, so it does nothing for a theme that does not call
 * them. Each classic theme still defines themeReady() and setMenuVisibility(),
 * and passes the parts that differ to the helpers below.
 */

/**
 * Sets up a classic theme page with the top tab bar and its drop-down menus.
 *
 * @param {object}         theme              What the theme changes
 * @param {Function}       theme.pageBottom   Returns the markup for the page footer. Default: an empty footer
 * @param {boolean|Array}  theme.graphIds     Give the graph view links ids: true for the usual ids, or the three ids to use
 * @param {boolean}        theme.graphSpans   Wrap the graph view labels in a span
 * @param {Function}       theme.graphMenu    Builds the graph view drop-down instead of classicThemeGraphMenu()
 * @param {Function}       theme.helpMenu     Builds the help drop-down instead of classicThemeHelpMenu()
 * @param {boolean}        theme.loggedInAs   Show the logged in user next to the user menu
 * @param {boolean}        theme.resize       Re-run the window layout once the menus are in place
 * @param {boolean}        theme.stopSlides   Stop a running user menu animation before starting the next
 * @param {boolean}        theme.scrollUp     The footer has a link that scrolls the page back to the top
 * @param {boolean}        theme.importFile   Turn the file import controls into jQuery UI buttons
 *
 * @return {void}
 */
function classicThemeReady(theme) {
	if ($('#cactiPageBottom').length == 0) {
		$(theme.pageBottom ? theme.pageBottom() : '<div id="cactiPageBottom" class="cactiPageBottom"></div>').insertAfter('#cactiContent');
	}

	classicThemeKeepWindowSize();

	// Setup the navigation menu
	setMenuVisibility();

	classicThemeFilters();

	/* clean up the navigation menu */
	$('.cactiConsoleNavigationArea').find('#menu').appendTo($('.cactiConsoleNavigationArea').find('#navigation'));
	$('.cactiConsoleNavigationArea').find('#navigation > table').remove();

	$('.maintabs nav ul li a.lefttab').each( function() {
		const id = $(this).attr('id');

		if (id == 'tab-graphs' && $(this).parent().hasClass('maintabs-has-submenu') == 0 ) {
			$(this).parent().addClass('maintabs-has-submenu');
			(theme.graphMenu || classicThemeGraphMenu)(theme).appendTo('body');
		}
	});

	/* user menu on the right ... */
	if ($('.usertabs').length == 0) {
		if (theme.loggedInAs) {
			$('.loggedInAs').show();
		}

		$('#userDocumentation').remove();
		$('#userCommunity').remove();
		$('.menuHr').remove();
		$('<div class="maintabs usertabs">'
			+'<nav><ul>'
				+'<li><a id="menu-user-help" class="usertabs-submenu" href="#"><i class="ti ti-question-mark"></i></a></li>'
				+'<li class="action-icon-user"><a class="pic" href="#"><i class="ti ti-user"></i></a></li>'
			+'</ul></nav>'
		+'</div>').insertAfter('.maintabs');

		(theme.helpMenu || classicThemeHelpMenu)().appendTo('body');
	}

	ajaxAnchors();

	/* User Menu */
	$('.menuoptions').parent().appendTo('body');

	if (theme.resize) {
		$(window).trigger('resize');
	}

	$('.action-icon-user').rebind('click', function(event) {
		event.preventDefault();

		if ($('.menuoptions').is(':visible') === false) {
			classicThemeSlide($('.submenuoptions'), theme).slideUp(120);
			classicThemeSlide($('.menuoptions'), theme).slideDown(120);
		} else {
			classicThemeSlide($('.menuoptions'), theme).slideUp(120);
		}

		return false;
	});

	if (theme.scrollUp) {
		$('.bottom_scroll_up').rebind('click', function(event) {
			event.preventDefault();
			$('#navigation_right').animate({ scrollLeft:0, scrollTop: 0 }, 1000, 'easeInOutQuart');
		});
	}

	/* Highlight sortable table columns */
	// Cacti tables mark sorted columns with primarySort/secondarySort; tablesorter tables use the fa-sort icons.
	$('.tableHeader th').has('i.fa-sort').add('.tableHeader th.sortable:not(.primarySort, .secondarySort)').removeClass('tableHeaderColumnHover tableHeaderColumnSelected');
	$('.tableHeader th').has('i.fa-sort-up').addClass('tableHeaderColumnSelected');
	$('.tableHeader th').has('i.fa-sort-down').addClass('tableHeaderColumnSelected');
	$('.tableHeader th.primarySort, .tableHeader th.secondarySort').addClass('tableHeaderColumnSelected');
	$('.tableHeader th').has('i.fa-sort').add('.tableHeader th.sortable:not(.primarySort, .secondarySort)').rebind('mouseenter.theme', function() {
			$(this).addClass('tableHeaderColumnHover');
		}).rebind('mouseleave.theme', function() {
			$(this).removeClass('tableHeaderColumnHover');
		});

	classicThemeInputs();

	if (theme.importFile) {
		classicThemeImportFile();
	}

	setNavigationScroll();
}

/**
 * Adds the window resize handler once, and only re-runs the layout on later
 * page loads, because keepWindowSize() binds a new handler on every call.
 *
 * @return {void}
 */
function classicThemeKeepWindowSize() {
	if (keepWindowSize.bound !== true) {
		keepWindowSize.bound = true;
		keepWindowSize();
	} else {
		$(window).trigger('resize');
	}
}

/**
 * Sets up the cacti, raspberry and paw themes: the paw login logo, then the
 * tab bar with the window layout re-run once the menus are in place.
 *
 * @param {object} theme Further options for classicThemeReady()
 *
 * @return {void}
 */
function classicThemePawReady(theme) {
	//login page
	$('.cactiLoginLogo').html("<i class='ti ti-paw'/>").css('font-size', '20px');

	classicThemeReady({resize: true, ...theme});
}

/**
 * Sets up a classic theme page that keeps the plain layout, without the top
 * tab bar, as dark and modern do.
 *
 * @param {Function} layout Sizes or hides the theme's own page elements, right after the body is sized
 *
 * @return {void}
 */
function classicThemePlainReady(layout) {
	$('body').css('height', $(window).height());
	layout();

	classicThemeKeepWindowSize();

	// Setup the navigation menu
	setMenuVisibility();

	classicThemeFilters();

	$('.checkboxgroup').children('br').remove();
	$('.checkboxgroup').controlgroup();

	classicThemeImportFile();

	$('#drp_action').rebind('change.theme', function() {
		if ($(this).val() != '0') {
			$('#submit').button('enable');
		} else {
			$('#submit').button('disable');
		}
	});

	// Only enables #alpha, so a repeated binding after applySkin() is harmless
	$('#graph_type_id').rebind('change.theme', function() {
		switch($(this).val()) {
		case '4':
		case '5':
		case '6':
		case '7':
		case '8':
				$('#alpha').prop('disabled', false);
		}
	});

	setNavigationScroll();
}

/**
 * Adds the search icon to the filter inputs once they are visible, and styles
 * the text inputs.
 *
 * @return {void}
 */
function classicThemeFilters() {
	// Add the search filter icon once the filter inputs are visible
	setTimeout(function() {
		if ($('input[id="filter"]').length > 0 && $('input[id="filter"]').is(':visible') && $('input[id="filter"]').next('i[class="ti ti-search filter"]').length < 1) {
			$('input[id="filter"]').after("<i class='ti ti-search filter'/>").attr('autocomplete', 'off').attr('placeholder', searchFilter).parent('td').css('white-space', 'nowrap');
		}

		if ($('input[id="filterd"]').length > 0 && $('input[id="filterd"]').is(':visible') && $('input[id="filterd"]').next('i[class="ti ti-search filter"]').length < 1) {
			$('input[id="filterd"]').after("<i class='ti ti-search filter'/>").attr('autocomplete', 'off').attr('placeholder', searchFilter).parent('td').css('white-space', 'nowrap');
		}

		if ($('input[id="rfilter"]').length > 0 && $('input[id="rfilter"]').is(':visible') && $('input[id="rfilter"]').next('i[class="ti ti-search filter"]').length < 1 && $('input[id="rfilter"]').closest('.cactiFilterEditTable').length < 1) {
			$('input[id="rfilter"]').after("<i class='ti ti-search filter'/>").attr('autocomplete', 'off').attr('placeholder', searchRFilter).parent('td').css('white-space', 'nowrap');
		}
	}, 0);

	classicThemeInputs();
}

/**
 * Gives the filter and text inputs the jQuery UI widget classes.
 *
 * @return {void}
 */
function classicThemeInputs() {
	$('input#filter, input#rfilter').addClass('ui-state-default ui-corner-all');

	$('input[type="text"], input[type="password"], input[type="checkbox"], textarea').not('image').addClass('ui-state-default ui-corner-all');
}

/**
 * Turns the file import controls into jQuery UI buttons that show the chosen
 * file name.
 *
 * @return {void}
 */
function classicThemeImportFile() {
	// Turn file buttons into jQueryUI buttons
	$('.import_label').button();
	$('.import_button').rebind('change.theme', function() {
		const text = this.value;
		setImportFile(text);
	});
	setImportFile(noFileSelected);

	function setImportFile(fileText) {
		$('.import_text').text(fileText);
	}
}

/**
 * Builds the drop-down of graph views under the Graphs tab.
 *
 * @param {object} theme The options given to classicThemeReady()
 *
 * @return {jQuery} The drop-down, not yet on the page
 */
function classicThemeGraphMenu(theme) {
	const ids = theme.graphIds === true ? ['tab-graphs-tree-view', 'tab-graphs-list-view', 'tab-graphs-pre_view'] : theme.graphIds;
	const views = [['tree', treeView], ['list', listView], ['preview', previewView]];
	let items = '';

	views.forEach(function([action, label], index) {
		items += '<li><a' + (ids ? ' id="' + ids[index] + '"' : '') + ' href="'+urlPath+'graph_view.php?action=' + action + '">'
			+ (theme.graphSpans ? '<span>' + label + '</span>' : label) + '</a></li>';
	});

	return $('<div class="dropdownMenu">'
		+'<ul id="submenu-tab-graphs" class="submenuoptions" style="display:none;">'
			+ items
		+'</ul>'
	+'</div>');
}

/**
 * Builds the help drop-down of the user menu.
 *
 * @return {jQuery} The drop-down, not yet on the page
 */
function classicThemeHelpMenu() {
	return $('<div class="dropdownMenu">'
		+'<ul id="submenu-user-help" class="submenuoptions right" style="display:none;">'
			+'<li><a href="https://www.cacti.net" target="_blank" rel="noopener"><span>'+cactiHome+'</span></a></li>'
			+'<li><a href="https://github.com/cacti" target="_blank" rel="noopener"><span>'+cactiProjectPage+'</span></a></li>'
			+'<li><hr class="menu"></li>'
			+'<li><a href="https://forums.cacti.net/" target="_blank" rel="noopener"><span>'+cactiCommunityForum+'</span></a></li>'
			+'<li><a href="https://github.com/Cacti/documentation/blob/develop/README.md" target="_blank" rel="noopener"><span>'+cactiDocumentation+'</span></a></li>'
			+'<li><hr class="menu"></li>'
			+'<li><a href="https://github.com/Cacti/cacti/issues/new" target="_blank" rel="noopener"><span>'+reportABug+'</span></a></li>'
			+'<li><a href="'+urlPath+'about.php"><span>'+aboutCacti+'</span></a></li>'
		+'</ul>'
	+'</div>');
}

/**
 * Returns a user menu ready to slide, stopping its running animation first
 * when the theme asks for that.
 *
 * @param {jQuery} menu  The menu to slide
 * @param {object} theme The options given to classicThemeReady()
 *
 * @return {jQuery} The menu
 */
function classicThemeSlide(menu, theme) {
	return theme.stopSlides ? menu.stop() : menu;
}

/**
 * Sets the initial state of the console navigation menu and lets each
 * section open and close, keeping the state in session storage.
 *
 * @param {boolean} followSelected Open only the section that holds the current page,
 *                                 rather than the sections stored as open
 *
 * @return {void}
 */
function classicThemeMenuVisibility(followSelected) {
	const storage = Storages.sessionStorage;

	// Initialize the navigation settings
	if (!followSelected) {
		$('#navigation').hide();
	}

	$('li.menuitem').each(function() {
		const id = $(this).attr('id');

		const active = followSelected ? (storage.isSet(id) ? storage.get(id) : null) : storage.get(id);

		if (active != null && active == 'active') {
			$(this).find('ul').attr('aria-hidden', 'false').attr('aria-expanded', 'true').show();
			$(this).next('a').show();
		} else {
			$(this).find('ul').attr('aria-hidden', 'true').attr('aria-expanded', 'false').hide();
			$(this).next('a').hide();
		}

		if (!followSelected) {
			return;
		}

		if ($(this).find('a.selected').length == 0) {
			$(this).find('ul').attr('aria-hidden', 'true').attr('aria-expanded', 'false').hide();
			$(this).next('a').hide();
			storage.set(id, 'collapsed');
		} else {
			$(this).find('ul').attr('aria-hidden', 'false').attr('aria-expanded', 'true').show();
			$(this).next('a').show();
			storage.set(id, 'active');
		}
	});

	if (!followSelected) {
		$('#navigation').show();
	}

	// Function to give life to the Navigation pane
	$('#nav li:has(ul) a.active').rebind('click', function(event) {
		event.preventDefault();

		const id = $(this).closest('.menuitem').attr('id');

		if ($(this).next().is(':visible')) {
			$(this).next('ul').attr('aria-hidden', 'true').attr('aria-expanded', 'false');
			$(this).next().slideUp( { duration: 200, easing: 'swing' } );
			storage.set(id, 'collapsed');
		} else {
			$(this).next('ul').attr('aria-hidden', 'false').attr('aria-expanded', 'true');
			$(this).next().slideToggle( { duration: 200, easing: 'swing' } );
			if ($(this).next().is(':visible')) {
				storage.set(id, 'active');
			} else {
				storage.set(id, 'collapsed');
			}
		}

		$('li.menuitem').not('#'+id).each(function() {
			$(this).find('ul').attr('aria-hidden', 'true').attr('aria-expanded', 'false');
			$(this).find('ul').slideUp( { duration: 200, easing: 'swing' } );
			storage.set($(this).attr('id'), 'collapsed');
		});
	});
}
