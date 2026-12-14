#!/usr/bin/env bash
# Boot the develop e2e compose stack (Cacti + MariaDB + OpenLDAP) and drive
# LDAP domain login through index.php.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO_DIR="$(cd "$SCRIPT_DIR/../.." && pwd)"
COMPOSE_PROJECT="${COMPOSE_PROJECT:-cacti_ldap_e2e_$$}"
export HOST_PORT="${HOST_PORT:-18090}"

cleanup() {
	cd "$SCRIPT_DIR"
	docker compose -p "$COMPOSE_PROJECT" down -v --remove-orphans >/dev/null 2>&1 || true
}
trap cleanup EXIT

cd "$SCRIPT_DIR"

echo "[ldap-e2e] building stack on HOST_PORT=${HOST_PORT}"
docker compose -p "$COMPOSE_PROJECT" up -d --build

echo "[ldap-e2e] waiting for Cacti"
ready=0
for _ in $(seq 1 60); do
	if docker compose -p "$COMPOSE_PROJECT" exec -T cacti curl -fsS http://127.0.0.1/ >/dev/null 2>&1; then
		ready=1
		break
	fi
	sleep 3
done
if [ "$ready" -ne 1 ]; then
	echo "[ldap-e2e] Cacti never became ready" >&2
	docker compose -p "$COMPOSE_PROJECT" logs --no-color >&2 || true
	exit 1
fi

DC=(docker compose -p "$COMPOSE_PROJECT")

run_curl() {
	"${DC[@]}" exec -T cacti curl -sS -b "$1" -c "$1" "${@:2}"
}

login_post() {
	local jar="$1"
	shift

	"${DC[@]}" exec -T cacti rm -f "$jar"
	run_curl "$jar" -L -o /tmp/ldap_form 'http://127.0.0.1/'
	local csrf
	csrf=$("${DC[@]}" exec -T cacti php /var/www/html/tests/e2e/extract_csrf.php /tmp/ldap_form || true)
	if [ -z "$csrf" ]; then
		echo "FAIL: could not extract __csrf_magic token" >&2
		"${DC[@]}" exec -T cacti head -c 800 /tmp/ldap_form >&2 || true
		exit 1
	fi

	run_curl "$jar" -L \
		-o /tmp/ldap_post \
		-w '%{url_effective}' \
		--data-urlencode "action=login" \
		--data-urlencode "__csrf_magic=$csrf" \
		"$@" \
		'http://127.0.0.1/'
}

body_is_login_page() {
	"${DC[@]}" exec -T cacti grep -q '<title>Login to Cacti</title>' /tmp/ldap_post
}

body_has_app_layout() {
	"${DC[@]}" exec -T cacti grep -qE "id='main_logo'|id=\"main_logo\"|class='cactiPageHead'|class=\"cactiPageHead\"" /tmp/ldap_post
}

echo "[ldap-e2e] valid LDAP credentials with realm 1001 log in"
FINAL_URL=$(login_post /tmp/c_ldap_ok.jar \
	--data-urlencode "login_username=ldapuser" \
	--data-urlencode "login_password=ldap-e2e-pass" \
	--data-urlencode "realm=1001")
if echo "$FINAL_URL" | grep -q 'auth_login\.php'; then
	echo "FAIL: valid LDAP login redirected to auth_login.php ($FINAL_URL)" >&2
	exit 1
fi
if body_is_login_page; then
	echo "FAIL: valid LDAP login still rendered the login page" >&2
	"${DC[@]}" exec -T cacti head -c 800 /tmp/ldap_post >&2 || true
	exit 1
fi
if ! body_has_app_layout; then
	echo "FAIL: valid LDAP login missing application layout marker" >&2
	"${DC[@]}" exec -T cacti head -c 800 /tmp/ldap_post >&2 || true
	exit 1
fi

echo "[ldap-e2e] wrong LDAP password stays on the login page"
login_post /tmp/c_ldap_bad.jar \
	--data-urlencode "login_username=ldapuser" \
	--data-urlencode "login_password=wrong-password" \
	--data-urlencode "realm=1001" >/dev/null
if ! body_is_login_page; then
	echo "FAIL: bad LDAP password did not stay on the login page" >&2
	exit 1
fi

