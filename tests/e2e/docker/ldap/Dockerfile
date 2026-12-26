# +-------------------------------------------------------------------------+
# | Copyright (C) 2004-2026 The Cacti Group                                 |
# |                                                                         |
# | This program is free software; you can redistribute it and/or           |
# | modify it under the terms of the GNU General Public License             |
# | as published by the Free Software Foundation; either version 2          |
# | of the License, or (at your option) any later version.                  |
# +-------------------------------------------------------------------------+
# | Cacti: The Complete RRDtool-based Graphing Solution                     |
# +-------------------------------------------------------------------------+
# | http://www.cacti.net/                                                   |
# +-------------------------------------------------------------------------+

# Test-only OpenLDAP server for the e2e stack, built from Debian's slapd so it
# follows Debian security updates. Dependabot refreshes the base digest.
FROM debian:trixie-slim@sha256:8aa5a7bf5a1955bddbe7d74fcdd0b91ab30e74362a8b73af672b0481b35b44a0

# Skip the package's debconf-generated directory; entrypoint.sh builds it.
RUN set -eux; \
	echo 'slapd slapd/no_configuration boolean true' | debconf-set-selections; \
	apt-get update; \
	DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends ldap-utils openssl slapd; \
	rm -rf /var/lib/apt/lists/* /etc/ldap/slapd.d/* /var/lib/ldap/*; \
	install -d -o openldap -g openldap /etc/ldap/slapd.d /etc/ldap/tls /var/lib/ldap /var/run/slapd

COPY entrypoint.sh /usr/local/bin/ldap-entrypoint

EXPOSE 389 636

# Docker lets an unprivileged user bind ports below 1024 inside the container.
USER openldap

ENTRYPOINT ["/usr/local/bin/ldap-entrypoint"]
