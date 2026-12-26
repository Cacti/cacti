/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2025 The Cacti Group                                 |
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
 * Audit Log page functions
 */

/**
 * Apply filter to audit log
 */
function audit_applyFilter() {
	var strURL = 'audit.php' +
		'?filter='+encodeURIComponent($('#filter').val())+
		'&rows='+encodeURIComponent($('#rows').val())+
		'&page='+encodeURIComponent($('#page').val())+
		'&event_page='+encodeURIComponent($('#event_page').val())+
		'&user_id='+encodeURIComponent($('#user_id').val())+
		'&header=false';
	loadPageNoHeader(strURL);
}

/**
 * Clear all filters
 */
function audit_clearFilter() {
	var strURL = 'audit.php?clear=1&header=false';
	loadPageNoHeader(strURL);
}

/**
 * Timer that opens or closes the event details
 */
var auditTimer = null;

/**
 * The event whose details are wanted, or null once the pointer has left it
 */
var auditRequest = null;

/**
 * Set while a closing dialog hands the keyboard focus back to its event
 */
var auditRestoring = false;

/**
 * Whether the details were opened from the keyboard rather than by hovering
 */
var auditKeyboard = false;

/**
 * Open dialog to display audit event details
 * @param {string} id - The audit event ID
 */
function audit_open_dialog(id) {
	auditRequest = id;

	$.get('audit.php?action=getdata&id='+encodeURIComponent(id), function(data) {
		// The pointer left the event while its details were loading
		if (auditRequest !== id) {
			return;
		}

		audit_close_dialog();

		var width = data.indexOf('narrow') > 0 ? 400 : 700;

		$('<div id="audit" style="display:none;"></div>')
			.attr('title', $('#form_audit').data('details-title'))
			.html(data)
			.appendTo('body')
			.dialog({
				minWidth: width,
				beforeClose: function() {
					auditRestoring = true;
					setTimeout(function() { auditRestoring = false; }, 0);
				},
				position: {
					my: 'left',
					at: 'right',
					of: $('span[id="event'+id+'"]')
				}
			});

		$('#audit').closest('.ui-dialog').hover(function() {
			clearTimeout(auditTimer);
		}, function() {
			// A keyboard user reading the details keeps them open; the dialog
			// takes the focus however it opened, so a hover is not one
			if (!auditKeyboard || !$.contains(this, document.activeElement)) {
				auditTimer = setTimeout(audit_close_dialog, 400);
			}
		}).on('focusin', function() {
			clearTimeout(auditTimer);
		});
	});
}

/**
 * Close audit dialog
 */
function audit_close_dialog() {
	if ($('#audit').length) {
		if ($('#audit').dialog('instance')) {
			$('#audit').dialog('destroy');
		}

		$('#audit').remove();
	}
}

/**
 * Initialize audit event handlers on document ready
 */
$(function() {
	// Filter change event handlers
	$('#event_page, #user_id, #rows').change(function() {
		audit_applyFilter();
	});

	$('#clear').click(function() {
		audit_clearFilter();
	});

	$('#purge').click(function() {
		if (!window.confirm($(this).data('confirm'))) {
			return;
		}

		loadPageUsingPost('audit.php?action=purge&header=false', {
			__csrf_magic: csrfMagicToken
		});
	});

	$('#syslog_test').click(function() {
		loadPageUsingPost('audit.php?action=syslog_test&header=false', {
			__csrf_magic: csrfMagicToken
		});
	});

	$('#syslog_retry').click(function() {
		if (!window.confirm($(this).data('confirm'))) {
			return;
		}

		loadPageUsingPost('audit.php?action=syslog_retry&header=false', {
			__csrf_magic: csrfMagicToken
		});
	});

	$('#export').click(function() {
		document.location = 'audit.php?action=export' +
			'&filter='+encodeURIComponent($('#filter').val())+
			'&event_page='+encodeURIComponent($('#event_page').val())+
			'&user_id='+encodeURIComponent($('#user_id').val());
	});

	// Go is the form's submit button, so the submit handler alone applies the filter
	$('#form_audit').submit(function(event) {
		event.preventDefault();
		audit_applyFilter();
	});

	// The event details open on hover, on keyboard focus, and on Enter or Space
	$('span[id^="event"]').on('mouseenter focus', function(event) {
		// Focus coming back from a closed dialog does not open it again
		if (event.type === 'focus' && auditRestoring) {
			return;
		}

		audit_close_dialog();

		auditKeyboard = event.type === 'focus';

		var id = $(this).attr('id').replace('event', '');

		if (auditTimer != null) {
			clearTimeout(auditTimer);
		}

		auditTimer = setTimeout(function() { audit_open_dialog(id); }, 400);
	}).on('keydown', function(event) {
		if (event.key === 'Enter' || event.key === ' ') {
			event.preventDefault();

			auditKeyboard = true;

			if (auditTimer != null) {
				clearTimeout(auditTimer);
			}

			audit_open_dialog($(this).attr('id').replace('event', ''));
		} else if (event.key === 'Escape') {
			auditRequest = null;
			audit_close_dialog();
		}
	}).on('mouseleave blur', function(event) {
		// Opening the details moves the keyboard focus into them
		if (event.type === 'blur' && $(event.relatedTarget).closest('.ui-dialog').find('#audit').length) {
			return;
		}

		auditRequest = null;

		if (auditTimer != null) {
			clearTimeout(auditTimer);
		}

		// Time to move onto the details, whose hover handler keeps them open
		auditTimer = setTimeout(audit_close_dialog, 400);
	});
});
