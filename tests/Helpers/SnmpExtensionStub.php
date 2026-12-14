<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Replacements for the SNMP extension functions that cacti_snmp_get() calls,
 * defined only when the extension is not loaded.  They raise the warning queued
 * in $GLOBALS['snmp_extension_stub'] the way the extension does, so a test can
 * run the real library code for an absent object, a timeout or a value.
 */

if (!function_exists('snmp2_get')) {
	/**
	 * Stand-in for the extension's snmp2_get() that raises the queued warning.
	 *
	 * @return mixed The queued result.
	 */
	function snmp2_get() {
		$queued = $GLOBALS['snmp_extension_stub'];

		if ($queued['warning'] !== '') {
			trigger_error($queued['warning'], E_USER_WARNING);
		}

		return $queued['result'];
	}

	/**
	 * Stand-in for the extension's quick print switch.
	 *
	 * @return void No value is returned.
	 */
	function snmp_set_quick_print() {
	}
}
