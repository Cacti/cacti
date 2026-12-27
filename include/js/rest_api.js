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

(function ($) {
	'use strict';

	if (!$ || $(document).data('restApiBound')) {
		return;
	}

	$(document).data('restApiBound', true);

	/* confirm single button forms in a modal jQuery UI dialog; once confirmed, the form submits for real */
	$(document).on('submit', 'form.restApiInline[data-confirm]', function (event) {
		var form = $(this);

		if (form.data('restApiConfirmed')) {
			form.removeData('restApiConfirmed');
			return;
		}

		event.preventDefault();
		event.stopImmediatePropagation();

		restApiConfirm(form, function () {
			form.data('restApiConfirmed', true).trigger('submit');
		});
	});

	/* copy a freshly created key */
	$(document).on('click', 'button.restApiCopy', function () {
		var input  = $('#' + $(this).attr('data-target'));
		var button = $(this);

		if (!input.length) {
			return;
		}

		var done = function () {
			var label = button.text();
			button.text('\u2713');
			setTimeout(function () { button.text(label); }, 1500);
		};

		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(input.val()).then(done);
		} else {
			input.trigger('select');
			document.execCommand('copy');
			done();
		}
	});

	/* download a freshly created key as a .env file, built in the browser so the key is not sent again */
	$(document).on('click', 'button.restApiDownload', function () {
		var button = $(this);
		var blob   = new Blob([button.attr('data-content')], { type: 'text/plain;charset=utf-8' });
		var url    = URL.createObjectURL(blob);
		var link   = $('<a>').attr({ href: url, download: button.attr('data-filename') }).css('display', 'none').appendTo('body');

		// native click: jQuery's trigger does not follow an anchor's href
		link[0].click();
		link.remove();

		setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
	});

	/* "All resources" and individual scopes are mutually exclusive */
	$(document).on('change', 'input.restApiScopeAll', function () {
		if (this.checked) {
			$(this).closest('form').find('input.restApiScope').prop('checked', false);
		}
	});

	$(document).on('change', 'input.restApiScope', function () {
		var form = $(this).closest('form');
		var any  = form.find('input.restApiScope:checked').length > 0;

		form.find('input.restApiScopeAll').prop('checked', !any);
	});

	/* filter selects submit their form */
	$(document).on('change', 'select.restApiAutoSubmit', function () {
		$(this.form).trigger('submit');
	});

	/* card toolbar pickers reload the page body with their value, like apcupsd's */
	$(document).on('change', 'select.restApiCardsReload', function () {
		var url = $(this).attr('data-url') + '&' + encodeURIComponent($(this).attr('data-param')) + '=' + encodeURIComponent(this.value);

		loadUrl({ url: url });
	});

	/* filter forms reload only the page body, like Cacti's own applyFilter() */
	$(document).on('submit', 'form.restApiFilter', function (event) {
		var form = $(this);
		var url  = form.attr('action') + '?' + form.serialize();

		event.preventDefault();

		loadUrl({ url: url });
	});

	/* help boxes fold away; the choice is remembered per box, like the syslog filters */
	$(document).on('click', '.restApiHelpBox .cactiTableTitleRow', function (event) {
		var box = $(this).closest('.restApiHelpBox');

		event.preventDefault();
		restApiHelpShow(box, box.hasClass('restApiFolded'), true);
	});

	/* the toggle is a link with role=button: Space activates it like Enter */
	$(document).on('keydown', '.restApiHelpBox a[role="button"]', function (event) {
		if (event.key === ' ' || event.key === 'Spacebar') {
			event.preventDefault();
			$(this).trigger('click');
		}
	});
})($);

/**
 * Ask for confirmation of a single button form in a modal jQuery UI
 * dialog titled and labelled after the form's button. A destructive
 * button (restApiDanger) gives the dialog's confirm button the same style.
 *
 * @param {jQuery}   form      The form with data-confirm.
 * @param {Function} onConfirm Called when the user confirms.
 */
