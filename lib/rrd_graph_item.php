<?php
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

/**
 * Graph item field contract.
 *
 * Graph item options are appended into RRDtool's colon delimited argument
 * strings rather than passed as their own argv entries, so they cannot be
 * escaped after the fact with cacti_escapeshellarg().  The stored value has to
 * be the right shape in the first place, and these validators are applied where
 * the command line is built so a row already in the database cannot reach a
 * shell.
 */

/**
 * rrd_graph_item_alpha - validates a graph item alpha channel
 *
 * Alpha is appended straight onto a #RRGGBB colour, so it has to be a pair of
 * hex digits.  Anything else is dropped and RRDtool renders the colour opaque.
 *
 * @param mixed $alpha The stored alpha channel
 *
 * @return string The hex pair, or an empty string when unusable
 */
function rrd_graph_item_alpha(mixed $alpha) : string {
	$alpha = trim((string) $alpha);

	return (strlen($alpha) === 2 && ctype_xdigit($alpha)) ? $alpha : '';
}

/**
 * rrd_graph_item_number_list - validates a comma separated numeric option
 *
 * RRDtool's dashes= option takes one or more comma separated lengths.
 *
 * @param mixed $value The stored option value
 *
 * @return string The validated list, or an empty string when unusable
 */
function rrd_graph_item_number_list(mixed $value) : string {
	$value = trim((string) $value);

	if ($value == '') {
		return '';
	}

	foreach (explode(',', $value) as $part) {
		if (!is_numeric($part)) {
			return '';
		}
	}

	return $value;
}

/**
 * rrd_graph_item_textalign - validates a graph item text alignment
 *
 * The keywords come from the RRD_ALIGN_* constants so the validator cannot
 * drift from what the graph item editor stores.
 *
 * @param mixed $align The stored alignment
 *
 * @return string One of RRDtool's alignment keywords, or an empty string
 */
function rrd_graph_item_textalign(mixed $align) : string {
	$align = trim((string) $align);

	$allowed = [RRD_ALIGN_LEFT, RRD_ALIGN_RIGHT, RRD_ALIGN_JUSTIFIED, RRD_ALIGN_CENTER];

	return in_array($align, $allowed, true) ? $align : '';
}

/**
 * rrd_graph_item_tick_fraction - formats the fraction field of a TICK item
 *
 * The value column defaults to an empty string and the TICK editor does not
 * require it.  RRDtool 1.7 rejects an empty fraction field and dropping the
 * field shifts the legend into its place, so a blank or non-numeric value
 * falls back to RRDtool's documented default of 0.1.
 *
 * @param mixed $value The stored graph item value
 *
 * @return string The fraction field, including its leading colon
 */
function rrd_graph_item_tick_fraction(mixed $value) : string {
	if (is_numeric($value)) {
		return ':' . (float) $value;
	}

	return ':0.1';
}

/**
 * rrd_graph_item_tick_legend - indents a TICK legend for older RRDtool releases
 *
 * RRDtool indents LINE, AREA, STACK and rule legends by two spaces to make
 * room for the coloured legend box, but before 1.10 it did not do this for
 * TICK, so the box covers the first character.  Indent the legend for those
 * releases instead.
 *
 * @param mixed       $legend  The TICK item's legend text
 * @param string|null $version The RRDtool version, or null for the configured version
 *
 * @return string The legend to pass to RRDtool
 */
function rrd_graph_item_tick_legend(mixed $legend, ?string $version = null) : string {
	$legend = (string) $legend;

	if ($legend === '') {
		return $legend;
	}

	$version ??= get_rrdtool_version();

	return version_compare($version, '1.10.0', '<') ? '  ' . $legend : $legend;
}
