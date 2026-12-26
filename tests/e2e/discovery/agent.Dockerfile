# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
FROM debian:trixie-slim@sha256:8aa5a7bf5a1955bddbe7d74fcdd0b91ab30e74362a8b73af672b0481b35b44a0
RUN apt-get update && apt-get install -y --no-install-recommends snmpd && rm -rf /var/lib/apt/lists/*
# The agents listen on 1161, and the package gives this user /var/lib/snmp.
USER Debian-snmp
CMD ["snmpd", "-f", "-Lo", "-C", "-c", "/etc/snmp/snmpd.conf"]
