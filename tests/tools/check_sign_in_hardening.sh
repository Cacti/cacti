#!/usr/bin/env bash
# Run only against a disposable Cacti CI database: this changes settings and
# accounts, and restores them on exit.
# PHP snippets and SQL are single-quoted on purpose.
# shellcheck disable=SC2016
set -euo pipefail
trap 'echo "Sign-in hardening check failed at line $LINENO" >&2' ERR
base=${CACTI_TEST_URL:-http://127.0.0.1/cacti}
fixtures=$(cd "$(dirname "$0")/../fixtures" && pwd)
tmp=$(mktemp -d)
sql() { mysql --batch --skip-column-names cacti -e "$1"; }
# SQL that restore() runs, in order, to undo what a check set up
cleanup=()
ldap_pid=

setting() { sql "SELECT value FROM settings WHERE name='$1'"; }
saved_guest=$(setting guest_user)
saved_auth=$(setting auth_method)
saved_guest_enabled=$(sql "SELECT enabled FROM user_auth WHERE id=3")
saved_admin_hash=$(sql "SELECT password FROM user_auth WHERE id=1")
saved_guest_realms=$(sql "SELECT realm_id FROM user_auth_realm WHERE user_id=3")
saved_admin_change=$(sql "SELECT IFNULL(must_change_password,'') FROM user_auth WHERE id=1")
restore() {
    set +e
    sql "REPLACE INTO settings (name,value) VALUES ('guest_user','$saved_guest'), ('auth_method','$saved_auth')"
    sql "UPDATE user_auth SET enabled='$saved_guest_enabled' WHERE id=3"
    sql "DELETE FROM user_auth_realm WHERE user_id=3"
    for realm in $saved_guest_realms; do
        sql "INSERT INTO user_auth_realm (realm_id,user_id) VALUES ($realm,3)"
    done
    sql "UPDATE user_auth SET password='$saved_admin_hash', must_change_password='$saved_admin_change' WHERE id=1"
    for statement in "${cleanup[@]}"; do
        sql "$statement"
    done
    [[ -z $ldap_pid ]] || kill "$ldap_pid"
    rm -rf "$tmp"
}
trap restore EXIT

# fetch <session> <page> [curl args]: print the HTTP status, keep the body
fetch() {
    local session=$1 page=$2
    shift 2
    curl -sS --max-time 30 -b "$tmp/$session.cookies" -c "$tmp/$session.cookies" \
        -o "$tmp/body" -w '%{http_code}' "$@" "$base/$page"
}
denied() { grep -q 'You are not permitted to access this section of Cacti' "$tmp/body"; }
token() { sed -n 's/.*var csrfMagicToken = "\([^"]*\)";.*/\1/p' "$tmp/body" | head -1; }
fail() { echo "$1" >&2; exit 1; }

# keep_setting <name>: put the setting back as it was when the checks end
keep_setting() {
    if [[ $(sql "SELECT COUNT(*) FROM settings WHERE name='$1'") == 1 ]]; then
        local value
        value=$(setting "$1")
        cleanup+=("REPLACE INTO settings (name,value) VALUES ('$1','${value//\'/\'\'}')")
    else
        cleanup+=("DELETE FROM settings WHERE name='$1'")
    fi
}

# sign_in <session> <user> <password> [realm]: post the sign-in form
sign_in() {
    rm -f "$tmp/$1.cookies"
    fetch "$1" index.php >/dev/null
    fetch "$1" index.php --data-urlencode "__csrf_magic=$(token)" --data-urlencode "login_username=$2" \
        --data-urlencode "login_password=$3" -d "action=login&realm=${4:-0}" >/dev/null
}
signed_in() {
    fetch "$1" "${2:-index.php}" >/dev/null
    ! grep -q 'login_username' "$tmp/body"
}
admin_password=
admin_sign_in() {
    if [[ -z $admin_password ]]; then
        admin_password=$(openssl rand -hex 20)
        local hash
        hash=$(printf '%s' "$admin_password" | php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);')
        sql "UPDATE user_auth SET password='$hash', must_change_password='' WHERE id=1"
    fi
    sign_in "$1" admin "$admin_password"
    signed_in "$1" || fail 'The administrator could not sign in'
}

# A guest session gets the guest account's realms and no others: give the
# guest account View Graphs (7) only.
check_guest() {
    sql "DELETE FROM user_auth_realm WHERE user_id=3"
    sql "INSERT INTO user_auth_realm (realm_id,user_id) VALUES (7,3)"
    sql "REPLACE INTO settings (name,value) VALUES ('guest_user','3'), ('auth_method','1')"
    sql "UPDATE user_auth SET enabled='on' WHERE id=3"
    for page in auth_profile.php graph_realtime.php; do
        rm -f "$tmp/anon.cookies"
        fetch anon "$page" >/dev/null
        denied || { echo "The guest account reached $page without its realm" >&2; exit 1; }
    done
    rm -f "$tmp/anon.cookies"
    fetch anon 'graph_view.php?action=list' >/dev/null
    grep -q "id='graph_list'" "$tmp/body" || { echo 'The guest account lost View Graphs' >&2; exit 1; }
    fetch anon 'graph_view.php?action=list' >/dev/null
    grep -q "id='graph_list'" "$tmp/body" || { echo 'A bound guest session lost View Graphs' >&2; exit 1; }
    sql "DELETE FROM user_auth_realm WHERE user_id=3 AND realm_id=7"
    fetch anon 'graph_view.php?action=list' >/dev/null
    denied || { echo 'A bound guest session kept View Graphs after it was removed' >&2; exit 1; }
    sql "INSERT IGNORE INTO user_auth_realm (realm_id,user_id) VALUES (7,3)"
    sql "REPLACE INTO settings (name,value) VALUES ('guest_user','$saved_guest')"
}

# A legacy No Authentication setting moves to local sign-in and signs no one in.
check_noauth() {
    sql "REPLACE INTO settings (name,value) VALUES ('auth_method','0')"
    rm -f "$tmp/noauth.cookies"
    status=$(fetch noauth index.php)
    [[ $status == 200 ]] && grep -q 'login_username' "$tmp/body" || { echo "No Authentication did not show the sign-in form ($status)" >&2; exit 1; }
    [[ $(setting auth_method) == 1 ]]
    [[ $(sql "SELECT password FROM user_auth WHERE id=1") == "$saved_admin_hash" ]]
}

# Group policy changes are accepted only by POST.
check_group_policy() {
    admin_sign_in admin
    fetch admin user_group_admin.php >/dev/null
    grep -q 'user_group_admin.php' "$tmp/body" || fail 'The administrator could not open user groups'
    status=$(fetch admin 'user_group_admin.php?update_policy=1&tab=permsg&id=1&policy_graphs=2')
    [[ $status == 405 ]] || { echo "A GET group policy update returned $status" >&2; exit 1; }
}

# Logging out everywhere ends the account's other sessions and keeps this one.
# Needs database sessions ($cacti_db_session = true in include/config.php).
check_logout_everywhere() {
    admin_sign_in here
    admin_sign_in other
    (( $(sql "SELECT COUNT(*) FROM sessions WHERE user_id=1") >= 2 )) ||
        fail 'logout_everywhere needs database sessions: set $cacti_db_session = true'
    fetch here auth_profile.php >/dev/null
    status=$(fetch here auth_profile.php --data-urlencode "__csrf_magic=$(token)" -d 'action=logout_everywhere')
    [[ $status == 200 ]] || fail "Logging out everywhere returned $status"
    signed_in other && fail 'Another session stayed signed in after logging out everywhere'
    signed_in here || fail 'Logging out everywhere ended the session that asked for it'
}

# csrf_token_secret <secret> <session id> <token>: print the hash that signed the token with this secret, if any
csrf_token_secret() {
    CSRF_SECRET=$1 php -r '
        [$sid, $token] = array_slice($argv, 1);
        [$type, $value] = explode(":", explode(";", $token)[0], 2) + ["", ""];
        [$hash, $time] = explode(",", $value, 2) + ["", ""];
        foreach (["sha1", "sha256"] as $algo) {
            $secret = getenv("CSRF_SECRET");
            if ($type === "sid" && hash_equals(hash_hmac($algo, hash_hmac($algo, "$time:$sid", $secret), $secret), $hash)) {
                echo $algo;
            }
        }' "$2" "$3"
}

# Form tokens are signed with a secret of this install, not a value shipped
# with Cacti or one that can be fetched over HTTP.
check_csrf_secret() {
    rm -f "$tmp/csrf.cookies"
    fetch csrf index.php >/dev/null
    fetch csrf index.php >/dev/null
    local sid csrf_token shipped=include/vendor/csrf/csrf-secret.php
    sid=$(awk '$6 == "Cacti" {print $7}' "$tmp/csrf.cookies")
    csrf_token=$(token)
    [[ -n $sid && $csrf_token == sid:* ]] || fail "No session token on the sign-in page ($csrf_token)"
    if [[ -f $shipped ]] && [[ -n $(csrf_token_secret "$(cat "$shipped")" "$sid" "$csrf_token") ]]; then
        fail "Form tokens are signed with $shipped"
    fi
    # Values once shipped in that file, which an older installer could copy into a packaged secret file
    for value in 5829483104da972116dde2a1e1e444d52df679c0 beb40b5dfd338db7b70095452841717a80ad0bdc; do
        [[ -z $(csrf_token_secret "$value" "$sid" "$csrf_token") ]] || fail 'Form tokens are signed with a secret once shipped with Cacti'
    done
    if [[ $(fetch csrf "$shipped") == 200 ]] && [[ -n $(csrf_token_secret "$(cat "$tmp/body")" "$sid" "$csrf_token") ]]; then
        fail 'The form token secret can be fetched over HTTP'
    fi
    # Without a packager-managed secret file the install keeps its own secret in settings.
    if ! grep -q '^\$path_csrf_secret' include/config.php; then
        local secret
        secret=$(setting csrf_secret)
        (( ${#secret} >= 32 )) || fail 'No per-install CSRF secret was stored'
        [[ -n $(csrf_token_secret "$secret" "$sid" "$csrf_token") ]] || fail 'Form tokens are not signed with the stored secret'
    fi
}

# ldap_attempts <user> <realm> <count>: fail to sign in that many times and print failed_attempts
ldap_attempts() {
    for ((attempt = 0; attempt < $3; attempt++)); do
        sign_in ldap "$1" "wrong-$attempt" "$2"
        # a refused attempt shows the sign-in form again; anything else did not reach the sign-in code
        grep -q 'login_username' "$tmp/body" || { echo "attempt $attempt did not return the sign-in form"; return; }
    done
    sql "SELECT CONCAT(failed_attempts, ':', IF(locked = 'on', 'locked', 'open')) FROM user_auth WHERE username='$1' AND realm=$2"
}

# ldap_fixture_user <user> <realm>: a directory account that may view graphs (realm 7)
ldap_fixture_user() {
    sql "INSERT INTO user_auth (username, password, realm, full_name, enabled) VALUES ('$1', '', $2, '$1', 'on')"
    sql "INSERT INTO user_auth_realm (realm_id, user_id) SELECT 7, id FROM user_auth WHERE username='$1' AND realm=$2"
    cleanup+=("DELETE FROM user_auth_realm WHERE user_id IN (SELECT id FROM user_auth WHERE username='$1' AND realm=$2)"
        "DELETE FROM user_auth WHERE username='$1' AND realm=$2")
}
reset_attempts() { sql "UPDATE user_auth SET failed_attempts=0, lastfail=0, locked='' WHERE username='$1'"; }

start_ldap_standin() {
    standin_port=$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1];')
    php "$fixtures/Core/LdapBindStandIn.php" "$standin_port" 300 directory-password &
    ldap_pid=$!
    for ((wait = 0; wait < 50; wait++)); do
        php -r 'exit(@fsockopen("127.0.0.1", (int) $argv[1]) ? 0 : 1);' "$standin_port" && return
        sleep 0.1
    done
    fail 'The LDAP stand-in did not start'
}

# A directory that cannot be reached, or that rejects the search account, does
# not count toward a user's lockout. A rejected user password still does, and
# the right one still signs in.
check_ldap_lockout() {
    local name closed_port
    for name in auth_method secpass_lockfailed secpass_unlocktime ldap_server ldap_port ldap_port_ssl ldap_version \
        ldap_encryption ldap_referrals ldap_mode ldap_dn ldap_search_base ldap_search_filter ldap_specific_dn \
        ldap_specific_password ldap_group_require ldap_search_account_alert; do
        keep_setting "$name"
    done
    # A port nothing listens on: the directory is unreachable.
    closed_port=$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1];')
    sql "REPLACE INTO settings (name,value) VALUES ('auth_method','3'), ('secpass_lockfailed','3'), ('secpass_unlocktime','1440'),
        ('ldap_server','127.0.0.1'), ('ldap_port','$closed_port'), ('ldap_port_ssl','$closed_port'), ('ldap_version','3'),
        ('ldap_encryption','0'), ('ldap_referrals','0'), ('ldap_mode','2'), ('ldap_dn','uid=<username>,dc=example,dc=test'),
        ('ldap_search_base','dc=example,dc=test'), ('ldap_search_filter','(uid=<username>)'),
        ('ldap_specific_dn','cn=search,dc=example,dc=test'), ('ldap_specific_password','search-account'), ('ldap_group_require','')"
    ldap_fixture_user p5ldap 3
    [[ $(ldap_attempts p5ldap 3 4) == 0:open ]] || fail 'Sign-in attempts while the LDAP directory was unreachable counted toward the lockout'

    start_ldap_standin
    sql "REPLACE INTO settings (name,value) VALUES ('ldap_port','$standin_port')"
    [[ $(ldap_attempts p5ldap 3 4) == 0:open ]] || fail 'A rejected LDAP search account counted toward the user lockout'

    sql "REPLACE INTO settings (name,value) VALUES ('ldap_mode','0')"
    [[ $(ldap_attempts p5ldap 3 1) == 1:open ]] || fail 'A rejected LDAP password did not count toward the lockout'
    reset_attempts p5ldap
    sign_in ldap p5ldap directory-password 3
    signed_in ldap || fail 'An LDAP user could not sign in with the right password'
    [[ $(ldap_attempts p5ldap 3 3) == 3:locked ]] || fail 'Rejected LDAP passwords did not lock the account'

    # The same rules for an LDAP domain.
    sql "REPLACE INTO settings (name,value) VALUES ('auth_method','4')"
    sql "INSERT INTO user_domains (domain_id, domain_name, type, enabled, user_id) VALUES (77, 'p5domain', 1, 'on', 0)"
    sql "INSERT INTO user_domains_ldap (domain_id, server, port, port_ssl, proto_version, encryption, referrals, mode, dn,
        group_require, group_dn, group_attrib, group_member_type, search_base, search_filter, specific_dn, specific_password)
        VALUES (77, '127.0.0.1', $closed_port, $closed_port, 3, 0, 0, 2, 'uid=<username>,dc=example,dc=test', '', '', '', 1,
        'dc=example,dc=test', '(uid=<username>)', 'cn=search,dc=example,dc=test', 'search-account')"
    cleanup+=('DELETE FROM user_domains_ldap WHERE domain_id=77' 'DELETE FROM user_domains WHERE domain_id=77')
    ldap_fixture_user p5dom 1077
    [[ $(ldap_attempts p5dom 1077 4) == 0:open ]] || fail 'Sign-in attempts while the domain directory was unreachable counted toward the lockout'
    sql "UPDATE user_domains_ldap SET port=$standin_port WHERE domain_id=77"
    [[ $(ldap_attempts p5dom 1077 4) == 0:open ]] || fail 'A rejected domain search account counted toward the user lockout'
    sql "UPDATE user_domains_ldap SET mode=0 WHERE domain_id=77"
    [[ $(ldap_attempts p5dom 1077 1) == 1:open ]] || fail 'A rejected domain password did not count toward the lockout'
    sign_in ldap p5dom directory-password 1077
    signed_in ldap || fail 'A domain user could not sign in with the right password'
}

# The domain edit page never contains the stored bind password, and saving it
# with the field left blank keeps that password.
check_domain_secret() {
    local marker save
    marker="bind-$(openssl rand -hex 8)"
    sql "INSERT INTO user_domains (domain_id, domain_name, type, enabled, user_id) VALUES (78, 'p5secret', 1, 'on', 0)"
    sql "INSERT INTO user_domains_ldap (domain_id, server, port, port_ssl, proto_version, encryption, referrals, mode, dn,
        group_require, group_dn, group_attrib, group_member_type, search_base, search_filter, specific_dn, specific_password)
        VALUES (78, '127.0.0.1', 389, 636, 3, 0, 0, 2, 'uid=<username>,dc=example,dc=test', '', '', '', 1,
        'dc=example,dc=test', '(uid=<username>)', 'cn=search,dc=example,dc=test', '$marker')"
    cleanup+=('DELETE FROM user_domains_ldap WHERE domain_id=78' 'DELETE FROM user_domains WHERE domain_id=78')
    admin_sign_in domain
    fetch domain 'user_domains.php?action=edit&domain_id=78' >/dev/null
    grep -q "id='specific_password'" "$tmp/body" || fail 'The domain edit page has no bind password field'
    grep -qF "$marker" "$tmp/body" && fail 'The domain edit page contains the stored bind password'

    save=(-d 'action=save&save_component_domain_ldap=1&domain_id=78&domain_name=p5secret&type=1&user_id=0&enabled=on'
        -d 'server=127.0.0.1&port=389&port_ssl=636&proto_version=3&encryption=0&referrals=0&mode=2&group_member_type=1'
        -d 'group_dn=&group_attrib=&cn_full_name=&cn_email=&specific_password_confirm='
        --data-urlencode 'dn=uid=<username>,dc=example,dc=test' --data-urlencode 'search_base=dc=example,dc=test'
        --data-urlencode 'search_filter=(uid=<username>)' --data-urlencode 'specific_dn=cn=search,dc=example,dc=test')
    fetch domain user_domains.php --data-urlencode "__csrf_magic=$(token)" "${save[@]}" -d 'specific_password=' >/dev/null
    [[ $(sql "SELECT specific_password FROM user_domains_ldap WHERE domain_id=78") == "$marker" ]] ||
        fail 'Saving the domain with a blank bind password field changed the stored password'
    [[ $(sql "SELECT search_filter FROM user_domains_ldap WHERE domain_id=78") == '(uid=<username>)' ]] ||
        fail 'The domain save did not run'

    fetch domain 'user_domains.php?action=edit&domain_id=78' >/dev/null
    fetch domain user_domains.php --data-urlencode "__csrf_magic=$(token)" "${save[@]}" -d "specific_password=$marker-new" >/dev/null
    [[ $(sql "SELECT specific_password FROM user_domains_ldap WHERE domain_id=78") == "$marker-new" ]] ||
        fail 'A typed bind password did not replace the stored one'
}

for check in "${@:-guest noauth group_policy csrf_secret ldap_lockout domain_secret}"; do
    for name in $check; do
        "check_$name"
        echo "Passed $name"
    done
done
echo 'Sign-in hardening checks passed'