echo "[ldap-e2e] empty LDAP password stays on the login page"
login_post /tmp/c_ldap_empty.jar \
	--data-urlencode "login_username=ldapuser" \
	--data-urlencode "login_password=" \
	--data-urlencode "realm=1001" >/dev/null
if ! body_is_login_page; then
	echo "FAIL: empty LDAP password did not stay on the login page" >&2
	exit 1
fi

echo "[ldap-e2e] forged realm 2 does not skip the bind"
BEFORE=$("${DC[@]}" exec -T mariadb mariadb -ucactiuser -pcactiuser cacti -Nse \
	"SELECT COUNT(*) FROM user_auth WHERE username='attacker'")
login_post /tmp/c_ldap_forge.jar \
	--data-urlencode "login_username=attacker" \
	--data-urlencode "login_password=anything" \
	--data-urlencode "realm=2" >/dev/null
if ! body_is_login_page; then
	echo "FAIL: forged realm 2 left the login page — bind skip is back" >&2
	exit 1
fi
AFTER=$("${DC[@]}" exec -T mariadb mariadb -ucactiuser -pcactiuser cacti -Nse \
	"SELECT COUNT(*) FROM user_auth WHERE username='attacker'")
if [ "$AFTER" != "$BEFORE" ]; then
	echo "FAIL: forged realm 2 created a user_auth row (before=$BEFORE after=$AFTER)" >&2
	exit 1
fi

# The image otherwise grants each user read access only to their own entry.
# Permit authenticated users to read this fixture group for the membership gate.
"${DC[@]}" exec -T openldap ldapmodify -Q -Y EXTERNAL -H ldapi:/// <<'LDIF'
dn: olcDatabase={1}mdb,cn=config
changetype: modify
add: olcAccess
olcAccess: {2}to dn.base="cn=cacti-operators,ou=groups,dc=example,dc=org" by users read by * none
olcAccess: {3}to dn.base="ou=users,dc=example,dc=org" by users read by * none
LDIF

echo "[ldap-e2e] first login provisions claims with a required DN group"
"${DC[@]}" exec -T mariadb mariadb -ucactiuser -pcactiuser cacti -e \
	"UPDATE login_providers SET user_id=1, parameters=JSON_SET(parameters, '$.mode', 2, '$.specific_dn', 'cn=admin,dc=example,dc=org', '$.specific_password', 'adminpassword', '$.group_dn', 'cn=cacti-operators,ou=groups,dc=example,dc=org', '$.group_attrib', 'member', '$.group_member_type', 1, '$.claim_full_name', 'displayName', '$.claim_email', 'mail') WHERE id=1;"
login_post /tmp/c_ldap_claims.jar \
	--data-urlencode "login_username=claimuser" \
	--data-urlencode "login_password=ldap-e2e-pass" \
	--data-urlencode "realm=1001" >/dev/null
if ! body_has_app_layout || body_is_login_page; then
	echo "FAIL: first LDAP claim login did not reach the application" >&2
	"${DC[@]}" exec -T openldap ldapsearch -x -H ldap://127.0.0.1 -b 'cn=cacti-operators,ou=groups,dc=example,dc=org' -D 'cn=claimuser,ou=users,dc=example,dc=org' -w ldap-e2e-pass -LLL member >&2 || true
	"${DC[@]}" exec -T cacti tail -60 /var/www/html/log/cacti.log >&2 || true
	"${DC[@]}" exec -T cacti head -c 3000 /tmp/ldap_post >&2 || true
	exit 1
fi
CLAIMS=$("${DC[@]}" exec -T mariadb mariadb -ucactiuser -pcactiuser cacti -Nse \
	"SELECT CONCAT(full_name, '|', email_address) FROM user_auth WHERE username='claimuser' AND realm=1001")
if [ "$CLAIMS" != 'Claim User|claimuser@example.org' ]; then
	echo "FAIL: LDAP claim attributes were not applied to the provisioned account" >&2
	exit 1
fi

echo "[ldap-e2e] a valid bind without group membership cannot provision an account"
login_post /tmp/c_ldap_outside.jar \
	--data-urlencode "login_username=outsideuser" \
	--data-urlencode "login_password=ldap-e2e-pass" \
	--data-urlencode "realm=1001" >/dev/null
