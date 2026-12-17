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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/* size the open dropdown to fit its options instead of the (possibly narrower) control */
if (typeof $ !== 'undefined' && $.fn.select2) {
	$.fn.select2.defaults.set('dropdownAutoWidth', true);
}

const MESSAGE_LEVEL_NONE  = 0;
const MESSAGE_LEVEL_INFO  = 1;
const MESSAGE_LEVEL_WARN  = 2;
const MESSAGE_LEVEL_ERROR = 3;
const MESSAGE_LEVEL_CSRF  = 4;
const MESSAGE_LEVEL_MIXED = 5;

var theme;
var myRefresh;
var userMenuTimer;
var userMenuOpenTimer = null;
var graphMenuTimer;
var graphMenuElement = 0;
var pulsating = true;
var pageLoaded = false;
var shiftPressed = false;
var sessionMessage = null;
var sessionMessageOpen = null;
var sessionMessageTimer = null;
var myTitle;
var myHref;
var lastPage = null;
var statePushed = false;
var popFired = false;
var hostInfoHeight = 0;
var marginLeftTree = null;
var marginLeftConsole = null;
var minTreeWidth = null;
var maxTreeWidth = null;
var pageName;
var columnsHidden = 0;
var lastColumnsHidden = {};
var lastWidth = {};
var resizeDelta = 100;
var resizeTime = 0;
var resizeTimeout = false;
var formArray;
var pageWidth = null;
var isHover = false;
var hoverTimer = false;
var previousMainWidth = null;
var previousColumns   = null;

/* include/global_session.php sets this, but the fatal error page does not load it */
var select2SearchRows;
var faIcons = {
	open: {
		icon: '<i class="fas fa-caret-down" aria-hidden="true"></i>'
	},
	close: {
		icon: '<i class="fas fa-times-circle" aria-hidden="true"></i>'
	},
	checkAll: {
		icon: '<i class="fas fa-check" aria-hidden="true"></i>'
	},
	uncheckAll: {
		icon: '<i class="fas fa-ban" aria-hidden="true"></i>'
	},
	flipAll: {
		icon: '<i class="fas fa-undo" aria-hidden="true"></i>'
	},
	collapseAll: {
		icon: '<i class="fas fa-double-angle-down" aria-hidden="true"></i>'
	},
	expandAll: {
		icon: '<i class="fas fa-double-angle-right" aria-hidden="true"></i>'
	},
	collapse: {
		icon: '<i class="fas fa-chevron-down" aria-hidden="true"></i>'
	},
	expand: {
		icon: '<i class="fas fa-chevron-right" aria-hidden="true"></i>'
	}
};

window.paceOptions = {
	ajax: true,
	document: true,
	elements: false,
	minTime: 400,
	startOnPageLoad: false,
	restartOnPushState: false,
	restartOnRequestAfter: 120,
	eventLag: false,
};

window.onbeforeunload = renderLoading;
function renderLoading () {
	Pace.stop();
	Pace.bar.render();
}

var isMobile = {
	Android: function() {
		return navigator.userAgent.match(/Android/i);
	},
	BlackBerry: function() {
		return navigator.userAgent.match(/BlackBerry/i);
	},
	iOS: function() {
		return navigator.userAgent.match(/iPhone|iPad|iPod/i);
	},
	Opera: function() {
		return navigator.userAgent.match(/Opera Mini/i);
	},
	Windows: function() {
		return navigator.userAgent.match(/IEMobile/i);
	},
	any: function() {
		return (isMobile.Android() || isMobile.BlackBerry() || isMobile.iOS() || isMobile.Opera() || isMobile.Windows());
	}
};

/* simple ajax request queueing */
jQuery.ajaxQ = (function(){
	var id = 0, Q = {};

	jQuery(document).ajaxSend(function(e, jqx){
		jqx._id = ++id;
		Q[jqx._id] = jqx;
	});

	jQuery(document).ajaxComplete(function(e, jqx){
		delete Q[jqx._id];
	});

	return {
		abortAll: function(){
		var r = [];
		jQuery.each(Q, function(i, jqx){
			r.push(jqx._id);
			jqx.abort();
		});
		return r;
		}
	};
})();

/* Every same-origin urlencoded POST, including those from plugins, carries its
 * action in the body rather than the URL; see cactiMovePostActionToBody(). */
$.ajaxPrefilter(function(options) {
	var type        = String(options.type || 'GET').toUpperCase();
	var contentType = options.contentType;

	if (type !== 'POST' || typeof options.url !== 'string') {
		return;
	}

	if (contentType !== false && typeof contentType == 'string' && contentType.indexOf('application/x-www-form-urlencoded') !== 0) {
		return;
	}

	try {
		var moved = cactiMovePostActionToBody(options.url, options.data);

		options.url  = moved.url;
		options.data = moved.data;
	} catch (e) {
		// Leave a URL the browser cannot parse to fail as it would have
	}
});

/** basename - this function will return the basename
 *  of the php script called
 *  @args path - the document.url
 *  @args suffix - remove the named suffix from the file */
function basename(path, suffix) {
	var b = path;
	var lastChar = b.charAt(b.length - 1);

	if (lastChar === '/' || lastChar === '\\\\') {
		b = b.slice(0, -1);
	}

	if (b.indexOf('?') > 0) {
		var questionPosition = b.indexOf('?');
		b = b.slice(0, questionPosition);
	}

	b = b.replace(/^.*[\\/\\\\]/g, '');

	if (suffix !== undefined && b.substr(b.length - suffix.length) == suffix) {
		b = b.substr(0, b.length - suffix.length);
	}

	return b;
}

/** getTimestampFromDate - Simple function to convert a MySQL Date
 * to a timestamp */
function getTimestampFromDate(dateStamp) {
	if (typeof dateStamp == 'string' && dateStamp.indexOf(' ') > 0) {
		var dateParts = dateStamp.split(' ');
		var timeParts = dateParts[1].split(':');

		dateParts = dateParts[0].split('-');
		var date = new Date(dateParts[0], parseInt(dateParts[1], 10) - 1, dateParts[2], timeParts[0], timeParts[1]);

		if (!isNaN(date.getTime())) {
			return date.getTime() / 1000;
		}
	}
	return '';
}

/** getGraphFilterTimestamp - Return the start or end of the graph date filter.
 *  The filter shows server time, so the epoch the server printed with the page
 *  is used when it has one. Reading the text in the browser moves the range by
 *  the difference between the browser and server time zones.
 *  @param serverEpoch - the page's graph_start or graph_end
 *  @param dateStamp - the text of the matching date filter
 *  @returns - the Unix timestamp */
function getGraphFilterTimestamp(serverEpoch, dateStamp) {
	if (serverEpoch > 0) {
		return Number(serverEpoch);
	}

	return getTimestampFromDate(dateStamp);
}

/** base64_encode - Simple function to base64 encode a utf-8 string */
function base64_encode(string) {
	return btoa(unescape(encodeURIComponent(string)));
}

/** getQueryString - this function will return the value
 *  of the get request variable defined as input.
 *  @args name - the variable name to return */
function getQueryString(name) {
	var match = RegExp('[?&]' + name + '=([^&]*)').exec(window.location.search);
	return match && decodeURIComponent(match[1].replace(/\+/g, ' '));
}


/** delayKeyup - this function will delay the keyup to
 *  provide debouncing of input strokes on the keyboard
 *  this preventing your backend server from becoming overloaded
 *  usage: $("#yourid").delayKeyup(function(){ console.log('do something'); }, 500);
 *  @args name - the variable name to return */
$.fn.delayKeyup = function(callback, ms){
	var timer = 0;
	$(this).keyup(function(){
		clearTimeout (timer);
		timer = setTimeout(callback, ms);
	});
	return $(this);
};

/** rebind - Shorthand for off(events).on(events, ...) to cleanly re-attach
 * an event handler, optionally for a delegated selector. */
$.fn.rebind = function(events) {
	// A string second argument is always a delegated selector (jQuery never
	// treats a string as handler data), including the .on(map, selector) overload.
	if (typeof arguments[1] === 'string') {
		this.off(events, arguments[1]);
	} else {
		this.off(events);
	}

	return this.on.apply(this, arguments);
};

/** bindFirst - Function ensures that the event is found at the top
 * of the event stack. */
$.fn.bindFirst = function(which, handler) {
	var $el = $(this);
	$el.off(which, handler);
	$el.on(which, handler);

	var events = $._data($el[0]).events;
	var registered = events[which];
	registered.unshift(registered.pop());

	events[which] = registered;
};

/** replaceOptions - function replaces the options in a select dropdown */
$.fn.replaceOptions = function(options, selected) {
	var self, $option;

	this.empty();
	self = this;

	$.each(options, function(index, option) {
		if (selected == option.value) {
			$option = $('<option></option>')
			.attr('value', option.value)
			.prop('selected', true)
			.text(option.text);
		} else {
			$option = $('<option></option>')
			.attr('value', option.value)
			.text(option.text);
		}
		self.append($option);
	});
};

/** textWidth - This function will return the natural width of a string
 *  without any wrapping. */
$.fn.textWidth = function(text){
	var org = $(this);
	var html = $('<span style="display:none;white-space:nowrap;position:absolute;width:auto;left:-9999px">' + (text || org.text()) + '</span>');
	if (!text) {
		html.css('font-family', org.css('font-family'));
		html.css('font-weight', org.css('font-weight'));
		html.css('font-size',   org.css('font-size'));
		html.css('padding',     org.css('padding'));
		html.css('margin',      org.css('margin'));
	}
	$('body').append(html);
	var width = html.width();
	html.remove();
	return width;
};

/** textBoxWidth - This function will return the natural width of a string
 *  without any wrapping. */
$.fn.textBoxWidth = function() {
	var org = $(this);
	if (org.val()) {
		var text = encodeURIComponent(org.val());
	} else {
		var text = encodeURIComponent(org.text());
	}

	var html = $('<span style="display:none;white-space:nowrap;position:absolute;width:auto;left:-9999px">' + text + '</span>');
	html.css('font-family', org.css('font-family'));
	html.css('font-weight', org.css('font-weight'));
	html.css('font-size',   org.css('font-size'));
	html.css('padding',     org.css('padding'));
	html.css('margin',      org.css('margin'));
	$('body').append(html);
	var width = html.width();
	html.remove();
	return width;
};

/** classes - This function will return an array of all
 *  classes of an element */
$.fn.classes = function(callback) {
	var classes = [];
	$.each(this, function(i, v) {
		var splitClassName = v.className.split(/\s+/);
		for (var j in splitClassName) {
			var className = splitClassName[j];
			if (-1 === classes.indexOf(className)) {
				classes.push(className);
			}
		}
	});
	if ('function' == typeof callback) {
		for (var i in classes) {
			callback(classes[i]);
		}
	}
	return classes;
};

/** These three functions will set the cursor into
 *  a textbox or textarea and optionally select characters */
$.fn.setCursorPosition = function(position) {
	if (this.length == 0) return this;
	return this.setSelection(position, position);
};

$.fn.selectRange = function(start, end) {
	if(!end) end = start;
	return this.each(function() {
		if (this.setSelectionRange) {
			this.focus();
			this.setSelectionRange(start, end);
		} else if (this.createTextRange) {
			var range = this.createTextRange();
			range.collapse(true);
			range.moveEnd('character', end);
			range.moveStart('character', start);
			range.select();
		}
	});

	//return this;
};

$.fn.focusEnd = function() {
	this.setCursorPosition($(this).val().length);
	return this;
};

$.fn.getObjectDetails = function() {
	var coords = {};

	coords.width  = $(this).outerWidth();
	coords.height = $(this).outerHeight();
	coords.left = 0;
	coords.top  = 0;

	$(this).parentsUntil('body').each(function(){
		coords.left += $(this).position().left;
		coords.top  += $(this).position().top;
	});

	return coords;
};

$.fn.serializeForm = function() {
	var arrayData, objectData;
	arrayData = this.serializeArray();
	formID = $(this).attr('id');
	arrayData = arrayData.concat(
		$('#'+formID+' input[type=checkbox]:not(:checked)').map(function() {
			return {"name": this.name, "value": $(this).is(':checked') ? 'on':''}
		}).get());

	objectData = {};

	$.each(arrayData, function() {
		var value;

		if (this.value != null) {
			value = this.value;
		} else {
			value = '';
		}

		if (objectData[this.name] != null) {
			if (!objectData[this.name].push) {
				objectData[this.name] = [objectData[this.name]];
			}

			objectData[this.name].push(value);
		} else {
			objectData[this.name] = value;
		}
	});

	return objectData;
};

$.fn.serializeObject = function() {
	var arrayData, objectData, formID;
	arrayData = this.serializeArray();
	formID = $(this).attr('id');

	objectData = {};

	$.each(arrayData, function() {
		var value;

		if (this.value != null) {
			value = this.value;
		} else {
			value = '';
		}

		if (objectData[this.name] != null) {
			if (!objectData[this.name].push) {
				objectData[this.name] = [objectData[this.name]];
			}

			objectData[this.name].push(value);
		} else {
			objectData[this.name] = value;
		}
	});

	return objectData;
};

// Borrowed from mustache.js
function escapeString(string) {
	var entityMap = {
		'<': '&lt;',
		'>': '&gt;',
		'"': '&quot;',
		"'": '&#39;',
		'`': '&#x60;'
	};

	return String(string).replace(/[<>"'`]/g, function fromEntityMap (s) {
		return entityMap[s];
	});
}

// Reverses escapeString()/html_escape() so a value that was already HTML-escaped
// server-side isn't escaped a second time by a renderer (e.g. Select2's escapeMarkup)
// that expects to receive raw text.
function decodeHtmlEntities(string) {
	var el = document.createElement('textarea');
	el.innerHTML = string;

	return el.value;
}

// Plugin to apply numeric format for tablesorter
$.tablesorter.addParser({
	id: 'numberFormat',
	is: function(s) {
		return /^[0-9]?[0-9,\.]*$/.test(s);
	},
	format: function(s) {
		return $.tablesorter.formatFloat(s.replace(/,/g, ''));
	},
	type: 'numeric'
});

/** Mini jquery plugin to determine if an element has a scrollbar present */
(function($) {
    $.fn.hasScrollBar = function() {
        return this.get(0).scrollHeight > this.outerHeight();
    };
})(jQuery);

/** Mini jquery plugin to create a bind to show/hide events */
(function ($) {
	$.each(['show', 'hide'], function (i, ev) {
		var el = $.fn[ev];
		$.fn[ev] = function () {
			this.trigger(ev);
			return el.apply(this, arguments);
		};
	});
})(jQuery);

// Helper function to get text dimensions
(function($) {
	$.textMetrics = function(el) {
		var h = 0, w = 0;

		var div = document.createElement('div');
		document.body.appendChild(div);
		$(div).css({
			position: 'absolute',
			left: -1000,
			top: -1000,
			display: 'none'
		});

		$(div).html($(el).html());

		var styles = ['font-size','font-style', 'font-weight', 'font-family','line-height', 'text-transform', 'letter-spacing'];

		$(styles).each(function() {
			var s = this.toString();
			$(div).css(s, $(el).css(s));
		});

		var h = $(div).outerHeight();
		var w = $(div).outerWidth();

		$(div).remove();

		var ret = {
			height: h,
			width: w
		};

		return ret;
	}
})(jQuery);

// helper function which selects row range when shift key is pressed during click
function updateCheckboxes(checkboxes, clicked_element) {
	var prev_checkbox = clicked_element.closest('table').find('[data-prev-check]:checkbox');

	if (!prev_checkbox.length) {
		return;
	}

	var check = prev_checkbox.attr('data-prev-check') == 'true';
	var start = checkboxes.index(prev_checkbox);
	var stop = checkboxes.index(clicked_element);
	var i = Math.min(start, stop);
	var j = Math.max(start, stop);

	for (var k = i; k <= j; k++) {
		var tr = $(checkboxes[k]).prop('checked', check).closest('tr');
		if (check) {
			tr.addClass('selected');
		} else {
			tr.removeClass('selected');
		}
	}
}

/** applySelectorVisibility - This function set's the initial visibility
 *  of graphs for creation. Is will scan the against preset variables
 *  taking action as required to enable or disable rows. */
function applySelectorVisibilityAndActions() {
	// Change for accessibility
	$('input[type="radio"]').rebind('click', function() {
		if ($(this).is(':checked')) {
			$(this).attr('aria-checked', 'true');
		} else {
			$(this).attr('aria-checked', 'false');
		}
	});

	// Apply disabled/enabled status first for Graph Templates
	$('tr[id^="gt_line"]').each(function(data) {
		var id = $(this).attr('id');
		var search = id.substr(7);
		if ($.inArray(search, gt_created_graphs) >= 0) {
			$(this).addClass('disabled_row');
			$(this).find(':checkbox').prop('disabled', true);
		}
	});

	// Create Actions for Rows
	$('tr[id^="gt_line"].selectable:not(.disabled_row)').rebind('click', function(event) {
		selectUpdateRow(event, $(this));
	});

	// Create Actions for Rows
	$('tr[id^="line"].selectable').filter(':not(.disabled_row)').rebind('click', function(event) {
		selectUpdateRow(event, $(this));
	});
}

function disableSelection() {
	$('tr.selectable').css('-webkit-user-select','none');
	$('tr.selectable').css('-moz-user-select','none');
	$('tr.selectable').css('-ms-user-select','none');
	$('tr.selectable').css('-o-user-select','none');
	$('tr.selectable').css('user-select','none');
}

function enableSelection() {
	$('tr.selectable').css('-webkit-user-select','');
	$('tr.selectable').css('-moz-user-select','');
	$('tr.selectable').css('-ms-user-select','');
	$('tr.selectable').css('-o-user-select','');
	$('tr.selectable').css('user-select','');
}

/** selectUpdateRow - Highlight a selectable row combined with checkbox
 *  @arg event - The click event to support multiple selections
 *  @arg element - The jQuery selected object */
function selectUpdateRow(event, element) {
	var checkboxes = element.closest('table').find('input[type=checkbox]:not(:disabled)');

	if (event.shiftKey) {
		updateCheckboxes(checkboxes, element.find(':checkbox'));
	} else {
		element.toggleClass('selected');
		if (element.hasClass('selected')) {
			element.find(':checkbox').prop('checked', true).attr('aria-checked', 'true').attr('data-prev-check', 'true');
		} else {
			element.find(':checkbox').prop('checked', false).removeAttr('aria-checked').removeAttr('data-prev-check');
		}
	}

	if (element.closest('table').find(':checked').length) {
		disableSelection();
	} else {
		enableSelection();
	}
}

/** dqUpdateDeps - When a user changes the Graph dropdown for a data query
 *  we have to check to see if those graphs are already created.
 *  @arg snmp_query_id - The snmp query id the is current */
function dqUpdateDeps(snmp_query_id) {
	$('tr[id^="dqline'+snmp_query_id+'_"]').addClass('selectable').removeClass('disabled_row').find(':checkbox').prop('disabled', false);

	var snmp_query_graph_id = $('#sgg_'+snmp_query_id).val();
	var removeSelectAll = false;

	// Check if select all is clicked
	var allChecked = $('#all_'+snmp_query_id).is(':checked');

	// Next for Data Queries
	$('tr[id^="dqline'+snmp_query_id+'_"]').each(function(data) {
		var id = $(this).attr('id');
		var pieces = id.split('_');
		var dq = pieces[0].substr(6);
		var hash = pieces[1];

		if ($.inArray(hash, created_graphs[snmp_query_graph_id]) >= 0) {
			if ($(this).hasClass('selected')) {
				removeSelectAll = true;
			}

			$(this).addClass('disabled_row').removeClass('selected').removeClass('selectable');
			$(this).find(':checkbox').prop('disabled', true).prop('checked', false);
		} else {
			removeSelectAll = true;
		}
	});

	if (allChecked && removeSelectAll) {
		$('#all_'+snmp_query_id).prop('checked', false);
	}

	$('tr[id^="dqline'+snmp_query_id+'_"]').not('.disabled_row').rebind('click', function(event) {
		selectUpdateRow(event, $(this));
	});
}

/** selectAll - This function will select all non-disabled rows
 *  @arg attrib - The Graph Type either graph template, or data query */
function selectAll(attrib, checked) {
	if (attrib == 'chk') {
		if (checked == true) {
			$('tr[id^="line"]:not(.disabled_row)').each(function(data) {
				$(this).addClass('selected');
				$(this).find(':checkbox').prop('checked', true).attr('aria-checked', 'true').attr('data-prev-check', 'true');
			});
			disableSelection();
		} else {
			$('tr[id^="line"]:not(.disabled_row)').each(function(data) {
				$(this).removeClass('selected');
				$(this).find(':checkbox').prop('checked', false).removeAttr('aria-checked').removeAttr('data-prev-check');
			});
		}
	} else if (attrib == 'sg') {
		if (checked == true) {
			$('tr[id^="gt_line"]:not(.disabled_row)').each(function(data) {
				$(this).addClass('selected');
				$(this).find(':checkbox').prop('checked', true).attr('aria-checked', 'true').attr('data-prev-check', 'true');
			});
			disableSelection();
		} else {
			$('tr[id^="gt_line"]:not(.disabled_row)').each(function(data) {
				$(this).removeClass('selected');
				$(this).find(':checkbox').prop('checked', false).removeAttr('aria-checked').removeAttr('data-prev-check');
			});
		}
	} else if (attrib.startsWith('sg_', 0)) {
		var attribSplit = attrib.split('_');
		var dq   = attribSplit[1];

		if (checked == true) {
			$('tr[id^="dqline'+dq+'\_"]:not(.disabled_row)').each(function(data) {
				$(this).addClass('selected');
				$(this).find(':checkbox').prop('checked', true).attr('aria-checked', 'true').attr('data-prev-check', 'true');
			});
			disableSelection();
		} else {
			$('tr[id^="dqline'+dq+'\_"]:not(.disabled_row)').each(function(data) {
				$(this).removeClass('selected');
				$(this).find(':checkbox').prop('checked', false).removeAttr('aria-checked').removeAttr('data-prev-check');
			});
		}
	} else {
		if (checked == true) {
			$('tr[id^="line_'+attrib+'"]:not(.disabled_row)').each(function(data) {
				$(this).addClass('selected');
				$(this).find(':checkbox').prop('checked', true).attr('aria-checked', 'true').attr('data-prev-check', 'true');
			});
			disableSelection();
		} else {
			$('tr[id^="line_'+attrib+'"]:not(.disabled_row)').each(function(data) {
				$(this).removeClass('selected');
				$(this).find(':checkbox').prop('checked', false).removeAttr('aria-checked').removeAttr('data-prev-check');
			});
		}
	}
}

/* graph filtering */
function applyTimespanFilterChange() {
	var href;

	href  = '?header=false&predefined_timespan=' + $('#predefined_timespan').val();
	href += '&predefined_timeshift=' + $('#predefined_timeshift').val();

	loadPageNoHeader(href);
}

/** cactiReturnTo - This function simply returns to the previous page
 *  @args href - the previous page */
function cactiReturnTo(href) {
	if (typeof href == 'string') {
		href = href + (href.indexOf('?') > 0 ? '&':'?') + 'header=false';
		loadPageNoHeader(href);
	} else {
		href = document.location.href;
		href = href + (href.indexOf('?') > 0 ? '&':'?') + 'header=false';
		loadPageNoHeader(href);
	}
}

