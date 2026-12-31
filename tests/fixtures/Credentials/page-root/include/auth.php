<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// The authentication boundary of a credential page probe. The probe has signed
// in a user and loaded the request, database and markup stubs; record that the
// page entered the boundary before doing anything else.
$GLOBALS['cp_auth_entered'] = !empty($_SESSION['sess_user_id']) && !isset($GLOBALS['cp_library_entered']);
