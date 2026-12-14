#!/bin/sh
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

# Build a disposable directory on first start, then run slapd in the
# foreground on ldap:// (plain, with StartTLS on request), ldaps:// and
# ldapi://. The server certificate is issued by a CA made on first start;
# ldap_login_docker.sh copies $TLS_DIR/ca.crt out to test a verified
# connection.
#
# The configuration reproduces the cn=config layout the stack had under
# osixia/openldap 1.5.0. Keep the olcAccess order on {1}mdb:
# ldap_login_docker.sh inserts rules at {2} and {3}, ahead of the final
# "to * by self read" rule, through ldapi:/// as root.
set -eu

: "${LDAP_DOMAIN:?LDAP_DOMAIN is required}"
: "${LDAP_ADMIN_PASSWORD:?LDAP_ADMIN_PASSWORD is required}"
LDAP_ORGANISATION="${LDAP_ORGANISATION:-$LDAP_DOMAIN}"
LDAP_SEED_DIR="${LDAP_SEED_DIR:-/ldap/seed}"

CONFIG_DIR=/etc/ldap/slapd.d
DATA_DIR=/var/lib/ldap
RUN_DIR=/var/run/slapd
TLS_DIR=/etc/ldap/tls
TLS_HOST="${LDAP_TLS_HOST:-openldap}"

mkdir -p "$CONFIG_DIR" "$DATA_DIR" "$RUN_DIR" "$TLS_DIR"

# Written only after every slapadd succeeds; without it, a partial earlier
# attempt is discarded and the directory is built again.
SEEDED="$DATA_DIR/.seeded"

