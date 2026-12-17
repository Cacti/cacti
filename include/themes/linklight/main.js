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

// Host Autocomplete Magic
var pageName = basename($(location).attr('pathname'));

/* Linklight is dark only. Set while <head> loads so the page never flashes
 * light; the CactiColorMode cookie tells lib/rrd.php to draw graphs with the
 * dark rrdtheme.php palette. */
$('html').attr('data-theme-color', 'dark');

if (!/(?:^|; )CactiColorMode=dark(?:;|$)/.test(document.cookie)) {
	document.cookie = 'CactiColorMode=dark; path=' + (typeof urlPath === 'string' ? urlPath : '/') +
		'; max-age=31536000; SameSite=Lax' + (window.location.protocol === 'https:' ? '; Secure' : '');
}

/* Cacti 1.2.31 and earlier: these helpers moved from the themes into core
 * layout.js after 1.2.31. layout.js loads before this file, so a copy is
 * installed only when core has none. */
if (typeof setMenuVisibility !== 'function') {
	window.setMenuVisibility = function() {
		var storage = Storages.localStorage;

		// the section holding the selected page starts open
		$('li.menuitem').each(function() {
			if ($(this).find('a.selected').length === 0) {
				$(this).find('ul').attr('aria-hidden', 'true').attr('aria-expanded', 'false').hide();
				$(this).next('a').hide();
			} else {
				$(this).find('ul').attr('aria-hidden', 'false').attr('aria-expanded', 'true').show();
				$(this).next('a').show();
			}
		});

		$('#nav li:has(ul) a.active').off().on('click', function(event) {
			event.preventDefault();

			var id = $(this).closest('.menuitem').attr('id');

			if ($(this).next().is(':visible')) {
				$(this).next('ul').attr('aria-hidden', 'true').attr('aria-expanded', 'false');
				$(this).next().slideUp({ duration: 200, easing: 'swing' });
				storage.set(id, 'collapsed');
			} else {
				$(this).next('ul').attr('aria-hidden', 'false').attr('aria-expanded', 'true');
				$(this).next().slideToggle({ duration: 200, easing: 'swing' });
				storage.set(id, $(this).next().is(':visible') ? 'active' : 'collapsed');
			}

			$('li.menuitem').not('#' + id).each(function() {
				$(this).find('ul').attr('aria-hidden', 'true').attr('aria-expanded', 'false').slideUp({ duration: 200, easing: 'swing' });
				storage.set($(this).attr('id'), 'collapsed');
			});
		});
	};
}

if (typeof addFilterSearchIcons !== 'function') {
	window.addFilterSearchIcons = function() {
		$('input[id="filter"], input[id="filterd"], input[id="rfilter"]').each(function() {
			var input = $(this);

			input.attr('autocomplete', 'off').attr('placeholder', this.id === 'rfilter' ? searchRFilter : searchFilter);

			if (this.type === 'hidden' || input.css('display') === 'none') {
				return;
			}

			if (input.next('i.fa-search.filter').length === 0) {
				input.after($('<i>').addClass('fa fa-search filter'));
				input.parent('td').css('white-space', 'nowrap');
			}
		});
	};
}

if (typeof setImportFields !== 'function') {
	window.setImportFields = function() {
		$('.import_label').button();
		$('.import_button').change(function() {
			$('.import_text').text(this.value);
		});
		$('.import_text').text(noFileSelected);
	};
}

