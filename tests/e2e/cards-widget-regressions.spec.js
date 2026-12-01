/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 | Licensed under the GNU General Public License, version 2 or later.     |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

'use strict';

const { test, expect } = require('@playwright/test');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

function renderCardWidgets() {
	const raw = execFileSync(process.env.CACTI_TEST_PHP || 'php', [
		'-d', 'display_errors=stderr',
		path.resolve(__dirname, '../fixtures/Core/CardWidgetMarkup.php'),
		'browser',
	], { encoding: 'utf8' });

	return JSON.parse(raw);
}

async function loadHarness(page) {
	const errors = [];
	page.on('pageerror', (error) => errors.push(String(error)));
	await page.goto('/tests/e2e/cards-widget-regressions.html');
	await expect.poll(() => page.evaluate(() => Boolean(window.CactiCards))).toBe(true);

	return errors;
}

test('PHP card widgets render finite bounds and omit invalid arcs, ranges and markers in Chromium', async ({ page }) => {
	const errors = await loadHarness(page);
	const widgets = renderCardWidgets();

	await page.setViewportSize({ width: 1280, height: 900 });
	await page.evaluate((snippets) => {
		const main = document.getElementById('harness');
		const grid = document.createElement('div');
		grid.className = 'ccGrid';
		grid.style.setProperty('--cc-cols', '3');

		Object.entries(snippets).forEach(([key, markup]) => {
			const card = document.createElement('section');
			card.className = 'ccCard ccW1 ccH1';
			card.setAttribute('data-card', key);
			card.setAttribute('data-severity', 'none');
			card.innerHTML = '<header class="ccCardHeader"><h2 class="ccTitle">' + key + '</h2></header>'
				+ '<div class="ccCardBody">' + markup + '</div>';
			grid.appendChild(card);
		});

		main.replaceChildren(grid);
	}, widgets);

	// No style or SVG attribute may contain a non-finite token.
	const badTokens = await page.evaluate(() => {
		const hits = [];
		document.querySelectorAll('#harness *').forEach((el) => {
			for (const attr of ['style', 'stroke-dasharray']) {
				const val = el.getAttribute(attr);
				if (val && /\b(nan|inf)\b/i.test(val)) {
					hits.push({ attr, val });
				}
			}
		});

		return hits;
	});
	expect(badTokens).toEqual([]);

	// Zero, NaN and unknown gauges omit the value arc so round caps do not paint a dot.
	for (const key of ['gaugeZero', 'gaugeNan', 'gaugeUnknown']) {
		const card = page.locator(`.ccCard[data-card="${key}"]`);
		await expect(card.locator('.ccGaugeValue')).toHaveCount(0);
		const trackBox = await card.locator('.ccGaugeTrack').boundingBox();
		expect(trackBox).not.toBeNull();
		expect(Number.isFinite(trackBox.width) && trackBox.width > 0).toBe(true);
		expect(Number.isFinite(trackBox.height) && trackBox.height > 0).toBe(true);
	}

	// Small non-zero and clamped gauges render finite arcs within their card body.
	for (const [key, expectedDash] of [['gaugeSmall', '0.50 100'], ['gaugeClamped', '100.00 100']]) {
		const card = page.locator(`.ccCard[data-card="${key}"]`);
		const arc = card.locator('.ccGaugeValue');
		await expect(arc).toHaveCount(1);
		await expect(arc).toHaveAttribute('stroke-dasharray', expectedDash);
		const geom = await card.evaluate((el) => {
			const body = el.querySelector('.ccCardBody').getBoundingClientRect();
			const svg = el.querySelector('.ccGaugeSvg').getBoundingClientRect();
			return { body, svg };
		});
		expect(Number.isFinite(geom.svg.width) && geom.svg.width > 0).toBe(true);
		expect(geom.svg.left).toBeGreaterThanOrEqual(geom.body.left - 1);
		expect(geom.svg.right).toBeLessThanOrEqual(geom.body.right + 1);
	}

	// Non-finite and unknown bars clamp to 0px; normal and over-100% bars stay within track bounds.
	for (const key of ['barNan', 'barUnknown']) {
		const bar = await page.locator(`.ccCard[data-card="${key}"]`).evaluate((card) => {
			const track = card.querySelector('.ccBar').getBoundingClientRect();
			const fill = card.querySelector('.ccBarFill').getBoundingClientRect();
			return { trackWidth: track.width, fillWidth: fill.width };
		});
		expect(bar.trackWidth).toBeGreaterThan(0);
		expect(bar.fillWidth).toBeLessThanOrEqual(0.5);
	}

	const barNormal = await page.locator('.ccCard[data-card="barNormal"]').evaluate((card) => {
		const track = card.querySelector('.ccBar').getBoundingClientRect();
		const fill = card.querySelector('.ccBarFill').getBoundingClientRect();
		return { track, fill };
	});
	const normalRatio = barNormal.fill.width / barNormal.track.width;
	expect(normalRatio).toBeGreaterThan(0.72);
	expect(normalRatio).toBeLessThan(0.78);
	expect(barNormal.fill.right).toBeLessThanOrEqual(barNormal.track.right + 0.5);

	const barOver = await page.locator('.ccCard[data-card="barOver"]').evaluate((card) => {
		const track = card.querySelector('.ccBar').getBoundingClientRect();
		const fill = card.querySelector('.ccBarFill').getBoundingClientRect();
		return { track, fill };
	});
	expect(Math.abs(barOver.fill.width - barOver.track.width)).toBeLessThanOrEqual(1);
	expect(barOver.fill.right).toBeLessThanOrEqual(barOver.track.right + 0.5);

	// Stacked bar clamps non-finite/unknown segments to 0 and keeps total width within the track.
	const stackMetrics = await page.locator('.ccCard[data-card="stackMixed"]').evaluate((card) => {
		const track = card.querySelector('.ccStack').getBoundingClientRect();
		const segs = Array.from(card.querySelectorAll('.ccStackSeg')).map((el) => el.getBoundingClientRect().width);
		return { trackWidth: track.width, segs };
	});
	expect(stackMetrics.trackWidth).toBeGreaterThan(0);
	expect(stackMetrics.segs).toHaveLength(3);
	expect(stackMetrics.segs[0] / stackMetrics.trackWidth).toBeGreaterThan(0.37);
	expect(stackMetrics.segs[0] / stackMetrics.trackWidth).toBeLessThan(0.43);
	expect(stackMetrics.segs[1]).toBeLessThanOrEqual(0.5);
	expect(stackMetrics.segs[2]).toBeLessThanOrEqual(0.5);
	expect(stackMetrics.segs.reduce((a, b) => a + b, 0)).toBeLessThanOrEqual(stackMetrics.trackWidth + 1);

	// Bullet widgets omit invalid range/marker elements and keep valid ones inside track bounds.
	const bulletNormal = await page.locator('.ccCard[data-card="bulletNormal"]').evaluate((card) => {
		const track = card.querySelector('.ccBulletTrack').getBoundingClientRect();
		const range = card.querySelector('.ccBulletRange').getBoundingClientRect();
		const marker = card.querySelector('.ccBulletMarker').getBoundingClientRect();
		return { track, range, marker };
	});
	expect(bulletNormal.range.left).toBeGreaterThanOrEqual(bulletNormal.track.left - 1);
	expect(bulletNormal.range.right).toBeLessThanOrEqual(bulletNormal.track.right + 1);
	expect(bulletNormal.marker.left).toBeGreaterThanOrEqual(bulletNormal.track.left - 2);
	expect(bulletNormal.marker.right).toBeLessThanOrEqual(bulletNormal.track.right + 2);
	expect(bulletNormal.range.width / bulletNormal.track.width).toBeGreaterThan(0.75);

	await expect(page.locator('.ccCard[data-card="bulletNanBound"] .ccBulletRange')).toHaveCount(0);
	await expect(page.locator('.ccCard[data-card="bulletNanBound"] .ccBulletMarker')).toHaveCount(1);

	await expect(page.locator('.ccCard[data-card="bulletInfAvg"] .ccBulletMarker')).toHaveCount(0);
	await expect(page.locator('.ccCard[data-card="bulletInfAvg"] .ccBulletRange')).toHaveCount(1);

	for (const key of ['bulletUnknown', 'bulletInfScale']) {
		const geom = await page.locator(`.ccCard[data-card="${key}"]`).evaluate((card) => {
			const track = card.querySelector('.ccBulletTrack').getBoundingClientRect();
			const range = card.querySelector('.ccBulletRange');
			const marker = card.querySelector('.ccBulletMarker');
			return {
				track,
				range: range ? range.getBoundingClientRect() : null,
				marker: marker ? marker.getBoundingClientRect() : null,
			};
		});
		expect(Number.isFinite(geom.track.width) && geom.track.width > 0).toBe(true);
		if (geom.range) {
			expect(geom.range.left).toBeGreaterThanOrEqual(geom.track.left - 1);
			expect(geom.range.right).toBeLessThanOrEqual(geom.track.right + 1);
		}
		if (geom.marker) {
			expect(geom.marker.left).toBeGreaterThanOrEqual(geom.track.left - 2);
			expect(geom.marker.right).toBeLessThanOrEqual(geom.track.right + 2);
		}
	}

	// Narrow viewport must not cause horizontal overflow from widget sizing.
	await page.setViewportSize({ width: 390, height: 900 });
	await page.evaluate(() => {
		document.querySelector('.ccGrid').style.setProperty('--cc-cols', '1');
	});
	expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(391);
	expect(errors).toEqual([]);
});

