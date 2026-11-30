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
*/

test('JS-embedded gettext strings use json_encode so apostrophes do not break scripts (#8555)', function (string $file, string $msgid) : void {
	$source = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
	expect($source)->not->toBeFalse();

	expect($source)->not->toContain("'<?php print __('$msgid');?>'")
		->and($source)->toContain("json_encode(__('$msgid'), JSON_HEX_TAG)");
})->with([
	['aggregate_graphs.php', 'Hide Item Details'],
	['aggregate_graphs.php', 'Show Item Details'],
	['cdef.php', 'Delete CDEF Item'],
	['data_source_profiles.php', 'Select Consolidation Function(s)'],
	['data_source_profiles.php', 'Delete Data Source Profile Item'],
	['host.php', 'Delete Item from Device'],
	['host_templates.php', 'Delete Item from Device Template'],
	['package_import.php', 'Key Generation Required to Use Plugin'],
]);

test('json_encode keeps French apostrophes valid as JavaScript string literals', function () : void {
	$french  = "Supprimer l'article du modèle d'appareil";
	$encoded = json_encode($french, JSON_HEX_TAG);

	expect($encoded)->toStartWith('"')
		->and($encoded)->toEndWith('"')
		->and(json_decode($encoded, true))->toBe($french);
});