if (typeof setHostAutocomplete !== 'function') {
	window.setHostAutocomplete = function() {
		var hostTimer = false;
		var clickTimeout = false;
		var hostOpen = false;

		$('#host').off().autocomplete({
			source: basename($(location).attr('pathname')) + '?action=ajax_hosts',
			autoFocus: true,
			minLength: 0,
			select: function(event, ui) {
				$('#host_id').val(ui.item.id);

				var callBack = $('#call_back').val();

				if (typeof callBack === 'string' && callBack !== 'undefined') {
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

		$('#host').autocomplete('widget').off('mouseenter mouseleave').on('mouseenter', function() {
			clearTimeout(hostTimer);
		}).on('mouseleave', function() {
			hostTimer = setTimeout(function() { $('#host').autocomplete('close'); }, 800);
			$(this).removeClass('ui-state-hover');
			$('input#host').removeClass('ui-state-hover');
		});
	};
}

if (typeof cactiIsSameOriginUrl !== 'function') {
	window.cactiIsSameOriginUrl = function(href) {
		try {
			return new URL(href, window.location.href).origin === window.location.origin;
		} catch (error) {
			return false;
		}
	};
}

// labels from core's ajax lists are escaped with htmlspecialchars(ENT_QUOTES)
if (typeof decodeHtmlEntities !== 'function') {
	window.decodeHtmlEntities = function(text) {
		var entities = { amp: '&', lt: '<', gt: '>', quot: '"', '#039': '\'', '#39': '\'', apos: '\'' };

		return String(text).replace(/&(amp|lt|gt|quot|#0?39|apos);/g, function(match, name) {
			return entities[name];
		});
	};
}

/* Compact Mode (the default) folds the console menu to an icon rail whose
 * sections open as flyouts. The toggle uses core's Standard/Compact Mode strings,
 * which 1.2.x defines for JS but does not use, so its label is translated. */
var linklightNavKey = 'linklight_nav_mode';
var linklightCompact = true;

try {
	linklightCompact = window.localStorage.getItem(linklightNavKey) !== 'standard';
} catch (e) {
	// no storage: stay compact for this page
}

$('html').toggleClass('llCompact', linklightCompact);

function linklightRailLabel() {
	var label = linklightCompact ? (window.standardGraphicalUserInterface || 'Standard Mode') : (window.compactGraphicalUserInterface || 'Compact Mode');

	$('#nav .llNavToggle a').attr('aria-label', label)
		.find('.fa').toggleClass('fa-angle-double-right', linklightCompact).toggleClass('fa-angle-double-left', !linklightCompact)
		.end().find('span').text(label);
}

/* keep a flyout on screen: lift it when it would run past the bottom, never above the header */
function linklightRailFlyout() {
	var ul = $(this).children('ul');

	if (!linklightCompact || !ul.length) {
		return;
	}

	ul.css('top', '');

	var top = ul.offset().top - $(window).scrollTop();
	var over = top + ul.outerHeight() - ($(window).height() - 12);

	if (over > 0) {
		ul.css('top', -Math.min(over, top - 96));
	}
}

function linklightConsoleRail() {
	var nav = $('#nav');

	if (!nav.length) {
		return;
	}

	nav.children('li').each(function() {
		$(this).children('ul').attr('data-ll-label', $(this).children('a').children('span').text());
	});

	nav.children('li').off('.llRail').on('mouseenter.llRail focusin.llRail', linklightRailFlyout).on('mouseleave.llRail', function() {
		$(this).removeClass('llDismiss');
	});

	// a picked page closes its flyout until the pointer leaves the section. Core's
	// link handler stops click propagation, so this hides on mouseup (after the
	// click target is fixed); mousedown keeps focus off the link so :focus-within
	// cannot reopen it
	nav.children('li').children('ul').off('.llRail').on('mousedown.llRail', 'a', function(event) {
		event.preventDefault();
	}).on('mouseup.llRail', 'a', function() {
		$(this).closest('ul').parent().addClass('llDismiss');
	});

	if (!nav.children('.llNavToggle').length) {
		var link = $('<a href="#" role="button"></a>').append('<i class="fa" aria-hidden="true"></i>', '<span></span>');

		link.on('click', function(event) {
			event.preventDefault();
			linklightCompact = !linklightCompact;

			try {
				window.localStorage.setItem(linklightNavKey, linklightCompact ? 'compact' : 'standard');
			} catch (e) {
				// no storage: the choice lasts for this page only
			}

			$('html').toggleClass('llCompact', linklightCompact);
			linklightRailLabel();
			$(window).trigger('resize');
		});

		nav.append($('<li class="llNavToggle"></li>').append(link));
	}

	linklightRailLabel();
}

/* Availability as a ring gauge, found by its sort column so column order does not matter. */
function linklightAvailabilityRings() {
	$('table.cactiTable').each(function() {
		var table = $(this);
		var header = table.find('tr.tableHeader').first();
		var column = header.children('th').filter(function() {
			return $(this).find('[sort-column="availability"]').length > 0;
		});

		if (column.length === 0) {
			return;
		}

		var index = header.children('th').index(column);

		table.find('tr.selectable').each(function() {
			var cell = $(this).children('td').eq(index);

			if (cell.length === 0 || cell.find('.llRing').length) {
				return;
			}

			var value = Number.parseFloat(cell.text());

			if (Number.isNaN(value)) {
				return;
			}

			value = Math.max(0, Math.min(100, value));

			var level = value >= 99 ? 'llRingGood' : (value >= 90 ? 'llRingWarn' : 'llRingBad');
			var ring = $('<span class="llRing" aria-hidden="true"></span>').addClass(level);

			ring[0].style.setProperty('--p', value);
			cell.addClass('llRingCell').prepend(ring);
		});
	});
}

/* rrdtool draws its grid dashed and themes cannot pass --grid-dash, but the
 * graphs arrive as SVG: drop the dash from the thin grid strokes only, so
 * dashed data lines from graph templates (1px and wider) stay as drawn.
 * Areas get a crisp line along their top edge over a fill that fades toward
 * the base, so overlapping series stay readable. On a dark canvas, dark series
 * colours are lifted to stay visible and white masks take the canvas colour.
 * PNG graphs cannot be rewritten and keep rrdtool's drawing. */
var linklightGridDone = (typeof WeakMap === 'function') ? new WeakMap() : null;
var linklightGridObserver = null;

function linklightPathPoints(d) {
	var points = [];
	var re = /[ML] (-?[\d.]+) (-?[\d.]+)/g;
	var m;

	while ((m = re.exec(d)) !== null) {
		points.push([Number.parseFloat(m[1]), Number.parseFloat(m[2])]);
	}

	return points;
}

function linklightPathBox(points) {
	var box = { x0: Infinity, y0: Infinity, x1: -Infinity, y1: -Infinity };

	points.forEach(function(p) {
		box.x0 = Math.min(box.x0, p[0]);
		box.x1 = Math.max(box.x1, p[0]);
		box.y0 = Math.min(box.y0, p[1]);
		box.y1 = Math.max(box.y1, p[1]);
	});

	return box;
}

/* rrdtool outlines an area as: first top point, base left to right, then the
 * top right to left. The top edge starts where x first turns back. */
function linklightAreaTop(points) {
	var i = 1;

	while (i < points.length - 1 && points[i + 1][0] >= points[i][0]) {
		i++;
	}

	return points.slice(i).concat([points[0]]).map(function(p, n) {
		return (n ? 'L ' : 'M ') + p[0] + ' ' + p[1];
	}).join(' ');
}

/* relative luminance of an SVG 'r%, g%, b%' colour */
function linklightLuma(rgb) {
	return rgb.split(',').reduce(function(sum, v, i) {
		v = Number.parseFloat(v) / 100;
		v = v <= 0.04045 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);

		return sum + v * [0.2126, 0.7152, 0.0722][i];
	}, 0);
}

/* mix a dark, saturated colour toward white until it reaches the luminance floor (4:1 on the canvas);
 * greys are left alone so shaded bands (smoke pings) keep their order */
function linklightLift(rgb, floor) {
	var c = rgb.split(',').map(function(v) {
		return Number.parseFloat(v) / 100;
	});

	if (Math.max.apply(null, c) - Math.min.apply(null, c) < 0.2 || linklightLuma(rgb) >= floor) {
		return rgb;
	}

	for (var t = 0.1; t < 1; t += 0.1) {
		var m = c.map(function(v) {
			return (v + (1 - v) * t) * 100 + '%';
		}).join(', ');

		if (linklightLuma(m) >= floor) {
			return m;
		}
	}

	return '100%, 100%, 100%';
}

function linklightSolidGridImage(img) {
	var prefix = 'data:image/svg+xml;base64,';
	var src = img.getAttribute('src') || '';

	if (src.indexOf(prefix) !== 0 || linklightGridDone.get(img) === src) {
		return;
	}

	var svg;

	try {
		svg = window.atob(src.slice(prefix.length));
	} catch (e) {
		return;
	}

	var changed = false;
	var canvas = null;
	var out = svg.replace(/<path\b[^>]*>/g, function(tag) {
		if (tag.indexOf('stroke-dasharray="1 1"') >= 0 && /stroke-width="0\.[0-6]\d*"/.test(tag)) {
			changed = true;
			return tag.replace(' stroke-dasharray="1 1"', '');
		}

		var area = /^<path fill-rule="nonzero" fill="(rgb\([^)]*\))" fill-opacity="([\d.]+)" d="([^"]*)"/.exec(tag);

		if (area === null) {
			return tag;
		}

		var parts = area[3].split('Z').map(linklightPathPoints).filter(function(p) {
			return p.length > 2;
		});

		var box = linklightPathBox([].concat.apply([], parts));

		// the first filled path is the plot canvas; legend swatches sit outside it
		if (canvas === null) {
			canvas = { fill: area[1], box: box };
			return tag;
		}

		if (area[1] === canvas.fill) {
			return tag;
		}

		// outside the plot: a legend key, at full strength (linklightGraphRestyle makes it a dot)
		if (box.x0 < canvas.box.x0 - 1 || box.x1 > canvas.box.x1 + 1 || box.y0 < canvas.box.y0 - 1 || box.y1 > canvas.box.y1 + 1) {
			changed = true;
			return tag.replace('<path ', '<path class="llKey" ').replace('fill-opacity="' + area[2] + '"', 'fill-opacity="1"');
		}

		// an opaque white area is a template mask drawn for a white canvas
		if (area[1] === 'rgb(100%, 100%, 100%)' && area[2] === '1') {
			changed = true;
			return tag.replace('fill="' + area[1] + '"', 'fill="' + canvas.fill + '"');
		}

		var line = parts.map(linklightAreaTop).join(' ');

		changed = true;

		// linklightGraphRestyle gives the area its fading fill
		return tag.replace('<path ', '<path class="llArea" ') +
			'<path fill="none" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" stroke="' + area[1] + '" d="' + line + '"/>';
	});

	var canvasLuma = canvas === null ? 1 : linklightLuma(canvas.fill.slice(4, -1));

	if (canvasLuma < 0.2) {
		var floor = 4 * (canvasLuma + 0.05) - 0.05;

		out = out.replace(/((?:fill|stroke)="rgb\()([^)]*)\)/g, function(all, head, rgb) {
			var lifted = linklightLift(rgb, floor);

			changed = changed || lifted !== rgb;
			return head + lifted + ')';
		});
	}

	if (canvas !== null) {
		var restyled = linklightGraphRestyle(out, canvas.box);

		changed = changed || restyled !== out;
		out = restyled;
	}

	if (changed) {
		src = prefix + window.btoa(out);
		img.setAttribute('src', src);
	}

	linklightGridDone.set(img, src);
}

var linklightSvgNs = 'http://www.w3.org/2000/svg';

/* jQuery cannot create nodes in an SVG namespace, so new shapes come from the document */
function linklightSvgNode(doc, name, attrs) {
	return $(doc.createElementNS(linklightSvgNs, name)).attr(attrs);
}

/* The quieter canvas, on the parsed SVG: only the labelled horizontal grid
 * lines and the time axis stay (no vertical lines, ticks or minor grid), 1px
 * data lines become round 1.5px strokes, areas fade from the series colour at
 * the top of the plot to almost nothing at its base (one gradient over the
 * plot height, so equal values look equally strong in every series), and
 * legend keys become dots. Nothing inside the plot moves. */
function linklightGraphRestyle(svg, box) {
	var doc;

	try {
		doc = $.parseXML(svg);
	} catch (e) {
		return svg;
	}

	var root = $(doc.documentElement);
	var defs = root.children('defs').first();
	var fades = {};
	var count = 0;

	if (!defs.length) {
		defs = linklightSvgNode(doc, 'defs', {}).prependTo(root);
	}

	var inside = function(b) {
		return b.x0 >= box.x0 - 1 && b.x1 <= box.x1 + 1 && b.y0 >= box.y0 - 1 && b.y1 <= box.y1 + 1;
	};

	// glyph outlines live in <defs>; everything drawn is outside it
	root.find('path').filter(function() {
		return !$(this).closest('defs').length;
	}).each(function() {
		var path = $(this);
		var stroke = path.attr('stroke');
		var width = Number.parseFloat(path.attr('stroke-width')) || 0;

		if (!stroke || stroke === 'none' || width <= 0) {
			return;
		}

		var b = linklightPathBox(linklightPathPoints(path.attr('d') || ''));

		if (width < 1) {
			// grid, axes and ticks: keep only long horizontal lines
			if ((b.x1 - b.x0 < 0.01 && b.y1 > b.y0) || Math.max(b.x1 - b.x0, b.y1 - b.y0) <= 4) {
				path.remove();
			}
		} else if (width === 1 && inside(b)) {
			path.attr({ 'stroke-width': '1.5', 'stroke-linejoin': 'round', 'stroke-linecap': 'round' });
		}
	});

	root.find('path').filter(function() {
		return $(this).attr('class') === 'llArea';
	}).each(function() {
		var area = $(this);
		var fill = area.attr('fill');
		var given = Number.parseFloat(area.attr('fill-opacity'));
		var opacity = Math.min(Number.isNaN(given) ? 1 : given, 0.4);
		var key = fill + ' ' + opacity;

		if (!fades[key]) {
			fades[key] = 'llFade' + count++;

			linklightSvgNode(doc, 'linearGradient', { id: fades[key], gradientUnits: 'userSpaceOnUse', x1: 0, y1: box.y0, x2: 0, y2: box.y1 })
				.append(linklightSvgNode(doc, 'stop', { offset: 0, 'stop-color': fill, 'stop-opacity': opacity }))
				.append(linklightSvgNode(doc, 'stop', { offset: 1, 'stop-color': fill, 'stop-opacity': 0.03 }))
				.appendTo(defs);
		}

		area.attr('fill', 'url(#' + fades[key] + ')').removeAttr('fill-opacity');
	});

	root.find('path').filter(function() {
		return $(this).attr('class') === 'llKey';
	}).each(function() {
		var key = $(this);
		var b = linklightPathBox(linklightPathPoints(key.attr('d') || ''));

		key.replaceWith(linklightSvgNode(doc, 'circle', { cx: (b.x0 + b.x1) / 2, cy: (b.y0 + b.y1) / 2, r: (b.x1 - b.x0) / 2, fill: key.attr('fill') }));
	});

	linklightGraphLayout(doc, box, Number.parseFloat(root.attr('width')) || 0);

	return new XMLSerializer().serializeToString(doc);
}

var linklightGraphInk = null;

/* The calmer layout, on the parsed SVG. rrdtool draws text as glyph outlines
 * (one <g> of <use> glyphs per string), so text is known by where it sits: the
 * title above the plot, y-axis labels beside it, time labels in the first row
 * under it, then Cacti's centred "From ... To ..." line and the legend. The
 * title moves to the legend's left edge, axis labels go muted, and the date
 * line goes, with the rows under it moving up into its place. The plot never
 * moves; a graph without a legend (thumbnails) keeps its title where it is. */
function linklightGraphLayout(doc, box, width) {
	var root = $(doc.documentElement);
	var glyphs = {};
	var texts = [];

	if (linklightGraphInk === null) {
		linklightGraphInk = {
			title: String($(':root').css('--ll-ink') || '#e3ecf1').trim(),
			axis: String($(':root').css('--ll-muted') || '#93a7b4').trim()
		};
	}

	// each glyph's outline extent from its origin, from every point including curve
	// controls (round letters are mostly curves); a space has no outline
	root.find('defs g[id]').each(function() {
		var xs = [];
		var ys = [];
		// anchored to a token start so a stray non-match stays linear (cairo writes 'M x y L x y')
		var re = /(?:^|\s)(-?[\d.]+) (-?[\d.]+)/g;
		var d = $(this).children('path').attr('d') || '';
		var m;

		while ((m = re.exec(d)) !== null) {
			xs.push(Number.parseFloat(m[1]));
			ys.push(Number.parseFloat(m[2]));
		}

		glyphs[$(this).attr('id')] = xs.length ? { l: Math.min.apply(null, xs), r: Math.max.apply(null, xs), t: Math.min.apply(null, ys), b: Math.max.apply(null, ys) } : null;
	});

	root.find('g').filter(function() {
		return !$(this).closest('defs').length;
	}).each(function() {
		var group = $(this);
		var shown = group.children('use').map(function() {
			var use = $(this);
			var glyph = glyphs[(use.attr('xlink:href') || '').slice(1)];
			var x = Number.parseFloat(use.attr('x'));

			var y = Number.parseFloat(use.attr('y'));

			return glyph ? { l: x + glyph.l, r: x + glyph.r, t: y + glyph.t, b: y + glyph.b, y: y } : null;
		}).get();

		if (!shown.length) {
			return;
		}

		texts.push({
			node: group,
			left: Math.min.apply(null, shown.map(function(u) { return u.l; })),
			right: Math.max.apply(null, shown.map(function(u) { return u.r; })),
			top: Math.min.apply(null, shown.map(function(u) { return u.y; })),
			inkTop: Math.min.apply(null, shown.map(function(u) { return u.t; })),
			inkBottom: Math.max.apply(null, shown.map(function(u) { return u.b; })),
			baseline: shown[0].y,
			vertical: shown.some(function(u) { return u.y !== shown[0].y; }),
			faint: Number.parseFloat(group.attr('fill-opacity')) < 1
		});
	});

	// y-axis labels sit beside the plot within its height (the '0' just under it); legend
	// labels can also end left of the plot, but sit below the time labels
	var axis = texts.filter(function(t) {
		return t.right < box.x0 && (t.vertical || t.baseline <= box.y1 + 8);
	});

	var title = texts.filter(function(t) {
		return !t.vertical && t.baseline < box.y0 && t.left < box.x1;
	});

	var rows = [];

	texts.filter(function(t) {
		return !t.vertical && t.baseline > box.y1 && axis.indexOf(t) < 0;
	}).sort(function(a, b) {
		return a.baseline - b.baseline;
	}).forEach(function(t) {
		var row = rows[rows.length - 1];

		if (row && Math.abs(row.baseline - t.baseline) < 0.5) {
			row.texts.push(t);
		} else {
			rows.push({ baseline: t.baseline, texts: [t] });
		}
	});

	var legend = rows.slice(1);
	var date = legend[0];

	if (date && date.texts.length === 1 && !date.texts[0].faint && Math.abs((date.texts[0].left + date.texts[0].right) / 2 - width / 2) <= 10) {
		var lift = legend[1] ? legend[1].baseline - date.baseline : 0;
		var shift = 'translate(0 ' + (-lift) + ')';

		date.texts[0].node.remove();
		legend = legend.slice(1);

		if (lift > 0) {
			texts.forEach(function(t) {
				if (t.top > date.baseline) {
					t.node.attr('transform', shift);
				}
			});

			root.find('path').filter(function() {
				return !$(this).closest('defs').length && linklightPathBox(linklightPathPoints($(this).attr('d') || '')).y0 > date.baseline;
			}).attr('transform', shift);

			root.find('circle').each(function() {
				var dot = $(this);
				var cy = Number.parseFloat(dot.attr('cy'));

				if (cy - Number.parseFloat(dot.attr('r')) > date.baseline) {
					dot.attr('cy', cy - lift);
				}
			});
		}
	}

	var edges = [];

	legend.forEach(function(row) {
		row.texts.forEach(function(t) {
			if (!t.faint) {
				edges.push(t.left);
			}
		});
	});

	root.find('circle').each(function() {
		var dot = $(this);

		if (Number.parseFloat(dot.attr('cy')) > box.y1) {
			edges.push(Number.parseFloat(dot.attr('cx')) - Number.parseFloat(dot.attr('r')));
		}
	});

	if (edges.length && title.length) {
		var dx = Math.min.apply(null, edges) - Math.min.apply(null, title.map(function(t) { return t.left; }));
		var labels = axis.filter(function(t) { return !t.vertical; });
		var titleTop = Math.min.apply(null, title.map(function(t) { return t.inkTop; }));
		var dy = 0;

		// over the y-axis labels now: lift it for a 6px gap above the top one, staying in the image
		if (labels.length) {
			var gap = Math.min.apply(null, labels.map(function(t) { return t.inkTop; })) - Math.max.apply(null, title.map(function(t) { return t.inkBottom; }));

			dy = Math.max(0, Math.min(6 - gap, titleTop - 2));
		}

		title.forEach(function(t) {
			t.node.attr({ transform: 'translate(' + dx + ' ' + (-dy) + ')', fill: linklightGraphInk.title });
		});
	}

	axis.concat(rows.length ? rows[0].texts : []).forEach(function(t) {
		t.node.attr('fill', linklightGraphInk.axis);
	});
}

function linklightSolidGrid() {
	if (linklightGridDone === null || typeof MutationObserver !== 'function') {
		return;
	}

	$('img.graphimage').each(function() {
		linklightSolidGridImage(this);
	});

	// graphs are swapped in by ajax, zoom and auto refresh after themeReady
	if (linklightGridObserver === null) {
		linklightGridObserver = new MutationObserver(function(records) {
			records.forEach(function(record) {
				if (record.type === 'attributes' && record.target.classList && record.target.classList.contains('graphimage')) {
					linklightSolidGridImage(record.target);
				} else if (record.type === 'childList') {
					$(record.addedNodes).find('img.graphimage').addBack('img.graphimage').each(function() {
						linklightSolidGridImage(this);
					});
				}
			});
		});

		linklightGridObserver.observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['src'] });
	}
}