test('refresh clicked during a resize is deferred until resize settles and stale refreshes cannot revert a grow', async ({ page }) => {
	const errors = await loadHarness(page);

	await page.evaluate(() => {
		function cardHtml(id, height, text) {
			const bodyHeight = height === 2 ? '220px' : '90px';
			return '<section class="ccCard ccW1 ccH' + height + '" data-card="' + id + '"'
				+ ' data-severity="none" data-size-model="steps" data-height="' + height + '" data-height-max="3">'
				+ '<header class="ccCardHeader">'
				+ '<button type="button" class="ccDrag" aria-label="Move card">::</button>'
				+ '<h2 class="ccTitle">Card ' + id + '</h2>'
				+ '<span class="ccTools">'
				+ '<button type="button" class="ccTool" data-tool="grow" aria-label="Grow">+</button>'
				+ '<button type="button" class="ccTool" data-tool="refresh" aria-label="Refresh">R</button>'
				+ '</span></header>'
				+ '<div class="ccCardBody" style="min-height:' + bodyHeight + '">' + text + '</div>'
				+ '</section>';
		}

		const main = document.getElementById('harness');
		main.innerHTML = '<div id="grid" class="ccGrid" style="--cc-cols:3">'
			+ cardHtml('a', 1, 'Initial a')
			+ cardHtml('b', 1, 'Initial b')
			+ cardHtml('c', 1, 'Initial c')
			+ '</div>';

		const pendingResize = {};
		const pendingRefresh = {};
		const fetchCalls = [];
		const layouts = [];

		window.__cardState = {
			cardHtml,
			pendingResize,
			pendingRefresh,
			fetchCalls,
			layouts,
			resolveResize(id, height, text) {
				pendingResize[id].shift().resolve(cardHtml(id, height, text));
			},
			rejectResize(id) {
				pendingResize[id].shift().reject(new Error('resize failed'));
			},
			resolveRefresh(id, text) {
				const req = pendingRefresh[id].shift();
				req.resolve(cardHtml(id, req.height, text));
			},
		};

		window.CactiCards.init(document.getElementById('grid'), {
			onResize(id) {
				return new Promise((resolve, reject) => {
					pendingResize[id] = pendingResize[id] || [];
					pendingResize[id].push({ resolve, reject });
				});
			},
			fetchCard(id, state) {
				fetchCalls.push({ id, height: state.height });
				return new Promise((resolve) => {
					pendingRefresh[id] = pendingRefresh[id] || [];
					pendingRefresh[id].push({ resolve, height: state.height });
				});
			},
			onLayoutChange(state) {
				layouts.push(state);
			},
		});
	});

	// 1. Click grow on card a, then click refresh twice while grow is in flight.
	const initialBox = await page.locator('.ccCard[data-card="a"]').boundingBox();
	await page.locator('.ccCard[data-card="a"] .ccTool[data-tool="grow"]').click();
	await page.locator('.ccCard[data-card="a"] .ccTool[data-tool="refresh"]').click();
	await page.locator('.ccCard[data-card="a"] .ccTool[data-tool="refresh"]').click();

	expect(await page.evaluate(() => window.__cardState.pendingResize.a.length)).toBe(1);
	expect(await page.evaluate(() => window.__cardState.fetchCalls.length)).toBe(0);

	// Resolve grow: the deferred refresh fires once and observes height 2.
	await page.evaluate(() => window.__cardState.resolveResize('a', 2, 'Grown a'));
	await expect.poll(() => page.evaluate(() => window.__cardState.fetchCalls.length)).toBe(1);
	expect(await page.evaluate(() => window.__cardState.fetchCalls[0])).toEqual({ id: 'a', height: 2 });

	await page.evaluate(() => window.__cardState.resolveRefresh('a', 'Refreshed a at height 2'));
	await expect(page.locator('.ccCard[data-card="a"]')).toHaveAttribute('data-height', '2');
	await expect(page.locator('.ccCard[data-card="a"]')).toHaveClass(/ccH2/);
	await expect(page.locator('.ccCard[data-card="a"] .ccCardBody')).toHaveText('Refreshed a at height 2');
	const grownBox = await page.locator('.ccCard[data-card="a"]').boundingBox();
	expect(grownBox.height).toBeGreaterThan(initialBox.height + 80);

	// 2. Click refresh BEFORE grow on card b; resolve grow first, then the stale refresh.
	await page.locator('.ccCard[data-card="b"] .ccTool[data-tool="refresh"]').click();
	await expect.poll(() => page.evaluate(() => (window.__cardState.pendingRefresh.b || []).length)).toBe(1);
	await page.locator('.ccCard[data-card="b"] .ccTool[data-tool="grow"]').click();
	await page.evaluate(() => window.__cardState.resolveResize('b', 2, 'Grown b'));
	await expect(page.locator('.ccCard[data-card="b"] .ccCardBody')).toHaveText('Grown b');

	// Now land the earlier refresh response (captured height 1); it must be discarded.
	await page.evaluate(() => window.__cardState.resolveRefresh('b', 'Stale b height 1'));
	await page.waitForTimeout(50);
	await expect(page.locator('.ccCard[data-card="b"]')).toHaveAttribute('data-height', '2');
	await expect(page.locator('.ccCard[data-card="b"] .ccCardBody')).toHaveText('Grown b');

	// 3. A failed resize still settles the counter and flushes a queued refresh.
	await page.locator('.ccCard[data-card="c"] .ccTool[data-tool="grow"]').click();
	await page.locator('.ccCard[data-card="c"] .ccTool[data-tool="refresh"]').click();
	expect(await page.evaluate(() => (window.__cardState.pendingRefresh.c || []).length)).toBe(0);
	await page.evaluate(() => window.__cardState.rejectResize('c'));
	await expect.poll(() => page.evaluate(() => (window.__cardState.pendingRefresh.c || []).length)).toBe(1);
	await page.evaluate(() => window.__cardState.resolveRefresh('c', 'Recovered c'));
	await expect(page.locator('.ccCard[data-card="c"] .ccCardBody')).toHaveText('Recovered c');

	// Persisted layout reflects the grown heights of a and b.
	await expect.poll(() => page.evaluate(() => {
		const latest = window.__cardState.layouts.at(-1);
		return latest ? { a: latest.cards.a.height, b: latest.cards.b.height, c: latest.cards.c.height } : null;
	})).toEqual({ a: 2, b: 2, c: 1 });
	expect(errors).toEqual([]);
});

