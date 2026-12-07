#!/usr/bin/env bash
# Run only against a disposable Cacti CI database: this changes settings and
# accounts, and restores them on exit.
# PHP snippets and SQL are single-quoted on purpose.
# shellcheck disable=SC2016
set -euo pipefail
trap 'echo "Sign-in hardening check failed at line $LINENO" >&2' ERR
base=${CACTI_TEST_URL:-http://127.0.0.1/cacti}
tmp=$(mktemp -d)
sql() { mysql --batch --skip-column-names cacti -e "$1"; }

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

for check in "${@:-guest noauth group_policy}"; do
    for name in $check; do
        "check_$name"
        echo "Passed $name"
    done
done
echo 'Sign-in hardening checks passed'