if [ ! -e "$SEEDED" ]; then
	find "$CONFIG_DIR" "$DATA_DIR" "$TLS_DIR" -mindepth 1 -delete

	openssl req -x509 -newkey rsa:2048 -nodes -days 2 \
		-keyout "$TLS_DIR/ca.key" -out "$TLS_DIR/ca.crt" \
		-subj '/CN=Cacti LDAP e2e throwaway CA' \
		-addext 'basicConstraints=critical,CA:TRUE' 2>/dev/null
	openssl req -newkey rsa:2048 -nodes -keyout "$TLS_DIR/server.key" \
		-out "$TLS_DIR/server.csr" -subj "/CN=$TLS_HOST" 2>/dev/null
	printf 'subjectAltName=DNS:%s,DNS:localhost\n' "$TLS_HOST" > "$TLS_DIR/server.ext"
	openssl x509 -req -in "$TLS_DIR/server.csr" -CA "$TLS_DIR/ca.crt" \
		-CAkey "$TLS_DIR/ca.key" -CAcreateserial -days 2 \
		-extfile "$TLS_DIR/server.ext" -out "$TLS_DIR/server.crt" 2>/dev/null
	rm -f "$TLS_DIR/ca.key" "$TLS_DIR/server.csr" "$TLS_DIR/server.ext" "$TLS_DIR/ca.srl"
	chown -R openldap:openldap "$TLS_DIR"

	base_dn="dc=$(printf '%s' "$LDAP_DOMAIN" | sed 's/\./,dc=/g')"
	admin_dn="cn=admin,$base_dn"
	root_pw="$(printf '%s' "$LDAP_ADMIN_PASSWORD" | slappasswd -n -T /dev/stdin)"
	root_peer='dn.exact=gidNumber=0+uidNumber=0,cn=peercred,cn=external,cn=auth'

	slapadd -n 0 -F "$CONFIG_DIR" <<-LDIF
	dn: cn=config
	objectClass: olcGlobal
	cn: config
	olcArgsFile: $RUN_DIR/slapd.args
	olcPidFile: $RUN_DIR/slapd.pid
	olcToolThreads: 1
	olcTLSCACertificateFile: $TLS_DIR/ca.crt
	olcTLSCertificateFile: $TLS_DIR/server.crt
	olcTLSCertificateKeyFile: $TLS_DIR/server.key

	dn: cn=module{0},cn=config
	objectClass: olcModuleList
	cn: module{0}
	olcModulePath: /usr/lib/ldap
	olcModuleLoad: {0}back_mdb
	olcModuleLoad: {1}memberof
	olcModuleLoad: {2}refint

	dn: cn=schema,cn=config
	objectClass: olcSchemaConfig
	cn: schema

	include: file:///etc/ldap/schema/core.ldif

	include: file:///etc/ldap/schema/cosine.ldif

	include: file:///etc/ldap/schema/nis.ldif

	include: file:///etc/ldap/schema/inetorgperson.ldif

	dn: olcDatabase={-1}frontend,cn=config
	objectClass: olcDatabaseConfig
	objectClass: olcFrontendConfig
	olcDatabase: {-1}frontend
	olcAccess: {0}to * by $root_peer manage by * break
	olcAccess: {1}to dn.exact="" by * read
	olcAccess: {2}to dn.base="cn=Subschema" by * read
	olcSizeLimit: 500

	dn: olcDatabase={0}config,cn=config
	objectClass: olcDatabaseConfig
	olcDatabase: {0}config
	olcAccess: {0}to * by $root_peer manage by * break

	dn: olcDatabase={1}mdb,cn=config
	objectClass: olcDatabaseConfig
	objectClass: olcMdbConfig
	olcDatabase: {1}mdb
	olcDbDirectory: $DATA_DIR
	olcSuffix: $base_dn
	olcRootDN: $admin_dn
	olcRootPW: $root_pw
	olcAccess: {0}to * by $root_peer manage by * break
	olcAccess: {1}to attrs=userPassword,shadowLastChange by self write by dn="$admin_dn" write by anonymous auth by * none
	olcAccess: {2}to * by self read by dn="$admin_dn" write by * none
	olcLastMod: TRUE
	olcDbCheckpoint: 512 30
	olcDbIndex: uid eq
	olcDbIndex: mail eq
	olcDbIndex: memberOf eq
	olcDbIndex: entryCSN eq
	olcDbIndex: entryUUID eq
	olcDbIndex: objectClass eq
	olcDbMaxSize: 1073741824

	dn: olcOverlay={0}memberof,olcDatabase={1}mdb,cn=config
	objectClass: olcOverlayConfig
	objectClass: olcMemberOf
	olcOverlay: {0}memberof
	olcMemberOfDangling: ignore
	olcMemberOfRefInt: TRUE
	olcMemberOfGroupOC: groupOfUniqueNames
	olcMemberOfMemberAD: uniqueMember
	olcMemberOfMemberOfAD: memberOf

	dn: olcOverlay={1}refint,olcDatabase={1}mdb,cn=config
	objectClass: olcOverlayConfig
	objectClass: olcRefintConfig
	olcOverlay: {1}refint
	olcRefintAttribute: owner
	olcRefintAttribute: manager
	olcRefintAttribute: uniqueMember
	olcRefintAttribute: member
	olcRefintAttribute: memberOf
	LDIF

	slapadd -n 1 -F "$CONFIG_DIR" <<-LDIF
	dn: $base_dn
	objectClass: top
	objectClass: dcObject
	objectClass: organization
	o: $LDAP_ORGANISATION
	dc: ${LDAP_DOMAIN%%.*}
	LDIF

	for ldif in "$LDAP_SEED_DIR"/*.ldif; do
		[ -e "$ldif" ] || continue
		echo "ldap-entrypoint: seeding $ldif"
		slapadd -n 1 -F "$CONFIG_DIR" -l "$ldif"
	done

	touch "$SEEDED"
	chown -R openldap:openldap "$CONFIG_DIR" "$DATA_DIR"
fi

chown openldap:openldap "$RUN_DIR"

exec slapd -h 'ldap:/// ldaps:/// ldapi:///' -u openldap -g openldap -F "$CONFIG_DIR" -d "${LDAP_LOG_LEVEL:-stats}"