/* Graph crosshair: pointing at a graph's plot draws a time line on that graph
 * with the time under it. Geometry and time span come from the attributes core
 * sets on each image (canvas_* in the image's own pixels, graph_start and
 * graph_end); the label uses the server's UTC offset when the page gives it,
 * like core's zoom, so it matches the axis. */
var linklightCrossFrame = null;
var linklightCrossNext = null;

function linklightGraphGeometry(img) {
	var $img = $(img);
	var scale = $img.width() / Number.parseFloat($img.attr('image_width'));
	var geometry = {
		start: Number.parseFloat($img.attr('graph_start')),
		end: Number.parseFloat($img.attr('graph_end')),
		left: Number.parseFloat($img.attr('canvas_left')) * scale,
		top: Number.parseFloat($img.attr('canvas_top')) * scale,
		width: Number.parseFloat($img.attr('canvas_width')) * scale,
		height: Number.parseFloat($img.attr('canvas_height')) * scale
	};

	return (geometry.end > geometry.start && geometry.width > 0 && geometry.height > 0) ? geometry : null;
}

function linklightCrossLabel(time, span) {
	var server = typeof timeOffset === 'number';
	// 24-hour, like the rrdtool axis labels it sits on
	var options = { weekday: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' };

	if (span > 172800) {
		options.month = 'short';
		options.day = 'numeric';
	}

	if (server) {
		options.timeZone = 'UTC';
	}

	var date = new Date((time + (server ? timeOffset : 0)) * 1000);

	try {
		return date.toLocaleString($('html').attr('lang') || undefined, options);
	} catch (e) {
		return date.toLocaleString(undefined, options);
	}
}

function linklightCrossHide() {
	linklightCrossNext = null;
	$('.llCross').remove();
}

function linklightCrossDraw() {
	linklightCrossFrame = null;

	if (linklightCrossNext === null) {
		return;
	}

	var img = $(linklightCrossNext.source);
	var wrap = img.parent();
	var line = wrap.children('.llCross');
	var geometry = linklightGraphGeometry(img[0]);

	if (geometry === null) {
		linklightCrossHide();
		return;
	}

	if (!line.length) {
		$('.llCross').remove();
		line = $('<div class="llCross" aria-hidden="true"><span></span></div>').appendTo(wrap);
	}

	var at = img.position();
	var time = linklightCrossNext.time;

	line.css({
		left: at.left + geometry.left + (time - geometry.start) / (geometry.end - geometry.start) * geometry.width,
		top: at.top + geometry.top,
		height: geometry.height
	});

	line.children('span').text(linklightCrossLabel(time, geometry.end - geometry.start));
}

// over the plot, core's zoom puts its own box above the image, so listen on the wrapper
$(document).off('.llCross').on('mousemove.llCross', '.graphWrapper', function(event) {
	var img = $(this).children('img.graphimage');
	var geometry = img.length ? linklightGraphGeometry(img[0]) : null;

	if (geometry === null) {
		linklightCrossHide();
		return;
	}

	var offset = img.offset();
	var x = event.pageX - offset.left - geometry.left;
	var y = event.pageY - offset.top - geometry.top;

	if (x < 0 || x > geometry.width || y < 0 || y > geometry.height) {
		linklightCrossHide();
		return;
	}

	linklightCrossNext = { time: geometry.start + x / geometry.width * (geometry.end - geometry.start), source: img[0] };

	if (linklightCrossFrame === null) {
		linklightCrossFrame = window.requestAnimationFrame(linklightCrossDraw);
	}
}).on('mouseleave.llCross', '.graphWrapper', linklightCrossHide);

/* Device search (Ctrl/Cmd K): an autocomplete in the path bar for devices and
 * graphs. Devices come from core's own device search, so a user sees only the
 * devices they may see; the Devices page is offered only to users whose console
 * menu has it (remembered for the session for pages without the menu). Labels
 * are inserted as text and every target is checked to be on this Cacti before
 * it is followed. */
function linklightJumpEditPage() {
	var key = 'linklight_devices_' + $('#user').text().trim();
	var page = null;

	try {
		if ($('#nav').length) {
			// the Devices list itself; Create > New Device is host.php with a query string
			var link = $('#nav a').filter(function() {
				return /(^|\/)host\.php$/.test($(this).attr('href') || '');
			}).first();

			if (link.length) {
				page = { label: (link.children('span').text() || link.text()).trim(), href: link.attr('href') };
			}

			window.sessionStorage.setItem(key, JSON.stringify(page));
		} else {
			page = JSON.parse(window.sessionStorage.getItem(key) || 'null');
		}
	} catch (e) {
		// no storage: the Devices page is offered only where the menu is
	}

	return page && typeof page.href === 'string' && cactiIsSameOriginUrl(page.href) ? { label: String(page.label), href: page.href } : null;
}

function linklightJumpSelect(field, index) {
	var options = field.find('.llJumpItem');
	var input = field.find('input');

	if (!options.length) {
		input.removeAttr('aria-activedescendant');
		return;
	}

	index = (index + options.length) % options.length;
	options.attr('aria-selected', 'false');

	var option = options.eq(index).attr('aria-selected', 'true');

	input.attr('aria-activedescendant', option.attr('id'));
	field.data('index', index);
	option[0].scrollIntoView({ block: 'nearest' });
}

/* one result row; the matched part of the label is bold, all text set as text */
function linklightJumpRow(list, item, query) {
	var label = item.label;
	var at = query === '' ? -1 : label.toLowerCase().indexOf(query);
	var name = $('<span class="llJumpLabel"></span>');
	var section = $('<span class="llJumpSection"></span>').text(item.section);

	if (at >= 0) {
		name.append($('<span></span>').text(label.slice(0, at)), $('<b></b>').text(label.slice(at, at + query.length)), $('<span></span>').text(label.slice(at + query.length)));
	} else {
		name.text(label);
	}

	if (item.icon) {
		section.prepend($('<i aria-hidden="true"></i>').addClass('fa ' + item.icon));
	}

	return $('<li role="option" class="llJumpItem"></li>').attr('id', 'llJumpOption' + list.children('.llJumpItem').length).data('item', item)
		.append(name, section)
		.appendTo(list);
}

/* separators people skip when typing a device name (mancini-fw as "mancinifw") */
function linklightJumpNorm(text) {
	return text.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, '');
}