function handleTableNav() {
	$('.navBarNavigationNext, .navBarNavigationCenter, .navBarNavigationPrevious, .navBarNavigationNone').find('a').each(function() {
		$(this).on('click', function(event) {
			var data_url = $(this).data('url');
			var returnTo = $(this).data('return');

			event.preventDefault();

			if (typeof url_graph === 'function') {
				var url_add = url_graph('');
			} else {
				var url_add = '';
			}

			if (data_url) {
				if (returnTo) {
					$.get(data_url+url_add+'&header=false', function(data) {
						$('#' + returnTo).html(data);
						applySkin();
					});
				} else {
					document.location = data_url + url_add;
				}
			}
		});
	});

	/* the requested page was past the last one, load the last page instead */
	$('a.navBarNavigationRestore').first().trigger('click');

	$('.tableSubHeaderCheckbox > input[type="checkbox"]').on('click', function() {
		var prefix = $(this).data('prefix');
		selectAll(prefix, $(this).is(':checked'));
	});

	$('.selectAllRealms').on('click', function() {
		selectAllRealms($(this).is(':checked'));
	});

	$('.cactiReturnTo').on('click', function() {
		var url = $(this).data('url');
		cactiReturnTo(url);
	});

	$('.cactiPostAction').off('click.cactiPostAction').on('click.cactiPostAction', function(event) {
		event.preventDefault();
		cactiPostActionClick(this);
	});
}

/** setupSelectmenuScrollClose - Close open select menus when their scroll
 *  container moves so the detached menu cannot remain over unrelated fields. */
function setupSelectmenuScrollClose() {
	$('.cactiConsoleContentArea, .cactiGraphContentArea, .cactiGraphContentAreaPreview, .cactiTreeNavigationArea')
		.add(window)
		.rebind('scroll.cactiSelectmenu', function() {
			if (!$('.ui-selectmenu-open').length) {
				return;
			}

			$('select').each(function() {
				if ($(this).selectmenu('instance') !== undefined) {
					$(this).selectmenu('close');
				}
			});
		});
}

/** Add one search icon per filter input. A filter inside a collapsed or hidden
 *  parent still gets its icon, which shows and hides with the input. Only an
 *  input that is itself hidden is left without an icon. */
function addFilterSearchIcons() {
	$('input[id="filter"], input[id="filterd"], input[id="rfilter"]').each(function() {
		const input = $(this);

		input.attr('autocomplete', 'off').attr('placeholder', this.id === 'rfilter' ? searchRFilter : searchFilter);

		if (this.type === 'hidden' || input.css('display') === 'none') {
			return;
		}

		if (input.next('i.fa-search.filter').length === 0) {
			input.after($('<i>').addClass('fa fa-search filter'));
			input.parent('td').css('white-space', 'nowrap');
		}
	});
}

/** applySkin - This function re-asserts all javascript behavior to a page
 *  that can't be set using a live attribute 'on()' */
function applySkin() {
	labelVisibleGraphActions();

	// Support callback nonces
	if (typeof cactiNonce !== 'undefined') {
		$.ajaxSetup({
			nonce: cactiNonce
		});
	}

	pageName = basename($(location).attr('pathname'));

	$('#messageContainer').remove();

	if (!theme || theme == 'classic') {
		theme = 'classic';

		// debounce submits
		$('form').on('submit', function() {
			$('input[type="submit"], button[type="submit"]').not('.import, .export').prop('disabled', true);
		});
	} else {
		$('input[type="submit"], input[type="button"], button').button();

		// Handle re-index changes
		$('fieldset.reindex_methods').buttonset();

		// debounce submits
		$('form').on('submit', function() {
			$('input[type="submit"], button[type="submit"]').not('.import, .export').button('disable');
		});
	}

	setGraphTabs();

	setupSortable();

	setupBreadcrumbs();

	applyTableSizing();

	setupPageTimeout();

	CsrfMagic.end();

	setupSpecialKeys();

	setupCollapsible();

	ajaxAnchors();

	applySelectorVisibilityAndActions();

	handleTableNav();

	$('.helpPage').rebind('click', function(event) {
		event.stopPropagation();
		getCactiHelp($(this).attr('data-page'));
	});

	// show and hide the value of a masked field
	$('.formUnmask').rebind('click', function() {
		const show = $(this).attr('aria-pressed') !== 'true';

		$(document.getElementById($(this).attr('aria-controls'))).attr('type', show ? 'text' : 'password');
		$(this).attr('aria-pressed', show ? 'true' : 'false').find('i').toggleClass('fa-eye', !show).toggleClass('fa-eye-slash', show);
	});

	if (typeof themeReady == 'function') {
		themeReady();
	}

	setupSelectmenuScrollClose();

	makeFiltersResponsive();

	setupResponsiveMenuAndTabs();

	setupButtonStyle();

	// Debug message actions
	$('table.debug tr:nth-child(1)').rebind('click', function() {
		if ($(this).parent().find('table').is(':visible')) {
			$(this).parent().find('table').slideUp('fast');
		} else {
			$(this).parent().find('table').slideDown('fast');
		}
	});

	$('.cactiTableCopy').rebind('click', function(event) {
		event.preventDefault();
		event.stopPropagation();
		var containerId =  $(this).attr('id');
		copyToClipboard(containerId);
	});

	$('i, a, th, img, input, label, select, button, .drillDown, .checkboxSlider')
	.tooltip({
		close: true
	})
	.on('focus', function() {
		if ($(this).tooltip('instance')) {
			$(this).tooltip('close');
		}
	})
	.on('click', function() {
		if ($(this).tooltip('instance')) {
			$(this).tooltip('close');
		}
	});

	$(document).tooltip({
		items: 'div.cactiTooltipHint, span.cactiTooltipHint, .checkboxSlider',
		content: function() {
			var element = $(this);

			if (element.is('div')) {
				var text = DOMPurify.sanitize($(this).find('span').html());
			} else if (element.is('span') || element.is('a')) {
				var text = DOMPurify.sanitize($(this).prop('title'));
			}

			return text;
		}
	});

	$(document).on('keyup keydown', function(event) {
		shiftPressed = event.shiftKey;
	});

	$('#main').css('display', 'table');

	var showPage = $('#main').map(function(i, el) {
		var dfd = $.Deferred();
		$(el).show(function() {
			dfd.resolve();
		});

		return dfd;
	});

	// applySkin() runs on every ajax page load, so bind the resize handler once
	if (keepWindowSize.bound !== true) {
		keepWindowSize.bound = true;
		keepWindowSize();
	} else {
		$(window).trigger('resize');
	}

	displayMessages();

	renderLanguages();

	/* applySkin() runs more than once per page view (initial load, then again
	 * after every AJAX load/filter apply); tear down any select2 widget still
	 * attached before the blocks below re-initialize, instead of relying only
	 * on the :not(.select2-hidden-accessible) guards to skip them, so a widget
	 * can never end up duplicated. */
	$('.select2-hidden-accessible').each(function() {
		if ($(this).data('select2')) {
			$(this).select2('destroy');
		}
	});

	$('select.select2:not(.select2-hidden-accessible)').each(function() {
		var options = {
			minimumResultsForSearch: select2SearchRows
		};

		if ($(this).closest('.ui-dialog').length) {
			options.dropdownParent = $(this).closest('.ui-dialog');
		}

		$(this).select2(options);
	});

	$('select.select2-nosearch:not(.select2-hidden-accessible)').each(function() {
		if ($(this).closest('.ui-dialog').length) {
			var dropdownParent = $(this).closest('.ui-dialog');

			$(this).select2({
				minimumResultsForSearch: Infinity,
				dropdownParent: dropdownParent
			});
		} else {
			$(this).select2({
				minimumResultsForSearch: Infinity
			});
		}
	});

	$('select.select2-tags:not(.select2-hidden-accessible)').each(function() {
		if ($(this).closest('.ui-dialog').length) {
			var dropdownParent = $(this).closest('.ui-dialog');

			$(this).select2({
				tags: true,
				dropdownParent: dropdownParent
			});
		} else {
			$(this).select2({
				tags: true
			});
		}
	});

	$('select.select2-multi:not(.select2-hidden-accessible)').each(function() {
		var options = {
			minimumResultsForSearch: select2SearchRows
		};

		if ($(this).closest('.ui-dialog').length) {
			options.dropdownParent = $(this).closest('.ui-dialog');
		}

		$(this).select2(options);
	});

	/* multi-select that reports "N selected"/"All selected" instead of one chip per option */
	/* select2 normally puts a multi-select's type-to-filter box inside the control itself,
	 * which grows its height and shoves the surrounding form down when opened. Build adapters
	 * that instead search from the floating dropdown panel (how single-selects behave) and
	 * drop the inline box entirely, so the control stays a fixed height whether open or closed */
	var multiCountDropdownAdapter, multiCountSelectionAdapter;
	if ($.fn.select2 && $.fn.select2.amd) {
		/* string-form require() resolves synchronously; the array form defers via
		 * setTimeout, which would leave these undefined when the init loop below runs */
		var s2amd            = $.fn.select2.amd;
		var Utils            = s2amd.require('select2/utils');
		var Dropdown         = s2amd.require('select2/dropdown');
		var DropdownSearch   = s2amd.require('select2/dropdown/search');
		var MinResults       = s2amd.require('select2/dropdown/minimumResultsForSearch');
		var AttachBody       = s2amd.require('select2/dropdown/attachBody');
		var MultipleSelection = s2amd.require('select2/selection/multiple');
		var EventRelay       = s2amd.require('select2/selection/eventRelay');

		multiCountDropdownAdapter = Utils.Decorate(
			Utils.Decorate(
				Utils.Decorate(Dropdown, DropdownSearch),
				MinResults
			),
			AttachBody
		);

		multiCountSelectionAdapter = Utils.Decorate(MultipleSelection, EventRelay);
	}

	$('select.select2-multi-count:not(.select2-hidden-accessible)').each(function() {
		var $select    = $(this);
		var allText    = $select.data('select-all-text') || 'All Selected';
		var countText  = $select.data('select-count-text') || 'Selected';
		var allValue   = $select.data('select-all-value');
		var zeroValue  = $select.data('select-zero-value');
		var zeroText   = $select.data('select-zero-text');

		var options = {
			/* without this select2 defaults width to 'resolve', which sizes the control
			 * (and thus the body-attached dropdown) to the native multi-select's wide
			 * content box instead of the rendered summary label */
			width: 'auto',
			minimumResultsForSearch: select2SearchRows,
			closeOnSelect: false,
			/* checkbox-styled option rows, closer to the old jquery-multiselect look;
			 * the checked mark itself is drawn from [aria-selected] via CSS */
			templateResult: function(state) {
				if (!state.id) {
					return state.text;
				}

				return $('<span class="select2-checkbox-option">').text(state.text);
			}
		};

		if (multiCountDropdownAdapter && multiCountSelectionAdapter) {
			options.dropdownAdapter  = multiCountDropdownAdapter;
			options.selectionAdapter = multiCountSelectionAdapter;
		}

		if ($select.closest('.ui-dialog').length) {
			options.dropdownParent = $select.closest('.ui-dialog');
		}

		$select.select2(options);

		function updateSelect2CountLabel() {
			var selected = $select.val() || [];
			var rendered = $select.next('.select2-container').find('.select2-selection__rendered');
			/* own span instead of bare text, so it can be centered independently of
			 * whatever else (e.g. select2's inline search box) shares this container */
			var label    = $('<span class="select2-count-label">');

			if (selected.length == 0 || (allValue !== undefined && $.inArray(String(allValue), selected) > -1)) {
				label.text(allText);
			} else if (zeroValue !== undefined && zeroText !== undefined && selected.length == 1 && selected[0] === String(zeroValue)) {
				label.text(zeroText);
			} else {
				label.text(selected.length + ' ' + countText);
			}

			rendered.empty().append(label);
		}

		$select.on('select2:select select2:unselect change', updateSelect2CountLabel);

		updateSelect2CountLabel();
	});

	$('select.select2-multi-tags:not(.select2-hidden-accessible)').each(function() {
		if ($(this).closest('.ui-dialog').length) {
			var dropdownParent = $(this).closest('.ui-dialog');

			$(this).select2({
				tags: true,
				dropdownParent: dropdownParent
			});
		} else {
			$(this).select2({
				tags: true
			});
		}
	});

	/* ajax-backed lookup select: replaces the legacy per-field jQuery UI autocomplete
	 * widget form_callback() prints inline, for fields opted into it (see
	 * form_callback()'s $class parameter) */
	$('select.select2-callback:not(.select2-hidden-accessible)').each(function() {
		var $select     = $(this);
		var action      = $select.data('action');
		var requestVars = $select.data('variables');
		var changeFunc  = $select.data('callback');

		var options = {
			dropdownParent: $select.closest('.ui-dialog').length ? $select.closest('.ui-dialog') : document.body,
			minimumInputLength: 0,
			ajax: {
				type: 'post',
				dataType: 'json',
				delay: 250,
				cache: false,
				url: function(params) {
					var url = pageName + '?action=' + encodeURIComponent(action);

					if (requestVars) {
						$.each(requestVars.split(','), function(index, field) {
							if ($('#' + field).length) {
								url += '&' + encodeURIComponent(field) + '=' + encodeURIComponent($('#' + field).val());
							}
						});
					}

					if (params.term !== undefined && params.term != '') {
						url += '&term=' + encodeURIComponent(params.term);
					}

					return url + '&page=' + encodeURIComponent(params.page || 1);
				},
				data: function() {
					// These callback endpoints are regular Cacti actions guarded by the same
					// CSRF check as any other POST - the nonce configured above is the CSP
					// nonce, not the CSRF token, so it must be sent separately here.
					return { __csrf_magic: csrfMagicToken };
				},
				processResults: function(data) {
					return {
						results: $.map(data, function(item) {
							// item.label is already HTML-escaped server-side (html_escape() in the
							// callback producers, e.g. lib/auth.php); Select2's default
							// templateResult/templateSelection escapes 'text' again via escapeMarkup,
							// so decode it once here first to avoid double-escaping (e.g. '&amp;'
							// becoming '&amp;amp;').
							return { id: item.id, text: decodeHtmlEntities(item.label) };
						})
					};
				}
			}
		};

		$select.select2(options);

		if (changeFunc) {
			/* namespaced + unbound-before-rebound: applySkin() destroys/recreates this
			 * select2 widget on every AJAX filter reload, but that destroy doesn't remove
			 * a plain jQuery listener bound to the underlying <select> itself, so without
			 * this the handler would accumulate and fire the callback multiple times */
			$select.rebind('select2:select.select2Callback', function() {
				executeFunctionByName(changeFunc.replace('(', '').replace(')', ''), window);
			});
		}
	});

	/* legacy jQuery UI selectmenu widget catch-all is superseded by select2 below; every plain
	 * <select> not already handled above (or explicitly excluded) becomes a select2 */
	$('select').not('#user_language').not('#i18n_default_language').not('.multiselect').not('.colordropdown')
		.not('.select2').not('.select2-nosearch').not('.select2-tags').not('.select2-multi').not('.select2-multi-tags').not('.select2-multi-count').not('.select2-callback')
		.not('.select2-hidden-accessible')
		.each(function() {
		var $this = $(this);

		/* a plugin may have already deliberately widget-ified this element with
		 * jQuery UI selectmenu itself; don't layer select2 on top of that too */
		if ($this.selectmenu('instance')) {
			return;
		}

		var options = {
			width: 'auto',
			minimumResultsForSearch: select2SearchRows
		};

		if ($this.closest('.ui-dialog').length) {
			options.dropdownParent = $this.closest('.ui-dialog');
		}

		$this.select2(options);
	});

	/* graph_template_id's '-1' option means "All Graphs & Templates"; picking it clears
	 * every other selection and picking anything else clears '-1' */
	var graphTemplateValueAtOpen = null;

	$('#graph_template_id.select2-multi-count').off('select2:select.graphTemplateSentinel select2:unselect.graphTemplateSentinel select2:open.graphTemplateSentinel select2:close.graphTemplateSentinel')
		.on('select2:open.graphTemplateSentinel', function(event) {
		graphTemplateValueAtOpen = ($(this).val() || []).join(',');
	}).on('select2:select.graphTemplateSentinel', function(event) {
		var $this    = $(this);
		var instance = $this.data('select2');

		if (!instance) {
			return;
		}

		/* unselect through select2's own event bus (not just the underlying <option>s)
		 * so the open dropdown's checkboxes redraw along with the selection - a plain
		 * .prop('selected', ...) + change only updates the "N Selected" summary label */
		if (event.params.data.id == '-1') {
			$this.find('option:selected').not('[value="-1"]').each(function() {
				instance.trigger('unselect', { data: { id: this.value, text: this.text, element: this } });
			});
		} else {
			var $allOption = $this.find('option[value="-1"]:selected');

			if ($allOption.length) {
				instance.trigger('unselect', { data: { id: '-1', text: $allOption.text(), element: $allOption[0] } });
			}
		}

		/* belt-and-suspenders: force the open dropdown's checkboxes to match the
		 * current selection right now, rather than trusting internal event-ordering
		 * between the data and results adapters to have already redrawn them */
		if (instance.results && instance.results.setClasses) {
			instance.results.setClasses();
		}
	}).on('select2:unselect.graphTemplateSentinel', function(event) {
		var $this      = $(this);
		var instance   = $this.data('select2');
		var $allOption = $this.find('option[value="-1"]');

		if (instance && $allOption.length && $this.find('option:selected').length == 0) {
			instance.trigger('select', { data: { id: '-1', text: $allOption.text(), element: $allOption[0] } });
		}

		if (instance && instance.results && instance.results.setClasses) {
			instance.results.setClasses();
		}
	}).on('select2:close.graphTemplateSentinel', function(event) {
		var currentValue = ($(this).val() || []).join(',');

		/* only reload if the selection actually changed while open - just opening
		 * and closing without picking anything shouldn't refresh the page */
		if (currentValue !== graphTemplateValueAtOpen) {
			/* List view has its own reload that preserves site_id/location/rows; Preview and Tree use applyGraphFilter */
			var reload = ($('#action').val() === 'list' && typeof applyFilter === 'function') ? applyFilter : applyGraphFilter;

			/* defer past select2's own close teardown so the reload isn't torn down with it */
			setTimeout(reload, 0);
		}
	});
}

function renderLanguages() {
	/* themeReady() no longer widget-ifies every select first, so init this
	 * directly instead of relying on an existing selectmenu instance to destroy */
	if ($('select#user_language').languageselect('instance') === undefined) {
		$('select#user_language').languageselect({
			width: '220',
			change: function() {
				var name  = $(this).attr('id');
				var value = $(this).val();
				var page  = basename(location.pathname);
				if (page == 'auth_profile.php') {
					$.post('auth_profile.php?tab='+currentTab+'&action=update_data', {
						__csrf_magic: csrfMagicToken,
						name: name,
						value: value
						}, function() {
						if (name == 'selected_theme' || name == 'user_language') {
							document.location = 'auth_profile.php?action=edit';
						}
					});
				}
			}
		}).languageselect('menuWidget').addClass('ui-menu-icons customicons');
	}

	if ($('select#i18n_default_language').languageselect('instance') === undefined) {
		$('select#i18n_default_language').languageselect({
			width: '220'
		}).languageselect('menuWidget').addClass('ui-menu-icons customicons');
	}

	$('#user_language-menu').css('max-height', '200px');
	$('#i18n_default_language-menu').css('max-height', '200px');
}

function setupButtonStyle() {
	if ($('input#submit').length) {
		$('input#submit').addClass('ui-state-active');
	} else if ($('input#return').length) {
		$('input#return').addClass('ui-state-active');
	}

	if ($('input#refresh').length) {
		$('input#refresh').addClass('ui-state-active');
	}

	if ($('input#go').length) {
		$('input#go').addClass('ui-state-active');
	}
}

function raiseMessage(title, header, detail, level) {
	var origErrorReasonTitle    = errorReasonTitle;
	var origErrorOnPage         = errorOnPage;
	var origMixedReasonTitle    = mixedReasonTitle;
	var origMixedOnPage         = mixedOnPage;
	var origSessionMessageTitle = sessionMessageTitle;
	var origSessionMessageSave  = sessionMessageSave;
	var origSessionMessage      = sessionMessage;

	/* a new message, as none may be pending, the pending one is put back below */
	sessionMessage = { message: detail, level: level };

	if (level == MESSAGE_LEVEL_ERROR) {
		errorReasonTitle  = title;
		errorOnPage       = header;
	} else if (level == MESSAGE_LEVEL_MIXED) {
		mixedOnPage       = header;
		mixedReasonTitle  = title;
	} else {
		sessionMessageTitle = title;
		sessionMessageSave  = header;
	}

	displayMessages();

	if (level == MESSAGE_LEVEL_ERROR) {
		errorReasonTitle  = origErrorReasonTitle;
		errorOnPage       = origErrorOnPage;
	} else if (level == MESSAGE_LEVEL_MIXED) {
		mixedOnPage      = origMixedOnPage;
		mixedReasonTitle = origMixedReasonTitle;
	} else {
		sessionMessageTitle = origSessionMessageTitle;
		sessionMessageSave  = origSessionMessageSave;
	}

	sessionMessage = origSessionMessage;
}

function displayMessages() {
	var error   = false;
	var title   = '';
	var header  = '';

	if (typeof sessionMessageTimer == 'function' || sessionMessageTimer !== null) {
		clearInterval(sessionMessageTimer);
	}

	if (sessionMessage == null) {
		return;
	}

	if (typeof sessionMessage.level != 'undefined') {
		if (sessionMessage.level == MESSAGE_LEVEL_ERROR) {
			title = errorReasonTitle;
			header = errorOnPage;
			var sessionMessageButtons = {
				'Ok': {
					text: sessionMessageOk,
					id: 'btnSessionMessageOk',
					click: function() {
						$(this).dialog('close');
					}
				}
			};

			sessionMessageOpen = {};
		} else if (sessionMessage.level == MESSAGE_LEVEL_MIXED) {
			title  = mixedReasonTitle;
			header = mixedOnPage;
			var sessionMessageButtons = {
				'Ok': {
					text: sessionMessageOk,
					id: 'btnSessionMessageOk',
					click: function() {
						$(this).dialog('close');
					}
				}
			};

			sessionMessageOpen = {};
		} else if (sessionMessage.level == MESSAGE_LEVEL_CSRF) {
			var href = document.location.href;
			href = href + (href.indexOf('?') > 0 ? '&':'?') + 'csrf_timeout=true';
			document.location = href;
			return false;
		} else {
			title = sessionMessageTitle;
			header = sessionMessageSave;
			var sessionMessageButtons = {
				'Pause': {
					text: sessionMessagePause,
					id: 'btnSessionMessagePause',
					click: function() {
						if (sessionMessageTimer != null) {
							clearInterval(sessionMessageTimer);
							sessionMessageTimer = null;
						}
						$('#btnSessionMessagePause').remove();
						$('#btnSessionMessageOk').empty().append($('<span>').addClass('ui-button-text').text(decodeHtmlEntities(sessionMessageOk)));
					}
				},
				'Ok': {
					text: sessionMessageOk,
					id: 'btnSessionMessageOk',
					click: function() {
						$(this).dialog('close');
						$('#messageContainer').remove();
						clearInterval(sessionMessageTimer);
					}
				}
			};

			sessionMessageOpen = function() {
				sessionMessageCountdown(5000);
			}
		}

		/* sanitize at the sink and insert as a node, so the message is not parsed a second time */
		$('#messageContainer').remove();
		// Keep the scroll area below floated dialog headers so device rows can use its full width.
		var messageDialog = $('<div>').attr('id', 'messageContainer')
			.css({clear: 'both', overflow: 'auto', overflowWrap: 'anywhere'}).hide()
			.append($('<h4>').html(DOMPurify.sanitize(header)))
			.append($('<p>').html(' ' + DOMPurify.sanitize(sessionMessage.message)))
			.appendTo('body');

		function messageDialogSize() {
			var width = $(window).width();

			return {
				width: width > 600 ? 600 : width - 50,
				maxHeight: Math.min(600, $(window).height() - 20)
			};
		}

		function fitMessageDialog() {
			messageDialog.dialog('option', messageDialogSize());
		}

		messageDialog.dialog($.extend(messageDialogSize(), {
			open: sessionMessageOpen,
			draggable: true,
			resizable: false,
			height: 'auto',
			title: title,
			buttons: sessionMessageButtons
		}));

		messageDialog.dialog('widget').addClass('cactiSessionMessageDialog');
		$(window).on('resize', fitMessageDialog);
		messageDialog.one('dialogclose remove', function() {
			$(window).off('resize', fitMessageDialog);
		});

		if (document.location.href.indexOf('csrf_timeout') >= 0) {
			window.history.replaceState(window.history.state, '', stripCsrfTimeoutMarker(document.location.href));
		}

		/* The csrf_timeout marker is a one-shot signal to raise the warning. Strip
		 * it from any cached navigation target so the graph filter (myHref) and the
		 * tree/page auto-refresh (refreshPage) do not request the warning again. */
		myHref = stripCsrfTimeoutMarker(myHref);

		if (typeof window.refreshPage != 'undefined') {
			window.refreshPage = stripCsrfTimeoutMarker(window.refreshPage);
		}

		sessionMessage = null;
	}
}

