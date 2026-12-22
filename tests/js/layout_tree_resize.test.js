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

'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const { layoutWindow } = require('./helpers/layout');

// A tree sidebar in the real layout.js. happy-dom has no layout engine, so the
// two measurements a browser takes from the rendered page are given here: the
// right edge of each tree anchor and the left edge of the tree.
function loadTree(t, state) {
	const window = layoutWindow(t, {
		html: `<div id="navigation" class="cactiTreeNavigationArea" style="width:${state.navWidth}px"><input id="searcher"><div id="jstree">` +
			state.anchorRightEdges.map(() => '<a class="jstree-anchor">node</a>').join('') +
			'</div></div><div class="cactiGraphContentArea"></div>',
	});
	// layout.js declares these itself, so they are set once it has run.
	Object.assign(window, { maxTreeWidth: 300, minTreeWidth: 170, theme: 'modern' });
	const anchors = [...window.document.querySelectorAll('.jstree-anchor')];

	anchors.forEach((anchor, index) => {
		anchor.getBoundingClientRect = () => ({ right: state.anchorRightEdges[index] });
	});
	window.$.fn.offset = () => ({ left: state.treeLeft });
	// happy-dom does not evaluate :visible; nothing is hidden in a rendered tree.
	const find = window.$.fn.find;

	window.$.fn.find = function (selector) {
		return find.call(this, typeof selector === 'string' ? selector.replace(':visible', '') : selector);
	};

	const styles = () => {
		const area = window.document.querySelector('.cactiTreeNavigationArea');

		return {
			navWidth: Number.parseInt(area.style.width, 10),
			overflowX: area.style.overflowX,
			graphMargin: Number.parseInt(window.document.querySelector('.cactiGraphContentArea').style.marginLeft, 10),
			searchWidth: Number.parseInt(window.document.getElementById('searcher').style.width, 10),
		};
	};

	return { window, styles };
}

test('collapsed anchors shrink the sidebar to their current footprint', (t) => {
	const tree = loadTree(t, { anchorRightEdges: [130, 220], navWidth: 260, treeLeft: 10 });

	tree.window.resizeTreePanel();
	const result = tree.styles();

	assert.equal(result.navWidth, 210);
	assert.equal(result.graphMargin, 215);
	assert.equal(result.overflowX, '');
});

test('anchor depth is included by measuring right edge from the tree origin', (t) => {
	const tree = loadTree(t, { anchorRightEdges: [190, 290], navWidth: 170, treeLeft: 10 });

	tree.window.resizeTreePanel();
	const result = tree.styles();

	assert.equal(result.navWidth, 280);
	assert.equal(result.graphMargin, 285);
	assert.equal(result.overflowX, 'auto');
});

test('tree and search widths retain their lower bounds', (t) => {
	const tree = loadTree(t, { anchorRightEdges: [40], navWidth: 260, treeLeft: 10 });

	tree.window.resizeTreePanel();
	const result = tree.styles();

	assert.equal(result.navWidth, 170);
	assert.equal(result.graphMargin, 175);
	assert.equal(result.searchWidth, 100);
	assert.equal(tree.window.getTreeSearchWidth(70), 40);
});