/* Nothing until two characters are typed. Then the devices found so far that
 * still match, and last a search of all graph titles in the graph view. */
function linklightJumpRender(field, keepIndex) {
	var text = field.find('input').val().trim();
	var query = text.toLowerCase();
	var list = field.find('ul').empty();

	if (text.length >= 2 && field.data('open')) {
		var wanted = linklightJumpNorm(text);
		var pattern = text;

		field.data('devices').forEach(function(item) {
			if (linklightJumpNorm(item.label).indexOf(wanted) >= 0) {
				linklightJumpRow(list, item, query);
			}
		});

		// the graph view's search is a regular expression; typed brackets are meant literally
		try {
			new RegExp(pattern);
		} catch (e) {
			pattern = text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
		}

		linklightJumpRow(list, {
			label: '“' + text + '”',
			section: field.data('graphsLabel'),
			icon: 'fa-search',
			href: urlPath + 'graph_view.php?action=preview&reset=true&rfilter=' + encodeURIComponent(base64_encode(pattern))
		}, query);
	}

	field.find('input').attr('aria-expanded', list.children().length ? 'true' : 'false');
	linklightJumpSelect(field, keepIndex ? field.data('index') || 0 : 0);
}

function linklightJumpDevices(field) {
	var query = field.find('input').val().trim();

	clearTimeout(field.data('timer'));

	if (field.data('xhr')) {
		field.data('xhr').abort();
	}

	if (query.length < 2) {
		field.data('devices', []);
		return;
	}

	field.data('timer', setTimeout(function() {
		linklightJumpFetch(field, query, query);
	}, 180));
}