function sessionMessageCountdown(time) {
	var sessionMessageTimeLeft = (time / 1000);

	$('#btnSessionMessageOk').empty().append($('<span>').addClass('ui-button-text').text(decodeHtmlEntities(sessionMessageOk) + ' (' + sessionMessageTimeLeft + ')'));

	sessionMessageTimer = setInterval(function() {
		sessionMessageTimeLeft--;

		$('#btnSessionMessageOk').empty().append($('<span>').addClass('ui-button-text').text(decodeHtmlEntities(sessionMessageOk) + ' (' + sessionMessageTimeLeft + ')'));

		if (sessionMessageTimeLeft <= 0) {
			clearInterval(sessionMessageTimer);
			$('#messageContainer').dialog('close');
			$('#messageContainer').remove();
		}
	}, 1000);
}

function markFilterTDs(child, filterNum) {
	trNum = 0;

	$('#'+child).find('tr').each(function() {
		tdNum = 0;
		$(this).find('td').each(function() {
			$(this).attr('id', 'fn'+filterNum+'tr'+trNum+'td'+tdNum);
			tdNum++;
		});
		trNum++;
	});
}

function makeFiltersResponsive() {
	storage = Storages.localStorage;

	filterNum = 0;

	if ($('div.cactiTableButton').closest('.cactiTable').not('#dqdebug').find('.filterTable').length) {
		$('div.cactiTableButton').closest('.cactiTable').not('#dqdebug').each(function() {
			if ($(this).find('.filterTable').length) {
				filterHeader = $(this).closest('.cactiTable');
				id     = filterHeader.attr('id');
				child  = id+'_child';
				filterContents = $('#'+child);

				filterHeader.find('.cactiTableTitle, .cactiTableButton').css('cursor', 'pointer');

				if (pageHasHidableColumnsAndProfile()) {
					if (filterHeader.find('.cactiSwitchConstraints').length == 0) {
						if (hScroll) {
							$('#main, .cactiConsoleContentArea').css({ 'overflow-x': 'auto' });
							filterHeader.find('div.cactiTableButton').append('<span class="cactiSwitchConstraintWrapper"><a title="'+tableConstraints+'" class="linkOverDark cactiSwitchConstraints" href="#"><i id="overflow" class="fa fa-compress"></i></a></span>');
						} else {
							$('#main, .cactiConsoleContentArea').css({ 'overflow-x': 'hidden' });
							filterHeader.find('div.cactiTableButton').append('<span class="cactiSwitchConstraintWrapper"><a title="'+tableConstraints+'" class="linkOverDark cactiSwitchConstraints" href="#"><i id="overflow" class="fa fa-expand"></i></a></span>');
						}

						$('.cactiSwitchConstraints').rebind('click', function(event) {
							event.preventDefault();
							event.stopPropagation();

							hScroll = !hScroll;

							$.post(urlPath + 'auth_profile.php?tab=general&action=update_data', {
								__csrf_magic: csrfMagicToken,
								name: 'enable_hscroll',
								value: hScroll ? 'on':''
								}, function() {
								if (hScroll) {
									$('#main, .cactiConsoleContentArea').css({ 'overflow-x': 'auto' });
									$('#overflow').removeClass('fa-expand').addClass('fa-compress');

									resetTables();
								} else {
									$('#main, .cactiConsoleContentArea').css({ 'overflow-x': 'hidden' });
									$('#overflow').removeClass('fa-compress').addClass('fa-expand');

									tuneTables();
								}

							});
						});
					}
				}

				if (filterHeader.find('div.cactiTableButton').find('.cactiFilterAdd').length) {
					markFilterTDs(child, filterNum);

					$('.cactiFilterAdd').tooltip();
				}

				if (filterContents.find('#export').length) {
					title = $('#export').attr('value');
					filterHeader.find('div.cactiTableButton').append('<span title="'+title+'" style="display:none;" class="cactiFilterExport"><i class="fa fa-arrow-down"></i></span>');

					$('.cactiFilterExport').rebind('click', function(event) {
						event.stopPropagation();
						$('#export').trigger('click');
					}).tooltip();
				}

				if (filterContents.find('#import').length) {
					title = $('#import').attr('value');
					filterHeader.find('div.cactiTableButton').append('<span title="'+title+'" style="display:none;" class="cactiFilterImport"><i class="fa fa-arrow-up"></i></span>');

					$('.cactiFilterImport').rebind('click', function(event) {
						event.stopPropagation();
						$('#import').trigger('click');
					}).tooltip();
				}

				if (filterContents.find('#clear').length) {
					if (filterHeader.find('.cactiFilterClear').length == 0) {
						filterHeader.find('div.cactiTableButton').append('<span title="'+clearFilterTitle+'" style="display:none;" class="cactiFilterClear"><i class="fa fa-trash-alt"></i></span>');
					}

					$('.cactiFilterClear').rebind('click', function(event) {
						event.stopPropagation();
						$('#clear').trigger('click');
					}).tooltip();
				}

				toggleFilterAndIcon(id, child, true);

				filterHeader.find('.cactiTableTitle, .cactiTableButton').rebind('click', function() {
					id     = $(this).closest('.cactiTable').attr('id');
					child  = id+'_child';
					toggleFilterAndIcon(id, child, false);
				});

				if (storage.isSet('filterVisibility')) {
					state = storage.get('filterVisibility');
				} else {
					state = 'visible';
				}

				if (state == 'hidden') {
					if (filterHeader.find('.cactiFilterState').length == 0) {
						filterHeader.find('div.cactiTableButton').append('<span class="cactiFilterState"><i class="fa fa-angle-double-down"></i></span>');
					}
				} else {
					if (filterHeader.find('.cactiFilterState').length == 0) {
						filterHeader.find('div.cactiTableButton').append('<span class="cactiFilterState"><i class="fa fa-angle-double-up"></i></span>');
					}
				}

				if (typeof showHideFilter != 'undefined') {
					$('.cactiFilterState').attr('title', showHideFilter).tooltip();
				}

				filterNum++;
			}
		});
	} else if ($('#dqdebug').length) {
		$('#dqdebug').find('div.cactiTableButton').each(function() {
			if ($(this).find('a').length) {
				anchors = $('div.cactiTableButton').find('a');
				anchors.each(function(){
					$(this).attr('title', $(this).text());
				});
				anchors.not('.cactiTableCopy').addClass('fa fa-trash-alt');
				anchors.filter('.cactiTableCopy').addClass('fa fa-copy');
				anchors.tooltip().text('');
			}
		});
	}

	if ($('#form_graph_view').length) {
		$('#form_graph_view').find('input, select').not('#date1, #date2').on('click', function() {
			closeDateFilters();
		});
	}
}

function toggleFilterAndIcon(id, child, initial) {
	storage = Storages.localStorage;

	if (storage.isSet('filterVisibility')) {
		state = storage.get('filterVisibility');
	} else {
		state = 'visible';
	}

	if (initial) {
		if (state == 'hidden') {
			$('#'+child).hide();
			$('#'+id).find('.cactiFilterClear, .cactiFilterImport, .cactiFilterExport').show();
		}
	} else if ($('#'+child).is(':visible')) {
		$('#'+child).hide();
		$('#'+id).find('.cactiFilterClear, .cactiFilterImport, .cactiFilterExport').show();
		$('.cactiFilterState').find('i').removeClass('fa-angle-double-up').addClass('fa-angle-double-down');
		storage.set('filterVisibility', 'hidden');
	} else {
		$('#'+child).show();
		$('#'+id).find('.cactiFilterClear, .cactiFilterImport, .cactiFilterExport').hide();
		$('.cactiFilterState').find('i').removeClass('fa-angle-double-down').addClass('fa-angle-double-up');
		storage.set('filterVisibility', 'visible');
	}

	$(window).trigger('resize');
}

function setGraphTabs() {
	page = window.location.href;

	if (page.indexOf('graph_view.php') >= 0) {
		$('.lefttab').removeClass('selected');
		$('#tab-graphs').addClass('selected');

		if (page.indexOf('action=tree') > 0) {
			$('#preview, #listview, #treeview').removeClass('selected').prop('aria-selected', false);
			$('#treeview').addClass('selected').prop('aria-selected', true);
		} else if (page.indexOf('action=list') > 0) {
			$('#preview, #listview, #treeview').removeClass('selected').prop('aria-selected', false);
			$('#listview').addClass('selected').prop('aria-selected', true);
		} else if (page.indexOf('action=preview') > 0) {
			$('#preview, #listview, #treeview').removeClass('selected').prop('aria-selected', false);
			$('#preview').addClass('selected').prop('aria-selected', true);
		}

		/* update menu selection */
		if (theme == 'classic') {
			$('.righttab').each(function() {
				if ($(this).hasClass('selected')) {
					if ($(this).find('img').length) {
						imageSRC = $(this).find('img').attr('src');
						if (imageSRC.indexOf('_down') < 0) {
							imageSRC = imageSRC.replace('.gif', '_down.gif');
							$(this).find('img').attr('src', imageSRC);
						}
					}
				} else {
					if ($(this).find('img').length) {
						imageSRC = $(this).find('img').attr('src');
						if (imageSRC.indexOf('_down') >= 0) {
							imageSRC = imageSRC.replace('_down.gif', '.gif');
							$(this).find('img').attr('src', imageSRC);
						}
					}
				}
			});
		}
	}
}

function setupResponsiveMenuAndTabs() {
	$('.maintabs a.lefttab, .dropdownMenu a, .menuoptions a, #gtabs a.righttab').not('[href^="http"], [href^="https"], [href^="#"], [target="_blank"]').rebind('click', function(event) {
		page = basename($(this).attr('href'));

		if (page == 'logout.php' || page == 'auth_changepassword.php') {
			return;
		} else if (page == 'index.php' && $(this).attr('href').indexOf('login') >= 0) {
			return;
		} else {
			event.preventDefault();
		}

		if ($('#navigation').length) {
			var hasNavigation = true;
		} else {
			var hasNavigation = false;
		}

		if (hasNavigation && ($(this).hasClass('selected') || (pageName == page && pageName != 'graph_view.php') && pageName != 'link.php')) {
			handleUserMenu(true);
		} else {
			var id   = $(this).attr('id');
			var href = $(this).attr('href');

			loadTopTab(href, id, false);
		}
	});

	$(window).on('orientationchange, fullscreenchange', function() {
		responsiveUI('force');
	});
}

function getMenuState() {
	var storage = Storages.localStorage;

	if (storage.isSet('menuState_' + pageName)) {
		state = storage.get('menuState_' + pageName);

		return state;
	} else {
		return 'visible';
	}
}

/** formFieldMaxWidth - The widest a text field can be in the value column of a
 *  form.  It leaves room for the padding of the form cell, which some themes
 *  widen, and for the padding and border of the field itself. */
function formFieldMaxWidth($field, $column) {
	var $cell    = $field.closest('.formData');
	var maxField = $column.prop('clientWidth') - ($cell.length ? $cell.outerWidth() - $cell.width() : 0);

	if ($field.css('box-sizing') != 'border-box') {
		maxField -= $field.outerWidth() - $field.width();
	}

	return maxField;
}

function responsiveUI(event) {
	var tree = false;

	if (event != 'force') {
	    if (new Date() - resizeTime < resizeDelta) {
			var myEvent = event;
			setTimeout(function() {
				responsiveUI(myEvent);
			}, resizeDelta);

			return false;
		} else {
			resizeTimeout = false;
		}
	}

	if ($('.cactiTreeNavigationArea').length > 0) {
		tree = true;
	} else {
		tree = false;
	}

	handleUserMenu(false);

	var mainWidth = getMainWidth();

	/* change textbox and textarea widths */
	$('input[type="text"], textarea').each(function() {
		if ($(this).attr('type') == 'text') {
			var offset = 20;
		} else {
			var offset = 5;
		}

		if (mainWidth != 100) {
			if ($(this).width() > mainWidth) {
				$(this).css('max-width', (mainWidth - offset)+'px');
			} else {
				$(this).css('max-width', '');
			}

			if ($(this).width() > mainWidth) {
				$(this).css('max-width', (mainWidth - offset)+'px');
			}

			var $column  = $(this).parents('.formColumnRight');
			var maxField = formFieldMaxWidth($(this), $column);

			if ($column.is(":visible") && $(this).width() > maxField) {
				$(this).css('max-width', maxField+'px');
			} else {
				$(this).css('max-width', '');
			}
		}
	});

	$('.filterTable').each(function() {
		tuneFilter($(this), mainWidth);
	});

	tuneTables();
}

function getMainWidth() {
	// Subtract 15px for the scroll bar
	if ($('#navigation').length && $('#navigation').is(':visible')) {
		var mainWidth = $('body').outerWidth() - $('#navigation').width() - 15;
	} else {
		var mainWidth = $('body').outerWidth() - 15;
	}

	return mainWidth;
}

function getCactiHelp(cactiPage) {
	var url = urlPath + 'help.php?page=' + cactiPage;

	$.getJSON(url, function(data) {
		if (data.status == 'Success') {
			window.open(data.location, '_blank');
		} else if (data.message) {
			raiseMessage(data.title, '', data.message, MESSAGE_LEVEL_WARN);
		}
	});
}

function responsiveResizeGraphs(initialize) {
	var mainWidth = getMainWidth() - 30;
	var myColumns = $('#columns').val();
	var isThumb   = $('#thumbnails').is(':checked');

	if ($('.tableRowGraph:first').length) {
		var graphRow = $('.tableRowGraph:first').width();
	} else {
		var graphRow = 0;
	}

	if ($('.graphDrillDown:first').length) {
		var drillDown = $('.graphDrillDown:first').outerWidth() + 15;
	} else {
		var drillDown = 0;
	}

	if (myColumns == null) {
		myColumns = 1;
	}

	if (mainWidth < graphRow) {
		graphRow = mainWidth - drillDown;
	} else if (graphRow == 0) {
		graphRow = mainWidth;
	}

	// Dont resize if nothing changed
	if (typeof initialize == 'undefined' && (previousMainWidth == null || (previousMainWidth == mainWidth && previousColumns == myColumns))) {
		previousMainWidth = mainWidth;
		return true;
	}

	var myWidth = parseInt((graphRow - (drillDown * myColumns)) / myColumns);

	$('.graphimage').each(function() {
		var graph_id = $(this).attr('graph_id');

		if (!(graph_id > 0)) {
			graph_id = $(this).attr('id').replace('wrapper_','');
			graph_id = $(this).attr('id').replace('graph_','');
		}

		var rra_id = $(this).attr('rra_id');
		var type   = $(this).attr('graph_type');

		var original_cwidth  = $('#wrapper_'+graph_id).attr('graph_width');
		var original_cheight = $('#wrapper_'+graph_id).attr('graph_height');

		/* original image attributes */
		var image_width   = $(this).attr('image_width');
		var image_height  = $(this).attr('image_height');
		var canvas_top    = $(this).attr('canvas_top');
		var canvas_left   = $(this).attr('canvas_left');
		var canvas_width  = $(this).attr('canvas_width');
		var canvas_height = $(this).attr('canvas_height');

		var remove_whcss = false;
		var ratio = myWidth / image_width;

		/* optimize display and set correct ratio if image is full size */
		if (image_width * original_cwidth / canvas_width < myWidth) {
			remove_whcss = true;
			ratio = original_cwidth / canvas_width;
		}

		// Dont change the size if the differential is small
		if (ratio > .97 && ratio < 1.03) {
			ratio = 1;
		}

		var new_image_width       = parseInt(image_width * ratio)
		var new_image_height      = parseInt(image_height * ratio)
		var new_canvas_width      = parseInt(canvas_width  * ratio);
		var new_canvas_height     = parseInt(canvas_height * ratio);
		var new_canvas_graph_top  = parseInt(canvas_top  * ratio);
		var new_canvas_graph_left = parseInt(canvas_left * ratio);

		$(this).attr('graph_width', new_canvas_width);
		$(this).attr('graph_height', new_canvas_height);
		$(this).attr('graph_top', new_canvas_graph_top);
		$(this).attr('graph_left', new_canvas_graph_left);

		if (!remove_whcss || type == 'svg+xml') {
			$(this).css('width', new_image_width);
			$(this).css('height', new_image_height);
		} else {
			$(this).css('width', '');
			$(this).css('height', '');
			// Reserve the image size while a replacement PNG is decoding.
			// Removing these attributes can collapse the row and clamp its scroll container.
			$(this).attr('width', image_width);
			$(this).attr('height', image_height);
		}
	});

	previousMainWidth = mainWidth;
	previousColumns   = myColumns;

	if ($('.cactiTreeNavigationArea').length) {
		resizeTreePanel();
	}
}

function resizeTreePanel() {
	if (theme != 'classic') {
		var docHeight      = $(window).outerHeight();
		var navWidth       = $('.cactiTreeNavigationArea').width();
		var searchHeight   = $('.cactiTreeSearch').outerHeight();
		var pageHeadHeight = $('.cactiPageHead').outerHeight();
		var breadCrHeight  = $('.breadCrumbBar').outerHeight();
		var pageBottomHeight = $('.cactiPageBottom').outerHeight();
		//console.log('----------------------');

		var jsTreeHeight  = Math.max.apply(Math, $('#jstree').children(':visible').map(function() {
			return $(this).outerHeight();
		}).get());

		var treeAreaHeight = docHeight - pageHeadHeight - breadCrHeight - searchHeight - pageBottomHeight;
		//console.log('docHeight:' + docHeight);
		//console.log('searchHeight:' + searchHeight);
		//console.log('pageHeadHeight:' + pageHeadHeight);
		//console.log('pageBottomHeight:' + pageBottomHeight);
		//console.log('breadCrHeight:' + breadCrHeight);
		//console.log('jsTreeHeight:' + jsTreeHeight);
		//console.log('treeAreaHeight:' + treeAreaHeight);

		$('#jstree').height(jsTreeHeight + 30);
		$('.cactiTreeNavigationArea').height(treeAreaHeight+searchHeight);

		// a page can carry the tree area without a tree; there is no width to fit then
		if ($('#jstree').length === 0) {
			return;
		}

		var treeLeft = $('#jstree').offset().left;
		var visWidth = Math.max.apply(Math, $('#jstree').find('.jstree-anchor:visible').map(function() {
			return this.getBoundingClientRect().right - treeLeft;
		}).get());

		if (visWidth < 0) {
			$('.cactiTreeNavigationArea').css('width', 0);
			$('.cactiGraphContentArea').css('margin-left', 0);
			$('.cactiTreeNavigationArea').css('overflow-x', '');
		} else if (visWidth < minTreeWidth) {
			$('.cactiTreeNavigationArea').css('width', minTreeWidth);
			$('.cactiGraphContentArea').css('margin-left', minTreeWidth+5);
			$('.cactiTreeNavigationArea').css('overflow-x', '');
		} else if (visWidth > maxTreeWidth) {
			$('.cactiTreeNavigationArea').css('width', maxTreeWidth);
			$('.cactiGraphContentArea').css('margin-left', maxTreeWidth+5);
			$('.cactiTreeNavigationArea').css('overflow-x', 'auto');
		} else if (visWidth > navWidth) {
			$('.cactiTreeNavigationArea').css('width', visWidth);
			$('.cactiGraphContentArea').css('margin-left', visWidth+5);
			$('.cactiTreeNavigationArea').css('overflow-x', 'auto');
		} else {
			$('.cactiTreeNavigationArea').css('width', visWidth);
			$('.cactiGraphContentArea').css('margin-left', visWidth+5);
			$('.cactiTreeNavigationArea').css('overflow-x', '');
		}
	}

	var navWidth = $('#navigation').width();
	$('#searcher').css('width', getTreeSearchWidth(navWidth));
}

function getTreeSearchWidth(navWidth) {
	return Math.max(navWidth-70, 40);
}

function countHiddenCols(object) {
	var hidden = 0;

	$(object).find('th').each(function() {
		if ($(this).css('display') == 'none') {
			hidden++;
		}
	});

	return hidden;
}

function tuneTables() {
	var mainWidth = getMainWidth();

	$('.cactiTable').each(function() {
		$(this).find('th:first-child').each(function() {
			var object = $(this).closest('.cactiTable');

			tuneTable(object, mainWidth);
		});
	});
}

function pageHasHidableColumnsAndProfile() {
	if (typeof userSettings != 'undefined' && userSettings && $(document).find('th').length) {
		return true;
	}

	return false;
}

function resetTables() {
	$('.cactiTable').each(function() {
		$(this).find('th:first-child').each(function() {
			var object = $(this).closest('.cactiTable');

			resetTable(object);
		});
	});
}

function resetTable(object) {
	var id = $(object).attr('id');
	var column = 1;
	$(object).find('th').each(function() {
		$('#'+id+' th:nth-child('+column+')').show();
		$('#'+id+' td:nth-child('+column+')').show();
		column++;
	});
}

