#!/usr/bin/env bash
# LDAP domain login through index.php for each form the Server(s) setting
# accepts and each encryption mode.
#
# For every case the domain's server, port and encryption are rewritten, then
# the correct password must reach the application and a wrong one must stay
# on the login page. Covers a bare host, ldap:// URIs with and without a port,
# ldaps:// URIs under None and SSL, an ldap:// URI under SSL (sent as
# ldaps://), a host with its own port, empty port settings, SSL, StartTLS,
# space delimited lists whose first server refuses connections, and bare and
# bracketed IPv6 loopback addresses forwarded to the OpenLDAP service.
set -euo pipefail
IFS=$'\n\t'

cd "$(dirname "$0")/.."

DC=(docker compose -f docker-compose.yml)

db() {
	"${DC[@]}" exec -T cacti-db mariadb -ucactiuser -pcactiuser cacti -Nse "$1"
}

run_curl() {
	"${DC[@]}" exec -T cacti-master curl -sS -b "$1" -c "$1" "${@:2}"
}

login_post() {
	local jar="$1"
	shift

	"${DC[@]}" exec -T cacti-master rm -f "$jar"

	run_curl "$jar" -L -o /tmp/ldap_form 'http://127.0.0.1/index.php'
	local csrf
	csrf=$("${DC[@]}" exec -T cacti-master php /var/www/html/tests/e2e/docker/probes/extract_csrf.php /tmp/ldap_form || true)
	if [ -z "$csrf" ]; then
		echo "FAIL: could not extract __csrf_magic token from index.php" >&2
		"${DC[@]}" exec -T cacti-master head -c 1500 /tmp/ldap_form >&2 || true
		exit 1
	fi

	run_curl "$jar" -L \
		-o /tmp/ldap_post \
		-w '%{url_effective}' \
		--data-urlencode "action=login" \
		--data-urlencode "__csrf_magic=$csrf" \
		"$@" \
		'http://127.0.0.1/index.php'
}

body_is_login_page() {
	"${DC[@]}" exec -T cacti-master grep -q '<title>Login to Cacti</title>' /tmp/ldap_post
}

body_has_app_layout() {
	"${DC[@]}" exec -T cacti-master grep -qE "id='main_logo'|id=\"main_logo\"|class='cactiPageHead'|class=\"cactiPageHead\"" /tmp/ldap_post
}

# Switch to domain authentication with one LDAP domain bound to the OpenLDAP
# service for this test only; the settings are restored on exit so the other
# tests keep local sign-in. The LDAP account is pre-created with realm 1001.
AUTH_METHOD=$(db "SELECT value FROM settings WHERE name='auth_method'")
restore_auth() {
	db "INSERT INTO settings (name, value) VALUES ('auth_method', '${AUTH_METHOD:-1}') ON DUPLICATE KEY UPDATE value=VALUES(value);
		DELETE FROM settings WHERE name='ldap_debug';
		DELETE FROM user_domains_ldap WHERE domain_id=1;
		DELETE FROM user_domains WHERE domain_id=1;" || true
}
trap restore_auth EXIT

# The installer runs as root; Apache must be able to write the log that the
# connect-URI checks read.
"${DC[@]}" exec -T -u root cacti-master sh -c 'mkdir -p /var/www/html/log && touch /var/www/html/log/cacti.log && chown -R www-data:www-data /var/www/html/log'

LDAP_HASH=$("${DC[@]}" exec -T cacti-master php -r 'echo password_hash("unused-local-hash", PASSWORD_DEFAULT);')
db "INSERT INTO settings (name, value) VALUES ('auth_method', '4') ON DUPLICATE KEY UPDATE value='4';
	INSERT INTO user_domains (domain_id, domain_name, type, enabled, defdomain, user_id) VALUES (1, 'E2E LDAP', 1, 'on', 0, 0) ON DUPLICATE KEY UPDATE domain_name=VALUES(domain_name), enabled='on', defdomain=0, user_id=0;
	INSERT INTO user_domains_ldap (domain_id, server, port, port_ssl, proto_version, encryption, referrals, mode, dn, group_require, group_dn, group_attrib, group_member_type, search_base, search_filter, specific_dn, specific_password, cn_full_name, cn_email) VALUES (1, 'openldap', 389, 636, 3, 0, 0, 0, 'cn=<username>,ou=users,dc=example,dc=org', '', '', '', 0, 'ou=users,dc=example,dc=org', '(cn=<username>)', '', '', '', '') ON DUPLICATE KEY UPDATE server=VALUES(server), port=VALUES(port), dn=VALUES(dn), mode=VALUES(mode), encryption=VALUES(encryption);
	INSERT INTO user_auth (id, username, password, realm, full_name, must_change_password, password_change, show_tree, show_list, show_preview, graph_settings, login_opts, policy_graphs, policy_trees, policy_hosts, policy_graph_templates, enabled, lastchange, lastlogin, password_history, locked, failed_attempts, lastfail, reset_perms) VALUES (1001, 'ldapuser', '${LDAP_HASH}', 1001, 'LDAP E2E User', '', '', 'on', 'on', 'on', 'on', 1, 2, 2, 2, 2, 'on', -1, -1, '-1', '', 0, 0, 0) ON DUPLICATE KEY UPDATE password=VALUES(password), realm=1001, enabled='on';
	INSERT INTO user_auth_realm (user_id, realm_id) SELECT 1001, realm_id FROM user_auth_realm WHERE user_id=1 ON DUPLICATE KEY UPDATE user_id=VALUES(user_id);"

