#!/usr/bin/env php
<?php
declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/infiniband_exporter.php';
require_once __DIR__ . '/../lib/exporter_cli.php';
exit(cacti_exporter_configuration_cli($_SERVER['argv'], infiniband_exporter_profiles(), 'path_ib_exporter_'));