function restApiConfirm(form, onConfirm) {
	var label     = form.attr('data-confirm-title') || form.find('button').first().text();
	var danger    = form.find('button.restApiDanger').length > 0;
	var confirmed = false;
	var $dialog   = $('<div class="restApiConfirm">').append($('<p>').text(form.attr('data-confirm')));

	$dialog.dialog({
		modal: true,
		appendTo: 'body',
		title: label,
		width: Math.min(460, $(window).width() - 40),
		resizable: false,
		close: function () {
			$dialog.dialog('destroy').remove();

			/* Cacti's submit debounce (layout.js) already disabled every submit button */
			if (!confirmed) {
				$('input[type="submit"], button[type="submit"]').each(function () {
					if ($(this).is(':data(ui-button)')) {
						$(this).button('enable');
					} else {
						$(this).prop('disabled', false);
					}
				});
			}
		},
		buttons: [
			{
				text: form.attr('data-cancel') || 'Cancel',
				click: function () {
					$dialog.dialog('close');
				}
			},
			{
				text: label,
				'class': danger ? 'restApiDanger' : '',
				click: function () {
					confirmed = true;
					$dialog.dialog('close');
					onConfirm();
				}
			}
		]
	});
}

/**
 * Open or fold a help box, update its chevron and keep its toggle
 * accessible: named after the section, with aria-expanded and
 * aria-controls describing the folded content.
 *
 * @param {jQuery}  box      The .restApiHelpBox.
 * @param {boolean} open     Whether to open it.
 * @param {boolean} remember Whether to store the choice.
 */
function restApiHelpShow(box, open, remember) {
	var icon    = box.find('.restApiHelpIcon');
	var toggle  = icon.closest('a');
	var content = box.find('table.cactiTable').first();

	box.toggleClass('restApiFolded', !open);
	icon.toggleClass('fa-chevron-down', !open).toggleClass('fa-chevron-up', open).attr('aria-hidden', 'true');

	toggle.attr({
		'role': 'button',
		'aria-label': box.attr('data-label') || '',
		'aria-expanded': open ? 'true' : 'false'
	});

	if (content.attr('id')) {
		toggle.attr('aria-controls', content.attr('id'));
	}

	if (remember) {
		try {
			localStorage.setItem('restApi.help.' + box.attr('data-help'), open ? 'open' : 'folded');
		} catch (error) {
			/* storage may be disabled */
		}
	}
}

/**
 * Connect the card dashboard (Usage, Status) to Cacti's shared card
 * controller, include/js/cards.js: refresh, maximize, remove, re-add and
 * drag to reorder, with the layout saved per user, plus refresh-all and an
 * auto-refresh interval saved per user, as apcupsd's dashboards have.
 * cards.js works on DOM elements, so the grid and cards are passed to it
 * unwrapped.
 */