# Forward [::1]:3389 inside the web container to the OpenLDAP service so a
# bracketed IPv6 address can be exercised without an IPv6 Docker network.
"${DC[@]}" exec -T -d cacti-master socat 'TCP6-LISTEN:3389,bind=[::1],fork,reuseaddr' TCP4:openldap:389
ipv6_forward_ready() {
	"${DC[@]}" exec -T cacti-master php -r 'exit(@fsockopen("[::1]", 3389) ? 0 : 1);'
}
for _ in $(seq 1 20); do
	ipv6_forward_ready && break
	sleep 0.5
done
if ! ipv6_forward_ready; then
	echo "FAIL: could not forward [::1]:3389 to OpenLDAP; is IPv6 loopback disabled in the cacti-master container?" >&2
	exit 1
fi

# The CA baked into the OpenLDAP image has expired, so issue a short-lived CA
# and a server certificate for "openldap" and point slapd at them. Cacti then
# verifies the server under the default TLS Certificate Requirements (demand)
# for SSL, StartTLS and an ldaps:// URI. libldap reads ldap.conf once per
# process, so Apache restarts its children gracefully to pick up the CA.
"${DC[@]}" exec -T -u root openldap bash <<'TLS'
set -euo pipefail
d=/container/run/service/slapd/assets/certs
cd "$d"
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj '/CN=Cacti E2E LDAP CA' \
	-keyout e2e-ca.key -out e2e-ca.crt 2>/dev/null
openssl req -newkey rsa:2048 -nodes -subj '/CN=openldap' \
	-keyout e2e-ldap.key -out e2e-ldap.csr 2>/dev/null
printf 'subjectAltName=DNS:openldap\nextendedKeyUsage=serverAuth\n' > e2e-ldap.ext
openssl x509 -req -in e2e-ldap.csr -CA e2e-ca.crt -CAkey e2e-ca.key -CAcreateserial \
	-days 2 -extfile e2e-ldap.ext -out e2e-ldap.crt 2>/dev/null
chown openldap:openldap e2e-ldap.key e2e-ldap.crt e2e-ca.crt
ldapmodify -Q -Y EXTERNAL -H ldapi:/// <<LDIF
dn: cn=config
changetype: modify
replace: olcTLSCACertificateFile
olcTLSCACertificateFile: $d/e2e-ca.crt
-
replace: olcTLSCertificateFile
olcTLSCertificateFile: $d/e2e-ldap.crt
-
replace: olcTLSCertificateKeyFile
olcTLSCertificateKeyFile: $d/e2e-ldap.key
LDIF
TLS
"${DC[@]}" exec -T openldap cat /container/run/service/slapd/assets/certs/e2e-ca.crt \
	| "${DC[@]}" exec -T -u root cacti-master sh -c 'mkdir -p /etc/ldap && cat > /etc/ldap/cacti-e2e-ca.crt && echo "TLS_CACERT /etc/ldap/cacti-e2e-ca.crt" > /etc/ldap/ldap.conf'
"${DC[@]}" exec -T cacti-master apachectl -k graceful
web_ready=0
for _ in $(seq 1 30); do
	if "${DC[@]}" exec -T cacti-master curl -fsS -o /dev/null http://127.0.0.1/index.php; then
		web_ready=1
		break
	fi
	sleep 1
done
if [ "$web_ready" -ne 1 ]; then
	echo "FAIL: index.php did not answer after the graceful Apache restart" >&2
	"${DC[@]}" logs --tail 40 cacti-master >&2 || true
	exit 1
fi

# LDAP debug logging records the URI each sign-in connects to.
db "INSERT INTO settings (name, value) VALUES ('ldap_debug', 'on') ON DUPLICATE KEY UPDATE value='on';"