/* Devices come from core's own device search (graph_view.php ajax_hosts), which
 * returns only the devices this user may see. It matches the text as typed, so
 * when that finds nothing the query is shortened a character at a time (it may
 * span a separator: "mancinifw" for mancini-fw) and the answers are matched
 * with separators ignored. A short prefix would hit core's result cap. */
function linklightJumpFetch(field, query, term) {
	field.data('xhr', $.getJSON(urlPath + 'graph_view.php', { action: 'ajax_hosts', term: term }).done(function(rows) {
		if (!$.contains(document.documentElement, field[0]) || field.find('input').val().trim() !== query) {
			return;
		}

		var wanted = linklightJumpNorm(query);
		var editPage = field.data('editPage');
		var items = [];

		rows = (Array.isArray(rows) ? rows : []).filter(function(row) {
			return row && Number.parseInt(row.id, 10) > 0 && (term === query || linklightJumpNorm(decodeHtmlEntities(String(row.label))).indexOf(wanted) >= 0);
		});

		if (!rows.length && term.length > 3 && query.length - term.length < 6) {
			linklightJumpFetch(field, query, term.slice(0, -1));
			return;
		}

		rows.slice(0, 6).forEach(function(row) {
			var id = Number.parseInt(row.id, 10);
			var label = decodeHtmlEntities(String(row.label));

			if (editPage) {
				items.push({ label: label, section: editPage.label, icon: 'fa-server', href: editPage.href + '?action=edit&id=' + id });
			}

			items.push({ label: label, section: field.data('graphsLabel'), icon: 'fa-chart-area', href: urlPath + 'graph_view.php?action=preview&reset=true&host_id=' + id });
		});

		field.data('devices', items);
		linklightJumpRender(field, true);
	}));
}

