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
  | Cacti: The Complete RRDTool-based Graphing Solution                     |
  +-------------------------------------------------------------------------+
  | This code is designed, written, and maintained by the Cacti Group. See  |
  | about.php and/or the AUTHORS file for specific developer information.   |
  +-------------------------------------------------------------------------+
  | http://www.cacti.net/                                                   |
  +-------------------------------------------------------------------------+
*/

/* Quiet chart chrome: the data carries the colour, grid lines whisper, the
 * axis arrows are hidden (alpha 00) and the background matches the panel.
 * Linklight is dark only, so every colour mode draws with this palette, even
 * when a request arrives without the CactiColorMode cookie or with a stale one. */
$rrdcolors['back']   = '11222D';
$rrdcolors['canvas'] = '11222D';
$rrdcolors['shadea'] = '11222D';
$rrdcolors['shadeb'] = '11222D';
$rrdcolors['grid']   = '8CB9D200'; // minor grid off: only the labelled lines remain, PNG graphs included
$rrdcolors['mgrid']  = '8CB9D22E';
$rrdcolors['font']   = 'C9D6DE';
$rrdcolors['axis']   = '8CB9D240';
$rrdcolors['arrow']  = '8CB9D200';
$rrdcolors['frame']  = '11222D';

$rrdcolors_light = $rrdcolors;
$rrdcolors_dark  = $rrdcolors;

/* Font families with a fallback: graphs use Atkinson Hyperlegible when it is
 * installed on the server, DejaVu otherwise. RRDtool ignores font file paths.
 * The legend stays monospaced because Cacti pads its columns with spaces. */
$linklight_sans = 'Atkinson Hyperlegible Next,DejaVu Sans';
$linklight_mono = 'Atkinson Hyperlegible Mono,DejaVu Sans Mono';

$rrdfonts['title']['font']     = $linklight_sans;
$rrdfonts['title']['size']     = '12';
$rrdfonts['axis']['font']      = $linklight_sans;
$rrdfonts['axis']['size']      = '9';
$rrdfonts['legend']['font']    = $linklight_mono;
$rrdfonts['legend']['size']    = '8';
$rrdfonts['unit']['font']      = $linklight_sans;
$rrdfonts['unit']['size']      = '9';
$rrdfonts['watermark']['font'] = $linklight_sans;
$rrdfonts['watermark']['size'] = '6';

# Only supported in RRDtool 1.4+
$rrdborder = 0;
$rrdborder_light = 0;
$rrdborder_dark = 0;