function tuneTable(object, width) {
	var rows           = $(object).find('tr').length;
	var tableWidth     = $(object).width();
	var totalCols      = $(object).find('th').length;
	var reducedWidth   = 0;
	var columnsHidden  = countHiddenCols(object);
	var visibleColumns = totalCols - columnsHidden;
	var id             = $(object).attr('id');

	if (rows > 101) return false;

	// Enable horizontal scroll bar
	if (hScroll) {
		$('#main, .cactiConsoleContentArea').css({ 'overflow-x': 'visible' });

		return false;
	} else {
		$('#main, .cactiConsoleContentArea').css({ 'overflow-x': 'hidden' });
	}

	// We have to both show and hide columns that fit.
	// So, always find the size of the page columns.
	var calculatedColumns = [];
	var calculatedWidth   = 0;
	var allSeenWidth      = 0;
	var calculatedPadding = 15;
	var tableChanged      = false;
	var stopExpand        = false;
	var debug             = false;

	var tableHeaders = $(object).find('th');
	var tableCheckBox = $(tableHeaders).each(function() {
		if ($(this).index() == tableHeaders.length) {
			calculatedColumns.addClass('noHide');
		}
	});

	// Traverse the table and look for columns to hide from left to right
	$($(object).find('th').get()).each(function() {
		var isLastCheckBox = $(this).hasClass('tableSubHeaderCheckbox') && $(this).index() == tableHeaders.length - 1;
		var columnWidth = $.textMetrics(this).width;

		// Get the width of columns that can not be hidden
		if ($(this).hasClass('noHide') || isLastCheckBox) {
			calculatedColumns.push($(this).index());
			calculatedWidth += columnWidth + calculatedPadding;
		}

		if ($(this).is(':visible')) {
			allSeenWidth += columnWidth + calculatedPadding;
		}
	});

	if (debug) {
		console.log(
			'allSeenWidth:'     + Math.round(allSeenWidth, 1) +
			', calulatedWidth:'  + Math.round(calculatedWidth, 1) +
			', tableWidth:' + Math.round(tableWidth, 1) +
			', width:'  + Math.round(width, 1)
		);
	}

	if (width < tableWidth) {
		$($(object).find('th').get()).each(function() {
			// Now traverse the available columns for hiding
			// and See which need to be hidden
			if (!calculatedColumns.includes($(this).index())) {
				var columnWidth = $.textMetrics(this).width + calculatedPadding;
				var name = $(this).find('div.sortinfo').attr('sort-column');

				if (debug) {
					console.log(
						'ColIndex:' + $(this).index() +
						', ColWidth:' + Math.round(columnWidth, 1) +
						', TotalWidth:' + Math.round(calculatedWidth, 1) +
						', PageWidth:' + Math.round(width, 1)
					);
				}

				if (width < calculatedWidth) {
					$(this).hide();
					tableChanged = true;
				} else {
					calculatedColumns.push($(this).index());
					calculatedWidth += columnWidth + calculatedPadding;
				}
			}
		});

		if (tableChanged) {
			$($(object).find('td').each(function() {
				if (!calculatedColumns.includes($(this).index())) {
					$(this).hide();
				}
			}));
		}
	}

	tableChanged = false;

	if (allSeenWidth < width) {
		// Since we can show hidden columns now, let's go
		// in reverse until we run out of space
		$($(object).find('th').get()).each(function() {
			if (!calculatedColumns.includes($(this).index())) {
				if ($(this).is(':hidden') && stopExpand == false) {
					var columnWidth = $.textMetrics(this).width + calculatedPadding;
					var name = $(this).find('div.sortinfo').attr('sort-column');

					if (allSeenWidth + columnWidth < tableWidth) {
						$(this).show();

						var newTableWidth = $(object).width();

						if (debug) {
							console.log(
								'Reverse ColIndex:' + $(this).index() +
								', columnWidth:' + Math.round(columnWidth, 1) +
								', allSeenWidth:' + Math.round(allSeenWidth, 1) +
								', width:' + Math.round(width, 1) +
								', newTableWidth:' + Math.round(newTableWidth, 1)
							);
						}

						if (newTableWidth > width) {
							$(this).hide();
							stopExpand = true;
						} else {
							calculatedColumns.push($(this).index());
							tableChanged = true;
						}
					}
				}
			}
		});

		if (tableChanged) {
			$($(object).find('td').each(function() {
				if (calculatedColumns.includes($(this).index())) {
					$(this).show();
				}
			}));
		}
	}
}

function tuneFilter(object, width) {
	if ($(object).find('#timespan').length && $(object).find('#timespan').is(':visible')) {
		var timespan = true;

		var timeShiftWidth = $(object).find('.shiftArrow').closest('td').width();
		var dateWidth      = $(object).find('#date1').closest('td').width() + $(object).find('#date1').closest('td').prev('td').width();
		var clearWidth     = $('#tsclear').width();
		var refreshWidth   = $('#tsrefresh').width();
	} else {
		var timespan = false;

		var clearWidth     = $(object).find('#clear').width();
		var saveWidth      = $(object).find('#save').width();
		var exportWidth    = $(object).find('#export').width();
		var importWidth    = $(object).find('#import').width();
	}

	var minTds = 2;
	var visTds = $(object).find('td:visible').length;

	if ($(object).find('input[type="button"]').length) {
		minTds++;
	}

	if ($(object).width() > width) {
		if (!timespan) {
			$($(object).find('td').get().reverse()).each(function() {
				if ($(this).find('input[type="button"]').length == 0) {
					if ($(this).is(':visible')) {
						$(this).hide();
						visTds--;

						if ($(this).closest('td').prev().find('input, select').length == 0) {
							$(this).closest('td').prev().hide();
							visTds--;
						}
					}

					if ($(object).width() < width) {
						return false;
					}

					if (visTds <= minTds) {
						return false;
					}
				}
			});

			if ($(object).width() > width) {
				if (saveWidth > 0) {
					$('#save').hide();
				}
			}

			if ($(object).width() > width) {
				if (exportWidth > 0) {
					$('#export').hide();
				}
			}

			if ($(object).width() > width) {
				if (importWidth > 0) {
					$('#import').hide();
				}
			}

			if ($(object).width() > width) {
				if (clearWidth > 0) {
					$('#clear').hide();
				}
			}
		} else {
			$('#date1').closest('td').hide().prev('td').hide();
			$('#date2').closest('td').hide().prev('td').hide();

			if ($(object).width() > width) {
				$('.shiftArrow').closest('td').hide();
			}

			if ($(object).width() > width) {
				$('#tsclear').hide();
			}

			if ($(object).width() > width) {
				$('#tsrefresh').hide();
			}
		}
	} else {
		if (!timespan) {
			if ($(object).width() + clearWidth < width) {
				$('#clear').show();
			}

			if ($(object).width() + importWidth < width) {
				$('#import').show();
			}

			if ($(object).width() + exportWidth < width) {
				$('#export').show();
			}

			if ($(object).width() + saveWidth < width) {
				$('#save').show();
			}

			if ($(object).width() < width) {
				$(object).find('td').each(function() {
					if ($(this).find('input[type="button"]').length == 0) {
						if (!$(this).is(':visible')) {
							showWidth = $(this).width();
							if ($(this).next('td').find('input, select').length > 0) {
								showWidth += $(this).next('td').width();
							}

							if ($(object).width() + showWidth < width) {
								$(this).show();
								if ($(this).next('td').find('input, select').length > 0) {
									$(this).next('td').show();
								}
							} else {
								return false;
							}
						}
					}
				});
			}
		} else {
			if ($(object).width() + refreshWidth < width) {
				$('#tsrefresh').show();
			}

			if ($(object).width() + clearWidth < width) {
				$('#tsclear').show();
			}

			if ($(object).width() + timeShiftWidth < width) {
				$('.shiftArrow').closest('td').show();
			}

			if ($(object).width() + (2 * dateWidth) < width) {
				$('#date1').closest('td').show().prev('td').show();
				$('#date2').closest('td').show().prev('td').show();
			}
		}
	}
}

function handleUserMenu(toggle) {
	var windowWidth = $(window).width();
	var savedState  = getMenuState();
	var curState    = $('#navigation').is(':visible') ? 'visible':'hidden';

	//console.log('handle called, curState:'+curState+', savedState:'+savedState+', Toggle:'+toggle);
	if ($('#navigation').length) {
		if (theme != 'classic') {
			if (curState == 'visible' && toggle) {
				menuHide(true);
			} else if (curState == 'hidden' && toggle) {
				menuShow();
			} else if (savedState == 'visible') {
				if (windowWidth < 640) {
					menuHide(false);
				} else {
					menuShow();
				}
			} else {
				menuHide(false);
			}
		} else if (windowWidth < 640) {
			menuHide(true);
		} else if (savedState == 'visible') {
			menuShow();
		} else {
			menuHide();
		}
	}
}

function menuHide(store) {
	var storage = Storages.localStorage;

	var myClass = '';
    var curMargin = parseInt($('#navigation_right').css('margin-left'));

	if ($('.cactiTreeNavigationArea').length) {
		myClass = '.cactiTreeNavigationArea';

		if (curMargin > 0) {
			marginLeftTree = curMargin;
			$('.cactiTreeNavigationArea').css('width', curMargin);
		}
	} else if ($('.cactiConsoleNavigationArea').length) {
		myClass = '.cactiConsoleNavigationArea';

		if (curMargin > 0) {
			marginLeftConsole = curMargin;
		}
	}

	$('#navigation_right').animate({'margin-left': '0px'}, 20);

	if (myClass != '') {
		$(myClass).hide('slide', {direction: 'left'}, 20, function() {
			responsiveResizeGraphs();
		});
	}

	$('#navigation').hide();

	if (myClass == '.cactiTreeNavigationArea' || pageName == 'graph_view.php') {
		responsiveResizeGraphs();
	}

	if (store) {
		storage.set('menuState_' + page, 'hidden');
	}
}

function menuShow() {
	var storage = Storages.localStorage;
	var myClass = '';

	if ($('.cactiTreeNavigationArea').length) {
		if (marginLeftTree == null) {
			marginLeftTree = minTreeWidth;
		}

		var treeWidth = $('.cactiTreeNavigationArea').width();

		myClass = '.cactiTreeNavigationArea';

		if (marginLeftTree > treeWidth) {
			$('#navigation_right').animate({'margin-left': marginLeftTree}, 20);
			$('.cactiTreeNavigationArea').css('width', marginLeftTree);
		}
	} else if ($('.cactiConsoleNavigationArea').length) {
		myClass = '.cactiConsoleNavigationArea';

		if (marginLeftConsole > 0) {
			$('#navigation_right').animate({'margin-left': marginLeftConsole}, 20);
		}
	}

	if (myClass != '') {
		$(myClass).show('slide', {direction: 'left'}, 20, function() {
			responsiveResizeGraphs();
		});
	}

	$('#navigation').show();

	storage.set('menuState_' + pageName, 'visible');
}

/* Page responses carry their own initialization scripts, so one is only
 * parsed when it was requested from this Cacti origin. */
function cactiIsSameOriginUrl(href) {
	try {
		return new URL(href, window.location.href).origin === window.location.origin;
	} catch (error) {
		return false;
	}
}

/* The trail is server markup (list items holding links), so it is sanitized
 * rather than text-encoded. A page without a trail keeps the current one. */
function cactiSetBreadcrumbs(breadCrumbs) {
	if (typeof breadCrumbs != 'undefined') {
		$('#breadcrumbs').html(DOMPurify.sanitize(breadCrumbs));
	}
}

function loadTopTab(href, id, force) {
	statePushed = false;
	var cont = false;

	if (force == undefined) {
		force = false;
	}

	if (!force) {
		cont = checkFormStatus(href, 'toptab', id);
	} else {
		cont = true;
	}

	if (cont) {
		var thref = stripHeaderSuppression(href);
		var url   = thref+(thref.indexOf('?') > 0 ? '&':'?') + 'headercontent=true';

		$('.submenuoptions').slideUp(120);
		$('.menuoptions').slideUp(120);

		if (href.indexOf('graph_view.php') >= 0) {
			$('.cactiGraphHeaderBackground').show();
			$('.cactiConsolePageHeadBackdrop').hide();
		} else {
			$('.cactiGraphHeaderBackground').hide();
			$('.cactiConsolePageHeadBackdrop').show();
		}

		closeDateFilters();

		clearAllTimeouts();

		$.ajaxQ.abortAll();
		$.get(url)
			.done(function(html) {
				if (!cactiIsSameOriginUrl(url)) {
					return false;
				}

				var htmlObject  = $(html);
				var matches     = html.match(/<title>(.*?)<\/title>/);

				$('#main').empty().hide();

				if (matches != null) {
					var htmlTitle   = matches[1];
					var breadCrumbs = htmlObject.find('#breadcrumbs').html();
					var parts       = html.split('</title>');
					var html        = parts[1];

					checkForRedirects(html, href);

					$('title').text(decodeHtmlEntities(htmlTitle));
					cactiSetBreadcrumbs(breadCrumbs);
					$('div[class^="ui-"]').remove();
					$('#cactiContent').replaceWith(html);

					myTitle = htmlTitle;
					myHref  = cleanHeader(href);

					pushState(myTitle, href);
				} else {
					checkForRedirects(html, href);

					$('#cactiContent').replaceWith(html);

					thref = stripHeaderSuppression(href);

					pushState(myTitle, href);
				}

				var hrefParts = href.split('?');
				pageName = basename(hrefParts[0]);

				if (pageName != '') {
					if ($('#menu').find("a[href^='"+escapeString(href)+"']").length > 0) {
						$('#menu').find('.pic').removeClass('selected');
						$('#menu').find("a[href^='"+escapeString(href)+"']").addClass('selected');
					} else if ($('#menu').find("a[href*='/"+pageName+"']").length > 0) {
						$('#menu').find('.pic').removeClass('selected');
						$('#menu').find("a[href*='/"+pageName+"']").addClass('selected');
					}
				}

				applySkin();

				if (isMobile.any() != null) {
					window.scrollTo(0,1);
				} else {
					window.scrollTo(0,0);
				}

				handleUserMenu();

				handleConsole(pageName);

				$('#main').css('display', 'table');

				Pace.stop();

				return false;
			})
			.fail(function(html) {
				getPresentHTTPErrorOrRedirect(html, url);
			}
		);

		/* update menu selection */
		if ($('#'+id).hasClass('lefttab')) {
			$('.lefttab').removeClass('selected');
			$('.submenuoptions').find('.selected').removeClass('selected');
			$('#'+id).addClass('selected');
			hideTabId = id.substring(0, id.length-9);
			if (hideTabId) {
				$('#'+hideTabId).addClass('selected');
			}
		} else if ($('#'+id).parents('.submenuoptions').length > 0) {
			$('#'+id).parents('.submenuoptions').find('.selected').removeClass('selected');
			$('#'+id).addClass('selected');
		}

		return true;
	} else {
		return false;
	}
}

function cactiPreparePostRequest(href, postData) {
	var target = new URL(href, window.location.href);
	if (target.origin !== window.location.origin) {
		throw new Error('Refusing to send a CSRF token to a different origin');
	}

	if (typeof postData === 'string') {
		postData = postData.replace(/(^|&)__csrf_magic=[^&]*/g, '').replace(/^&|&$/g, '');
		postData = '__csrf_magic=' + encodeURIComponent(csrfMagicToken) + (postData === '' ? '' : '&' + postData);
	} else if (Array.isArray(postData)) {
		postData = [{name: '__csrf_magic', value: csrfMagicToken}].concat(postData.filter(function(field) {
			return !field || field.name !== '__csrf_magic';
		}));
	} else {
		postData = $.extend({__csrf_magic: csrfMagicToken}, postData || {});
		postData.__csrf_magic = csrfMagicToken;
	}

	target.hash = '';

	return cactiMovePostActionToBody(cactiSameOriginPath(target), postData);
}

/** cactiSameOriginPath - The path, query and fragment of a same-origin URL object,
 *  as a URL that still resolves to that origin. A path beginning with // would be
 *  read as a protocol-relative URL naming another host, so it keeps the origin. */
function cactiSameOriginPath(target) {
	var path = target.pathname + target.search + target.hash;

	return path.indexOf('//') === 0 ? target.origin + path : path;
}

/** cactiMovePostActionToBody - Move the action named in a same-origin POST URL into
 *  the body. The query string of a POST stays in REQUEST_URI, so a redirect that
 *  replays the request, such as a CSRF timeout, would send a POST-only action as a
 *  GET that is answered with an empty 405. An action already in the body wins;
 *  otherwise the last action in the URL is moved, the one PHP dispatches. Data
 *  that is not a urlencoded string, a plain object or a serializeArray() list of
 *  name/value pairs is left alone. */
function cactiMovePostActionToBody(href, data) {
	var target = new URL(href, window.location.href);

	if (target.origin !== window.location.origin || !target.searchParams.has('action')) {
		return {url: href, data: data};
	}

	var actions = target.searchParams.getAll('action');
	var action  = actions[actions.length - 1];

	if (data === undefined || data === null || data === '') {
		data = 'action=' + encodeURIComponent(action);
	} else if (typeof data === 'string') {
		if (!new URLSearchParams(data).has('action')) {
			data = 'action=' + encodeURIComponent(action) + '&' + data;
		}
	} else if (Array.isArray(data)) {
		var hasAction = data.some(function(field) {
			return field && field.name === 'action';
		});

		if (!hasAction) {
			data = [{name: 'action', value: action}].concat(data);
		}
	} else if ($.isPlainObject(data)) {
		if (!Object.prototype.hasOwnProperty.call(data, 'action')) {
			data = $.extend({action: action}, data);
		}
	} else {
		return {url: href, data: data};
	}

	target.searchParams.delete('action');

	return {
		url: cactiSameOriginPath(target),
		data: data
	};
}

function cactiPreparePostRequestFromUrl(href) {
	var target = new URL(href, window.location.href);
	if (target.origin !== window.location.origin) {
		throw new Error('Refusing to send a CSRF token to a different origin');
	}

	var fields = [];
	target.searchParams.forEach(function(value, name) {
		if (name !== '__csrf_magic') {
			fields.push({name: name, value: value});
		}
	});

	return cactiPreparePostRequest(target.origin + target.pathname, $.param(fields));
}

function submitPageUsingPost(href) {
	var request = cactiPreparePostRequestFromUrl(href);
	var form = $('<form>', {method: 'post', action: request.url});
	new URLSearchParams(request.data).forEach(function(value, name) {
		form.append($('<input>', {type: 'hidden', name: name, value: value}));
	});

	form.appendTo(document.body);
	form[0].submit();
}

/** cactiPostActionClick - Send a .cactiPostAction link's action as a POST. The
 *  result is shown in the running page, as loadPage() does for a GET, because the
 *  handlers redirect to a header=false URL that is only a page fragment. A link
 *  whose result changes the surrounding page (data-full-page, as the plugin
 *  actions do for the menu) navigates with a form submit instead. */
function cactiPostActionClick(element) {
	var url = $(element).data('url') || $(element).attr('href');

	if ($(element).data('fullPage')) {
		submitPageUsingPost(url);
	} else {
		loadPageUsingPostAction(url);
	}
}

/* a second click on an action link while the first POST is in flight is dropped,
 * so a double click on a move arrow moves the item once */
var cactiPostActionBusy = false;

/** cactiShowPostActionLocation - Put the page a POST action landed on in the
 *  address bar and the menu selection, as loadPage() does for a GET. */
function cactiShowPostActionLocation(responseUrl) {
	if (!responseUrl || !cactiIsSameOriginUrl(responseUrl)) {
		return;
	}

	var landed = cleanHeader(responseUrl);

	if (typeof window.history.replaceState != 'undefined') {
		window.history.replaceState({Page: document.title, Url: landed}, document.title, landed);
	}

	var pageName = basename(landed.split('?')[0]);

	if (pageName != '' && $('#menu').find("a[href*='/"+pageName+"']").length > 0) {
		$('#menu').find('.pic').removeClass('selected');
		$('#menu').find("a[href*='/"+pageName+"']").addClass('selected');
	}
}

/** loadPageUsingPostAction - POST the action in a URL's query string and show the
 *  page the handler redirects to, whether that is a header=false fragment or a
 *  whole page. Redirect and error handling use the current location, never the
 *  POST target, so a failure cannot issue a GET to a POST-only action. */
function loadPageUsingPostAction(href) {
	if (cactiPostActionBusy) {
		return;
	}

	var request = cactiPreparePostRequestFromUrl(href);
	var url     = appendHeaderSuppression(request.url);
	var here    = document.location.href;
	var rawXhr  = null;

	cactiPostActionBusy = true;

	closeDateFilters();

	clearAllTimeouts();

	$.ajaxQ.abortAll();
	$.ajax({
		type: 'POST',
		url: url,
		data: request.data,
		xhr: function() {
			rawXhr = $.ajaxSettings.xhr();

			return rawXhr;
		}
	})
		.done(function(html) {
			checkForRedirects(html, here);

			var matches = html.match(/<title>(.*?)<\/title>/);

			if (matches != null) {
				var htmlObject  = $(html);
				var breadCrumbs = htmlObject.find('#breadcrumbs').html();
				var content     = htmlObject.find('#main').html();

				$('#main').empty().hide();
				$('title').text(decodeHtmlEntities(matches[1]));
				cactiSetBreadcrumbs(breadCrumbs);
				$('div[class^="ui-"]').remove();
				$('#main').html(content);
			} else {
				$('#main').empty().hide();
				$('div[class^="ui-"]').remove();
				$('#main').html(html);
			}

			cactiShowPostActionLocation(rawXhr ? rawXhr.responseURL : '');

			applySkin();

			if (isMobile.any() != null) {
				window.scrollTo(0,1);
			} else {
				window.scrollTo(0,0);
			}
		})
		.fail(function(data) {
			getPresentHTTPErrorOrRedirect(data, here);
		})
		.always(function() {
			cactiPostActionBusy = false;
		});
}

function loadPageUsingPostUrl(href, returnLocation) {
	var request = cactiPreparePostRequestFromUrl(href);

	return loadPageUsingPost(request.url, request.data, returnLocation);
}

function loadPageUsingPost(href, postData, returnLocation) {
	var request = cactiPreparePostRequest(href, postData);

	$.post(request.url, request.data, function(data) {
		if (returnLocation !== undefined) {
			$('#'+returnLocation).empty().html(data);
		} else {
			$('#main').empty().html(data);
		}

		applySkin();
	});
}

function loadPage(href, force) {
	statePushed = false;
	cont = false;

	if (force == undefined) {
		force = false;
	}

	if (!force) {
		cont = checkFormStatus(href, 'loadpage');
	} else {
		cont = true;
	}

	if (cont) {
		closeDateFilters();

		clearAllTimeouts();

		$.ajaxQ.abortAll();
		$.get(href)
			.done(function(html) {
				if (!cactiIsSameOriginUrl(href)) {
					return false;
				}

				var htmlObject  = $(html);
				var matches     = html.match(/<title>(.*?)<\/title>/);

				if (matches != null) {
					var htmlTitle   = matches[1];
					var breadCrumbs = htmlObject.find('#breadcrumbs').html();
					var html        = htmlObject.find('#main').html();
					var jstree		= htmlObject.find('.cactiTreeNavigationArea').html();

					checkForRedirects(html, href);
					if(typeof jstree !== 'undefined' && $('.cactiTreeNavigationArea').length !== 0) {
						$('.cactiTreeNavigationArea').html(jstree);
					}
					$('#main').empty().hide();
					$('title').text(decodeHtmlEntities(htmlTitle));
					cactiSetBreadcrumbs(breadCrumbs);
					$('div[class^="ui-"]').remove();
					$('#main').html(html);

					myTitle = htmlTitle;
					myHref  = cleanHeader(href);

					pushState(myTitle, href);
				} else {
					checkForRedirects(html, href);

					$('#main').empty().hide();
					$('#main').html(html);

					thref = stripHeaderSuppression(href);

					pushState(myTitle, href);
				}

				var hrefParts = href.split('?');
				pageName = basename(hrefParts[0]);

				if (pageName != '') {
					// Workaround for Create Device
					if (pageName == 'host.php') {
						if (href.indexOf('create') >= 0) {
							$('#menu').find('.pic').removeClass('selected');
							$('#menu').find("a[href='"+escapeString(href)+"']").addClass('selected');
						} else {
							$('#menu').find('.pic').removeClass('selected');
							$('#menu').find("a[href$='host.php']").addClass('selected');
						}
					} else if ($('#menu').find("a[href^='"+escapeString(href)+"']").length > 0) {
						$('#menu').find('.pic').removeClass('selected');
						$('#menu').find("a[href^='"+escapeString(href)+"']").addClass('selected');
					} else if ($('#menu').find("a[href*='/"+pageName+"']").length > 0) {
						$('#menu').find('.pic').removeClass('selected');
						$('#menu').find("a[href*='/"+pageName+"']").addClass('selected');
					}

					if (pageName == 'graph_templates_items.php' || pageName == 'graph_templates_inputs.php') {
						$('#menu').find('a[href*="graph_templates.php"]').addClass('selected');
					}
				}

				applySkin();

				if (isMobile.any() != null) {
					window.scrollTo(0,1);
				} else {
					window.scrollTo(0,0);
				}

				handleConsole(pageName);

				Pace.stop();

				return false;
			})
			.fail(function(html) {
				getPresentHTTPErrorOrRedirect(html, href);
			}
		);
	}

	return false;
}

