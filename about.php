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

require('./include/auth.php');

top_header();

html_start_box(__('About Cacti'), '100%', false, 3, 'center', '');

?>

<tr class='tableHeader'>
	<td class='tableSubHeaderColumn' colspan='2'>
		<span class='textSubHeaderDark'><?php print CACTI_VERSION_TEXT_FULL; ?></span>
	</td>
</tr>
<tr>
	<td style='vertical-align:top;' class='odd textArea'>
		<div style='float:right;'>
			<a href='http://www.cacti.net/' target='_blank'><img class='right' alt='cactiHome' src='images/cacti_about_logo.gif'></a>
		</div>

		<p><?php print __('Cacti is designed to be a complete graphing solution based on the RRDtool Time Series Database (TSDB) and Graphing solution. Its goal is to make the Network Administrator\'s job easier by taking care of all the important details necessary to create meaningful Graphs.'); ?></p>

		<p><?php print __('Please see the official %sCacti website%s for information on how to use Cacti, get support, and updates.', '<a href="http://www.cacti.net/?version=' . CACTI_VERSION . '" target="_blank">', '</a>'); ?></p>

		<div class='flexContainer'>
		<div class='flexChild' style='min-width:300px;'>
		<p><strong><?php print __('Active Developers'); ?></strong></p>
		<p style='min-height:45px'><?php print __('Developers working on Cacti, its Architecture, Documentation and Future Releases.'); ?></p>
		<ul style='list-style-type:disc'>
			<li>Larry Adams <i>(TheWitness)</i></li>
			<li>Mark Brugnoli-Vinten <i>(netniV)</i></li>
			<li>Jimmy Conner <i>(cigamit)</i></li>
			<li>Petr Macek <i>(xmacan)</i></li>
			<li>Sean Mancini <i>(bmfmancini)</i></li>
			<li>Andreas Braun <i>(browniebraun)</i></li>
			<li>Thomas Vincent <i>(somethingwithproof)</i></li>
		</ul>
		</div>
		<div class='flexChild' style='min-width:300px;'>
		<p><strong><?php print __('Honorable Mentions'); ?></strong></p>
		<p style='min-height:45px'><?php print __('Contributors to Code, Documentation, Translations, QA, Packaging, the Forums and our YouTube page.'); ?></p>
		<ul style='list-style-type:disc'>
			<li>Thomas Urban <i>(phalek)</i></li>
			<li>Paul Gevers (Debian) <i>(paulgevers)</i></li>
			<li>Morten Stevens (Fedora) <i>(mortenstevens)</i></li>
			<li>Patrick Rademaker <i>(reboot1983)</i></li>
			<li>Javier (MacTrack) <i>(jpobeda)</i></li>
			<li>David Liedke <i>(DavidLiedke)</i></li>
			<li>Daniel Nylander (Translations) <i>(yeager)</i></li>
			<li>Ekaterine Papava (Translations) <i>(EkaterinePapava)</i></li>
			<li>micke2k</li>
		</ul>
		</div>
		<div class='flexChild' style='min-width:300px;'>
		<p><strong><?php print __('Emeritus Members'); ?></strong></p>
		<p style='min-height:45px'><?php print __('Former members of the Cacti Group and longtime contributors.  We are grateful for everything they have given to Cacti.'); ?></p>
		<ul style='list-style-type:disc'>
			<li>Ian Berry <i>(raX)</i></li>
			<li>Reinhard Scheck <i>(gandalf)</i></li>
			<li>Tony Roman <i>(rony)</i></li>
			<li>Chris Bell (Windows) <i>(BSOD2600)</i></li>
			<li>Andy Blyler <i>(ablyler)</i></li>
			<li>Jing Chen <i>(ddb4github)</i></li>
			<li>J.P. Pasnak, CD <i>(Linegod)</i> - Till we meet again!</li>
		</ul>
		</div>
		</div>

		<p><strong><?php print __('Thanks'); ?></strong></p>
		<ul style='list-style-type:disc'>
			<li>
				<?php print __('A very special thanks to %sTobi Oetiker%s, the creator of %sRRDtool%s and the very popular %sMRTG%s.', '<a href="http://tobi.oetiker.ch/" target="_blank"><strong>', '</strong></a>', '<a href="http://www.rrdtool.org/" target="_blank">', '</a>', '<a href="http://www.rrdtool.org" target="_blank">', '</a>'); ?>
			</li>
			<li>
				<strong><?php print __('The users of Cacti'); ?></strong>
				<?php print __('Especially anyone who has taken the time to create an issue report, or otherwise help fix a Cacti related problems. Also to anyone who has contributed to supporting Cacti.'); ?>
			</li>
		</ul>

		<strong><?php print __('License'); ?></strong><br>

		<p><?php print __('Cacti is licensed under the GNU GPL:'); ?></p>

		<p><span style='font-family:monospace;'><?php print __('This program is free software; you can redistribute it and/or modify it under the terms of the GNU General Public License as published by the Free Software Foundation; either version 2 of the License, or (at your option) any later version.'); ?></span></p>

		<p><span style='font-family:monospace;'><?php print __('This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more details.'); ?></span></p>
	</td>
</tr>

<?php
html_end_box();

bottom_footer();
