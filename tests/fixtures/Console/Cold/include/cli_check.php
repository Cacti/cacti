<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

$GLOBALS['consoleBootCount']    = ($GLOBALS['consoleBootCount'] ?? 0) + 1;
$database_default               = 'console_fixture';
$heartbeats                     = [600 => 'Ten minutes'];
$fields_data_input_field_edit_1 = ['name' => 'fixture'];
// A lookup table that global_form.php re-declares with `global`.
$tree_sort_types                = [0 => 'Fixture ordering'];
