<?php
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

declare(strict_types = 1);

test('layout.js keeps a clicked tooltip open until it is closed', function (string $fragment) {
	expect(file_get_contents(dirname(__DIR__, 4) . '/include/layout.js'))->toContain($fragment);
})->with([
	'tracks the pinned element'  => 'var pinnedTooltipElement = null;',
	'can clear the pin'          => 'function clearPinnedTooltip() {',
	'removes the pinned flag'    => "target.removeData('cacti-tooltip-pinned');",
	'pins on click'              => ".on('click.cactiTooltipPin', 'div.cactiTooltipHint, span.cactiTooltipHint'",
	'sets the pinned flag'       => "target.data('cacti-tooltip-pinned', true);",
	'reopens after the click'    => "$(document).tooltip('open', $.Event('mouseover', {",
	'watches for other clicks'   => ".on('click.cactiTooltipPin', function (event) {",
	'finds the open tooltip'     => "tooltip = tooltipId ? $('#' + tooltipId) : $();",
	'runs when a tooltip closes' => 'close: function( event ) {',
	'checks the pinned flag'     => "target.data( 'cacti-tooltip-pinned' ) === true",
	'closes on Escape'           => 'if (event.keyCode === $.ui.keyCode.ESCAPE) {',
	'clears the pin on close'    => 'clearPinnedTooltip();',
]);