OUTSIDE=$("${DC[@]}" exec -T mariadb mariadb -ucactiuser -pcactiuser cacti -Nse \
	"SELECT COUNT(*) FROM user_auth WHERE username='outsideuser'")
if ! body_is_login_page || [ "$OUTSIDE" != 0 ]; then
	echo "FAIL: LDAP group restriction admitted or provisioned a nonmember" >&2
	exit 1
fi

echo "[ldap-e2e] resolved-DN membership also accepts the group member"
"${DC[@]}" exec -T mariadb mariadb -ucactiuser -pcactiuser cacti -e \
	"UPDATE login_providers SET parameters=JSON_SET(parameters, '$.group_member_type', 2) WHERE id=1;"
login_post /tmp/c_ldap_dn.jar \
	--data-urlencode "login_username=claimuser" \
	--data-urlencode "login_password=ldap-e2e-pass" \
	--data-urlencode "realm=1001" >/dev/null
if ! body_has_app_layout || body_is_login_page; then
	echo "FAIL: resolved-DN group membership rejected the member" >&2
	exit 1
fi

db_value() {
	"${DC[@]}" exec -T mariadb mariadb -ucactiuser -pcactiuser cacti -Nse "$1"
}

provider_set() {
	db_value "UPDATE login_providers SET parameters=JSON_SET(parameters, $1) WHERE id=1"
}

body_says() {
	"${DC[@]}" exec -T cacti grep -qF -- "$1" /tmp/ldap_post
}

# The page a login POST renders is not proof of a session; ask again with the
# cookie jar alone.
jar_is_signed_in_as() {
	run_curl "$1" -L -o /tmp/ldap_check 'http://127.0.0.1/index.php'
	"${DC[@]}" exec -T cacti grep -qF -- "Logged in as $2<" /tmp/ldap_check
}

ldap_accounts() {
	db_value "SELECT COUNT(*) FROM user_auth WHERE realm=1001"
}

# Back to a plain bind with no group requirement.
provider_set "'$.mode', 0, '$.group_dn', '', '$.group_attrib', '', '$.group_member_type', 0"

echo "[ldap-e2e] a signed-in LDAP user keeps the session and logout ends it"
login_post /tmp/c_ldap_session.jar \
	--data-urlencode "login_username=claimuser" \
	--data-urlencode "login_password=ldap-e2e-pass" \
	--data-urlencode "realm=1001" >/dev/null
if ! jar_is_signed_in_as /tmp/c_ldap_session.jar claimuser; then
	echo "FAIL: the LDAP login did not leave an authenticated session" >&2
	exit 1
fi
run_curl /tmp/c_ldap_session.jar -o /dev/null 'http://127.0.0.1/logout.php'
if jar_is_signed_in_as /tmp/c_ldap_session.jar claimuser; then
	echo "FAIL: the LDAP session survived logout" >&2
	exit 1
fi

echo "[ldap-e2e] a user the directory does not know is refused and not provisioned"
BEFORE=$(ldap_accounts)
login_post /tmp/c_ldap_unknown.jar \
	--data-urlencode "login_username=nosuchuser" \
	--data-urlencode "login_password=ldap-e2e-pass" \
	--data-urlencode "realm=1001" >/dev/null
if ! body_is_login_page || jar_is_signed_in_as /tmp/c_ldap_unknown.jar nosuchuser || [ "$(ldap_accounts)" != "$BEFORE" ]; then
	echo "FAIL: an unknown LDAP user was admitted or provisioned" >&2
	exit 1
fi

echo "[ldap-e2e] an account disabled in Cacti is refused despite a valid bind"
db_value "UPDATE user_auth SET enabled='' WHERE username='claimuser' AND realm=1001"
login_post /tmp/c_ldap_disabled.jar \
	--data-urlencode "login_username=claimuser" \
	--data-urlencode "login_password=ldap-e2e-pass" \
	--data-urlencode "realm=1001" >/dev/null
if ! body_is_login_page || ! body_says 'User account disabled.' || jar_is_signed_in_as /tmp/c_ldap_disabled.jar claimuser; then
	echo "FAIL: a disabled account signed in through LDAP" >&2
	exit 1
fi