function linklightJumpGo(field) {
	var item = field.find('.llJumpItem[aria-selected="true"]').data('item');

	if (item && cactiIsSameOriginUrl(item.href)) {
		document.location = item.href;
	}
}

function linklightJumpField() {
	var bar = $('#breadCrumbBar');
	var graphsLabel = $('#tab-graphs').text().trim();

	// note the Devices page on every console page, for searches made on pages without the menu
	linklightJumpEditPage();

	// devices are searched through the graph view; without it there is nothing to offer
	if (!bar.length || bar.children('.llJump').length || graphsLabel === '') {
		return;
	}

	var label = window.searchFilter || 'Enter a search term';
	var mac = /Mac|iPhone|iPad/.test(navigator.platform || '');
	var field = $('<div class="llJump" role="search">' +
		'<i class="fa fa-search" aria-hidden="true"></i>' +
		'<input type="text" role="combobox" aria-expanded="false" aria-controls="llJumpList" aria-autocomplete="list" autocomplete="off" spellcheck="false">' +
		'<kbd aria-hidden="true"></kbd>' +
		'<ul id="llJumpList" role="listbox"></ul></div>');

	field.find('input').attr({ placeholder: label, 'aria-label': label });
	field.find('kbd').text(mac ? '⌘K' : 'Ctrl K');
	field.data({ devices: [], graphsLabel: graphsLabel, editPage: null, open: false });

	field.on('focusin', 'input', function() {
		field.data({ open: true, editPage: linklightJumpEditPage() });
		linklightJumpRender(field);
	}).on('focusout', 'input', function() {
		field.data('open', false);
		field.find('ul').empty();
		$(this).attr('aria-expanded', 'false').removeAttr('aria-activedescendant');
	}).on('input', 'input', function() {
		linklightJumpDevices(field);
		linklightJumpRender(field);
	}).on('keydown', 'input', function(event) {
		if ((event.key === 'ArrowDown' || event.key === 'ArrowUp') && field.find('.llJumpItem').length) {
			event.preventDefault();
			linklightJumpSelect(field, field.data('index') + (event.key === 'ArrowDown' ? 1 : -1));
		} else if (event.key === 'Enter') {
			event.preventDefault();
			linklightJumpGo(field);
		} else if (event.key === 'Escape') {
			event.preventDefault();

			if ($(this).val() !== '') {
				$(this).val('').trigger('input');
			} else {
				$(this).trigger('blur');
			}
		}
	}).on('mousedown', '.llJumpItem', function(event) {
		event.preventDefault(); // keep focus in the field so the list stays until the click lands
	}).on('mousemove', '.llJumpItem', function() {
		if ($(this).attr('aria-selected') !== 'true') {
			linklightJumpSelect(field, field.find('.llJumpItem').index(this));
		}
	}).on('click', '.llJumpItem', function() {
		linklightJumpSelect(field, field.find('.llJumpItem').index(this));
		linklightJumpGo(field);
	}).on('mousedown', function(event) {
		if (!$(event.target).is('input') && !$(event.target).closest('ul').length) {
			event.preventDefault();
			field.find('input').trigger('focus');
		}
	});

	field.insertBefore(bar.children('.infoBar'));
}