/* Host filter, menu section and file import handling that the themes with a navigation
 * menu share. A theme calls these from its own setup. */
function setImportFields() {
	// Turn file buttons into jQueryUI buttons
	$('.import_label').button();
	$('.import_button').change(function() {
		var text = this.value;
		setImportFile(text);
	});

	setImportFile(noFileSelected);

	function setImportFile(fileText) {
		$('.import_text').text(fileText);
	}
}

function setHostAutocomplete() {
	var page = basename($(location).attr('pathname'));
	var hostTimer = false;
	var clickTimeout = false;
	var hostOpen = false;

	$('#host').off().autocomplete({
		source: page+'?action=ajax_hosts',
		autoFocus: true,
		minLength: 0,
		select: function(event,ui) {
			$('#host_id').val(ui.item.id);
			let callBack = $('#call_back').val();
			if (typeof callBack === 'string') {
				if (callBack.indexOf('applyFilter') >= 0) {
					applyFilter();
				} else if (callBack.indexOf('applyGraphFilter') >= 0) {
					applyGraphFilter();
				}
			} else if (typeof applyGraphFilter === 'function') {
				applyGraphFilter();
			} else {
				applyFilter();
			}
		}
	}).addClass('ui-state-default ui-selectmenu-text').css('border', 'none').css('background-color', 'transparent');

	$('#host_click').css('z-index', '4');
	$('#host_wrapper').off().dblclick(function() {
		hostOpen = false;
		clearTimeout(hostTimer);
		clearTimeout(clickTimeout);
		$('#host').autocomplete('close').select();
	}).click(function() {
		if (hostOpen) {
			$('#host').autocomplete('close');
			clearTimeout(hostTimer);
			hostOpen = false;
		} else {
			clickTimeout = setTimeout(function() {
				$('#host').autocomplete('search', '');
				clearTimeout(hostTimer);
				hostOpen = true;
			}, 200);
		}
		$('#host').select();
	}).on('mouseenter', function() {
		$(this).addClass('ui-state-hover');
		$('input#host').addClass('ui-state-hover');
	}).on('mouseleave', function() {
		$(this).removeClass('ui-state-hover');
		$('#host').removeClass('ui-state-hover');
		hostTimer = setTimeout(function() { $('#host').autocomplete('close'); }, 800);
		hostOpen = false;
	});

	var hostPrefix = '';
	$('#host').autocomplete('widget').each(function() {
		hostPrefix=$(this).attr('id');

		if (hostPrefix != '') {
			$('ul[id="'+hostPrefix+'"]').on('mouseenter', function() {
				clearTimeout(hostTimer);
			}).on('mouseleave', function() {
				hostTimer = setTimeout(function() { $('#host').autocomplete('close'); }, 800);
				$(this).removeClass('ui-state-hover');
				$('input#host').removeClass('ui-state-hover');
			});
		}
	});
}

function setMenuVisibility() {
	let storage = Storages.localStorage;

	// Initialize the navigation settings
	// This will setup the initial visibility of the menu: the section holding the selected page is open
	$('li.menuitem').each(function() {
		if ($(this).find('a.selected').length === 0) {
			$(this).find('ul').attr('aria-hidden', 'true').attr('aria-expanded', 'false').hide();
			$(this).next('a').hide();
		} else {
			$(this).find('ul').attr('aria-hidden', 'false').attr('aria-expanded', 'true').show();
			$(this).next('a').show();
		}
	});

	// Function to give life to the Navigation pane
	$('#nav li:has(ul) a.active').off().on('click', function(event) {
		event.preventDefault();

		let id = $(this).closest('.menuitem').attr('id');

		if ($(this).next().is(':visible')) {
			$(this).next('ul').attr('aria-hidden', 'true').attr('aria-expanded', 'false');
			$(this).next().slideUp( { duration: 200, easing: 'swing' } );
			storage.set(id, 'collapsed');
		} else {
			$(this).next('ul').attr('aria-hidden', 'false').attr('aria-expanded', 'true');
			$(this).next().slideToggle( { duration: 200, easing: 'swing' } );
			if ($(this).next().is(':visible')) {
				storage.set($(this).closest('.menuitem').attr('id'), 'active');
			} else {
				storage.set(id, 'collapsed');
			}
		}

		$('li.menuitem').not('#'+id).each(function() {
			let text = $(this).attr('id');
			let id   = $(this).attr('id');

			$(this).find('ul').attr('aria-hidden', 'true').attr('aria-expanded', 'false');
			$(this).find('ul').slideUp( { duration: 200, easing: 'swing' } );
			storage.set($(this).attr('id'), 'collapsed');
		});
	});
}

function setNavigationScroll() {
	var object = '';

	$('.cactiConsoleNavigationArea, .cactiTreeNavigationArea').unbind('mousemove').on('mousemove', function(pos) {
		object = '';

		if ($('.cactiConsoleNavigationArea').length) {
			object = '.cactiConsoleNavigationArea';
		} else if ($('.cactiTreeNavigationArea').length) {
			object = '.cactiTreeNavigationArea';
		}

		if (object != '') {
			var mpos   = $(object).position();
			var width  = $(object).outerWidth();
			var height = $(object).outerHeight();
			if (pos.pageX < mpos.left ||
				pos.pageY < mpos.top ||
				pos.pageX > mpos.left + width - 1 ||
				pos.pageY > mpos.top + height - 1) {

				if (isHover) {
					clearTimeout(hoverTimer);
					hoverTimer = setTimeout(function() {
						$(object).css('overflow-y', 'hidden');
					}, 500);
				}

				isHover = false;
			} else {
				if (!isHover) {
					clearTimeout(hoverTimer);
					hoverTimer = setTimeout(function() {
						$(object).css('overflow-y', 'auto');
					}, 500);
				}

				isHover = true;
			}
		}
	});

	$('.cactiConsoleNavigationArea, .cactiTreeNavigationArea').unbind('mouseleave').on('mouseleave', function(pos) {
		if ($('.cactiConsoleNavigationArea').length) {
			object = '.cactiConsoleNavigationArea';
		} else if ($('.cactiTreeNavigationArea').length) {
			object = '.cactiTreeNavigationArea';
		}

		isHover = false;

		clearTimeout(hoverTimer);
		hoverTimer = setTimeout(function() {
			$(object).css('overflow-y', 'hidden');
		}, 500);
	});
}

function loadPageNoHeader(href, scroll, force) {
	statePushed = false;
	cont = false;

	if (scroll == undefined) {
		scroll = false;
	}

	if (force == undefined) {
		force = false;
	}

	if (!force) {
		cont = checkFormStatus(href, 'noheader', scroll);
	} else {
		cont = true;
	}

	if (cont) {
		closeDateFilters();

		clearAllTimeouts();

		$.ajaxQ.abortAll();
		$.get(href)
			.done(function(html) {
				if (!cactiIsSameOriginUrl(href)) {
					return false;
				}

				var htmlObject  = $(html);
				var matches     = html.match(/<title>(.*?)<\/title>/);

				if (matches != null) {
					checkForRedirects(html, href);

					var htmlTitle   = matches[1];
					var breadCrumbs = htmlObject.filter('#breadcrumbs').html();
					var html        = htmlObject.filter('#main').html();

					$('#main').empty().hide();
					$('title').text(decodeHtmlEntities(htmlTitle));
					cactiSetBreadcrumbs(breadCrumbs);
					$('div[class^="ui-"]').remove();
					$('#main').html(html);

					myTitle = htmlTitle;
					myHref  = cleanHeader(href);

					pushState(myTitle, href);
				} else {
					checkForRedirects(html, href);

					$('#main').empty().hide();
					$('div[class^="ui-"]').remove();
					$('#main').html(html);

					var hrefParts = href.split('?');
					pageName = basename(hrefParts[0]);

					if (pageName != '') {
						// Workaround for Create Device
						if (pageName == 'host.php') {
							if (href.indexOf('create') >= 0) {
								$('#menu').find('.pic').removeClass('selected');
								$('#menu').find("a[href='"+escapeString(href)+"']").addClass('selected');
							} else {
								$('#menu').find('.pic').removeClass('selected');
								$('#menu').find("a[href$='host.php']").addClass('selected');
							}
						} else if ($('#menu').find("a[href^='"+escapeString(href)+"']").length > 0) {
							$('#menu').find('.pic').removeClass('selected');
							$('#menu').find("a[href^='"+escapeString(href)+"']").addClass('selected');
						} else if ($('#menu').find("a[href*='/"+pageName+"']").length > 0) {
							$('#menu').find('.pic').removeClass('selected');
							$('#menu').find("a[href*='/"+pageName+"']").addClass('selected');
						}

						if (pageName == 'graph_templates_items.php' || pageName == 'graph_templates_inputs.php') {
							$('#menu').find('a[href*="graph_templates.php"]').addClass('selected');
						}
					}

					applySkin();

					pushState(myTitle, href);
				}

				if (isMobile.any() != null) {
					window.scrollTo(0,1);
				} else {
					window.scrollTo(0,0);
				}

				handleConsole(pageName);

				Pace.stop();

				return false;
			})
			.fail(function(html) {
				getPresentHTTPErrorOrRedirect(html, href);
			}
		);
	}

	return false;
}

function getPresentHTTPError(data) {
	getPresentHTTPErrorOrRedirect(data);
}

/** cactiLoadRefusedGet - A GET answered with 405 and "Allow: POST" named a
 *  POST-only action, for example from a history entry or bookmark saved before the
 *  action required POST. Load the bare script instead of leaving the page blank,
 *  replacing the history entry when it is the refused URL. Returns false for any
 *  other failure, and for the bare script itself so a POST-only script cannot loop. */
function cactiLoadRefusedGet(xhr, href) {
	if (!xhr || xhr.status != 405 || typeof xhr.getResponseHeader != 'function') {
		return false;
	}

	if (String(xhr.getResponseHeader('Allow') || '').toUpperCase().indexOf('POST') < 0) {
		return false;
	}

	var target;

	try {
		target = new URL(cleanHeader(href), window.location.href);
	} catch (e) {
		return false;
	}

	if (target.origin !== window.location.origin || target.search === '') {
		return false;
	}

	var current = new URL(cleanHeader(window.location.href));
	var bare    = new URL(target.href);

	bare.search = '';
	bare.hash   = '';

	$.ajaxQ.abortAll();

	if (cactiComparableLocation(current) == cactiComparableLocation(target)) {
		window.location.replace(cactiSameOriginPath(bare));
	} else {
		window.location.assign(cactiSameOriginPath(bare));
	}

	return true;
}

/** cactiComparableLocation - The path and re-serialized query of a URL object, so
 *  URLs that differ only in empty delimiters left by cleanHeader() compare equal. */
function cactiComparableLocation(target) {
	return target.pathname + '?' + new URLSearchParams(target.search).toString();
}

function getPresentHTTPErrorOrRedirect(data, url) {
	if (typeof url != 'undefined' && cactiLoadRefusedGet(data, url)) {
		return;
	}

	if (typeof data.status != 'undefined') {
		var errorStr  = data.status;
		var errorSub  = data.statusText;
		var errorText = errorReasonUnexpected;
		var found     = false;

		if (typeof data.responseText != 'undefined') {
			var dataText = data.responseText;

			var title_match = dataText.match(/<title>(.*?)<\/title>/);
			var head_match  = dataText.match(/<h1>(.*?)<\/h1>/);
			var para_match  = dataText.match(/<p>(.*?)<\/p>/);

			if (title_match != null) {
				var errorSub = title_match[1];
				found = true;
			}

			if (head_match != null) {
				var errorSub = head_match[1];
				found = true;
			}

			if (para_match != null) {
				var errorText = para_match[1];
				found = true;
			}

			if (!found && dataText != '') {
				var errorText = dataText;
			}

			// The status and body come from an error page, which is HTML. Read
			// them as text through an inert DOMParser document, which runs no
			// scripts and loads nothing, so tags show as their text.
			var errorParser = new DOMParser();
			errorSub  = errorParser.parseFromString(String(errorSub), 'text/html').body.textContent;
			errorText = errorParser.parseFromString(String(errorText), 'text/html').body.textContent;

			// Build the dialog as nodes. The labels are trusted, already-escaped
			// i18n strings, so they are rendered as HTML; the error number,
			// status and body go in as text nodes.
			var errorDiv = $('<div>', { id: 'httperror', style: 'display:none' });
			$('<h4>').html(errorOnPage).appendTo(errorDiv);
			errorDiv.append('<hr>');

			var numberRow = $('<div>', { style: 'padding-bottom: 5px;' });
			$('<div>', { style: 'display:table-cell;width:75px' }).append($('<b>').html(errorNumberPrefix)).appendTo(numberRow);
			$('<div>', { style: 'display:table-cell' }).text(' ' + errorStr + ' ' + errorSub).appendTo(numberRow);
			errorDiv.append(numberRow);

			var reasonRow = $('<div>');
			$('<div>', { style: 'display:table-cell;width:75px' }).append($('<b>').html(errorReasonPrefix)).appendTo(reasonRow);
			$('<div>', { style: 'display:table-cell' }).text(' ' + errorText).appendTo(reasonRow);
			errorDiv.append(reasonRow);

			var messageWidth = $(window).width();
			if (messageWidth > 400) {
				messageWidth = 400;
			} else {
				messageWidth -= 50;
			}

			$('#httperror').remove();
			$('body').append(errorDiv);
			$('#httperror').dialog({
				resizable: false,
				height: 'auto',
				width: messageWidth,
				title: errorReasonTitle,
				buttons: {
					Ok: function() {
						$(this).dialog('close');
					}
				}
			});
		}
	}

	if (typeof url != 'undefined') {
		if (data.status >= 500) {
			// Let the HTTP Error stick log an error
			$.get(urlPath + 'help.php?page=' + encodeURIComponent(url) + '&error=' + data.status);
		} else if (data.status >= 400) {
			// Let the HTTP Error stick
		} else if (data.statusText != 'abort') {
			$.ajaxQ.abortAll();
			document.location = stripHeaderSuppression(url);
		}
	}
}

function ajaxAnchors() {
	$('a.pic, a.linkOverDark, a.linkEditMain, a.console, a.hyperLink, a.tab').not('[href^="http"], [href^="https"], [href^="#"], [href^="mailto"], [target="_blank"]').rebind('click', function(event) {
		event.preventDefault();
		event.stopPropagation();

		if ($(window).width() < 640) {
			if (theme != 'classic') {
				menuHide(false);
			}
		}

		/* determine the page name */
		var href = $(this).attr('href');

		if (href == '#') {
			return false;
		}

		if ($(this).hasClass('cactiPostAction')) {
			event.stopImmediatePropagation();
			cactiPostActionClick(this);

			return false;
		}

		/* update menu selection */
		if ($(this).hasClass('pic')) {
			$(this).addClass('selected');
		}

		/* update menu selection */
		if ($(this).hasClass('lefttab')) {
			$('.lefttab').removeClass('selected');
			$(this).addClass('selected');
		}

		/* update menu selection */
		if ($(this).hasClass('righttab')) {
			$('.righttab').removeClass('selected');
			$(this).addClass('selected');
		}

		if (href != null) {
			pageName = basename(href);
		}

		loadPage(href);

		return false;
	});
}

function checkFormStatus(href, type, scroll_or_id) {
	var changed = false;

	if ($('.cactiFormStart').not('#chk').length) {
		$('.cactiFormStart').not('#chk').each(function() {
			var formID     = $(this).attr('id');
			var submitData = $(this).serializeForm();

			if (typeof formArray != 'undefined' && typeof formArray[formID] != 'undefined') {
				var formData   = formArray[formID];

				$.each(submitData, function(index, value) {
					if (typeof formData[index] != 'undefined') {
						if (formData[index] != value) {
							if (index == 'settings_sendmail_path' || index == 'rrd_archive' || index == '__csrf_magicSubmit' || index == '__csrf_magic' || index == 'settings_smtp_password' || index == 'settings_smtp_password_confirm') {
								// Ignore this entry
							} else if (index.indexOf('[]') > 0) {
								// Ignore this entry
							} else {
								console.log('Index:-'+index+'-:Submit:'+value+', Orig:'+formData[index]);
								changed = true;
							}
						}
					}
				});
			}
		});

		if (changed) {
			warningMessage(href, type, scroll_or_id);
			return false;
		} else {
			return true;
		}
	} else {
		return true;
	}
}

function setupCollapsible() {
	var storage = Storages.localStorage;

	$('.collapsible').each(function(data) {
		var id = $(this).attr('id')+'_cs';
		if (storage.isSet(id)) {
			var state = storage.get(id);
		} else {
			var state = 'show';
		}

		if (state == 'hide') {
			$(this).addClass('collapsed');
			$(this).nextUntil('div.spacer', 'div.formRow').hide();
			$(this).find('i').removeClass('fa-angle-double-up').addClass('fa-angle-double-down');
			storage.set(id, 'hide');
		}
	});

	$('.collapsible').rebind('click', function(data) {
		var id = $(this).attr('id')+'_cs';

		if ($(this).find('i').hasClass('fa-angle-double-up')) {
			$(this).addClass('collapsed');
			$(this).nextUntil('div.spacer', 'div.formRow').slideUp('slow');
			$(this).find('i').removeClass('fa-angle-double-up').addClass('fa-angle-double-down');
			storage.set(id, 'hide');
		} else {
			$(this).removeClass('collapsed');
			$(this).nextUntil('div.spacer', 'div.formRow').slideDown('slow');
			$(this).nextUntil('div.spacer', 'div.formRow').each(function(data) {
				$(this).find('input, select').change();
			});
			$(this).find('i').removeClass('fa-angle-double-down').addClass('fa-angle-double-up');
			storage.set(id, 'show');
		}
	});
}

function openUserMenu() {
	$('.user').removeClass('usermenuup').addClass('usermenudown');
	$('.menuoptions').slideDown(120, 'easeInOutCubic');
}

function closeUserMenu() {
	$('.user').removeClass('usermenudown').addClass('usermenuup');
	$('.menuoptions').slideUp(120, 'easeInOutCubic');
}

function handleConsole(pageName) {
	if (pageName == null) {
		pageName = basename($(location).attr('pathname'));
	}

	// Modify the console pic
	$('#menu_main_console').find('.menu_parent').attr('href', 'index.php').addClass('console selected');
	$('#menu_main_console_div').remove();
	if (pageName != 'index.php') {
		$('#menu_main_console').find('.menu_parent').removeClass('selected');
	}
}

function setupUserMenu() {
	handleConsole();

	$('.menuoptions').mouseenter(function() {
		clearTimeout(userMenuTimer);
	}).mouseleave(function() {
		if ($('.menuoptions').is(':visible')) {
			userMenuTimer = setTimeout(function() { closeUserMenu(); }, 1000);
		}
	});

	$('.user').mouseenter(function(data) {
		clearTimeout(userMenuTimer);
		userMenuOpenTimer = setTimeout(function() { openUserMenu(); }, 400);
		openUserMenu();
	}).mouseleave(function(data) {
		if ($('.menuoptions').is(':visible')) {
			userMenuTimer = setTimeout(function() { closeUserMenu(); }, 1000);
		} else {
			clearTimeout(userMenuOpenTimer);
		}
	});
}

function setupSpecialKeys() {
	if (!isMobile.any()) {
		$('#filter, #rfilter').focus();
	} else {
		$('#filter, #rfilter').prop('size', '15');
	}
}

/** setupSortable - This function will set all actions for sortable columns
 *  every time a page is regenerated */
function setupSortable() {
	$('th.sortable').on('click', function(e) {
		document.getSelection().removeAllRanges();

		var $target = $(e.target);
		var sortAdd = '';
		var href    = '';

		if (!$target.is('.ui-resizable-handle')) {
			var page      = $(this).find('.sortinfo').attr('sort-page');
			var column    = $(this).find('.sortinfo').attr('sort-column');
			var direction = $(this).find('.sortinfo').attr('sort-direction');
			var returnto  = $(this).find('.sortinfo').attr('sort-return');

			if (shiftPressed) {
				sortAdd='&add=true';
			} else {
				sortAdd='&add=reset';
			}

			href = page+(page.indexOf('?') > 0 ? '&':'?') +
				'sort_column=' + column +
				'&sort_direction=' + direction +
				'&header=false' +
				sortAdd;

			closeDateFilters();

			$.ajaxQ.abortAll();
			$.get(href)
				.done(function(data) {
					checkForRedirects(data, href);

					$('#'+returnto).empty().hide();

					if (returnto == 'main') {
						$('div[class^="ui-"]').remove();
					}

					$('#'+returnto).html(data).show();

					applySkin();
				})
				.fail(function(data) {
					getPresentHTTPErrorOrRedirect(data, href);
				}
			);
		}
	});
}

function setupBreadcrumbs() {
	$('#breadcrumbs > li > a').on('click', function(event) {
		event.preventDefault();
		event.stopPropagation();

		var href =  $(this).attr('href');

		if (href != '#') {
			href = href.replace('action=tree_content', 'action=tree');
			$(this).prop('href', href);
			document.location = href;
		}
	});
}

/** saveTableWidths - This function will initialize table widths on page
 *  load.  It includes the 'initial' boolean to initialize the page */
function saveTableWidths(initial) {
	// We will save columns widths persistently
	var storage = Storages.localStorage;
	var key;

	// Initialize table width on the page
	$('.cactiTable').each(function(data) {
		var table = $(this);

		// The outer wrapper shares the cactiTable class but carries no
		// data-colsizing key; its attributed child persists the widths, so skip
		// the wrapper to avoid also writing its action-dependent DOM id.
		// Standalone/plugin tables without an attributed child still fall through.
		if (table.attr('data-colsizing') === undefined &&
			table.find('.cactiTable[data-colsizing]').length > 0) {
			return;
		}

		// Persist widths under the action-independent data-colsizing key when it
		// is present, so a table keeps its column widths across reloads that
		// change the request action/report/tab (e.g. a filter refresh). Fall back
		// to the DOM id for any table without the attribute.
		var key = table.attr('data-colsizing');

		if (key === undefined || key === '') {
			key = table.attr('id');
		}

		if (storage.isSet(key)) {
			var sizes = storage.get(key);
		} else {
			var sizes = new Array();
		}

		var items  = sizes ? sizes: new Array();
		var width  = $(document).width();

		// if the table width changes, reset the columns
		if (key !== undefined && sizes == undefined) {
			storage.remove(key);

			var sizes = new Array();
			var items = new Array();
		} else if (key !== undefined && initial) {
			if (items.length > 0) {
				if (items[0] + 18 < width) {
					storage.remove(key);

					var sizes = new Array();
					var items = new Array();
				}
			}
		}

		var i = 1;

		items[0] = width;
		sizes[0] = width;

		if (key !== undefined) {
			if (initial && items.length) {
				table.find('th.ui-resizable').each(function(data) {
					if (items[i] == 0) {
						items[i] = $(this).width();
						sizes[i] = items[i];
					}

					if (items[i] != 0) {
						$(this).css('width', items[i]);
						$(this).attr('resizeWidth', items[i]);
					}
					i++;
				});
			} else {
				table.find('th.ui-resizable').each(function(data) {
					sizes[i] = $(this).width();

					if (sizes[i] != 0) {
						$(this).css('width', items[i]);
						$(this).attr('resizeWidth', sizes[i]);
					}
					i++;
				});

				if (i > 1) {
					storage.set(key, sizes);
				}
			}
		}
	});
}