test('drop targeting uses row starts across tall cards, avoids redundant moves and stays in the source grid', async ({ page }) => {
	const errors = await loadHarness(page);

	await page.setViewportSize({ width: 1200, height: 1000 });
	await page.evaluate(() => {
		function cardHtml(id, heightClass, bodyHeight) {
			return '<section class="ccCard ccW1 ' + heightClass + '" data-card="' + id + '" data-severity="none" data-height="' + (heightClass === 'ccH2' ? '2' : '1') + '">'
				+ '<header class="ccCardHeader">'
				+ '<button type="button" class="ccDrag" aria-label="Move ' + id + '">::</button>'
				+ '<h2 class="ccTitle">Card ' + id + '</h2>'
				+ '</header>'
				+ '<div class="ccCardBody" style="min-height:' + bodyHeight + 'px">Body ' + id + '</div>'
				+ '</section>';
		}

		const main = document.getElementById('harness');
		main.innerHTML = '<div id="grid_primary" class="ccGrid" style="--cc-cols:3">'
			+ cardHtml('A', 'ccH1', 90)
			+ cardHtml('B', 'ccH2', 260)
			+ cardHtml('D', 'ccH1', 90)
			+ cardHtml('C', 'ccH1', 90)
			+ cardHtml('E', 'ccH1', 90)
			+ cardHtml('X', 'ccH1', 90)
			+ '</div>'
			+ '<div id="grid_secondary" class="ccGrid" style="--cc-cols:2">'
			+ cardHtml('S1', 'ccH1', 90)
			+ '</div>';

		const primary = document.getElementById('grid_primary');
		const secondary = document.getElementById('grid_secondary');
		const primaryLayouts = [];
		const secondaryLayouts = [];
		let insertMoves = 0;

		const origInsertBefore = primary.insertBefore.bind(primary);
		primary.insertBefore = (child, ref) => {
			insertMoves++;
			return origInsertBefore(child, ref);
		};

		window.__dragState = {
			primaryLayouts,
			secondaryLayouts,
			getMoves: () => insertMoves,
			orderOf: (gridId) => Array.from(document.querySelectorAll('#' + gridId + ' .ccCard'))
				.map((card) => card.getAttribute('data-card')),
		};

		window.CactiCards.init(primary, {
			onLayoutChange(state) {
				primaryLayouts.push(state.order);
			},
		});
		window.CactiCards.init(secondary, {
			onLayoutChange(state) {
				secondaryLayouts.push(state.order);
			},
		});
	});

	// Confirm the real CSS Grid layout puts B in row 0 while its box spans across row 1.
	const rects = await page.evaluate(() => {
		const box = (sel) => {
			const r = document.querySelector(sel).getBoundingClientRect();
			return { left: r.left, right: r.right, top: r.top, bottom: r.bottom, width: r.width, height: r.height };
		};
		return {
			A: box('#grid_primary .ccCard[data-card="A"]'),
			B: box('#grid_primary .ccCard[data-card="B"]'),
			D: box('#grid_primary .ccCard[data-card="D"]'),
			C: box('#grid_primary .ccCard[data-card="C"]'),
			E: box('#grid_primary .ccCard[data-card="E"]'),
			X: box('#grid_primary .ccCard[data-card="X"]'),
			S1: box('#grid_secondary .ccCard[data-card="S1"]'),
		};
	});

	expect(Math.abs(rects.A.top - rects.B.top)).toBeLessThan(1);
	expect(Math.abs(rects.A.top - rects.D.top)).toBeLessThan(1);
	expect(Math.abs(rects.C.top - rects.E.top)).toBeLessThan(1);
	expect(rects.C.top).toBeGreaterThan(rects.A.bottom);
	expect(rects.B.bottom).toBeGreaterThan(rects.C.top + rects.C.height / 2);

	// Arm drag via the handle and start dragging X.
	const dragX = page.locator('#grid_primary .ccCard[data-card="X"]');
	await dragX.locator('.ccDrag').dispatchEvent('mousedown');
	expect(await dragX.evaluate((el) => el.draggable)).toBe(true);
	await dragX.dispatchEvent('dragstart');
	await expect(dragX).toHaveClass(/ccCardDragging/);

	// Dragging over another grid container must not move X out of its source grid.
	await page.locator('#grid_secondary').evaluate((grid, point) => {
		grid.dispatchEvent(new DragEvent('dragover', {
			bubbles: true,
			cancelable: true,
			clientX: point.x,
			clientY: point.y,
		}));
	}, { x: rects.S1.left + 20, y: rects.S1.top + 20 });

	expect(await page.evaluate(() => window.__dragState.orderOf('grid_secondary'))).toEqual(['S1']);
	expect(await page.evaluate(() => window.__dragState.getMoves())).toBe(0);

	// Drag over row 1, left of C's centre: B spans this band from row 0, so X must land before C, not B.
	const targetPoint = { x: rects.C.left + 15, y: rects.C.top + rects.C.height / 2 };
	await page.locator('#grid_primary').evaluate((grid, point) => {
		grid.dispatchEvent(new DragEvent('dragover', {
			bubbles: true,
			cancelable: true,
			clientX: point.x,
			clientY: point.y,
		}));
	}, targetPoint);

	expect(await page.evaluate(() => window.__dragState.orderOf('grid_primary'))).toEqual(['A', 'B', 'D', 'X', 'C', 'E']);
	expect(await page.evaluate(() => window.__dragState.getMoves())).toBe(1);

	// Repeated dragover in the same target slot must skip redundant DOM moves.
	await page.locator('#grid_primary').evaluate((grid, point) => {
		grid.dispatchEvent(new DragEvent('dragover', {
			bubbles: true,
			cancelable: true,
			clientX: point.x + 4,
			clientY: point.y + 2,
		}));
	}, targetPoint);
	expect(await page.evaluate(() => window.__dragState.getMoves())).toBe(1);

	// Dragging below every card appends X to the end of its grid.
	const maxBottom = Math.max(rects.B.bottom, rects.C.bottom, rects.E.bottom, rects.X.bottom);
	await page.locator('#grid_primary').evaluate((grid, point) => {
		grid.dispatchEvent(new DragEvent('dragover', {
			bubbles: true,
			cancelable: true,
			clientX: point.x,
			clientY: point.y,
		}));
	}, { x: rects.C.left + 15, y: maxBottom + 40 });
	expect(await page.evaluate(() => window.__dragState.orderOf('grid_primary'))).toEqual(['A', 'B', 'D', 'C', 'E', 'X']);

	// Move back before C and finish the drag.
	await page.locator('#grid_primary').evaluate((grid, point) => {
		grid.dispatchEvent(new DragEvent('dragover', {
			bubbles: true,
			cancelable: true,
			clientX: point.x,
			clientY: point.y,
		}));
	}, targetPoint);
	await dragX.dispatchEvent('dragend');
	await expect(dragX).not.toHaveClass(/ccCardDragging/);
	expect(await dragX.evaluate((el) => el.draggable)).toBe(false);

	await expect.poll(() => page.evaluate(() => window.__dragState.primaryLayouts.at(-1))).toEqual(['A', 'B', 'D', 'X', 'C', 'E']);
	expect(await page.evaluate(() => window.__dragState.secondaryLayouts)).toEqual([]);

	// Keyboard reordering on the drag handle updates order and keeps focus on the handle.
	const handleX = dragX.locator('.ccDrag');
	await handleX.focus();
	await page.keyboard.press('ArrowLeft');
	expect(await page.evaluate(() => window.__dragState.orderOf('grid_primary'))).toEqual(['A', 'B', 'X', 'D', 'C', 'E']);
	await expect(handleX).toBeFocused();
	expect(errors).toEqual([]);
});

