#!/bin/sh
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
# sendmail stand-in for the disposable test stack: store the message, send nothing.
umask 022
cat > "/var/spool/sanitizer-mail/$(date +%s%N)-$$.eml"