/** applyTableSizing - This function sets all table headers to be resizable using
 *  the jQueryUI function resizable.  It also calls the saveTableWidths function
 *  to store the widths in localStorage every time a column is resized. */
function applyTableSizing() {
	var originalSize = 0;
	var colWidth = 0;

	$('.tableHeader').not('.tableFixed').find('th').resizable({
		handles: 'e',

		start: function(event, ui) {
			colWidth     = $(this).width();
			originalSize = ui.size.width;

			if (originalSize == 0) {
				originalSize = $(this).width();
			}

			$(ui.originalElement).siblings().each(function(data) {
				$(this).attr('resizeWidth', $(this).width());
			});
		 },

		resize: function(event, ui) {
			var resizeDelta = ui.size.width - originalSize;
			var newColWidth = colWidth + resizeDelta;
			var nextWidth = $(ui.element).next().attr('resizeWidth');
			$(ui.element).next().css('width', nextWidth-resizeDelta);
			$(ui.element).prevUntil('tr').each(function(data) {
				$(this).css('width', $(this).attr('resizeWidth'));
			});
			$(this).css('height', 'auto');
		},

		stop: function(event, ui) {
			saveTableWidths(false);
		}
	});

	$('.tableHeader').not('.tableFixed').each(function() {
		$(this).find('th:visible').last().resizable('destroy');
	});

	saveTableWidths(true);
}

function appendHeaderSuppression(url) {
	if (url.indexOf('action=tree_content') < 0 && url.indexOf('action=tree') >= 0) {
		url = url.replace('action=tree', 'action=tree_content');
	}

	if (url.indexOf('header=false') < 0) {
		url += (url.indexOf('?') > 0 ? '&header=false':'?header=false');
	}

	url = url.replace('?&', '?').replace('&&', '&');

	return url;
}

function stripHeaderSuppression(url) {
	url = url.replace('header=false', '').replace('?&', '?').replace('&&', '&');
	return url.replace('headercontent=true', '').replace('?&', '?').replace('&&', '&');
}

/** setupPageTimeout - This function will setup the page timeout based upon
 *  the plugin developers $refresh requirements.  It also sets up a location
 *  to redirect the user to upon timeout.  This is generally done for automatically
 *  logging out the user, but can be used for simply refreshing the page as in the
 *  case of the Graphs page. */
function setupPageTimeout() {
	if (typeof myRefresh != 'undefined') {
		clearTimeout(myRefresh);
	}

	if (typeof refreshMSeconds != 'undefined') {
		myRefresh = setTimeout(function() {
			if (refreshIsLogout) {
				document.location = urlPath + 'logout.php?action=timeout';
			} else {
				if (previousPage != '') {
					refreshPage = previousPage;
				}

				/* fix coner case with tree refresh */
				refreshPage = appendHeaderSuppression(refreshPage);

				closeDateFilters();

				$.ajaxQ.abortAll();
				$.get(refreshPage)
					.done(function(data) {
						checkForRedirects(data, refreshPage);

						$('#main').empty().hide();
						$('div[class^="ui-"]').remove();
						$('#main').html(data);
						applySkin();
					})
					.fail(function(data) {
						getPresentHTTPErrorOrRedirect(data, refreshPage);
					}
				);
			}
		}, refreshMSeconds);
	}
}

function pulsateStart(element) {
	pulsating = true;
	pulsate(element);
}

function pulsate(element) {
	if (pulsating) {
		$(element || this).delay(100).fadeOut(800).delay(100).fadeIn(800, pulsate);
	}
}

function pulsateStop(element) {
	pulsating = false;
}

function setTitleAndHref() {
	myHref  = $(location).attr('href');
	myTitle = $(document).attr('title');
}

function clearAllTimeouts() {
	if (typeof installTimer != 'undefined') {
		return true;
	}

	var id = window.setTimeout(function() {}, 0);

	while (id--) {
		window.clearTimeout(id); // will do nothing if no timeout with id is present
	}
}

function setZoneInfo() {
	var dt     = new Date();
	var tz     = -dt.getTimezoneOffset();
	var maxAge = 365*86400;

	var CactiDateTime = 'CactiDateTime=' + dt.toString() + '; Max-Age=' + maxAge + '; path=' + urlPath + '; SameSite=Strict;';
	var CactiTimeZone = 'CactiTimeZone=' + tz.toString() + '; Max-Age=' + maxAge + '; path=' + urlPath + '; SameSite=Strict;';

	if (window.location.protocol == 'https:') {
		CactiDateTime += ' Secure;';
		CactiTimeZone += ' Secure;';
	}

	document.cookie = CactiDateTime;
	document.cookie = CactiTimeZone;
}

$(function() {
	statePushed = false;
	popFired    = false;
	var tapped  = false;

	/**
	 * Unbind key elements to debounce actions
	 */
	$('input, select, textarea, a').unbind();

	// Use traditional popstate handler
	window.onpopstate = function(event) {
		handlePopState();
	}

	$('#filter, #rfilter').on('keydown', function(event) {
		if (event.keyCode == 8 && $(this).val() == '') {
			handlePopState();
		}
	});

	setZoneInfo();

	setTitleAndHref();

	setupUserMenu();

	applySkin();

	initGraphDrilldown();

	setupEllipsis();

	handleUserMenu();

	$('#navigation_right').show();

	if (isMobile.any() != null) {
		$(window).on('touchstart', function(event) {
			if (!tapped) {
				tapped = setTimeout(function() { tapped=null; }, 300);
			} else {
				clearTimeout(tapped);
				tapped = null;

				if (screenfull.isEnabled) {
					screenfull.request();
				}
			}
		});

		$(window).on('load', function(event) {
			setTimeout(function() { window.scrollTo(0, 1); }, 0);
		});
	}
});

/* only perform the recalculation of elements at the final end of the windows resize event */
var waitForFinalEvent = (function () {
  var timers = {};

  return function (callback, ms, uniqueId) {
    if (!uniqueId) {
      uniqueId = "Don't call this twice without a uniqueId";
    }

    if (timers[uniqueId]) {
      clearTimeout(timers[uniqueId]);
    }

    timers[uniqueId] = setTimeout(callback, ms);
  };
})();

function setupEllipsis() {
	$('<div class="dropdownMenu">'
		+'<ul id="submenu-ellipsis" class="submenuoptions" style="display:none;">'
		+'</ul>'
	+'</div>').appendTo('body');

	$('.maintabs-submenu, .usertabs-submenu, .submenu-ellipsis').rebind('click', function(event) {
		event.preventDefault();

		var submenu_index = $(this).attr('id').replace('menu-', 'submenu-');
		var submenu = $('#'+submenu_index);

		if (submenu.is(':visible') === false) {
			/* close other drop down menus first */
			$('.submenuoptions').slideUp(120);
			$('.menuoptions').slideUp(120);

			/* re-position */
			var position = $(this).position();

			if (position.left - parseInt(submenu.outerWidth()) < 0) {
				submenu.css({'left': 0}).slideDown(120);
			} else {
				submenu.css({'left': position.left - parseInt(submenu.outerWidth()) + parseInt($(this).outerWidth())}).slideDown(120);
			}
		} else {
			submenu.slideUp(120);
		}

		return false;
	});

	$('.submenuoptions').mouseenter(function(event) {
		clearTimeout(userMenuTimer);
	}).mouseleave(function(event) {
		if ($('.submenuoptions').is(':visible')) {
			userMenuTimer = setTimeout(function() {$('.submenuoptions').stop().slideUp(120);}, 1000);
		} else {
			clearTimeout(userMenuOpenTimer);
		}
	});

	$(window).on('click', function(event) {
		if($(event.target).parents('.submenuoptions').length == 0 && $('.submenuoptions').is(':visible')) {
			$('.submenuoptions').slideUp(120);
		}
		if($(event.target).parents('.menuoptions').length == 0 && $('.menuoptions').is(':visible')) {
			$('.menuoptions').slideUp(120);
		}
	});
}

function keepWindowSize() {
	$(window).on('resize', function (event) {
		waitForFinalEvent(function() {
			$('.cactiGraphContentArea').show();

   			var resizeTime = new Date();
			var myEvent = event;
			if (resizeTimeout === false) {
				resizeTimeout = true;
				setTimeout(function() {
					responsiveUI(myEvent);
				}, resizeDelta);
			}
			heightPage = $(window).height();

			if ($('#cactiPageHead').is(':visible')) {
				heightPageHead = $('#cactiPageHead').outerHeight();
			} else {
				heightPageHead = 0;
			}

			if ($('#breadCrumbBar').is(':visible')) {
				heightBreadCrumbBar = $('#breadCrumbBar').outerHeight();
			} else {
				heightBreadCrumbBar = 0;
			}

			if ($('#cactiPageBottom').is(':visible')) {
				heightPageBottom = $('#cactiPageBottom').outerHeight();
			} else {
				heightPageBottom = 0;
			}

			heightPageContent = heightPage - heightPageHead - heightPageBottom - heightBreadCrumbBar;

			if (theme != 'classic') {
				$('body').css('height', heightPage);
				$('#cactiContent, #navigation, #navigation_right').css('height', heightPageContent);

				// Handle links pages
				$('#content').css({'width':'100%', 'height':heightPageContent-4});
			} else {
				// Handle links pages
				$('#content').css({'width':'100%', 'height':$(document).height()});
			}

			var navWidth = $('#navigation').width();
			$('#searcher').css('width', getTreeSearchWidth(navWidth));

			responsiveResizeGraphs();

			/* close open dropdown menus first off */
			$('.dropdownMenu > ul').hide();

			if ($('#gtabs > .tabs').is(':visible')) {
				var graphTabWidth = $('#gtabs > .tabs').outerWidth();
			} else {
				var graphTabWidth = 0;
			}

			if ($('.usertabs').length) {
				var userTabs = $('.usertabs').outerWidth();
			} else {
				var userTabs = 0;
			}

			var bodyWidth     = $('body').width();
			var otherWidth    = 0;
			$('#tabs').find('div:not(.maintabs):visible').each(function() {
				otherWidth += $(this).outerWidth();
			});

			var ellipsisWidth = $('.maintabs-submenu-ellipsis').outerWidth();
			var tabHeight     = $('#tabs').outerHeight();
			var mainTabPos    = false;

			if ($('.maintabs').length) {
				mainTabPos    = $('.maintabs:first').position();
			}

			if ($('.usertabs').length) {
				mainTabHeight = tabHeight;
				userTabPos = $('.usertabs').position();
			} else if (mainTabPos != false) {
				mainTabHeight = $('.maintabs:first nav').outerHeight();
				userTabPos = mainTabPos;
			}

			pageWidth = bodyWidth;

			var items = $($('.maintabs nav ul li a.lefttab').get());
			var done = false;
			items.each(function() {
				var id = $(this).attr('id');

				showCurrentTab(id);
			});

			// Hide top menus if you have to
			var items = $($('.maintabs nav ul li a.lefttab').get().reverse());
			var done = false;
			items.each(function() {
				var id = $(this).attr('id');

				if (!done) {
					if (tabsWrapping()) {
						hideCurrentTab(id, true);
					} else {
						done = true;
					}
				}
			});

			if ($('#submenu-ellipsis li').length == 0) {
				$('.ellipsis').hide();
			} else {
				$('.ellipsis').show();
			}
		}, 50, 'resize-content');
	}).trigger('resize');
}

function hideCurrentTab(id, shrinking) {
	if ($('#'+id+'-ellipsis').length == 0) {
		var myid     = id+'-ellipsis';
		var href     = $('#'+id).attr('href');
		var selected = $('#'+id).hasClass('selected');
		var text     = $('#'+id).text();

		/* text() returns the decoded tab title, so build the copy as elements, not markup */
		var item = $('<li>').append($('<a>').addClass('lefttab' + (selected ? ' selected':'')).attr('id', myid).attr('href', href).text(text));

		if (shrinking) {
			$('#submenu-ellipsis').prepend(item);
		} else {
			$('#submenu-ellipsis').append(item);
		}

		setupResponsiveMenuAndTabs();

		$('#'+id).parent().hide();
	}
}

function showCurrentTab(id) {
	$('#'+id+'-ellipsis').parent().remove();
	$('#'+id).parent().show();
}

function tabsWrapping() {
	var mainTabPos    = $('.maintabs:first').position();
	var tabHeight     = $('#tabs').height();

	if ($('.usertabs').length) {
		var mainTabHeight = tabHeight;
		var userTabPos    = $('.usertabs').position();
	} else {
		var mainTabHeight = $('.maintabs:first nav').height();
		var userTabPos    = mainTabPos;
	}

	var bodyWidth     = $('body').width();
	var otherWidth    = 0;
	$('#tabs').find('div:not(.maintabs):visible').each(function() {
		otherWidth += $(this).outerWidth();
	});

	var ellipsisWidth = $('.maintabs-submenu-ellipsis').outerWidth();
	var mtabsWidth  = $('.maintabs:not(.usertabs)').outerWidth();

	if ($('#gtabs>.tabs').length) {
		var gtabsWidth = $('#gtabs>.tabs').outerWidth();
	} else {
		var gtabsWidth = 0;
	}

	if ($('.usertabs').length) {
		var utabsWidth  = $('.usertabs').outerWidth();
	} else {
		var utabsWidth  = 0;
	}

	if (gtabsWidth + mtabsWidth + utabsWidth + otherWidth + ellipsisWidth > bodyWidth - 20) {
		return true;
	}

	if (mainTabPos.top != userTabPos.top || mainTabHeight > tabHeight) {
		return true;
	} else {
		return false;
	}
}

/* Graph related javascript functions */
if (typeof urlPath == 'undefined') {
	var urlPath = '';
}

var graphPage  = urlPath + 'graph_view.php';
var pageAction = 'preview';

function checkForLogout(data) {
	checkForRedirects(data, null);
}

function checkForRedirects(data, href) {
	if (typeof data == 'undefined') {
		return true;
	} else if (typeof data == 'object') {
		return true;
	} else if (data.indexOf('cactiLoginSuspend') >= 0) {
		$.ajaxQ.abortAll();
		document.location = urlPath + 'logout.php?action=disabled';
	} else if (data.indexOf('cactiRemoteState') >= 0) {
		$.ajaxQ.abortAll();
		document.location = urlPath + 'logout.php?action=remote';
	} else if (data.indexOf('cactiPermissionDenied') >= 0) {
		$.ajaxQ.abortAll();
		document.location = urlPath + 'permission_denied.php';
	} else if (data.indexOf('cactiRedirect') >= 0) {
		if (typeof href == 'undefined' || href == null) {
			$.ajaxQ.abortAll();
			document.location = stripHeaderSuppression(document.location.href);
		} else {
			$.ajaxQ.abortAll();
			document.location = stripHeaderSuppression(href);
		}
	} else if (data.indexOf('cactiLoginLogo') >= 0) {
		$.ajaxQ.abortAll();
		document.location = urlPath + 'logout.php?action=timeout';
	}

	return false;
}

function clearGraphFilter() {
	var href = appendHeaderSuppression(graphPage+'?action='+pageAction+'&clear=1');

	closeDateFilters();

	$.ajaxQ.abortAll();
	$.get(href)
		.done(function(data) {
			checkForRedirects(data, href);

			$('#main').empty().hide();
			$('div[class^="ui-"]').remove();
			$('#main').html(data);

			applySkin();
		})
		.fail(function(data) {
			getPresentHTTPErrorOrRedirect(data, href);
		}
	);
}

function closeDateFilters() {
	date1Open = false;
	date2Open = false;

	$('#date1').datetimepicker('hide');
	$('#date2').datetimepicker('hide');
}

function saveGraphFilter(section) {
	closeDateFilters();

	var error_href = graphPage;

	$.post(graphPage+'?action=save', {
		section: section,
		columns: $('#columns').val(),
		graphs: $('#graphs').val(),
		graph_template_id: $('#graph_template_id').val(),
		predefined_timespan: $('#predefined_timespan').val(),
		predefined_timeshift: $('#predefined_timeshift').val(),
		thumbnails: $('#thumbnails').is(':checked'),
		__csrf_magic: csrfMagicToken
		}).done(function(data) {
			checkForRedirects(data);

			$('#text').show().text(filterSettingsSaved).fadeOut(2000, function() {
				$('#text').empty();
			});
		})
		.fail(function(data) {
			getPresentHTTPErrorOrRedirect(data, error_href);
		}
	);
}

function applyGraphFilter() {
	statePushed = false;

	var href = appendHeaderSuppression(graphPage+'?action='+pageAction +
		'&rfilter=' + encodeURIComponent(base64_encode($('#rfilter').val())) +
		(typeof $('#host_id').val() != 'undefined' ? '&host_id=' + $('#host_id').val():'') +
		'&columns=' + $('#columns').val() +
		'&graphs='  + $('#graphs').val() +
		'&graph_template_id=' + $('#graph_template_id').val() +
		'&thumbnails=' + $('#thumbnails').is(':checked'));

	/* replace myHref parameter for address bar update */
	var urlParts  = myHref.split('?');
	var urlParams = new URLSearchParams(urlParts[1]);

	urlParams.set('rfilter', base64_encode($('#rfilter').val()));
	if (typeof $('#host_id').val() != 'undefined') {
		urlParams.set('host_id', $('#host_id').val());
	}
	myHref = urlParts[0]+ '?' + urlParams.toString();

	closeDateFilters();

	$.ajaxQ.abortAll();
	$.get(href)
		.done(function(data) {
			checkForRedirects(data, href);

			$('#main').empty().hide();
			$('div[class^="ui-"]').remove();
			$('#main').html(data);
			applySkin();

			pushState(myTitle, myHref);
		})
		.fail(function(data) {
			getPresentHTTPErrorOrRedirect(data, href);
		}
	);
}

function cleanHeader(href) {
	href = stripHeaderSuppression(href);
	href = href.replace('action=tree_content', 'action=tree');
	href = href.replace('?nostate=true', '?').replace('&nostate=true', '').replace('?&', '?');

	return href;
}

/* Remove the one-shot csrf_timeout marker from a URL while preserving the path,
 * remaining query parameters, and the fragment. Accepts absolute or relative
 * URLs and returns non-string/markerless input unchanged. */
function stripCsrfTimeoutMarker(url) {
	if (typeof url != 'string' || url.indexOf('csrf_timeout') < 0) {
		return url;
	}

	var hashIndex       = url.indexOf('#');
	var fragment        = hashIndex >= 0 ? url.slice(hashIndex) : '';
	var withoutFragment = hashIndex >= 0 ? url.slice(0, hashIndex) : url;

	var queryIndex = withoutFragment.indexOf('?');
	if (queryIndex < 0) {
		return url;
	}

	var path   = withoutFragment.slice(0, queryIndex);
	var params = new URLSearchParams(withoutFragment.slice(queryIndex + 1));
	params.delete('csrf_timeout');

	var query = params.toString();

	return path + (query !== '' ? '?' + query : '') + fragment;
}

/* Remove the one-shot clear parameter of a filter reset from a URL.  Sorting
 * and paging do not update the address bar, so a kept clear=1 would reset
 * them again on the next browser refresh. */
function stripClearFilterMarker(url) {
	if (typeof url != 'string' || !/[?&]clear=/.test(url)) {
		return url;
	}

	var hashIndex       = url.indexOf('#');
	var fragment        = hashIndex >= 0 ? url.slice(hashIndex) : '';
	var withoutFragment = hashIndex >= 0 ? url.slice(0, hashIndex) : url;
	var queryIndex      = withoutFragment.indexOf('?');

	var path   = withoutFragment.slice(0, queryIndex);
	var params = new URLSearchParams(withoutFragment.slice(queryIndex + 1));
	params.delete('clear');

	var query = params.toString();

	return path + (query !== '' ? '?' + query : '') + fragment;
}

function pushState(myTitle, myHref) {
	if (myHref.indexOf('nostate') < 0) {
		if (statePushed == false) {
			if (typeof window.history.pushState != 'undefined') {
				var myObject = { Page: myTitle, Url: stripClearFilterMarker(cleanHeader(myHref)) };
				window.history.pushState(myObject, myObject.Page, myObject.Url);
			}
		}
	} else if (typeof window.history.popState == 'function') {
		window.history.popState();
	}

	statePushed = true;
}

function handlePopState() {
	var href = document.location.href;

	if (popFired == false) {
		if (href.indexOf('#') == -1) {
			if (href.indexOf('header=false') > 0) {
				loadPageNoHeader(href + '&nostate=true');
			} else if (basename(href) == lastPage) {
				loadPageNoHeader(href + (href.indexOf('?') > 0 ? '&header=false&nostate=true':'?header=false&nostate=true'));
			} else {
				href = href.replace('header=false','').replace('?&', '?').replace('&&', '&');
				document.location = href + (href.indexOf('?') > 0 ? '&nostate=true':'?nostate=true');
			}
		}
	}

	popFired = true;
	lastPage = basename(href);
}

function applyGraphTimespan() {
	var href = appendHeaderSuppression(graphPage+'?action='+pageAction+
		'&predefined_timespan='+$('#predefined_timespan').val()+
		($('#rfilter').length ? '&rfilter=' + encodeURIComponent(base64_encode($('#rfilter').val())):'') +
		'&predefined_timeshift='+$('#predefined_timeshift').val());

	closeDateFilters();

	$.ajaxQ.abortAll();
	$.get(href)
		.done(function(data) {
			checkForRedirects(data, href);

			$('#main').empty().hide();
			$('div[class^="ui-"]').remove();
			$('#main').html(data);
			applySkin();
		})
		.fail(function(data) {
			getPresentHTTPErrorOrRedirect(data, href);
		}
	);
}

function refreshGraphTimespanFilter() {
	var json = {
		custom: 1,
		button_refresh_x: 1,
		date1: $('#date1').val(),
		rfilter: base64_encode($('#rfilter').val()),
		date2: $('#date2').val(),
		predefined_timespan: $('#predefined_timespan').val(),
		predefined_timeshift: $('#predefined_timeshift').val(),
		__csrf_magic: csrfMagicToken
	};

	var href = appendHeaderSuppression(graphPage+'?action='+pageAction);

	closeDateFilters();

	$.ajaxQ.abortAll();
	$.post(href, json).done(function(data) {
		checkForRedirects(data, href);

		$('#main').empty().hide();
		$('div[class^="ui-"]').remove();
		$('#main').html(data);
		applySkin();
	});
}

function timeshiftGraphFilterLeft() {
	var json = {
		move_left_x: 1,
		move_left_y: 1,
		date1: $('#date1').val(),
		date2: $('#date2').val(),
		predefined_timespan: $('#predefined_timespan').val(),
		predefined_timeshift: $('#predefined_timeshift').val(),
		__csrf_magic: csrfMagicToken
	};

	var href = appendHeaderSuppression(graphPage+'?action='+pageAction);

	closeDateFilters();

	$.ajaxQ.abortAll();
	$.post(href, json).done(function(data) {
		checkForRedirects(data, href);

		$('#main').empty().hide();
		$('div[class^="ui-"]').remove();
		$('#main').html(data);
		applySkin();
	});
}

function timeshiftGraphFilterRight() {
	var json = {
		move_right_x: 1,
		move_right_y: 1,
		date1: $('#date1').val(),
		date2: $('#date2').val(),
		predefined_timespan: $('#predefined_timespan').val(),
		predefined_timeshift: $('#predefined_timeshift').val(),
		__csrf_magic: csrfMagicToken
	};

	var href = appendHeaderSuppression(graphPage+'?action='+pageAction);

	closeDateFilters();

	$.ajaxQ.abortAll();
	$.post(href, json).done(function(data) {
		checkForRedirects(data, href);

		$('#main').empty().hide();
		$('div[class^="ui-"]').remove();
		$('#main').html(data);
		applySkin();
	});
}