$(document).off('keydown.llJump').on('keydown.llJump', function(event) {
	if ((event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey && (event.key === 'k' || event.key === 'K') && $('.llJump input').length) {
		event.preventDefault();
		$('.llJump input').trigger('focus').trigger('select');
	}
});

/* Main console: large cards for the places operators go next, built from links
 * already on the page so labels stay translated and permissions are respected. */
function linklightConsoleCards() {
	if (pageName !== 'index.php' || $('#main .llCards').length) {
		return;
	}

	var welcome = $('#main td.textAreaNotes ul').first();

	if (welcome.length === 0) {
		return;
	}

	var sources = [
		{ link: $('#nav a[href$="host.php"]').first(), icon: 'fa-server' },
		{ link: $('#tab-graphs'), icon: 'fa-chart-area' },
		{ link: $('#tab-logs'), icon: 'fa-stream' },
		{ link: $('#nav a[href$="settings.php"]').first(), icon: 'fa-sliders-h' }
	];

	var cards = $('<nav class="llCards"></nav>');

	$.each(sources, function(i, source) {
		if (source.link.length === 0) {
			return;
		}

		var card = $('<a class="llCard"><span class="llCardIcon"><i class="fa"></i></span><span class="llCardTitle"></span></a>');

		card.attr('href', source.link.attr('href'));
		card.find('i').addClass(source.icon);
		card.find('.llCardTitle').text(source.link.text().trim());
		cards.append(card);
	});

	if (cards.children().length) {
		welcome.hide();
		$('#main > table.cactiTable').first().before(cards);
	}
}

function themeReady() {
	$('body').css('height', $(window).height());
	var chrome = $('#cactiPageHead').outerHeight() + $('#breadCrumbBar').outerHeight();
	$('#navigation').css('height', ($(window).height()-chrome)+'px');
	$('#navigation_right').css('height', ($(window).height()-chrome)+'px');

	// Core can mark two top tabs selected (e.g. Console and Logs); keep the one for this page
	var selectedTabs = $('.maintabs a.lefttab.selected');
	if (selectedTabs.length > 1) {
		var current = selectedTabs.filter(function() {
			return basename($(this).attr('href')) == pageName;
		});

		if (current.length) {
			selectedTabs.not(current).removeClass('selected').attr('aria-selected', 'false');
		}
	}

	// Setup the navigation menu
	setMenuVisibility();

	// Wait until filter inputs have been made visible.
	setTimeout(addFilterSearchIcons, 0);

	$('input#filter, input#rfilter').addClass('ui-state-default ui-corner-all');

	$('input[type="text"], input[type="password"], input[type="checkbox"], textarea').not('image').addClass('ui-state-default ui-corner-all');

	$('.checkboxgroup').children('br').remove();
	$('.checkboxgroup').buttonset();

	setImportFields();

	var maxWidth = 480;

	$('select.colordropdown').dropcolor();

	/* jQuery UI selectmenu is superseded by select2, applied later in applySkin();
	 * don't double-widgetize every select here, just keep multi-selects' outline */
	$('select').not('.colordropdown').filter(function() {
		return $(this).prop('multiple') === true;
	}).addClass('ui-state-default ui-corner-all');

	// Cacti 1.2.31 and earlier have no select2: single selects get jQuery UI's selectmenu as before
	if (typeof $.fn.select2 !== 'function') {
		$('select').not('.colordropdown').filter(function() {
			return $(this).prop('multiple') !== true;
		}).each(function() {
			$(this).selectmenu({
				open: function() {
					var instance = $(this).selectmenu('instance');
					instance.menuInstance.focus(null, instance._getSelectedItem());
				},
				change: function(event, ui) {
					$(this).val(ui.item.value).change();
				},
				position: {
					my: 'left top',
					at: 'left bottom',
					collision: 'flip'
				},
				width: 'auto'
			});

			$(this).selectmenu('menuWidget').css('max-height', '250px');
		});
	}

	$('#drp_action').change(function() {
		if ($(this).val() != '0') {
			$('#submit').button('enable');
		} else {
			$('#submit').button('disable');
		}
	});

	$('#graph_type_id').change(function() {
		switch($(this).val()) {
		case '4':
		case '5':
		case '6':
		case '7':
		case '8':
			$('#alpha').prop('disabled', false);

			if ($('#alpha').selectmenu('instance')) {
				$('#alpha').selectmenu('enable');
			}
		}
	});

	setHostAutocomplete();

	setNavigationScroll();

	linklightAvailabilityRings();
	linklightConsoleCards();
	linklightConsoleRail();
	linklightJumpField();
	linklightSolidGrid();
}