function restApiCardsInit() {
	var $grid = $('#rest_api_cards');
	var grid  = $grid.get(0);

	if (!grid || !window.CactiCards || $grid.data('restApiInit')) {
		return;
	}

	var params  = $grid.data('params') || {};
	var catalog = $grid.data('catalog') || {};

	if (typeof params !== 'object' || typeof catalog !== 'object') {
		return;
	}

	$grid.data('restApiInit', true);

	var post = function (extra) {
		var data = $.extend({ __csrf_magic: window.csrfMagicToken, dash: $grid.attr('data-dash') }, params, extra);

		return $.post('rest_api.php', data, null, 'json');
	};

	var fetchCard = function (id) {
		return post({ action: 'card', card: id }).then(function (data) {
			return data && data.html ? data.html : null;
		});
	};

	/* the "add card" list offers exactly the cards that are not on the grid */
	var syncAdd = function () {
		var $add    = $('#rest_api_cards_add');
		var present = {};

		if (!$add.length) {
			return;
		}

		$grid.find('.ccCard').each(function () {
			present[$(this).attr('data-card')] = true;
		});

		$add.find('option').slice(1).remove();

		$.each(catalog, function (key, title) {
			if (!present[key]) {
				$add.append($('<option>').val(key).text(title));
			}
		});
	};

	var adapter = {
		addControl: 'rest_api_cards_add',
		fetchCard: function (id) {
			return fetchCard(id);
		},
		onAddCard: function (id) {
			return fetchCard(id);
		},
		onLayoutChange: function (state) {
			post({ action: 'cards_layout', layout: JSON.stringify({ order: state.order }) });
			syncAdd();
		},
		maximize: function (id, mode, card) {
			var $dialog = $('#rest_api_cards_dialog');
			var $card   = $(card);

			if (!$dialog.length) {
				return;
			}

			$dialog.empty().append($('<div class="ccDialogBody">').html($card.find('.ccCardBody').html() || '')).prop('hidden', false);

			$dialog.dialog({
				modal: true,
				appendTo: 'body',
				width: Math.min(900, $(window).width() - 40),
				title: $card.find('.ccTitle').text()
			});
		}
	};

	CactiCards.init(grid, adapter);
	syncAdd();

	/* refresh every card in place; the button icon spins until all are back */
	var $refreshNow = $('#rest_api_cards_refresh_now');

	var refreshAll = function () {
		var $icon   = $refreshNow.find('.fas');
		var $cards  = $grid.find('.ccCard');
		var pending = $cards.length;

		if (!pending || $grid.data('restApiRefreshing')) {
			return;
		}

		$grid.data('restApiRefreshing', true);
		$icon.addClass('fa-spin');

		$cards.each(function () {
			var card     = this;
			var expanded = $(card).hasClass('ccCardExpanded');

			fetchCard($(card).attr('data-card')).then(function (html) {
				if (html && $(card).closest('body').length) {
					CactiCards.replaceCard(grid, adapter, card, html, expanded);
				}
			}).always(function () {
				if (--pending <= 0) {
					$grid.data('restApiRefreshing', false);
					$icon.removeClass('fa-spin');
				}
			});
		});
	};

	$refreshNow.off('click.restApi').on('click.restApi', refreshAll);

	/* auto-refresh runs while this grid is on the page, at the saved interval */
	var arm = function (seconds) {
		if (window.restApiCardsTimer) {
			clearInterval(window.restApiCardsTimer);
			window.restApiCardsTimer = null;
		}

		if (seconds > 0) {
			window.restApiCardsTimer = setInterval(function () {
				if (!$grid.closest('body').length) {
					clearInterval(window.restApiCardsTimer);
					window.restApiCardsTimer = null;
				} else if (!document.hidden) {
					refreshAll();
				}
			}, seconds * 1000);
		}
	};

	arm(parseInt($grid.attr('data-refresh') || '0', 10));

	$('#rest_api_cards_refresh').off('change.restApi').on('change.restApi', function () {
		var value   = $(this).val();
		var seconds = parseInt(value || '0', 10);

		post({ action: 'cards_refresh', refresh: value }).done(function () {
			$grid.attr('data-refresh', String(seconds));
			arm(seconds);
		});
	});

	/* Cacti turns the select into Select2, which fires a jQuery change but not
	 * the native event cards.js listens for (trigger() does not reach native
	 * listeners); forward it once. */
	$('#rest_api_cards_add').off('change.restApi').on('change.restApi', function () {
		var $add = $(this);

		if ($add.data('restApiBridging') || !$add.val()) {
			return;
		}

		$add.data('restApiBridging', true);
		this.dispatchEvent(new Event('change', { bubbles: true }));
		$add.data('restApiBridging', false);
	});
}

/* runs on every page load, including Cacti's ajax navigation */
$(function () {
	$('.restApiHelpBox').each(function () {
		var box   = $(this);
		var state = null;

		try {
			state = localStorage.getItem('restApi.help.' + box.attr('data-help'));
		} catch (error) {
			/* storage may be disabled */
		}

		restApiHelpShow(box, state === 'open', false);
	});

	restApiCardsInit();
});