function clearGraphTimespanFilter() {
	var json = {
		button_clear: 1,
		date1: $('#date1').val(),
		date2: $('#date2').val(),
		predefined_timespan: $('#predefined_timespan').val(),
		predefined_timeshift: $('#predefined_timeshift').val(),
		__csrf_magic: csrfMagicToken
	};

	var href = appendHeaderSuppression(graphPage+'?action='+pageAction);

	closeDateFilters();

	$.ajaxQ.abortAll();
	$.post(href, json).done(function(data) {
		checkForRedirects(data, href);

		$('#main').empty().hide();
		$('div[class^="ui-"]').remove();
		$('#main').html(data);
		applySkin();
	});
}

function removeSpikes(method, dryrun, local_graph_id) {
	var graph_start = $('#graph_' + local_graph_id).attr('graph_start');
	var graph_end   = $('#graph_' + local_graph_id).attr('graph_end');

	if (!(graph_start > 0 && graph_end > 0)) {
		console.log('FATAL: Can not find Graph ID: ' + local_graph_id);
		return false;
	}

	closeDateFilters();

	var postData = {
		method: method,
		local_graph_id: local_graph_id,
		'outlier-start': graph_start,
		'outlier-end': graph_end,
		__csrf_magic: csrfMagicToken
	};
	if (dryrun) {
		postData.dryrun = true;
	}

	$.post(urlPath + 'spikekill.php', postData, null, 'json')
		.done(function(data) {
			checkForRedirects(data, href);

			redrawGraph(local_graph_id);

			$('#spikeresults').remove();
			$('body').append($('<div>').attr({id: 'spikeresults', title: decodeHtmlEntities(spikeKillResults)}).css('overflow-y', 'scroll'));
			$('#spikeresults').html(DOMPurify.sanitize(data.results));
			$('#spikeresults').dialog({ width:1100, maxHeight: 600 });
		})
		.fail(function(data) {
			getPresentHTTPError(data);
		}
	);
}

/* Graph JSON is data: each value is set as an attribute of one image
 * element instead of being concatenated into markup and parsed. */
function cactiGraphImage(data) {
	return $('<img>').attr({
		'class': 'graphimage',
		id: 'graph_' + data.local_graph_id,
		src: 'data:image/' + data.type + ';base64,' + data.image,
		rra_id: data.rra_id,
		graph_type: data.type,
		graph_id: data.local_graph_id,
		graph_start: data.graph_start,
		graph_end: data.graph_end,
		graph_left: data.graph_left,
		graph_top: data.graph_top,
		graph_width: data.graph_width,
		graph_height: data.graph_height,
		width: data.image_width,
		height: data.image_height,
		image_width: data.image_width,
		image_height: data.image_height,
		canvas_top: data.graph_top,
		canvas_left: data.graph_left,
		canvas_width: data.graph_width,
		canvas_height: data.graph_height,
		value_min: data.value_min,
		value_max: data.value_max
	});
}

function redrawGraph(graph_id) {
	var mainWidth = getMainWidth() - 30;
	var isThumb   = $('#thumbnails').is(':checked');
	var myColumns = $('#columns').val();
	var graphRow  = $('.tableRowGraph').width();
	var drillDown = $('.graphDrillDown:first').outerWidth() + 10;

	if (mainWidth < graphRow) {
		graphRow = mainWidth - drillDown;
	} else if (graphRow == 0) {
		graphRow = mainWidth;
	}

	var myWidth = (graphRow-(drillDown * myColumns)) / myColumns;

	var graph_height = $('#wrapper_'+graph_id).attr('graph_height');
	var graph_width  = $('#wrapper_'+graph_id).attr('graph_width');

	closeDateFilters();

	var url = 'graph_json.php?rra_id=0'   +
		'&local_graph_id=' + graph_id     +
		'&graph_start='    + graph_start  +
		'&graph_end='      + graph_end    +
		'&graph_height='   + graph_height +
		'&graph_width='    + graph_width  +
		(isThumb ? '&graph_nolegend=true':'');

	$.getJSON(url)
		.done(function(data) {
			if (typeof data.status == 'undefined') {
				if (myWidth < data.image_width) {
					ratio=myWidth/data.image_width;
					data.image_width  = parseInt(data.image_width  * ratio);
					data.image_height = parseInt(data.image_height * ratio);
					data.graph_width  = parseInt(data.graph_width  * ratio);
					data.graph_height = parseInt(data.graph_height * ratio);
					data.graph_top    = parseInt(data.graph_top  * ratio);
					data.graph_left   = parseInt(data.graph_left * ratio);
				}

				$('#wrapper_'+data.local_graph_id).empty().append(cactiGraphImage(data));

				$('#graph_'+data.local_graph_id).zoom({
					inputfieldStartTime : 'date1',
					inputfieldEndTime : 'date2',
					serverTimeOffset : timeOffset
				});

				data = undefined;
			} else {
				getPresentHTTPError(data);
			}
		})
		.fail(function(data) {
			getPresentHTTPError(data);
		}
	);
}

function labelVisibleGraphActions() {
	// Visible icons keep their tooltips and also expose names to assistive technology.
	$('.graphDrillDownAlways .iconWrapper a').each(function () {
		var link = $(this);
		var currentLabel = link.attr('aria-label');
		var generatedLabel = link.attr('data-graph-action-label');
		if (currentLabel && currentLabel !== generatedLabel) {
			return;
		}
		var label = link.attr('title') || link.find('i[title], img[title]').first().attr('title');
		if (label) {
			link.attr('aria-label', label);
			link.attr('data-graph-action-label', label);
		}
	});
}

function initGraphDrilldown() {
	// Common graph drilldown behaviour for every theme (styled in graph_drilldown.css).
	// A hamburger glyph over the graph's top-right toggles the action icons; they
	// close on a second click, on moving off the graph image, or on an outside click.
	$(document).off('.graphdd');

	labelVisibleGraphActions();

	$(document).on('keydown.graphdd', function (event) {
		if (event.keyCode == 27 && typeof spikeKillClose == 'function' && typeof spikeKillAnchor != 'undefined' && spikeKillAnchor) {
			var anchor = $(spikeKillAnchor);
			if (anchor.closest('.graphDrillDownAlways').length) {
				spikeKillClose();
				anchor.trigger('focus');
			}
		}
	});

	// Turn the icon strip into a labelled menu the first time a graph's strip is
	// opened: each action becomes a row of its glyph followed by the text taken
	// from the glyph's title.  Done here (not at page load) so only the single
	// open strip is touched - never all graphs - and only once per strip.  The
	// core icons and plugin-contributed ones share the .iconLink / inner <i title>
	// convention, so a plugin's icons are labelled without the plugin changing.
	function labelGraphDrilldownIcons(container) {
		var wrapper = container.find('.iconWrapper');

		if (wrapper.data('ddLabeled')) {
			return;
		}

		wrapper.find('br').remove();

		wrapper.find('.iconLink').each(function () {
			var link  = $(this);
			// Core icons carry the drillDown class; a plugin-contributed glyph may
			// not, so fall back to the first titled <i> in the link.
			var glyph = link.find('.drillDown').first();
			if (glyph.length == 0) {
				glyph = link.find('i[title]').first();
			}
			var label = glyph.attr('title') || link.attr('title') || $.trim(link.text());

			if (label != '' && link.find('.iconLabel').length == 0) {
				// The visible label replaces the tooltip, so strip the title from the
				// row and glyph to suppress the duplicate native/jQuery-UI tooltip.
				link.removeAttr('title');
				glyph.removeAttr('title').attr('aria-hidden', 'true');
				link.prepend($('<span class="iconLabel"></span>').text(label));
			}
		});

		wrapper.data('ddLabeled', true);
	}

	$(document).on('click.graphdd', '.graphDrillDownToggle .graphDrillDownMenu', function (event) {
		event.preventDefault();
		event.stopPropagation();

		var menu      = $(this);
		var container = menu.closest('.graphDrillDownToggle');
		var willOpen  = !container.hasClass('open');

		$('.graphDrillDownToggle.open').not(container).each(function () {
			closeGraphDrilldown($(this));
		});

		if (willOpen) {
			container.addClass('open');
			container.closest('.graphWrapperOuter').addClass('graphDrillActive');
			menu.attr('aria-expanded', 'true');
			labelGraphDrilldownIcons(container);
		} else {
			closeGraphDrilldown(container);
		}
	});

	$(document).on('keydown.graphdd', '.graphDrillDownToggle .graphDrillDownMenu', function (event) {
		if (event.keyCode == 13 || event.keyCode == 32) {
			event.preventDefault();
			$(this).trigger('click');
		}
	});

	// The hamburger is revealed only while the pointer is over this graph's image or
	// the toggle overlaid on its top-right.  A grace period lets the pointer dip off
	// and back (including onto the toggle) without hiding, and a native tooltip's
	// spurious mouseleave is ignored by re-checking real hover.
	var graphDrilldownCloseTimer;

	function graphDrilldownToggleFor(el) {
		return $(el).closest('.graphWrapperOuter').find('.graphDrillDownToggle');
	}

	function graphDrilldownStillHovered(toggle) {
		// A pending close timer can run after the graph area has been reloaded
		// (Details/Time View), leaving the toggle or its image detached.  Use the
		// native Element.matches(':hover') instead of jQuery's :hover, which
		// delegates to Sizzle for a node outside the document and throws
		// "unsupported pseudo: hover"; a detached node is treated as not hovered.
		function hovered($el) {
			var node = $el && $el.length ? $el[0] : null;

			return node != null && node.isConnected && node.matches(':hover');
		}

		return hovered(toggle) || hovered(toggle.closest('.graphWrapperOuter').find('.graphimage'));
	}

	function graphDrilldownHide(toggle) {
		if (toggle.find('.iconWrapper :focus, .graphDrillDownMenu:focus-visible').length > 0) {
			return;
		}

		toggle.removeClass('reveal');

		if (toggle.hasClass('open')) {
			closeGraphDrilldown(toggle);
		}

		// Keyboard focus is left intact: the menu is revealed for keyboard
		// users via :focus-visible (not :focus), so a mouse click never latches
		// the reveal and there is nothing to blur away on pointer exit.
	}

	$(document).on('mouseenter.graphdd', '.graphimage, .graphDrillDownToggle', function () {
		clearTimeout(graphDrilldownCloseTimer);

		var toggle = $(this).hasClass('graphDrillDownToggle') ? $(this) : graphDrilldownToggleFor(this);

		// Entering a graph hides every other graph's hamburger and closes its strip.
		$('.graphDrillDownToggle').not(toggle).each(function () {
			graphDrilldownHide($(this));
		});

		toggle.addClass('reveal');
	});

	$(document).on('mouseleave.graphdd', '.graphimage, .graphDrillDownToggle', function () {
		var toggle = $(this).hasClass('graphDrillDownToggle') ? $(this) : graphDrilldownToggleFor(this);

		clearTimeout(graphDrilldownCloseTimer);

		graphDrilldownCloseTimer = setTimeout(function () {
			if (!graphDrilldownStillHovered(toggle)) {
				graphDrilldownHide(toggle);
			}
		}, 500);
	});

	$(document).on('click.graphdd', function (event) {
		if ($(event.target).closest('.graphDrillDownToggle').length == 0) {
			$('.graphDrillDownToggle.open').each(function () {
				closeGraphDrilldown($(this));
			});
		}
	});

	$(document).on('keydown.graphdd', '.graphDrillDownToggle', function (event) {
		if (event.keyCode == 27) {
			var toggle = $(this);
			closeGraphDrilldown(toggle);
			toggle.find('.graphDrillDownMenu').trigger('focus');
		}
	});

	$(document).on('focusout.graphdd', '.graphDrillDownToggle', function () {
		var toggle = $(this);
		setTimeout(function () {
			if (!graphDrilldownStillHovered(toggle)) {
				graphDrilldownHide(toggle);
			}
		}, 0);
	});
}

function closeGraphDrilldown(container) {
	// Return focus before hiding the action that currently owns it.
	if (container.find('.iconWrapper :focus').length > 0) {
		container.find('.graphDrillDownMenu').trigger('focus');
	}

	container.removeClass('open');
	container.closest('.graphWrapperOuter').removeClass('graphDrillActive');
	container.find('.graphDrillDownMenu').attr('aria-expanded', 'false');

	// Close an open SpikeKill submenu so it is not orphaned with the strip.
	if (typeof spikeKillClose == 'function') {
		spikeKillClose();
	}
}

function initializeGraphs(disable_cache) {
	disable_cache = (typeof disable_cache == 'undefined') ? false : true;

	$.ajaxQ.abortAll();

	$('a[id$="_mrtg"]').each(function() {
		var graph_id = $(this).attr('id').replace('graph_','').replace('_mrtg','');

		$(this).attr('href', urlPath + 'graph.php?local_graph_id=' + graph_id);

		$(this).rebind('click', function(event) {
			var graph_id=$(this).attr('id').replace('graph_','').replace('_mrtg','');

			event.preventDefault();
			event.stopPropagation();

			closeDateFilters();

			var url = urlPath + 'graph.php?local_graph_id=' + graph_id + '&header=false';

			$.ajaxQ.abortAll();
			$.get(url)
				.done(function(data) {
					checkForRedirects(data);

					$('#main').empty().hide();
					// The former current-page crumb becomes the return link from the detail view.
					$('#breadcrumbs > li:last-child > a[href="#"]').attr('href', window.location.href);
					$('#breadcrumbs').append('<li><a id="nav_mrgt" href="#">'+timeGraphView+'</a></li>');
					$('div[class^="ui-"]').remove();
					$('#main').html(data);
					applySkin();
					clearTimeout(myRefresh);
				})
				.fail(function(data) {
					getPresentHTTPErrorOrRedirect(data, url);
				}
			);
		});
	});

	// Get these outside of the each to reduce calls
	var timestampDate1 = getGraphFilterTimestamp(window.graph_start, $('#date1').val());
	var timestampDate2 = getGraphFilterTimestamp(window.graph_end, $('#date2').val());

	$('a[id$="_csv"]').each(function() {
		var graph_id=$(this).attr('id').replace('graph_','').replace('_csv','');

		// Disable context menu
		$(this).children().contextmenu(function() {
			return false;
		});

		var url = urlPath +
			'graph_xport.php'  +
			'?local_graph_id=' + graph_id +
			'&rra_id=0'        +
			'&view_type=tree'  +
			'&graph_start='    + timestampDate1 +
			'&graph_end='      + timestampDate2;

		$(this).attr('href', url);

		$(this).rebind('click', function(event) {
			var graph_id = $(this).attr('id').replace('graph_','').replace('_csv','');
			event.preventDefault();
			event.stopPropagation();

			document.location = urlPath +
				'graph_xport.php'  +
				'?local_graph_id=' + graph_id+
				'&rra_id=0'        +
				'&view_type=tree'  +
				'&graph_start='    + timestampDate1+
				'&graph_end='      + timestampDate2;

			Pace.stop();
		});
	});

	$('#form_graph_view').rebind('submit', function(event) {
		event.preventDefault();
		event.stopPropagation();
		applyGraphFilter();
	});

	var mainWidth = getMainWidth() - 30;
	var myColumns = $('#columns').val();
	var isThumb   = $('#thumbnails').is(':checked');
	var myWidth   = (mainWidth-(30*myColumns))/myColumns;
	var numGraphs = $('.graphWrapper').length;

	$('.graphWrapper').each(function() {
		var graph_id = $(this).attr('graph_id');
		if (!(graph_id > 0)) {
			graph_id=$(this).attr('id').replace('wrapper_','');
		}

		var rra_id = $(this).attr('rra_id');
		if (!(rra_id > 0)) {
			rra_id=0;
		}

		var graph_start = $(this).attr('graph_start') || '';
		var graph_end = $(this).attr('graph_end') || '';
		// Graph lists use the current date filters; detailed panels keep their own ranges.
		if (rra_id == 0 && $('#date1').length && $('#date2').length &&
			timestampDate1 > 0 && timestampDate2 > timestampDate1) {
			graph_start = timestampDate1;
			graph_end = timestampDate2;
		}

		var graph_height = $(this).attr('graph_height');
		var graph_width  = $(this).attr('graph_width');
		var error_url    = urlPath + 'graph_view.php';

		closeDateFilters();

		var url = urlPath + 'graph_json.php' +
			'?rra_id='         +rra_id +
			'&local_graph_id=' + graph_id +
			'&graph_start='    + graph_start +
			'&graph_end='      + graph_end +
			'&graph_height='   + graph_height +
			'&graph_width='    + graph_width +
			(disable_cache ? '&disable_cache=true':'') +
			(isThumb ? '&graph_nolegend=true':'');

		$.getJSON(url)
			.done(function(data) {
				if (myWidth < data.image_width) {
					ratio = myWidth/data.image_width;

					data.image_width  = parseInt(data.image_width  * ratio);
					data.image_height = parseInt(data.image_height * ratio);
					data.graph_width  = parseInt(data.graph_width  * ratio);
					data.graph_height = parseInt(data.graph_height * ratio);
					data.graph_top    = parseInt(data.graph_top  * ratio);
					data.graph_left   = parseInt(data.graph_left * ratio);
				}

				var wrapper_id = '#wrapper_'+data.local_graph_id;

				if (rra_id > 0) {
					wrapper_id += '[rra_id=\'' + data.rra_id + '\']';
				}

				$(wrapper_id).empty().append(cactiGraphImage(data));

				var graph_id = '#graph_'+data.local_graph_id;
				if (rra_id > 0) {
					graph_id += '[rra_id=\'' + data.rra_id + '\']';
				}

				$(graph_id).zoom({
					inputfieldStartTime : 'date1',
					inputfieldEndTime : 'date2',
					serverTimeOffset : timeOffset
				});

				if (typeof realtimeArray != 'undefined') {
					realtimeArray[data.local_graph_id] = false;
					setRealtimeLabel(data.local_graph_id, false);
				}

				if (!--numGraphs) {
					responsiveResizeGraphs();
				}

				data = undefined;
			})
			.fail(function(data) {
				getPresentHTTPErrorOrRedirect(data, error_url);
			}
		);
	});

	$('#realtimeoff').rebind('click', function() {
		stopRealtime();
	});

	$('#ds_step').rebind('change', function() {
		realtimeGrapher();
	});

	$('a[id$="_util"]').each(function() {
		var graph_id = $(this).attr('id').replace('graph_','').replace('_util','');

		$(this).attr('href', urlPath +
			'graph.php'    +
			'?action=zoom' +
			'&rra_id=0'    +
			'&local_graph_id=' + graph_id +
			'&graph_start='    + timestampDate1 +
			'&graph_end='      + timestampDate2);

		$(this).rebind('click', function(event) {
			var graph_id = $(this).attr('id').replace('graph_','').replace('_util','');

			event.preventDefault();
			event.stopPropagation();

			closeDateFilters();

			var url = urlPath + 'graph.php' +
				'?action=zoom'  +
				'&header=false' +
				'&rra_id=0'     +
				'&local_graph_id=' + graph_id +
				'&graph_start='    + getGraphFilterTimestamp(window.graph_start, $('#date1').val()) +
				'&graph_end='      + getGraphFilterTimestamp(window.graph_end, $('#date2').val());

			$.ajaxQ.abortAll();
			$.get(url)
				.done(function(data) {
					checkForRedirects(data);

					$('#main').empty().hide();
					$('div[class^="ui-"]').remove();
					$('#main').html(data);
					$('#breadcrumbs').append('<li><a id="nav_butil" href="#">'+utilityView+'</a></li>');
					applySkin();
					clearTimeout(myRefresh);
				})
				.fail(function(data) {
					getPresentHTTPErrorOrRedirect(data, url);
				}
			);
		});
	});

	$('a[id$="_realtime"]').each(function() {
		// Disable right click
		$(this).children().on('contextmenu', function(event) {
			return false;
		});

		$(this).rebind('click', function(event) {
			var graph_id = $(this).attr('id').replace('graph_','').replace('_realtime','');

			event.preventDefault();
			event.stopPropagation();

			if (realtimeArray[graph_id]) {
				$('#wrapper_'+graph_id).html(keepRealtime[graph_id]).change();
				setRealtimeLabel(graph_id, false);

				$('#graph_'+graph_id).tooltip().zoom({
					inputfieldStartTime : 'date1',
					inputfieldEndTime : 'date2',
					serverTimeOffset : timeOffset
				});

				realtimeArray[graph_id] = false;
				setFilters();
			} else {
				keepRealtime[graph_id]  = $('#wrapper_'+graph_id).html();
				setRealtimeLabel(graph_id, true);
				realtimeArray[graph_id] = true;
				setFilters();
				realtimeGrapher();
			}

			closeGraphDrilldown($(this).closest('.graphDrillDownToggle'));
		});
	});
}

$.widget('ui.tooltip', $.ui.tooltip, {
	_create: function() {
		this._on( {
			mouseover: 'open',
			focusin: 'open'
		} );

		// IDs of generated tooltips, needed for destroy
		this.tooltips = {};

		// IDs of parent tooltips where we removed the title attribute
		this.parents = {};

		// Append the aria-live region so tooltips announce correctly,
		// but only once !
		let liveRegion = $('[role=log].ui-helper-hidden-accessible');
		if ( liveRegion.length === 0 ) {
			this.liveRegion = $( '<div>' )
				.attr( {
					role: 'log',
					'aria-live': 'assertive',
					'aria-relevant': 'additions'
				} )
				.appendTo( this.document[ 0 ].body );
			this._addClass( this.liveRegion, null, 'ui-helper-hidden-accessible' );
		}else{
			this.liveRegion = liveRegion;
		}
		this.disabledTitles = $( [] );
	},
	// jQuery UI attaches a tooltip to the nearest .ui-front ancestor, such as a
	// dialog (jQuery UI #10739). There the dialog squeezes the tooltip width,
	// and any part outside a non-modal dialog stacks below the page content
	// next to it, so attach every tooltip to the body instead.
	_appendTo: function() {
		return $( this.document[ 0 ].body );
	},
	_open: function( event, target, content ) {
		var tooltipData, tooltip, delayedShow, a11yContent,
			positionOption = $.extend( {}, this.options.position );

		if ( !content ) {
			return;
		}

		// Content can be updated multiple times. If the tooltip already
		// exists, then just update the content and bail.
		tooltipData = this._find( target );
		if ( tooltipData ) {
			tooltipData.tooltip.find( '.ui-tooltip-content' ).html( content );
			return;
		}

		// If we have a title, clear it to prevent the native tooltip
		// we have to check first to avoid defining a title if none exists
		// (we don't want to cause an element to start matching [title])
		//
		// We use removeAttr only for key events, to allow IE to export the correct
		// accessible attributes. For mouse events, set to empty string to avoid
		// native tooltip showing up (happens only when removing inside mouseover).
		if ( target.is( '[title]' ) ) {
			if ( event && event.type === 'mouseover' ) {
				target.attr( 'title', '' );
			} else {
				target.removeAttr( 'title' );
			}
		}

		tooltipData = this._tooltip( target );
		tooltip = tooltipData.tooltip;
		this._addDescribedBy( target, tooltip.attr( 'id' ) );
		tooltip.find( '.ui-tooltip-content' ).html( content );

		// Support: Voiceover on OS X, JAWS on IE <= 9
		// JAWS announces deletions even when aria-relevant="additions"
		// Voiceover will sometimes re-read the entire log region's contents from the beginning
		this.liveRegion.empty();
		a11yContent = $( '<div>' ).html( tooltip.find( '.ui-tooltip-content' ).html() );
		a11yContent.removeAttr( 'name' ).find( '[name]' ).removeAttr( 'name' );
		a11yContent.removeAttr( 'id' ).find( '[id]' ).removeAttr( 'id' );
		a11yContent.appendTo( this.liveRegion );

		function position( event ) {
			positionOption.of = event;
			if ( tooltip.is( ':hidden' ) ) {
				return;
			}
			tooltip.position( positionOption );
		}
		if ( this.options.track && event && /^mouse/.test( event.type ) ) {
			this._on( this.document, {
				mousemove: position
			} );

			// trigger once to override element-relative positioning
			position( event );
		} else {
			tooltip.position( $.extend( {
				of: target
			}, this.options.position ) );
		}

		tooltip.hide();

		this._show( tooltip, this.options.show );

		// Handle tracking tooltips that are shown with a delay (#8644). As soon
		// as the tooltip is visible, position the tooltip using the most recent
		// event.
		// Adds the check to add the timers only when both delay and track options are set (#14682)
		if ( this.options.track && this.options.show && this.options.show.delay ) {
			delayedShow = this.delayedShow = setInterval( function() {
				if ( tooltip.is( ':visible' ) ) {
					position( positionOption.of );
					clearInterval( delayedShow );
				}
			}, 13 );
		}

		this._trigger( 'open', event, { tooltip: tooltip } );
	},
})