echo "[ldap-e2e] an account locked in Cacti is refused despite a valid bind"
db_value "UPDATE user_auth SET enabled='on', locked='on' WHERE username='claimuser' AND realm=1001"
login_post /tmp/c_ldap_locked.jar \
	--data-urlencode "login_username=claimuser" \
	--data-urlencode "login_password=ldap-e2e-pass" \
	--data-urlencode "realm=1001" >/dev/null
if ! body_is_login_page || jar_is_signed_in_as /tmp/c_ldap_locked.jar claimuser; then
	echo "FAIL: a locked account signed in through LDAP" >&2
	exit 1
fi
db_value "UPDATE user_auth SET locked='' WHERE username='claimuser' AND realm=1001"

# Every fixture user has the same password, so each name below would sign in
# if its metacharacters reached the directory as syntax. 'nested' sits one
# level below the DN template; the wildcards match claimuser in a search.
echo "[ldap-e2e] DN metacharacters in the username do not reach another entry"
BEFORE=$(ldap_accounts)
login_post /tmp/c_ldap_dn.jar \
	--data-urlencode "login_username=nested,ou=other" \
	--data-urlencode "login_password=ldap-e2e-pass" \
	--data-urlencode "realm=1001" >/dev/null
if ! body_is_login_page || [ "$(ldap_accounts)" != "$BEFORE" ]; then
	echo "FAIL: a username carrying DN syntax bound as an entry outside the template" >&2
	exit 1
fi

echo "[ldap-e2e] filter metacharacters in the username do not widen the search"
provider_set "'$.mode', 2"
for name in 'claim*' '*' 'claimuser)(|(cn=*' 'nosuchuser)(|(cn=claimuser'; do
	login_post /tmp/c_ldap_filter.jar \
		--data-urlencode "login_username=$name" \
		--data-urlencode "login_password=ldap-e2e-pass" \
		--data-urlencode "realm=1001" >/dev/null
	if ! body_is_login_page || [ "$(ldap_accounts)" != "$BEFORE" ]; then
		echo "FAIL: the username '$name' matched a directory entry" >&2
		exit 1
	fi
done

echo "[ldap-e2e] directory group membership grants and revokes the mapped User Group"
# Groups are looked up by name under the search base, so it has to span them.
provider_set "'$.search_base', 'dc=example,dc=org'"
db_value "DELETE FROM user_auth_group WHERE name='LDAP e2e operators'; INSERT INTO user_auth_group (name, description, enabled, auto_assignments) VALUES ('LDAP e2e operators', 'ldap_login_docker.sh', 'on', JSON_OBJECT('1', 'cacti-operators'))"
mapped() {
	db_value "SELECT COUNT(*) FROM user_auth_group_members AS m INNER JOIN user_auth_group AS g ON g.id = m.group_id INNER JOIN user_auth AS u ON u.id = m.user_id WHERE g.name = 'LDAP e2e operators' AND u.username = '$1' AND u.realm = 1001"
}
for name in claimuser ldapuser; do
	login_post /tmp/c_ldap_map.jar \
		--data-urlencode "login_username=$name" \
		--data-urlencode "login_password=ldap-e2e-pass" \
		--data-urlencode "realm=1001" >/dev/null
	if ! body_has_app_layout; then
		echo "FAIL: $name could not sign in for the group mapping check" >&2
		exit 1
	fi
done
if [ "$(mapped claimuser)" != 1 ] || [ "$(mapped ldapuser)" != 0 ]; then
	echo "FAIL: the directory group was not mapped to its members only" >&2
	exit 1
fi
db_value "UPDATE user_auth_group SET auto_assignments = JSON_OBJECT('1', 'cacti-auditors') WHERE name='LDAP e2e operators'"
login_post /tmp/c_ldap_map.jar \
	--data-urlencode "login_username=claimuser" \
	--data-urlencode "login_password=ldap-e2e-pass" \
	--data-urlencode "realm=1001" >/dev/null
if [ "$(mapped claimuser)" != 0 ]; then
	echo "FAIL: a directory group the user is not in still grants the User Group" >&2
	exit 1
fi
db_value "DELETE FROM user_auth_group WHERE name='LDAP e2e operators'"
provider_set "'$.search_base', 'ou=users,dc=example,dc=org'"