test('add-control binds once across re-initialised grids for pointer and keyboard use without duplicate handlers', async ({ page }) => {
	const errors = await loadHarness(page);

	await page.evaluate(() => {
		const main = document.getElementById('harness');
		main.innerHTML = '<div class="ccToolbar">'
			+ '<button id="before_add" type="button">Before add</button>'
			+ '<select id="add_card" class="ccAdd" aria-label="Add card">'
			+ '<option value="">Add a card...</option>'
			+ '<option value="cpu">CPU Load</option>'
			+ '<option value="mem">Memory Usage</option>'
			+ '<option value="disk">Disk I/O</option>'
			+ '</select>'
			+ '</div>'
			+ '<div id="grid_one" class="ccGrid" style="--cc-cols:2"></div>'
			+ '<div id="grid_two" class="ccGrid" style="--cc-cols:2"></div>'
			+ '<div id="grid_three" class="ccGrid" style="--cc-cols:2"></div>';

		function makeCardHtml(id) {
			return '<section class="ccCard ccW1 ccH1" data-card="' + id + '" data-severity="up"'
				+ ' data-expandable="1" data-expanded="0" data-height="1">'
				+ '<header class="ccCardHeader">'
				+ '<button type="button" class="ccDrag" aria-label="Move ' + id + '">::</button>'
				+ '<h2 class="ccTitle">Card ' + id + '</h2>'
				+ '<span class="ccTools">'
				+ '<button type="button" class="ccTool" data-tool="expand" aria-label="Expand">+</button>'
				+ '<button type="button" class="ccTool" data-tool="collapse" aria-label="Collapse">-</button>'
				+ '</span></header>'
				+ '<div class="ccCardBody">Body for ' + id + '</div>'
				+ '</section>';
		}

		const calls = [];
		const pendingDisk = [];

		function adapterFor(name) {
			return {
				addControl: 'add_card',
				onAddCard(id) {
					calls.push(name + ':' + id);
					if (id === 'disk') {
						return new Promise((resolve) => {
							pendingDisk.push(() => resolve(makeCardHtml(id)));
						});
					}
					return makeCardHtml(id);
				},
			};
		}

		const gridOne = document.getElementById('grid_one');
		const gridTwo = document.getElementById('grid_two');

		window.CactiCards.init(gridOne, adapterFor('grid_one'));
		window.CactiCards.init(gridTwo, adapterFor('grid_two'));
		// Re-calling init on an already initialised grid must remain a no-op.
		window.CactiCards.init(gridTwo, adapterFor('grid_two_duplicate'));

		window.__addState = {
			calls,
			pendingDisk,
			initGridThree() {
				window.CactiCards.init(document.getElementById('grid_three'), adapterFor('grid_three'));
			},
			resolveAllDisk() {
				while (pendingDisk.length) {
					pendingDisk.shift()();
				}
			},
		};
	});

	const addSelect = page.locator('#add_card');

	// Pointer/option selection after re-init fires once and targets only the latest grid.
	await addSelect.selectOption('cpu');
	await expect(page.locator('#grid_two .ccCard[data-card="cpu"]')).toHaveCount(1);
	await expect(page.locator('#grid_one .ccCard')).toHaveCount(0);
	await expect(addSelect).toHaveValue('');
	expect(await page.evaluate(() => window.__addState.calls)).toEqual(['grid_two:cpu']);

	// Re-initialise onto a third grid sharing the same #add_card control and drive it via keyboard.
	await page.evaluate(() => window.__addState.initGridThree());
	await page.locator('#before_add').focus();
	await page.keyboard.press('Tab');
	await expect(addSelect).toBeFocused();
	// Typeahead matches "Memory Usage" and dispatches change on a focused native select.
	await page.keyboard.press('m');
	await expect(page.locator('#grid_three .ccCard[data-card="mem"]')).toHaveCount(1);
	await expect(page.locator('#grid_two .ccCard[data-card="mem"]')).toHaveCount(0);
	await expect(addSelect).toHaveValue('');
	expect(await page.evaluate(() => window.__addState.calls)).toEqual(['grid_two:cpu', 'grid_three:mem']);

	// Verify the dynamically added card's controls are bound once and support keyboard activation.
	const memCard = page.locator('#grid_three .ccCard[data-card="mem"]');
	const expandBtn = memCard.locator('.ccTool[data-tool="expand"]');
	const collapseBtn = memCard.locator('.ccTool[data-tool="collapse"]');
	await expandBtn.focus();
	await page.keyboard.press('Enter');
	await expect(memCard).toHaveAttribute('data-expanded', '1');
	await expect(collapseBtn).toBeFocused();
	await page.keyboard.press('Space');
	await expect(memCard).toHaveAttribute('data-expanded', '0');
	await expect(expandBtn).toBeFocused();

	// Selecting the same card twice while the first add is pending still appends only one card.
	await addSelect.selectOption('disk');
	await addSelect.selectOption('disk');
	expect(await page.evaluate(() => window.__addState.pendingDisk.length)).toBe(2);
	await page.evaluate(() => window.__addState.resolveAllDisk());
	await expect(page.locator('#grid_three .ccCard[data-card="disk"]')).toHaveCount(1);
	expect(errors).toEqual([]);
});