log_lines() {
	"${DC[@]}" exec -T cacti-master sh -c 'wc -l < /var/www/html/log/cacti.log'
}

failures=0

# check_case <label> <server> <port> <port_ssl> <encryption: 0 None, 1 SSL, 2 TLS> [<expected connect URI>]
check_case() {
	local label="$1" server="$2" port="$3" port_ssl="$4" encryption="$5" uri="${6:-}"
	local start

	db "UPDATE user_domains_ldap SET server='${server}', port=${port}, port_ssl=${port_ssl}, encryption=${encryption} WHERE domain_id=1;
		UPDATE user_auth SET failed_attempts=0, locked='', lastfail=0 WHERE id=1001;"

	start=$(log_lines)
	login_post /tmp/c09_ok.jar \
		--data-urlencode "login_username=ldapuser" \
		--data-urlencode "login_password=ldap-e2e-pass" \
		--data-urlencode "realm=1001" >/dev/null
	if body_is_login_page || ! body_has_app_layout; then
		echo "FAIL [$label]: correct password did not sign in (server='$server' encryption=$encryption)" >&2
		failures=$((failures + 1))
	else
		echo "ok   [$label]: correct password signs in"
	fi

	if [ -n "$uri" ]; then
		if "${DC[@]}" exec -T cacti-master sh -c "tail -n +$((start + 1)) /var/www/html/log/cacti.log" \
			| awk -v want="LDAP: Connect using ${uri}" \
				'length($0) >= length(want) && substr($0, length($0) - length(want) + 1) == want { found = 1 } END { exit !found }'; then
			echo "ok   [$label]: connects to ${uri}"
		else
			echo "FAIL [$label]: no 'LDAP: Connect using ${uri}' log line" >&2
			failures=$((failures + 1))
		fi
	fi

	login_post /tmp/c09_bad.jar \
		--data-urlencode "login_username=ldapuser" \
		--data-urlencode "login_password=wrong-password" \
		--data-urlencode "realm=1001" >/dev/null
	if ! body_is_login_page; then
		echo "FAIL [$label]: wrong password left the login page (server='$server' encryption=$encryption)" >&2
		failures=$((failures + 1))
	else
		echo "ok   [$label]: wrong password stays on the login page"
	fi
}

echo "[09] Server(s) forms and encryption modes"
check_case 'None, bare host and port'           'openldap'                                  389  636 0 'ldap://openldap:389'
check_case 'None, ldap:// URI'                  'ldap://openldap'                           389  636 0 'ldap://openldap'
check_case 'None, ldap:// URI with its port'    'ldap://openldap:389'                       3899 636 0 'ldap://openldap:389'
check_case 'None, ldaps:// URI'                 'ldaps://openldap:636'                      389  636 0 'ldaps://openldap:636'
check_case 'SSL, bare host'                     'openldap'                                  389  636 1 'ldaps://openldap:636'
check_case 'SSL, ldaps:// URI with its port'    'ldaps://openldap:636'                      389  6360 1 'ldaps://openldap:636'
check_case 'TLS, bare host'                     'openldap'                                  389  636 2 'ldap://openldap:389'
check_case 'TLS, ldap:// URI with its port'     'ldap://openldap:389'                       3899 636 2
check_case 'None, list, first server down'      'cacti-db openldap'                         389  636 0
check_case 'None, URI list, first server down'  'ldap://cacti-db:389 ldap://openldap:389'   389  636 0
check_case 'None, bracketed IPv6 address'       '[::1]'                                     3389 636 0 'ldap://[::1]:3389'
check_case 'None, bare IPv6 address'            '::1'                                       3389 636 0 'ldap://[::1]:3389'
check_case 'SSL, ldap:// URI'                   'ldap://openldap'                           389  636  1 'ldaps://openldap'
check_case 'None, host with its own port'       'openldap:389'                              3899 636  0 'ldap://openldap:389'
# A domain port of 0 falls back to the global LDAP ports, so clear those too
# for the two empty-port cases; the URI then carries no port at all.
db "INSERT INTO settings (name, value) VALUES ('ldap_port', ''), ('ldap_port_ssl', '') ON DUPLICATE KEY UPDATE value='';"
check_case 'None, LDAP port setting 0'          'openldap'                                  0    636  0 'ldap://openldap'
check_case 'SSL, LDAPS port setting 0'          'openldap'                                  389  0    1 'ldaps://openldap'
db "DELETE FROM settings WHERE name IN ('ldap_port', 'ldap_port_ssl');"

if [ "$failures" -ne 0 ]; then
	echo "FAIL: $failures LDAP server form check(s) failed" >&2
	exit 1
fi

echo "PASS: LDAP sign-in for every Server(s) form and encryption mode"