$.widget('custom.languageselect', $.ui.selectmenu, {
	_renderItem: function(ul, item) {
		var li = $('<li>');
		var wrapper = $('<div>', { text: item.label });
		if (item.disabled) {
			li.addClass( 'ui-state-disabled' );
		}

		$('<span>', {
			style: item.element.attr('data-style') + ';float:right',
			'class': 'right fi fis ' + item.element.attr('data-class')
		}).appendTo(wrapper);

		return li.append(wrapper).appendTo(ul);
	}
});

// combobox example borrowed from jqueryui
$.widget('custom.dropcolor', {
	_create: function() {
		this.wrapper = $('<span style="display:inline-flex"><span class="ui-select-text"><div id="bgc" class="ui-icon color-icon" style="margin-left:2px;margin-right:3px;"></div></span></span>')
		.addClass('ui-selectmenu-button ui-selectmenu-button-closed ui-corner-all ui-button ui-widget')
		.insertAfter(this.element);

		this.element.hide();
		this._createAutocomplete();
		this._createShowAllButton();
	},

	_createAutocomplete: function() {
		var selected = this.element.children(':selected');
		var value  = selected.val() ? selected.text() : '';
		var regExp = /\(([^)]+)\)/;
		var hex    = regExp.exec(value);

		if (hex != null) {
			this.wrapper.find('#bgc').css('background-color', '#'+hex[1]);
		}
		// GHSA-9x9h-2577-9w86: build the input as a node so a colour name cannot
		// break out of the value attribute once the browser decodes the entities.
		this.input = $('<input>', {
			'class': 'ui-autocomplete-input ui-state-default ui-selectmenu-text',
			style: 'background:transparent;border:0px;padding:0px;padding-left:24px;margin-left:-24px',
			value: value
		})
		.appendTo(this.wrapper)
		.on('click', function() {
			$(this).autocomplete('search', '');
		})
		.autocomplete({
			delay: 0,
			minLength: 0,
			source: $.proxy(this, '_source'),
			select: $.proxy(this, '_select'),
			search: function() {
				$(this).data('ui-autocomplete').menu.bindings = $();
			},
			close: function() {
				$(this).data('ui-autocomplete').menu.bindings = $();
			},
			create: function() {
				$(this).data('ui-autocomplete')._renderItem = function(ul, item) {
					// GHSA-9x9h-2577-9w86: build nodes and insert the label as text,
					// dropping the parseHTML round-trip, so a decoded colour name
					// cannot be re-parsed as HTML.
					var regExp = /\(([^)]+)\)/;
					var hex    = regExp.exec(item.label);
					var icon   = $('<span>', { 'class': 'ui-icon color-icon' });

					if (hex !== null) {
						icon.css('background-color', '#' + hex[1]);
					}

					return $('<li>').attr('data-value', item.value)
						.append($('<div>').append(icon).append(document.createTextNode(item.label)))
						.appendTo(ul);
				}

				$(this).data('ui-autocomplete')._resizeMenu = function () {
					var ul = this.menu.element;
					ul.outerWidth('220px');
				}
			}
		});

		this._on(this.input, {
			autocompleteselect: function(event, ui) {
				ui.item.option.selected = true;
				this._trigger('select', event, {
					item: ui.item.option
				});
			},

			autocompletechange: '_removeIfInvalid'
		});
	},

	_select: function(event, ui) {
		var regExp = /\(([^)]+)\)/;
		var hex    = regExp.exec(ui.item.label);
		var id     = $(ui.item.option).attr('value');

		if (hex !== null) {
			color = hex[1];
			this.wrapper.find('#bgc').css('background-color', '#'+color);
			this.wrapper.find('input').val(ui.item.value);
		} else {
			this.wrapper.find('#bgc').css('background-color', '');
			this.wrapper.find('input').val(ui.item.value);
		}
	},

	_createShowAllButton: function() {
		var input = this.input;
		var wasOpen = false;

		$('<span>')
		.attr('tabIndex', -1)
		.appendTo(this.wrapper)
		.addClass('ui-icon ui-icon-triangle-1-s ui-selectmenu-icon')
		.on('mousedown', function() {
			wasOpen = input.autocomplete('widget').is(':visible');
		})
		.on('click', function() {
			input.trigger('focus');

			// Close if already visible
			if (wasOpen) {
				return;
			}

			input.autocomplete('search', '');
		});
	},

	_source: function(request, response) {
		var matcher = new RegExp($.ui.autocomplete.escapeRegex(request.term), 'i');
		results = this.element.children('option').map(function() {
			var text = $(this).text();
			if (this.value && (!request.term || matcher.test(text))) {
				return {
					label: text,
					value: text,
					option: this
				};
			}
		});

		response(results);
	},

	_removeIfInvalid: function(event, ui) {
		// Selected an item, nothing to do
		if (ui.item) {
			return;
		}

		// Search for a match (case-insensitive)
		var value = this.input.val();
		var valueLowerCase = value.toLowerCase();
		var valid = false;

		this.element.children('option').each(function() {
			if ($(this).text().toLowerCase() === valueLowerCase) {
				this.selected = valid = true;
				return false;
			}
		});

		// Found a match, nothing to do
		if (valid) {
			return;
		}

		// Remove invalid value
		this.input.val('');
		this.element.val('');
		this._delay(function() {
			this.input.tooltip('close').attr('title', '');
		}, 2500 );
		this.input.autocomplete('instance').term = '';
	},

	_destroy: function() {
		this.wrapper.remove();
		this.element.show();
	}
});

function expandClipboardSection(section) {
	var isVisible = section.is(':visible');
	if (!isVisible) {
		section.slideDown('fast');
	}

	var children = section.find('table').each(function (i) {
		expandClipboardSection($(this));
	});
}

function copyToClipboard(containerId) {
	var clipboardDataId = containerId.replace('copyToClipboard','clipboardData');
	var clipboardData   = document.getElementById(clipboardDataId);

	var messageWidth = $(window).width();
	if (messageWidth > 350) {
		messageWidth = 350;
	} else {
		messageWidth -= 50;
	}

	if (clipboardData == null) {
		$('body').append('<div style="display:none;" id="clipboardMessage" title="'+clipboard+'">'+clipboardCopyFailed+'<br/><br/>'+clipboardID+': '+clipboardDataId+'</div>');

		$('#clipboardMessage').dialog({
			resizable: false,
			draggable: false,
			height: 170,
			width: messageWidth,
			buttons: {
				Ok: function() {
					$(this).dialog('close');
					$('#clipboardMessage').remove();
				}
			}
		});

		$('#clipboardMessage').dialog('open');
	} else if (!document.queryCommandSupported('copy')) {
		$('body').append('<div style="display:none;" id="clipboardMessage" title="'+clipboard+'">'+clipboardNotAvailable+'</div>');

		$('#clipboardMessage').dialog({
			resizable: false,
			draggable: false,
			height: 120,
			width: messageWidth,
			buttons: {
				Ok: function() {
					$(this).dialog('close');
					$('#clipboardMessage').remove();
				}
			}
		});

		$('#clipboardMessage').dialog('open');
	} else {
		var clipboardHeaderId = containerId.replace('copyToClipboard','clipboardHeader');
		var clipboardHeader   = document.getElementById(clipboardHeaderId);

		if (clipboardData != null) {
			expandClipboardSection($(clipboardData));
		}

		if (clipboardHeader != null) {
			expandClipboardSection($(clipboardHeader));
		}

		// get Selection object from currently user selected text
		var selection = window.getSelection();

		// unselect any user selected text (if any)
		selection.removeAllRanges();

		// create new range object
		var range = document.createRange();

		// set range to encompass desired element text
		if (clipboardHeader == null) {
			range.selectNode(clipboardData);
		} else {
			range.selectNode(clipboardHeader);
		}

		// add range to Selection object to select it
		selection.addRange(range);

		var success = document.execCommand('copy');
		selection.removeAllRanges();

		var successMessage = (!success ? clipboardNotUpdated : clipboardUpdated);

		$('body').append('<div style="display:none;" id="clipboardMessage" title="'+clipboard+'">'+successMessage+'</div>');

		$('#clipboardMessage').dialog({
			resizable: false,
			draggable: false,
			height: 120,
			width: messageWidth,
			buttons: {
				Ok: function() {
					$(this).dialog('close');
					$('#clipboardMessage').remove();
				}
			}
		});

		$('#clipboardMessage').dialog('open');
	}
}

var snmp_password        = '';
var snmp_auth_protocol   = '';
var snmp_priv_protocol   = '';
var snmp_priv_passphrase = '';
var snmp_security_initialized = false;

function storeSNMPSecurity() {
	if ($('#snmp_version').val() == '3') {
		if ($('#snmp_auth_protocol').val() != '[None]') {
			snmp_auth_protocol = $('#snmp_auth_protocol').val();
			snmp_password      = $('#snmp_password').val();
		} else {
			snmp_auth_protocol = '';
			snmp_password      = '';
		}

		if ($('#snmp_priv_protocol').val() != '[None]') {
			snmp_priv_protocol   = $('#snmp_priv_protocol').val();
			snmp_priv_passphrase = $('#snmp_priv_passphrase').val();
		} else {
			snmp_priv_protocol   = '';
			snmp_priv_passphrase = '';
		}
	} else {
		$('#snmp_security_level').val(defaultSNMPSecurityLevel);
	}
}

function setSNMPSecurity() {
	if ($('#snmp_version').val() == '3') {
		if (!snmp_security_initialized) {
			if ($('#snmp_auth_protocol').val() == '[None]') {
				$('#snmp_security_level').val('noAuthNoPriv');
			} else if ($('#snmp_priv_protocol').val() == '[None]') {
				$('#snmp_security_level').val('authNoPriv');
			} else {
				$('#snmp_security_level').val('authPriv');
			}

			var selectmenu = ($('#snmp_security_level').selectmenu('instance') !== undefined);
			if (selectmenu) {
				$('#snmp_security_level').selectmenu('refresh');
			} else if ($('#snmp_security_level').hasClass('select2-hidden-accessible')) {
				$('#snmp_security_level').trigger('change.select2');
			}

			$('#snmp_password').on('keyup', function() {
				checkSNMPPassphrase('auth');
			});

			$('#snmp_password_confirm').on('keyup', function() {
				checkSNMPPassphraseConfirm('auth');
			});

			$('#snmp_priv_passphrase').on('keyup', function() {
				checkSNMPPassphrase('priv');
			});

			$('#snmp_priv_passphrase_confirm').on('keyup', function() {
				checkSNMPPassphraseConfirm('priv');
			});
		}

		snmp_security_initialized = true;
	}
}

function setSNMP() {
	// Select2 notifications also invoke DOM0 change handlers synchronously.
	if (setSNMP.rendering) {
		return;
	}

	setSNMP.rendering = true;
	try {
		var snmp_version = $('#snmp_version').val();

		storeSNMPSecurity();
		setSNMPSecurity();

		switch(snmp_version) {
			case '0': // Not in Use
				$('#row_snmp_username').hide();
				$('#row_snmp_password').hide();
				$('#row_snmp_community').hide();
				$('#row_snmp_security_level').hide();
				$('#row_snmp_auth_password').hide();
				$('#row_snmp_auth_protocol').hide();
				$('#row_snmp_priv_passphrase').hide();
				$('#row_snmp_priv_protocol').hide();
				$('#row_snmp_engine_id').hide();
				$('#row_snmp_context').hide();
				$('#row_snmp_port').hide();
				$('#row_snmp_timeout').hide();
				$('#row_max_oids').hide();
				$('#row_bulk_walk_size').hide();

				if ($('#row_snmp_engine_id')) {
					$('#row_snmp_engine_id').hide();
				}

				if ($('#row_snmp_retries')) {
					$('#row_snmp_retries').hide();
				}

				break;
			case '1': // SNMP v1
			case '2': // SNMP v2c
				$('#row_snmp_username').hide();
				$('#row_snmp_password').hide();
				$('#row_snmp_community').show();
				$('#row_snmp_security_level').hide();
				$('#row_snmp_auth_password').hide();
				$('#row_snmp_auth_protocol').hide();
				$('#row_snmp_priv_passphrase').hide();
				$('#row_snmp_priv_protocol').hide();
				$('#row_snmp_engine_id').hide();
				$('#row_snmp_context').hide();
				$('#row_snmp_port').show();
				$('#row_snmp_timeout').show();
				$('#row_max_oids').show();
				$('#row_bulk_walk_size').show();

				if ($('#row_snmp_engine_id')) {
					$('#row_snmp_engine_id').hide();
				}

				if ($('#row_snmp_retries')) {
					$('#row_snmp_retries').show();
				}

				break;
			case '3': // SNMP v3
				$('#row_snmp_username').show();
				$('#row_snmp_password').show();
				$('#row_snmp_community').hide();
				$('#row_snmp_security_level').show();
				$('#row_snmp_auth_password').show();
				$('#row_snmp_auth_protocol').show();
				$('#row_snmp_priv_passphrase').show();
				$('#row_snmp_priv_protocol').show();
				$('#row_snmp_engine_id').show();
				$('#row_snmp_context').show();
				$('#row_snmp_port').show();
				$('#row_snmp_timeout').show();
				$('#row_max_oids').show();
				$('#row_bulk_walk_size').show();

				if ($('#row_snmp_engine_id')) {
					$('#row_snmp_engine_id').show();
				}

				if ($('#row_snmp_retries')) {
					$('#row_snmp_retries').show();
				}

				if ($('#snmp_security_level').val() == 'noAuthNoPriv') {
					$('#snmp_auth_protocol option[value*="None"').prop('disabled', false);
					$('#snmp_priv_protocol option[value*="None"').prop('disabled', false);

					if ($('#snmp_auth_protocol').val() != '[None]') {
						snmp_auth_protocol   = $('#snmp_auth_protocol').val();
						snmp_password        = $('#snmp_password').val();
					}

					if ($('#snmp_priv_protocol').val() != '[None]') {
						snmp_priv_protocol   = $('#snmp_priv_protocol').val();
						snmp_priv_passphrase = $('#snmp_priv_passphrase').val();
					}

					$('#snmp_auth_protocol').val('[None]');
					$('#snmp_priv_protocol').val('[None]');
					$('#row_snmp_auth_protocol').hide();
					$('#row_snmp_priv_protocol').hide();
					$('#row_snmp_password').hide();
					$('#row_snmp_priv_passphrase').hide();
				} else if ($('#snmp_security_level').val() == 'authNoPriv') {
					$('#snmp_auth_protocol option[value*="None"').prop('disabled', false);
					$('#snmp_priv_protocol option[value*="None"').prop('disabled', false);

					if ($('#snmp_priv_protocol').val() != '[None]') {
						snmp_priv_protocol   = $('#snmp_priv_protocol').val();
						snmp_priv_passphrase = $('#snmp_priv_passphrase').val();
					}

					if (snmp_auth_protocol != '[None]' && snmp_auth_protocol != '' && $('#snmp_auth_protocol').val() == '[None]') {
						$('#snmp_auth_protocol').val(snmp_auth_protocol);
						$('#snmp_password').val(snmp_password);
						$('#snmp_password_confirm').val(snmp_password);
					} else if ($('#snmp_auth_protocol').val() == '[None]' || $('#snmp_auth_protocol').val() == '') {
						if (defaultSNMPAuthProtocol == '' || defaultSNMPAuthProtocol == '[None]') {
							$('#snmp_auth_protocol').val('MD5');
						} else {
							$('#snmp_auth_protocol').val(defaultSNMPAuthProtocol);
						}
					}

					$('#snmp_priv_protocol').val('[None]');
					$('#row_snmp_priv_protocol').hide();
					$('#row_snmp_priv_passphrase').hide();

					$('#snmp_auth_protocol option[value*="None"').prop('disabled', true);
					$('#snmp_priv_protocol option[value*="None"').prop('disabled', false);
					checkSNMPPassphrase('auth');
				} else {
					$('#snmp_auth_protocol option[value*="None"').prop('disabled', false);
					$('#snmp_priv_protocol option[value*="None"').prop('disabled', false);

					if (snmp_auth_protocol != '' && $('#snmp_auth_protocol').val() == '[None]') {
						$('#snmp_auth_protocol').val(snmp_auth_protocol);
						$('#snmp_password').val(snmp_password);
						$('#snmp_password_confirm').val(snmp_password);
					} else if ($('#snmp_auth_protocol').val() == '[None]' || $('#snmp_auth_protocol').val() == '') {
						if (defaultSNMPAuthProtocol == '' || defaultSNMPAuthProtocol == '[None]') {
							$('#snmp_auth_protocol').val('MD5');
						} else {
							$('#snmp_auth_protocol').val(defaultSNMPAuthProtocol);
						}
					}

					if (snmp_priv_protocol != '' && $('#snmp_priv_protocol').val() == '[None]') {
						$('#snmp_priv_protocol').val(snmp_priv_protocol);
						$('#snmp_priv_passphrase').val(snmp_priv_passphrase);
						$('#snmp_priv_passphrase_confirm').val(snmp_priv_passphrase);
					} else if ($('#snmp_priv_protocol').val() == '[None]' || $('#snmp_priv_protocol').val() == '') {
						if (defaultSNMPPrivProtocol == '' || defaultSNMPPrivProtocol == '[None]') {
							$('#snmp_priv_protocol').val('DES');
						} else {
							$('#snmp_priv_protocol').val(defaultSNMPPrivProtocol);
						}
					}

					$('#snmp_auth_protocol option[value*="None"').prop('disabled', true);
					$('#snmp_priv_protocol option[value*="None"').prop('disabled', true);
					checkSNMPPassphrase('auth');
					checkSNMPPassphrase('priv');
				}

				if ($('#snmp_auth_protocol').val() == '[None]') {
					$('#row_snmp_password').hide();
					$('#snmp_password').val('');
					$('#snmp_password_confirm').val('');
				}

				if ($('#snmp_priv_protocol').val() == '[None]') {
					$('#row_snmp_priv_passphrase').hide();
					$('#snmp_priv_passphrase').val('');
					$('#snmp_priv_passphrase_confirm').val('');
				}

				selectmenu = ($('#snmp_security_level').selectmenu('instance') !== undefined);
				if (selectmenu) {
					$('#snmp_security_level').selectmenu('refresh');
					$('#snmp_auth_protocol').selectmenu('refresh');
					$('#snmp_priv_protocol').selectmenu('refresh');
				}

				if ($('#snmp_security_level').hasClass('select2-hidden-accessible')) {
					$('#snmp_security_level').trigger('change.select2');
					$('#snmp_auth_protocol').trigger('change.select2');
					$('#snmp_priv_protocol').trigger('change.select2');
				}

				break;
		}

		// The cases above show rows by SNMP version. Keep a collapsed section collapsed,
		// or only some of its rows reappear (without the SNMP Version row itself).
		var snmpHeader = $('#row_snmp_version').prevAll('div.spacer').first();
		if (snmpHeader.hasClass('collapsed')) {
			snmpHeader.nextUntil('div.spacer', 'div.formRow').hide();
		}
	} finally {
		setSNMP.rendering = false;
	}
}

function checkSNMPPassphrase(type) {
	var minChars = 8;

	if (type == 'priv') {
		var pass = '#snmp_priv_passphrase';
		var conf = '#snmp_priv_passphrase_confirm';
		var span = 'priv';
	} else {
		var pass = '#snmp_password';
		var conf = '#snmp_password_confirm';
		var span = 'auth';
	}

	if ($(pass).val().length == 0) {
		$('#'+span).remove();
		$('#'+span+'conf').remove();
	} else if ($(pass).val().length < minChars) {
		$('#'+span).remove();
		$(pass).after('<span id="'+span+'"><i class="badpassword fa fa-times"></i><span style="padding-left:4px;">'+passwordTooShort+'<span></span>');
		checkSNMPPassphraseConfirm(type);
	} else {
		$('#'+span).remove();
		$(pass).after('<span id="'+span+'"><i class="goodpassword fa fa-check"></i><span style="padding-left:4px;">'+passwordPass+'</span></span>');
		checkSNMPPassphraseConfirm(type);
	}
}

function checkSNMPPassphraseConfirm(type) {
	var minChars = 8;

	if (type == 'priv') {
		var pass     = '#snmp_priv_passphrase';
		var conf     = '#snmp_priv_passphrase_confirm';
		var span     = 'priv';
		var spanconf = 'privconf';
	} else {
		var pass     = '#snmp_password';
		var conf     = '#snmp_password_confirm';
		var span     = 'auth';
		var spanconf = 'authconf';
	}

	if ($(conf).val().length < minChars) {
		var passphrase = $(pass).val();

		if (passphrase.indexOf($(conf).val()) == 0) {
			$('#'+spanconf).remove();
			$(conf).after('<span id="'+spanconf+'"><i class="badpassword fa fa-times"></i><span style="padding-left:4px;">'+passwordMatchTooShort+'<span></span>');
		} else {
			$('#'+spanconf).remove();
			$(conf).after('<span id="'+spanconf+'"><i class="badpassword fa fa-times"></i><span style="padding-left:4px;">'+passwordNotMatchTooShort+'<span></span>');
		}
	} else {
		if ($(pass).val() != $(conf).val()) {
			$('#'+spanconf).remove();
			$(conf).after('<span id="'+spanconf+'"><i class="badpassword fa fa-times"></i><span style="padding-left:4px;">'+passwordNotMatch+'</span></span>');
		} else {
			$('#'+span).remove();
			$('#'+spanconf).remove();
			$(pass).after('<span id="'+spanconf+'"><i class="goodpassword fa fa-check"></i><span style="padding-left:4px;">'+passwordMatch+'</span></span>');
		}
	}
}

/* resolves a dotted-path function name (e.g. 'Foo.bar') against context and invokes it;
 * used by select2-callback's opt-in $on_change contract */
function executeFunctionByName(functionName, context /*, args */) {
	var args       = Array.prototype.slice.call(arguments, 2);
	var namespaces = functionName.split('.');
	var func       = namespaces.pop();

	for (var i = 0; i < namespaces.length; i++) {
		context = context[namespaces[i]];
	}

	return context[func].apply(context, args);
}