echo "[ldap-e2e] anonymous searching finds nobody in a directory that denies anonymous reads"
provider_set "'$.mode', 1"
login_post /tmp/c_ldap_anon.jar \
	--data-urlencode "login_username=claimuser" \
	--data-urlencode "login_password=ldap-e2e-pass" \
	--data-urlencode "realm=1001" >/dev/null
if ! body_is_login_page || jar_is_signed_in_as /tmp/c_ldap_anon.jar claimuser; then
	echo "FAIL: an anonymous search that returns nothing still signed the user in" >&2
	exit 1
fi
provider_set "'$.mode', 0"

# tls_certificate 0 is "never", 2 is "demand" (LDAP_OPT_X_TLS_*). encryption 1
# is LDAPS on port_ssl and 2 is StartTLS on port.
tls_login() {
	provider_set "'$.encryption', $1, '$.tls_certificate', $2"
	login_post /tmp/c_ldap_tls.jar \
		--data-urlencode "login_username=claimuser" \
		--data-urlencode "login_password=ldap-e2e-pass" \
		--data-urlencode "realm=1001" >/dev/null
}

# libldap reads its TLS settings once per process, so each phase below starts
# with fresh Apache workers; otherwise a worker left over from one phase could
# answer the next with the previous phase's verification mode. No request is
# in flight between phases, so a graceful restart retires every idle worker
# at once.
restart_workers() {
	"${DC[@]}" exec -T -u root cacti apache2ctl -k graceful 2>/dev/null
	for _ in $(seq 1 30); do
		if "${DC[@]}" exec -T cacti curl -fsS -o /dev/null http://127.0.0.1/ 2>/dev/null; then
			return 0
		fi
		sleep 1
	done
	echo "FAIL: Apache did not come back after a restart" >&2
	exit 1
}

# Control for the refusal below: with verification off the same untrusted
# certificate is accepted, so the refusal is Cacti's tls_certificate setting
# at work and not a listener that is down.
echo "[ldap-e2e] LDAPS and StartTLS sign in when certificate verification is off"
restart_workers
for encryption in 1 2; do
	tls_login "$encryption" 0
	if ! jar_is_signed_in_as /tmp/c_ldap_tls.jar claimuser; then
		echo "FAIL: encryption mode $encryption did not sign in with verification off" >&2
		exit 1
	fi
done

echo "[ldap-e2e] LDAPS and StartTLS refuse a server certificate from an unknown CA"
restart_workers
for encryption in 1 2; do
	tls_login "$encryption" 2
	if ! body_is_login_page || jar_is_signed_in_as /tmp/c_ldap_tls.jar claimuser; then
		echo "FAIL: encryption mode $encryption accepted an unverifiable certificate" >&2
		exit 1
	fi
done

echo "[ldap-e2e] LDAPS and StartTLS sign in once the directory's CA is trusted"
"${DC[@]}" exec -T openldap cat /etc/ldap/tls/ca.crt \
	| "${DC[@]}" exec -T -u root cacti sh -c 'mkdir -p /etc/ldap && cat > /etc/ssl/certs/ldap-e2e-ca.pem && printf "TLS_CACERT /etc/ssl/certs/ldap-e2e-ca.pem\n" > /etc/ldap/ldap.conf'
restart_workers
for encryption in 1 2; do
	tls_login "$encryption" 2
	if ! jar_is_signed_in_as /tmp/c_ldap_tls.jar claimuser; then
		echo "FAIL: encryption mode $encryption did not sign in with a verified certificate" >&2
		"${DC[@]}" exec -T cacti tail -20 /var/www/html/log/cacti.log >&2 || true
		exit 1
	fi
done

echo "[ldap-e2e] a wrong password is still refused over TLS"
provider_set "'$.encryption', 1, '$.tls_certificate', 2"
login_post /tmp/c_ldap_tls_bad.jar \
	--data-urlencode "login_username=claimuser" \
	--data-urlencode "login_password=wrong-password" \
	--data-urlencode "realm=1001" >/dev/null
if ! body_is_login_page || jar_is_signed_in_as /tmp/c_ldap_tls_bad.jar claimuser; then
	echo "FAIL: a wrong password signed in over LDAPS" >&2
	exit 1
fi
provider_set "'$.encryption', 0"

echo "PASS: LDAP login bind, rejection, forged realm, provisioning claims, DN groups, account state, escaping, group mapping and TLS"
