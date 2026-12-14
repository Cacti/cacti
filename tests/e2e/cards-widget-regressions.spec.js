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

test('PHP extended card widgets lay out their rings, plots, zero lines and aligned series in Chromium', async ({ page }) => {
	const errors = await loadHarness(page);
	const widgets = renderCardWidgets();
	const keys = ['gaugeTicks', 'statDelta', 'distribution', 'tiles', 'minibar', 'pill', 'donut', 'ring', 'boxplot', 'columns', 'multiline', 'waffle'];

	await page.setViewportSize({ width: 1280, height: 900 });
	await page.evaluate(([snippets, wanted]) => {
		const grid = document.createElement('div');
		grid.className = 'ccGrid';
		grid.style.setProperty('--cc-cols', '3');

		wanted.forEach((key) => {
			const card = document.createElement('section');
			card.className = 'ccCard ccW1 ccH1';
			card.setAttribute('data-card', key);
			card.innerHTML = '<header class="ccCardHeader"><h2 class="ccTitle">' + key + '</h2></header>'
				+ '<div class="ccCardBody">' + snippets[key] + '</div>';
			grid.appendChild(card);
		});

		document.getElementById('harness').replaceChildren(grid);
	}, [widgets, keys]);

	const card = (key) => page.locator(`.ccCard[data-card="${key}"]`);
	const box = async (locator) => {
		const rect = await locator.boundingBox();
		expect(rect).not.toBeNull();
		return rect;
	};

	await expect(card('gaugeTicks').locator('.ccGaugeTick')).toHaveCount(2);

	// The ring is painted by the stylesheet alone: a square conic-gradient ring with its label inside.
	const ring = await card('ring').locator('.ccRing').evaluate((el) => ({
		rect: el.getBoundingClientRect().toJSON(),
		paint: getComputedStyle(el, '::before').backgroundImage,
		mask: getComputedStyle(el, '::before').maskImage || getComputedStyle(el, '::before').webkitMaskImage,
	}));
	expect(ring.rect.width).toBe(96);
	expect(ring.rect.height).toBe(96);
	expect(ring.paint).toContain('conic-gradient');
	expect(ring.mask).toContain('radial-gradient');
	const ringText = await box(card('ring').locator('.ccRingValue'));
	expect(ringText.x).toBeGreaterThan(ring.rect.left);
	expect(ringText.x + ringText.width).toBeLessThan(ring.rect.right);

	// The donut draws one arc per non-empty segment and centres its label over the figure.
	await expect(card('donut').locator('.ccDonutSeg')).toHaveCount(2);
	await expect(card('donut').locator('.ccStackLegend .ccStackChip')).toHaveCount(2);
	const figure = await box(card('donut').locator('.ccDonutFigure'));
	const label = await box(card('donut').locator('.ccDonutValue'));
	expect(Math.abs((label.x + label.width / 2) - (figure.x + figure.width / 2))).toBeLessThanOrEqual(1);
	expect(Math.abs((label.y + label.height / 2) - (figure.y + figure.height / 2))).toBeLessThanOrEqual(8);

	// The box sits inside the whisker, and the median inside the box.
	const track = await box(card('boxplot').locator('.ccBoxTrack'));
	const whisker = await box(card('boxplot').locator('.ccBoxWhisker'));
	const body = await box(card('boxplot').locator('.ccBoxBody'));
	const median = await box(card('boxplot').locator('.ccBoxMedian'));
	expect(whisker.x).toBeGreaterThanOrEqual(track.x);
	expect(body.x).toBeGreaterThanOrEqual(whisker.x);
	expect(body.x + body.width).toBeLessThanOrEqual(whisker.x + whisker.width + 0.5);
	expect(median.x + median.width / 2).toBeGreaterThan(body.x);
	expect(median.x + median.width / 2).toBeLessThan(body.x + body.width);

	// The zero line is drawn; the negative bar hangs below it and the positive bars rise above it.
	const base = await box(card('columns').locator('.ccColsBase'));
	const bars = await card('columns').locator('.ccColsBar').evaluateAll((els) => els.map((el) => el.getBoundingClientRect().toJSON()));
	expect(bars).toHaveLength(3);
	expect(bars[0].top).toBeGreaterThanOrEqual(base.y - 1);
	for (const bar of bars.slice(1)) {
		expect(bar.bottom).toBeLessThanOrEqual(base.y + base.height + 1);
	}

	// Sample 1 of both series lines up even though the second series' sample 0 is unknown.
	const lines = await card('multiline').locator('.ccSparkLine').evaluateAll((els) => els.map((el) => {
		const svg = el.ownerSVGElement.getBoundingClientRect();
		const point = el.points.getItem(el.points.numberOfItems === 3 ? 1 : 0);
		return svg.left + (point.x / 100) * svg.width;
	}));
	expect(lines).toHaveLength(2);
	expect(Math.abs(lines[0] - lines[1])).toBeLessThanOrEqual(0.5);

	// The waffle lays 100 cells out as 10 square columns, 42 of them filled.
	const waffle = await card('waffle').locator('.ccWaffle').evaluate((el) => {
		const cells = Array.from(el.children).map((cell) => cell.getBoundingClientRect());
		return {
			count: cells.length,
			columns: new Set(cells.map((cell) => Math.round(cell.left))).size,
			square: cells.every((cell) => Math.abs(cell.width - cell.height) <= 0.5),
			filled: el.querySelectorAll('.ccWaffleCell--up').length,
		};
	});
	expect(waffle).toEqual({ count: 100, columns: 10, square: true, filled: 42 });

	// A rise that is bad (lower is better) is coloured with the down severity.
	await expect(card('statDelta').locator('.ccStatDelta--down')).toHaveCSS('color', 'rgb(204, 0, 0)');
	// The verdict does not rest on colour alone: a tooltip, and text that is read but takes no space.
	await expect(card('statDelta').locator('.ccStatDelta--down')).toHaveAttribute('title', 'Worse');
	const verdict = card('statDelta').locator('.ccStatDelta--down > span:last-child');
	await expect(verdict).toContainText('Worse');
	const verdictBox = await box(verdict);
	expect(verdictBox.width).toBeLessThanOrEqual(1);
	expect(verdictBox.height).toBeLessThanOrEqual(1);

	const distribution = await card('distribution').locator('.ccDistRow').evaluateAll((rows) => rows.map((row) => {
		const trackRect = row.querySelector('.ccDistTrack').getBoundingClientRect();
		return row.querySelector('.ccDistFill').getBoundingClientRect().width / trackRect.width;
	}));
	expect(distribution[0]).toBeCloseTo(1, 2);
	expect(distribution[1]).toBeCloseTo(0.25, 2);
	await expect(card('distribution').locator('.ccDistFill--down')).toHaveCSS('background-color', 'rgb(204, 0, 0)');

	const minibar = await card('minibar').locator('.ccMiniBar').evaluate((el) => el.querySelector('.ccMiniBarFill').getBoundingClientRect().width / el.getBoundingClientRect().width);
	expect(minibar).toBeCloseTo(0.4, 2);
	await expect(card('tiles').locator('.ccTile')).toHaveCount(2);
	await expect(card('pill').locator('.ccPill--up')).toHaveText('Up');

	await page.setViewportSize({ width: 390, height: 900 });
	await page.evaluate(() => document.querySelector('.ccGrid').style.setProperty('--cc-cols', '1'));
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

// Dark card themes darken the status pills through one --cc-pill-mix token instead of
// repeating the card-widgets.css pill rules; without it the pills keep the 70% mix.
for (const [theme, mix] of [['', '70%'], ['emerald', '50%'], ['sunrise', '50%']]) {
	test(`${theme || 'unthemed'} card pills mix their severity colour ${mix} with black`, async ({ page }) => {
		await loadHarness(page);
		if (theme) {
			await page.addStyleTag({ url: `/include/themes/${theme}/main.css` });
		}

		const severities = ['up', 'warn', 'down'];
		const pills = await page.evaluate(([severities, mix]) => {
			const fallback = { up: '#3c9a5f', warn: '#d9830f', down: '#cc0000' };
			const grid = document.createElement('div');
			grid.className = 'ccGrid';
			grid.innerHTML = '<section class="ccCard"><div class="ccCardBody"></div></section>';
			document.body.appendChild(grid);
			const body = grid.querySelector('.ccCardBody');

			return severities.map((severity) => {
				const pill = document.createElement('span');
				const reference = document.createElement('span');
				pill.className = 'ccPill ccPill--' + severity;
				reference.style.background = `color-mix(in srgb, var(--cc-sev-${severity}, ${fallback[severity]}) ${mix}, #000)`;
				body.append(pill, reference);

				return [severity, getComputedStyle(pill).backgroundColor, getComputedStyle(reference).backgroundColor];
			});
		}, [severities, mix]);

		for (const [severity, actual, expected] of pills) {
			expect(actual, `${severity} pill`).toBe(expected);
		}
	});
}
// Sunrise sets the card text colour literally: Stream points --cc-text at currentColor on its
// grid, so a var(--cc-text) colour would inherit the black page text again.
test('sunrise card grids keep light text when a dashboard points --cc-text at currentColor', async ({ page }) => {
	await loadHarness(page);
	await page.addStyleTag({ url: '/include/themes/sunrise/main.css' });
	await page.addStyleTag({ content: '#stream_dashboard.ccGrid { --cc-card: transparent; --cc-text: currentColor; }' });

	const colours = await page.evaluate(() => {
		const grid = document.createElement('div');
		grid.id = 'stream_dashboard';
		grid.className = 'ccGrid';
		grid.innerHTML = '<section class="ccCard"><div class="ccCardBody"><span>Stream</span></div></section>';
		document.body.appendChild(grid);

		return [grid, grid.querySelector('.ccCard'), grid.querySelector('span')].map((element) => getComputedStyle(element).color);
	});

	expect(colours).toEqual(['rgb(232, 232, 232)', 'rgb(232, 232, 232)', 'rgb(232, 232, 232)']);
});
